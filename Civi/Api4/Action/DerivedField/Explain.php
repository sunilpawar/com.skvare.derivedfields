<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\Formula\FormulaException;
use Civi\DerivedFields\Preview;

/**
 * EXPLAIN the SQL of a definition and warn about full table scans.
 *
 * @method $this setId(int $id)
 * @method $this setValues(array $values)
 */
class Explain extends AbstractAction {

  use DefinitionTrait;

  public function _run(Result $result) {
    try {
      $def = $this->getCompiledDefinition();
    }
    catch (FormulaException $e) {
      throw new \CRM_Core_Exception($e->getMessage(), 0, ['formula_error' => $e->toArray()]);
    }
    $result[] = Preview::explain($def, $this->getCheckPermissions());
  }

}
