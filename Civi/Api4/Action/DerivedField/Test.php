<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\Formula\FormulaException;
use Civi\DerivedFields\Preview;
use Civi\DerivedFields\Registry;

/**
 * Compute a definition for specific records ("Test against record").
 *
 * Returns one row per record: id, value, and (for stored fields) the stored
 * value, so the two can be compared.
 *
 * @method $this setId(int $id)
 * @method $this setValues(array $values)
 * @method $this setEntityIds(array $entityIds)
 */
class Test extends AbstractAction {

  use DefinitionTrait;

  /**
   * Records to compute.
   *
   * @var array
   * @required
   */
  protected $entityIds = [];

  public function _run(Result $result) {
    $ids = array_values(array_filter(array_map('intval', (array) $this->entityIds)));
    if (!$ids) {
      throw new \CRM_Core_Exception('Specify at least one record ID.');
    }
    try {
      $def = $this->getCompiledDefinition();
    }
    catch (FormulaException $e) {
      throw new \CRM_Core_Exception($e->getMessage(), 0, ['formula_error' => $e->toArray()]);
    }
    $out = Preview::test($def, $ids, $this->getCheckPermissions());

    $stored = [];
    $saved = $this->id ? Registry::get((int) $this->id) : NULL;
    if ($saved && $saved['storage'] === 'stored' && !empty($saved['table_name'])) {
      $dao = \CRM_Core_DAO::executeQuery(sprintf('SELECT entity_id, `%s` AS v FROM `%s` WHERE entity_id IN (%s)',
        $saved['column_name'], $saved['table_name'], implode(',', $ids)));
      while ($dao->fetch()) {
        $stored[$dao->entity_id] = $dao->v;
      }
    }
    $result->debug['sql'] = $out['sql'];
    foreach ($ids as $id) {
      $row = [
        'id' => $id,
        'found' => array_key_exists($id, $out['values']),
        'value' => $out['values'][$id] ?? NULL,
        'sql' => $out['sql'],
      ];
      if ($saved && $saved['storage'] === 'stored') {
        $row['stored_value'] = $stored[$id] ?? NULL;
      }
      $result[] = $row;
    }
  }

}
