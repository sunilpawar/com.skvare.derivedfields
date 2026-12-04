<?php

namespace Civi\DerivedFields;

use Civi\DerivedFields\Formula\Compiler;
use Civi\DerivedFields\Formula\FormulaException;
use Civi\DerivedFields\Formula\Type;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Validates and compiles a whole derived field definition.
 */
class FieldCompiler {

  const TYPES = ['formula', 'rollup', 'sql'];

  const STORAGES = ['virtual', 'stored'];

  /**
   * @param array $def
   *   Definition values: id (optional), name, entity, type, storage,
   *   expression, rollup_definition, return_type, blank_mode.
   * @param \Civi\DerivedFields\Api4Schema|null $schema
   *
   * @return array
   *   - compiled: what is saved in compiled_sql
   *   - return_type, inferred_type, time_relative, dependencies, derived_refs
   *   - hash
   * @throws FormulaException
   */
  public static function compile(array $def, ?Api4Schema $schema = NULL): array {
    $entity = Util::normalizeEntity($def['entity'] ?? NULL);
    if (!$entity || !isset(Util::entityOptions()[$entity])) {
      throw new FormulaException(E::ts("Derived fields are not supported on '%1'.", [1 => $def['entity'] ?? '']));
    }
    $type = $def['type'] ?? 'formula';
    if (!in_array($type, self::TYPES, TRUE)) {
      throw new FormulaException(E::ts("Unknown field type '%1'.", [1 => $type]));
    }
    $storage = $def['storage'] ?? 'virtual';
    if (!in_array($storage, self::STORAGES, TRUE)) {
      throw new FormulaException(E::ts("Unknown storage '%1'.", [1 => $storage]));
    }
    $returnType = $def['return_type'] ?? NULL;
    if ($returnType !== NULL && $returnType !== '' && !in_array($returnType, Type::RETURN_TYPES, TRUE)) {
      throw new FormulaException(E::ts("Unknown return type '%1'.", [1 => $returnType]));
    }
    $returnType = $returnType ?: NULL;
    $blankMode = $def['blank_mode'] ?? 'propagate';
    // Field-level permissions of the saving admin apply.
    $schema = $schema ?: Api4Schema::forCurrentUser(!empty($def['id']) ? (int) $def['id'] : NULL);

    switch ($type) {
      case 'formula':
        $expression = trim((string) ($def['expression'] ?? ''));
        if ($expression === '') {
          throw new FormulaException(E::ts('Enter a formula.'));
        }
        $out = Compiler::compileFormula($expression, $entity, $schema, [
          'blank_mode' => $blankMode,
          'return_type' => $returnType,
          'self_name' => $def['name'] ?? NULL,
        ]);
        // Checked by the Validate action; not part of the stored definition.
        $optionChecks = $out['option_checks'] ?? [];
        unset($out['option_checks']);
        $result = [
          'compiled' => $out,
          'option_checks' => $optionChecks,
          'return_type' => $out['return_type'],
          'inferred_type' => $out['inferred_type'],
          'time_relative' => $out['time_relative'],
          'dependencies' => $out['dependencies'],
          'derived_refs' => $out['derived_refs'],
          'references' => $out['references'],
        ];
        break;

      case 'rollup':
        $out = Rollup::compile($def['rollup_definition'] ?? NULL, $entity, $schema, $returnType);
        $result = [
          'compiled' => ['version' => 2, 'definition' => $out['definition'], 'derived_refs' => $out['derived_refs'], 'dependencies' => $out['dependencies']],
          'return_type' => $out['return_type'],
          'inferred_type' => $out['inferred_type'],
          'time_relative' => $out['time_relative'],
          'dependencies' => $out['dependencies'],
          'derived_refs' => $out['derived_refs'],
          'references' => [],
        ];
        break;

      case 'sql':
        if (!\Civi::settings()->get('derivedfields_allow_raw_sql')) {
          throw new FormulaException(E::ts('Raw SQL fields are disabled. An administrator must enable them in Derived Fields settings.'));
        }
        $expression = trim((string) ($def['expression'] ?? ''));
        if ($expression === '') {
          throw new FormulaException(E::ts('Enter a SQL expression.'));
        }
        if (!$returnType) {
          throw new FormulaException(E::ts('Raw SQL fields need a return type.'));
        }
        $result = [
          'compiled' => ['version' => 1, 'raw' => TRUE],
          'return_type' => $returnType,
          'inferred_type' => Type::ANY,
          // Unknown inputs: the scheduled job keeps it fresh.
          'time_relative' => TRUE,
          'dependencies' => [],
          'derived_refs' => [],
          'references' => [],
        ];
        break;
    }

    if (!empty($def['id'])) {
      DependencyGraph::assertNoCycle((int) $def['id'], $result['derived_refs']);
    }

    $result['hash'] = hash('sha256', json_encode([
      $entity,
      $type,
      $storage,
      $result['return_type'],
      $blankMode,
      ($type === 'formula') ? $result['compiled']['sql'] : NULL,
      ($type === 'formula') ? $result['compiled']['fields'] : NULL,
      ($type === 'formula') ? $result['compiled']['params'] : NULL,
      ($type === 'formula') ? $result['compiled']['options'] : NULL,
      ($type === 'formula') ? $result['compiled']['runtime'] : NULL,
      ($type === 'rollup') ? $result['compiled']['definition'] : NULL,
      ($type === 'sql') ? $def['expression'] : NULL,
    ]));
    return $result;
  }

  /**
   * Validate without throwing; returns errors in a UI-friendly form.
   */
  public static function validate(array $def): array {
    try {
      $result = self::compile($def);
      return ['valid' => TRUE, 'errors' => []] + $result;
    }
    catch (FormulaException $e) {
      return ['valid' => FALSE, 'errors' => [$e->toArray()]];
    }
    catch (\CRM_Core_Exception $e) {
      return ['valid' => FALSE, 'errors' => [['message' => $e->getMessage(), 'line' => NULL, 'column' => NULL]]];
    }
  }

}
