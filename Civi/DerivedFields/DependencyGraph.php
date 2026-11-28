<?php

namespace Civi\DerivedFields;

use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Graph of derived fields that reference other derived fields.
 *
 * Used for cycle detection at save and for evaluating stored fields in
 * topological order, so a formula that reads a rollup sees the fresh value.
 */
class DependencyGraph {

  /**
   * Edges: field ID => list of derived field IDs it reads.
   *
   * @param array|null $override
   *   Replace or add one definition's edges (for validating an unsaved edit):
   *   [id => [ids it reads]].
   */
  public static function edges(?array $override = NULL): array {
    $edges = [];
    foreach (Registry::all() as $id => $def) {
      $edges[$id] = array_map('intval', $def['compiled']['derived_refs'] ?? []);
    }
    if ($override) {
      foreach ($override as $id => $refs) {
        $edges[$id] = array_map('intval', $refs);
      }
    }
    return $edges;
  }

  /**
   * Throw if adding these edges creates a cycle.
   *
   * @param int $id
   *   Field being saved (0 for a new field, which cannot be referenced yet).
   * @param int[] $refs
   *
   * @throws \Civi\DerivedFields\Formula\FormulaException
   */
  public static function assertNoCycle(int $id, array $refs): void {
    if (!$id || !$refs) {
      return;
    }
    $edges = self::edges([$id => $refs]);
    $path = self::findPath($edges, $refs, $id, [$id]);
    if ($path !== NULL) {
      $names = array_map(function ($fid) {
        $def = Registry::get($fid);
        return $def ? $def['name'] : "#$fid";
      }, $path);
      throw new Formula\FormulaException(E::ts('Circular reference: %1.', [1 => implode(' → ', $names)]));
    }
  }

  private static function findPath(array $edges, array $starts, int $target, array $trail, array &$seen = []): ?array {
    foreach ($starts as $node) {
      if ($node === $target) {
        return array_merge($trail, [$node]);
      }
      if (isset($seen[$node])) {
        continue;
      }
      $seen[$node] = TRUE;
      $found = self::findPath($edges, $edges[$node] ?? [], $target, array_merge($trail, [$node]), $seen);
      if ($found !== NULL) {
        return $found;
      }
    }
    return NULL;
  }

  /**
   * Order field IDs so each comes after the fields it reads.
   *
   * @param int[] $ids
   * @return int[]
   */
  public static function topologicalOrder(array $ids): array {
    $edges = self::edges();
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $wanted = array_flip($ids);
    $order = [];
    $state = [];
    $visit = function (int $id) use (&$visit, &$order, &$state, $edges, $wanted) {
      if (($state[$id] ?? 0) === 2) {
        return;
      }
      if (($state[$id] ?? 0) === 1) {
        // Cycle: should have been rejected at save. Break it here.
        return;
      }
      $state[$id] = 1;
      foreach ($edges[$id] ?? [] as $dep) {
        $visit($dep);
      }
      $state[$id] = 2;
      if (isset($wanted[$id])) {
        $order[] = $id;
      }
    };
    foreach ($ids as $id) {
      $visit($id);
    }
    return $order;
  }

  /**
   * Fields that read the given field, directly.
   *
   * @return int[]
   */
  public static function dependents(int $id): array {
    $out = [];
    foreach (self::edges() as $fid => $refs) {
      if (in_array($id, $refs, TRUE)) {
        $out[] = $fid;
      }
    }
    return $out;
  }

}
