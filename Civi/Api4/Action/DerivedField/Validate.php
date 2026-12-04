<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\Formula\FormulaException;
use Civi\DerivedFields\OptionCheck;
use Civi\DerivedFields\Preview;

/**
 * Check a definition without saving it.
 *
 * Returns one row: valid, errors (message, line, column, hint), warnings
 * (option values that match no option), return_type,
 * inferred_type, time_relative, references, dependencies and the compiled
 * SQL for the field's entity.
 *
 * @method $this setId(int $id)
 * @method $this setValues(array $values)
 */
class Validate extends AbstractAction {

  use DefinitionTrait;

  /**
   * Also render the final SQL (requires a valid definition).
   *
   * @var bool
   */
  protected $includeSql = TRUE;

  public function _run(Result $result) {
    try {
      $def = $this->getCompiledDefinition();
      $compiled = $def['compile_result'];
      $row = [
        'valid' => TRUE,
        'errors' => [],
        'warnings' => OptionCheck::warnings($compiled['option_checks'] ?? []),
        'return_type' => $compiled['return_type'],
        'inferred_type' => $compiled['inferred_type'],
        'time_relative' => $compiled['time_relative'],
        'references' => array_values($compiled['references'] ?? []),
        'dependencies' => $compiled['dependencies'],
        'sql' => NULL,
      ];
      if ($this->includeSql) {
        $row['sql'] = Preview::selectSql($def, NULL, $this->getCheckPermissions(), 1);
      }
    }
    catch (FormulaException $e) {
      $row = ['valid' => FALSE, 'errors' => [$e->toArray()], 'warnings' => []];
    }
    catch (\CRM_Core_Exception $e) {
      $row = ['valid' => FALSE, 'errors' => [['message' => $e->getMessage(), 'line' => NULL, 'column' => NULL, 'hint' => NULL]], 'warnings' => []];
    }
    $result[] = $row;
  }

}
