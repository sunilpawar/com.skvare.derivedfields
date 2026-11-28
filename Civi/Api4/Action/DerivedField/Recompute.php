<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractBatchAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\DependencyGraph;
use Civi\DerivedFields\Recomputer;
use Civi\DerivedFields\Registry;
use Civi\DerivedFields\StoredWriter;

/**
 * Recompute stored derived fields now.
 *
 * Select fields with `where` (e.g. `[['id', '=', 5]]`, or
 * `[['is_active', '=', TRUE]]` for all). Fields that depend on the
 * recomputed ones are updated too.
 *
 * Example: `cv api4 DerivedField.recompute +w id=5 entityIds=[12,13]`
 *
 * @method $this setEntityIds(array $entityIds)
 * @method $this setContactIds(array $contactIds)
 * @method $this setDryRun(bool $dryRun)
 */
class Recompute extends AbstractBatchAction {

  /**
   * Only recompute these records (IDs of the fields' entity). Default: all.
   *
   * @var array|null
   */
  protected $entityIds;

  /**
   * Alias of entityIds for contact fields.
   *
   * @var array|null
   */
  protected $contactIds;

  /**
   * Return the SQL and the number of rows that would change, without writing.
   *
   * @var bool
   */
  protected $dryRun = FALSE;

  public function _run(Result $result) {
    $ids = $this->entityIds ?? $this->contactIds;
    $ids = ($ids === NULL || $ids === '') ? NULL : array_values(array_filter(array_map('intval', (array) $ids)));

    Registry::flush(FALSE);
    $fieldIds = array_map('intval', array_column($this->getBatchRecords(), 'id'));
    $ordered = DependencyGraph::topologicalOrder($fieldIds);

    if ($this->dryRun) {
      foreach ($ordered as $fieldId) {
        $def = Registry::get($fieldId);
        $row = ['id' => $fieldId, 'name' => $def['name'], 'storage' => $def['storage']];
        if ($def['storage'] !== 'stored') {
          $result[] = $row + ['status' => 'virtual', 'rows_affected' => 0];
          continue;
        }
        $res = StoredWriter::recompute($def, $ids, 'manual', TRUE);
        $result[] = $row + $res;
      }
      return;
    }

    $work = [];
    foreach ($ordered as $fieldId) {
      $def = Registry::get($fieldId);
      if ($def && $def['is_active']) {
        $work[$fieldId] = $ids;
      }
    }
    $rows = Recomputer::run($work, 'manual');
    Registry::flush(FALSE);
    foreach ($rows + array_fill_keys($ordered, 0) as $fieldId => $changed) {
      $def = Registry::get((int) $fieldId);
      if (!$def) {
        continue;
      }
      $isError = is_string($changed);
      $result[] = [
        'id' => (int) $fieldId,
        'name' => $def['name'],
        'storage' => $def['storage'],
        'status' => $def['storage'] === 'stored' ? ($isError ? 'error' : 'success') : 'virtual',
        'rows_affected' => $isError ? 0 : (int) $changed,
        'error' => $isError ? $changed : NULL,
        'propagated' => !in_array((int) $fieldId, $ordered, TRUE),
      ];
    }
  }

}
