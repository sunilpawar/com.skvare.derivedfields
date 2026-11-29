<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\DerivedFields\FieldCompiler;
use Civi\DerivedFields\Formula\FormulaException;
use Civi\DerivedFields\Registry;
use Civi\DerivedFields\Util;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Shared by actions that work on a saved definition (id) or an unsaved one
 * (values).
 */
trait DefinitionTrait {

  /**
   * ID of a saved derived field.
   *
   * @var int|null
   */
  protected $id;

  /**
   * Unsaved definition: entity, type, storage, expression,
   * rollup_definition, return_type, blank_mode, name. Overrides the saved
   * values when combined with id.
   *
   * @var array
   */
  protected $values = [];

  /**
   * Resolve the definition and compile it.
   *
   * @return array
   *   Definition including 'compiled' (and the FieldCompiler result under
   *   'compile_result').
   * @throws FormulaException
   * @throws \CRM_Core_Exception
   */
  protected function getCompiledDefinition(): array {
    $def = [];
    if ($this->id) {
      $saved = Registry::get((int) $this->id);
      if (!$saved) {
        throw new \CRM_Core_Exception(E::ts('Derived field %1 not found.', [1 => $this->id]));
      }
      $def = $saved;
      $def['rollup_definition'] = $saved['rollup'];
    }
    $def = array_merge($def, $this->values);
    if (empty($def['entity'])) {
      throw new \CRM_Core_Exception(E::ts('Specify an entity.'));
    }
    $def['entity'] = Util::normalizeEntity($def['entity']);
    $def += ['type' => 'formula', 'storage' => 'virtual', 'blank_mode' => 'propagate', 'label' => $def['name'] ?? 'preview'];
    if ($def['type'] === 'sql' && $this->getCheckPermissions() && !\CRM_Core_Permission::check('administer derivedfields raw sql')) {
      throw new \CRM_Core_Exception(E::ts('Previewing raw SQL requires the "administer derivedfields raw sql" permission.'));
    }
    $result = FieldCompiler::compile($def);
    $def['compiled'] = $result['compiled'];
    $def['return_type'] = $result['return_type'];
    $def['compile_result'] = $result;
    return $def;
  }

}
