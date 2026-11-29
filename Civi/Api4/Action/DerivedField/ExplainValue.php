<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\Preview;
use Civi\DerivedFields\Registry;
use Civi\DerivedFields\Rollup;
use Civi\DerivedFields\Util;
use Civi\DerivedFields\Window;

/**
 * Explain one record's value using the viewer's record and field permissions.
 *
 * @method $this setId(int $id)
 * @method $this setValues(array $values)
 * @method $this setEntityId(int $entityId)
 * @method $this setLimit(int $limit)
 * @method $this setOffset(int $offset)
 */
class ExplainValue extends AbstractAction {

  use DefinitionTrait;

  /**
   * @var int
   * @required
   */
  protected $entityId;

  /** @var int */
  protected $limit = 50;

  /** @var int */
  protected $offset = 0;

  public function _run(Result $result) {
    $def = $this->getCompiledDefinition();
    $id = (int) $this->entityId;
    $limit = max(1, min(500, (int) $this->limit));
    $offset = max(0, (int) $this->offset);
    $permissions = $this->getCheckPermissions();
    $preview = Preview::test($def, [$id], $permissions);
    if (!array_key_exists($id, $preview['values'])) {
      throw new \CRM_Core_Exception('Record not found or not visible.');
    }
    $row = [
      'entity_id' => $id,
      'entity' => $def['entity'],
      'type' => $def['type'],
      'value' => $preview['values'][$id],
      'expression' => $def['expression'] ?? NULL,
      'inputs' => [],
      'records' => [],
      'has_more' => FALSE,
      'offset' => $offset,
      'limit' => $limit,
    ];
    $saved = $this->id ? Registry::get((int) $this->id) : NULL;
    if ($saved && $saved['storage'] === 'stored' && !empty($saved['table_name'])) {
      $stored = civicrm_api4($saved['entity'], 'get', [
        'checkPermissions' => $permissions,
        'select' => ['id', $saved['api_name']],
        'where' => [['id', '=', $id]],
      ])->first();
      $row['stored_value'] = $stored[$saved['api_name']] ?? NULL;
      // These timestamps describe the field's runs, not a per-record refresh.
      $row['last_run_date'] = $saved['last_run_date'];
      $row['last_full_run_date'] = $saved['last_full_run_date'];
      $row['last_run_status'] = $saved['last_run_status'];
    }

    if ($def['type'] === 'formula') {
      $fields = array_values(array_unique($def['compiled']['fields']));
      if ($fields) {
        $input = civicrm_api4($def['entity'], 'get', [
          'checkPermissions' => $permissions,
          'select' => array_merge(['id'], $fields),
          'where' => [['id', '=', $id]],
        ])->first();
        foreach ($fields as $field) {
          $row['inputs'][] = ['field' => $field, 'value' => $input[$field] ?? NULL];
        }
      }
    }
    elseif ($def['type'] === 'rollup') {
      $rollup = $def['compiled']['definition'];
      $parentKey = $rollup['parent_key'] ?? 'id';
      $parent = civicrm_api4($def['entity'], 'get', [
        'checkPermissions' => $permissions,
        'select' => array_values(array_unique(['id', $parentKey])),
        'where' => [['id', '=', $id]],
      ])->first();
      if (!$parent) {
        throw new \CRM_Core_Exception('Record not found or not visible.');
      }
      $runtime = Util::runtimeValues();
      $row['child'] = $rollup['child'];
      $row['aggregate'] = $rollup['aggregate'];
      $row['field'] = $rollup['field'];
      $row['expression'] = $rollup['expression'] ?? NULL;
      $row['filters'] = $rollup['filters'];
      $row['window'] = Window::range($rollup['window'], Util::today(), $runtime['fy_month'], $runtime['fy_day']);
      $row['order_by'] = $rollup['order_by'];
      $inner = Rollup::innerSql($rollup, $permissions, [[$rollup['link'], '=', $parent[$parentKey]]]);
      $col = fn(string $name) => 'r.`' . str_replace('`', '``', $name) . '`';
      $valueColumn = Rollup::valueColumn($rollup);
      $value = $valueColumn ? $col($valueColumn) : '1';
      $order = 'r.`id` ASC';
      $orderValue = 'NULL';
      if (in_array($rollup['aggregate'], ['FIRST', 'LAST'], TRUE)) {
        $orderValue = $col($rollup['order_by']);
        $direction = $rollup['aggregate'] === 'FIRST' ? 'ASC' : 'DESC';
        $order = "($orderValue IS NULL), $orderValue $direction, r.`id` $direction";
      }
      // The inner SQL is already compiled and may contain literal "%1" text.
      // Do not run DAO placeholder substitution over it a second time.
      $fetchLimit = $limit + 1;
      $dao = \CRM_Core_DAO::executeQuery("SELECT r.id, $value AS value, $orderValue AS order_value FROM ($inner) r ORDER BY $order LIMIT $fetchLimit OFFSET $offset");
      while ($dao->fetch()) {
        $row['records'][] = ['id' => (int) $dao->id, 'value' => $dao->value, 'order_value' => $dao->order_value];
      }
      $row['has_more'] = count($row['records']) > $limit;
      $row['records'] = array_slice($row['records'], 0, $limit);
    }
    $result[] = $row;
  }

}
