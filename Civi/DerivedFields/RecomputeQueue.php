<?php

namespace Civi\DerivedFields;

/**
 * SQL queue of pending recomputes, drained by the scheduled job.
 *
 * Items are plain arrays: ['field_id' => int, 'ids' => int[]|null, 'trigger' => string].
 */
class RecomputeQueue {

  const MAX_ATTEMPTS = 5;

  const FAILED_QUEUE = 'derivedfields_failed';

  public static function failedQueue(): \CRM_Queue_Queue {
    return \Civi::queue(self::FAILED_QUEUE, ['type' => 'Sql', 'reset' => FALSE]);
  }

  public static function status(): array {
    return ['pending' => self::count(), 'failed' => (int) self::failedQueue()->numberOfItems()];
  }

  /** Retry a bounded snapshot so concurrent additions cannot extend the request. */
  public static function retryFailed(): int {
    $failed = self::failedQueue();
    $limit = min(1000, (int) $failed->numberOfItems());
    $retried = 0;
    while ($retried < $limit && ($item = $failed->claimItem(600))) {
      $data = $item->data;
      unset($data['attempts'], $data['last_error']);
      $data['retry'] = TRUE;
      self::queue()->createItem($data);
      $failed->deleteItem($item);
      $retried++;
    }
    return $retried;
  }

  public static function queue(): \CRM_Queue_Queue {
    return \Civi::queue(Util::QUEUE_NAME, [
      'type' => 'Sql',
      'reset' => FALSE,
      'error' => 'delete',
    ]);
  }

  /**
   * @param array $work
   *   field ID => int[] IDs or NULL (all records)
   */
  public static function enqueue(array $work, string $trigger): void {
    $queue = self::queue();
    $batchSize = max(100, (int) (\Civi::settings()->get('derivedfields_batch_size') ?: 5000));
    foreach ($work as $fieldId => $ids) {
      if ($ids === NULL) {
        $queue->createItem(['field_id' => (int) $fieldId, 'ids' => NULL, 'trigger' => $trigger]);
        continue;
      }
      foreach (array_chunk(array_values($ids), $batchSize) as $chunk) {
        $queue->createItem(['field_id' => (int) $fieldId, 'ids' => $chunk, 'trigger' => $trigger]);
      }
    }
  }

  public static function count(): int {
    return (int) self::queue()->numberOfItems();
  }

  /**
   * Process queued items until the queue is empty or time runs out.
   *
   * Items for the same field are merged, so a field queued many times by
   * separate requests is recomputed once.
   *
   * @return array
   *   ['items' => n, 'fields' => [field ID => rows changed], 'errors' => [...]]
   */
  public static function drain(int $deadline): array {
    $queue = self::queue();
    $summary = ['items' => 0, 'fields' => [], 'errors' => [], 'retried' => 0, 'failed' => 0];
    while (time() < $deadline) {
      // Claim a handful of items and merge them.
      $claimed = [];
      $work = [];
      for ($i = 0; $i < 50; $i++) {
        $item = $queue->claimItem(600);
        if (!$item) {
          break;
        }
        $claimed[] = $item;
        $data = $item->data;
        if (!is_array($data) || empty($data['field_id'])) {
          continue;
        }
        $fid = (int) $data['field_id'];
        if (array_key_exists($fid, $work) && $work[$fid] === NULL) {
          continue;
        }
        // A full recompute already ran after this was queued (e.g. "Save and
        // Recompute" in the editor): nothing left to do.
        if ($data['ids'] === NULL && empty($data['attempts']) && empty($data['retry']) && !empty($item->submit_time)) {
          $def = Registry::get($fid);
          if ($def && empty($def['needs_recompute']) && !empty($def['last_full_run_date'])
            && strtotime($def['last_full_run_date']) >= strtotime($item->submit_time)) {
            continue;
          }
        }
        $work[$fid] = ($data['ids'] === NULL) ? NULL : array_merge($work[$fid] ?? [], $data['ids']);
      }
      if (!$claimed) {
        break;
      }
      $errors = [];
      try {
        // NULL IDs mean a full recompute; run() handles both and propagates.
        // With the deadline, a full recompute stops between batches and
        // saves its progress for the scheduled job to continue.
        foreach (Recomputer::run($work, 'queue', $deadline) as $fid => $rows) {
          $summary['fields'][$fid] = $rows;
          if (is_string($rows) && strpos($rows, 'error: ') === 0) {
            $errors[] = "$fid: $rows";
          }
        }
      }
      catch (\Throwable $e) {
        $errors[] = $e->getMessage();
      }
      $summary['errors'] = array_merge($summary['errors'], $errors);
      foreach ($claimed as $item) {
        if ($errors && is_array($item->data) && !empty($item->data['field_id'])) {
          // Retry the original work, including propagation. Recomputes are
          // idempotent; a dependent failure must not discard its source IDs.
          $data = $item->data;
          $data['attempts'] = (int) ($data['attempts'] ?? 0) + 1;
          $data['last_error'] = implode('; ', $errors);
          if ($data['attempts'] >= self::MAX_ATTEMPTS) {
            self::failedQueue()->createItem($data);
            $summary['failed']++;
          }
          else {
            $delay = min(3600, 60 * (2 ** ($data['attempts'] - 1)));
            $queue->createItem($data, ['release_time' => \CRM_Utils_Time::time() + $delay]);
            $summary['retried']++;
          }
        }
        // Delete only after durable retry/failure storage has succeeded.
        $queue->deleteItem($item);
        $summary['items']++;
      }
    }
    return $summary;
  }

}
