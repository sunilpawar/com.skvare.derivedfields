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
   *
   * @return array
   *   field ID => rows changed
   */
  public static function run(array $work, string $trigger): array {
    $pending = [];
    foreach ($work as $fieldId => $ids) {
      self::merge($pending, (int) $fieldId, $ids);
    }
    $results = [];
    $steps = 0;
    while ($pending && $steps++ < self::MAX_STEPS) {
      $order = DependencyGraph::topologicalOrder(array_keys($pending));
      $fieldId = $order[0] ?? array_key_first($pending);
      $ids = $pending[$fieldId];
      unset($pending[$fieldId]);
      $def = Registry::get($fieldId);
      if (!$def || !$def['is_active']) {
        continue;
      }
      $idList = ($ids === NULL) ? NULL : array_keys($ids);
      if ($def['storage'] === 'stored') {
        try {
          $res = StoredWriter::recompute($def, $idList, $trigger);
          $results[$fieldId] = ($results[$fieldId] ?? 0) + $res['rows_affected'];
        }
        catch (\Throwable $e) {
          // Logged by the writer; carry on with other fields.
          $results[$fieldId] = 'error: ' . $e->getMessage();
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
        self::merge($pending, $dependentId, $affected);
      }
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
