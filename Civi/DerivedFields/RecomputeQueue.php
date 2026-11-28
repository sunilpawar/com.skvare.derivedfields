<?php

namespace Civi\DerivedFields;

/**
 * SQL queue of pending recomputes, drained by the scheduled job.
 *
 * Items are plain arrays: ['field_id' => int, 'ids' => int[]|null, 'trigger' => string].
 */
class RecomputeQueue {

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
    $summary = ['items' => 0, 'fields' => [], 'errors' => []];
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
        if ($data['ids'] === NULL && !empty($item->submit_time)) {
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
      try {
        // NULL IDs mean a full recompute; run() handles both and propagates.
        foreach (Recomputer::run($work, 'queue') as $fid => $rows) {
          $summary['fields'][$fid] = $rows;
        }
      }
      catch (\Throwable $e) {
        $summary['errors'][] = $e->getMessage();
      }
      foreach ($claimed as $item) {
        $queue->deleteItem($item);
        $summary['items']++;
      }
    }
    return $summary;
  }

}
