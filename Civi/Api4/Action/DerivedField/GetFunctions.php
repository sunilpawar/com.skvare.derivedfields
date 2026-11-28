<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\Formula\FunctionRegistry;

/**
 * List the functions available in formulas: name, category, signature,
 * description, example, min_args, max_args, time_relative.
 *
 * @method $this setCategory(string $category)
 */
class GetFunctions extends AbstractAction {

  /**
   * Only functions in this category (Logic, Number, Text, Date, CiviCRM).
   *
   * @var string|null
   */
  protected $category;

  public function _run(Result $result) {
    foreach (FunctionRegistry::describe() as $function) {
      if ($this->category && strcasecmp($function['category'], $this->category) !== 0) {
        continue;
      }
      $result[] = $function;
    }
  }

}
