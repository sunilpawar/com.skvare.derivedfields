<?php

namespace Civi\DerivedFields;

/** Rebuild generated metadata without replacing custom fields or definitions. */
class DefinitionMigration {

  /**
   * Rebuild healthy fields; retain and report definitions needing manual repair.
   *
   * @return array
   *   Field ID => error message for definitions that could not be rebuilt.
   */
  public static function rebuild(?array $ids = NULL): array {
    $errors = [];
    try {
      Registry::flush(FALSE);
      $definitions = Registry::all();
      $ids = $ids ?? array_keys($definitions);
      foreach (DependencyGraph::topologicalOrder($ids) as $id) {
        $def = $definitions[$id];
        // Disabled definitions are compiled when re-enabled. Raw SQL has no
        // generated dependency metadata and may have been switched off globally.
        if (!$def['is_active'] || $def['type'] === 'sql') {
          continue;
        }
        // A savepoint isolates this field even inside the upgrader's transaction.
        $transaction = new \CRM_Core_Transaction(TRUE);
        try {
          $def['rollup_definition'] = $def['rollup'];
          $compiled = FieldCompiler::compile($def, new Api4Schema(FALSE, $id));
          if (array_intersect($compiled['compiled']['derived_refs'] ?? [], array_keys($errors))) {
            throw new \CRM_Core_Exception('A referenced derived field could not be rebuilt. Repair it first.');
          }
          \CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field SET compiled_sql = %1, compiled_hash = %2, is_time_relative = %3, needs_recompute = %4 WHERE id = %5', [
            1 => [json_encode($compiled['compiled']), 'String'],
            2 => [$compiled['hash'], 'String'],
            3 => [(int) $compiled['time_relative'], 'Integer'],
            4 => [(int) ($def['storage'] === 'stored'), 'Integer'],
            5 => [$id, 'Integer'],
          ]);
          \CRM_Derivedfields_BAO_DerivedFieldDependency::replaceFor($id, $compiled['dependencies']);
          if ($def['storage'] === 'stored') {
            RecomputeQueue::enqueue([$id => NULL], 'save');
          }
          $transaction->commit();
        }
        catch (\Throwable $e) {
          $transaction->rollback()->commit();
          $errors[$id] = $e->getMessage();
          \Civi::log()->error('Derived Fields: could not rebuild definition {id} ({name}): {error}', [
            'id' => $id, 'name' => $def['name'], 'error' => $e->getMessage(),
          ]);
        }
        finally {
          Registry::flush(FALSE);
        }
      }
    }
    finally {
      Registry::flush();
    }
    return $errors;
  }

}
