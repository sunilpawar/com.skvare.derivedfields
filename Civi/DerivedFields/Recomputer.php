<?php

namespace Civi\DerivedFields;

/**
 * Orchestrates recomputes: topological order and propagation to fields
 * that read other derived fields.
 */
class Recomputer {

  /**
   * Guard against runaway propagation.
   */
  const MAX_STEPS = 500;

  /**
   * Recompute specific records of specific fields, then everything that
   * depends on them.
   *
   * @param array $work
   *   field ID => int[] record IDs, or NULL for all records of that field.
   * @param string $trigger
   * @param int|null $deadline
   *   Stop starting fields after this time and queue remaining work. A full
   *   recompute (NULL IDs) also stops between batches after it and saves
   *   where it stopped; the scheduled job continues it (see $resume).
   * @param array $resume
   *   field ID => record ID: continue that field's unfinished full
   *   recompute after this ID instead of starting from the first record.
   *
   * @return array
   *   field ID => rows changed
   */
  public static function run(array $work, string $trigger, ?int $deadline = NULL, array $resume = []): array {
    $pending = [];
    foreach ($work as $fieldId => $ids) {
      self::merge($pending, (int) $fieldId, $ids);
    }
    $results = [];
    $blocked = [];
    $steps = 0;
    while ($pending && $steps++ < self::MAX_STEPS) {
      if ($deadline !== NULL && time() >= $deadline) {
        $remaining = [];
        foreach ($pending as $fieldId => $ids) {
          if (isset($blocked[$fieldId])) {
            $results[$fieldId] = 'error: An upstream derived field failed.';
            continue;
          }
          if ($ids === NULL && isset($resume[$fieldId])) {
            // Its saved progress stays; the next scheduled run continues it.
            continue;
          }
          $remaining[$fieldId] = $ids === NULL ? NULL : array_keys($ids);
        }
        if ($remaining) {
          RecomputeQueue::enqueue($remaining, $trigger);
        }
        $pending = [];
        break;
      }
      $order = DependencyGraph::topologicalOrder(array_keys($pending));
      $fieldId = $order[0] ?? array_key_first($pending);
      $ids = $pending[$fieldId];
      unset($pending[$fieldId]);
      if (isset($blocked[$fieldId])) {
        $results[$fieldId] = 'error: An upstream derived field failed.';
        continue;
      }
      $def = Registry::get($fieldId);
      if (!$def || !Registry::isAvailable($def)) {
        continue;
      }
      $idList = ($ids === NULL) ? NULL : array_keys($ids);
      if ($def['storage'] === 'stored') {
        try {
          if ($idList === NULL) {
            $res = StoredWriter::recompute($def, NULL, $trigger, FALSE, $deadline, $resume[$fieldId] ?? NULL);
          }
          else {
            $res = StoredWriter::recompute($def, $idList, $trigger);
          }
          $results[$fieldId] = ($results[$fieldId] ?? 0) + $res['rows_affected'];
          if (isset($res['complete']) && !$res['complete']) {
            // Its dependents follow once the pass completes (a later
            // scheduled run continues it and propagates then).
            continue;
          }
        }
        catch (\Throwable $e) {
          // Logged by the writer; carry on with other fields.
          $results[$fieldId] = 'error: ' . $e->getMessage();
          $todo = DependencyGraph::dependents($fieldId);
          while ($todo) {
            $dependent = array_pop($todo);
            if (!isset($blocked[$dependent])) {
              $blocked[$dependent] = TRUE;
              $todo = array_merge($todo, DependencyGraph::dependents($dependent));
            }
          }
          continue;
        }
      }
      // Propagate to fields that read this one (stored or virtual: a virtual
      // field may itself be read by a stored one).
      foreach (DependencyGraph::dependents($fieldId) as $dependentId) {
        $affected = ($idList === NULL) ? NULL : ChangeTracker::affectedByDerived($def, $dependentId, $idList);
        if ($affected === []) {
          continue;
        }
        // Records it already wrote in an unfinished pass used the old
        // values: start that pass again from the first record.
        unset($resume[$dependentId]);
        self::merge($pending, $dependentId, $affected);
      }
    }
    foreach ($pending as $fieldId => $ids) {
      $results[$fieldId] = 'error: Recompute propagation limit reached; work must be retried.';
    }
    return $results;
  }

  /**
   * Full recompute of the given stored fields (or all), in dependency order.
   *
   * @param int[]|null $fieldIds
   * @param string $trigger
   * @param int|null $deadline
   *   Unix time after which no new field is started.
   *
   * @return array
   *   field ID => result array from StoredWriter
   */
  public static function full(?array $fieldIds, string $trigger, ?int $deadline = NULL): array {
    $stored = Registry::stored();
    $ids = ($fieldIds === NULL) ? array_keys($stored) : array_values(array_intersect(array_map('intval', $fieldIds), array_keys($stored)));
    $results = [];
    foreach (DependencyGraph::topologicalOrder($ids) as $fieldId) {
      if ($deadline && time() >= $deadline) {
        break;
      }
      try {
        $results[$fieldId] = StoredWriter::recompute($stored[$fieldId], NULL, $trigger);
      }
      catch (\Throwable $e) {
        $results[$fieldId] = ['status' => 'error', 'error' => $e->getMessage()];
      }
    }
    return $results;
  }

  /**
   * Merge record IDs into a pending work list. NULL means "all records".
   */
  private static function merge(array &$pending, int $fieldId, ?array $ids): void {
    if (array_key_exists($fieldId, $pending) && $pending[$fieldId] === NULL) {
      return;
    }
    if ($ids === NULL) {
      $pending[$fieldId] = NULL;
      return;
    }
    $pending[$fieldId] = ($pending[$fieldId] ?? []) + array_fill_keys(array_map('intval', $ids), TRUE);
  }

}
