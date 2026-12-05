<?php

use Civi\Core\Event\PostEvent;
use Civi\Core\Event\PreEvent;
use Civi\Core\HookInterface;
use Civi\DerivedFields\CustomFieldManager;
use Civi\DerivedFields\FieldCompiler;
use Civi\DerivedFields\Formula\FormulaException;
use Civi\DerivedFields\Formula\Type;
use Civi\DerivedFields\RecomputeQueue;
use Civi\DerivedFields\Registry;
use Civi\DerivedFields\Util;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Business logic for derived field definitions.
 *
 * Every save validates and compiles the definition (parse, resolve, type
 * check, cycle check) and keeps the custom field and dependency rows in step.
 */
class CRM_Derivedfields_BAO_DerivedField extends CRM_Derivedfields_DAO_DerivedField implements HookInterface {

  /**
   * Values before an update/delete, keyed by ID, for use in post.
   *
   * @var array
   */
  private static $previous = [];

  /**
   * Compile results from pre, keyed by ID ('new' for creates).
   *
   * @var array
   */
  private static $compiled = [];

  /**
   * IDs being deleted together by one API request (set by the Delete action),
   * so a field and the fields that read it can be removed in one go.
   *
   * @var int[]
   */
  private static $deletingTogether = [];

  /**
   * Saves (keyed like $compiled) that need a new full recompute: an
   * unfinished pass of the old definition must not be continued, and the
   * dates a time-relative field used no longer apply.
   *
   * @var array
   */
  private static $resetRunState = [];

  /**
   * Run a delete of several definitions as one batch.
   *
   * @param int[] $ids
   * @param callable $delete
   *
   * @return mixed
   *   Whatever $delete returns.
   */
  public static function deleteTogether(array $ids, callable $delete) {
    $before = self::$deletingTogether;
    self::$deletingTogether = array_merge($before, array_map('intval', $ids));
    try {
      return $delete();
    }
    finally {
      self::$deletingTogether = $before;
    }
  }

  // ------------------------------------------------------- Option callbacks

  public static function entityOptions(): array {
    return Util::entityOptions();
  }

  public static function typeOptions(): array {
    $options = [
      'formula' => E::ts('Formula'),
      'rollup' => E::ts('Rollup'),
    ];
    if (Civi::settings()->get('derivedfields_allow_raw_sql')) {
      $options['sql'] = E::ts('Raw SQL');
    }
    return $options;
  }

  public static function storageOptions(): array {
    return [
      'virtual' => E::ts('Virtual (computed when read)'),
      'stored' => E::ts('Stored (custom field)'),
    ];
  }

  public static function returnTypeOptions(): array {
    return [
      Type::MONEY => E::ts('Money'),
      Type::FLOAT => E::ts('Number (decimal)'),
      Type::INTEGER => E::ts('Number (whole)'),
      Type::STRING => E::ts('Text'),
      Type::DATE => E::ts('Date'),
      Type::TIMESTAMP => E::ts('Date and time'),
      Type::BOOLEAN => E::ts('Yes/No'),
    ];
  }

  public static function blankModeOptions(): array {
    return [
      'propagate' => E::ts('Blank inputs give a blank result'),
      'zero' => E::ts('Treat blank as zero (or empty text)'),
    ];
  }

  // ------------------------------------------------------------------ Hooks

  /**
   * Validate and compile before writing.
   *
   * @throws \CRM_Core_Exception
   */
  public static function self_hook_civicrm_pre(PreEvent $event): void {
    if ($event->action === 'delete') {
      if ($event->id) {
        Registry::flush(FALSE);
        $previous = Registry::get((int) $event->id);
        // Deleting a field that others read would break them (their compiled
        // SQL points at it). Allow it only when they go in the same request.
        $users = array_diff(\Civi\DerivedFields\DependencyGraph::referencedBy((int) $event->id), self::$deletingTogether);
        if ($previous && $users) {
          $names = [];
          foreach ($users as $userId) {
            $user = Registry::get($userId);
            $names[] = $user ? sprintf('"%s" (%s)', $user['label'], $user['name']) : "#$userId";
          }
          throw new CRM_Core_Exception(E::ts('Cannot delete "%1": it is used by %2. Delete those fields too (they can be selected together), or change them so they no longer use it.', [
            1 => $previous['label'],
            2 => implode(', ', $names),
          ]), 0, ['used_by' => array_values($users)]);
        }
        self::$previous[$event->id] = $previous;
      }
      return;
    }
    if (!in_array($event->action, ['create', 'edit'], TRUE)) {
      return;
    }
    $params = &$event->params;
    // The API HTML-encodes < and > in string input ("&gt;=" for ">="), which
    // would break formulas and SQL. Store and compile the text as written;
    // API reads decode again, which leaves plain text unchanged.
    $coder = CRM_Utils_API_HTMLInputCoder::singleton();
    if (isset($params['expression']) && is_string($params['expression'])) {
      $params['expression'] = $coder->decodeValue($params['expression']);
    }
    if (isset($params['rollup_definition'])) {
      if (is_string($params['rollup_definition'])) {
        $params['rollup_definition'] = $coder->decodeValue($params['rollup_definition']);
      }
      elseif (is_array($params['rollup_definition'])) {
        array_walk_recursive($params['rollup_definition'], function (&$value) use ($coder) {
          if (is_string($value)) {
            $value = $coder->decodeValue($value);
          }
        });
      }
    }
    $id = !empty($params['id']) ? (int) $params['id'] : ($event->id ? (int) $event->id : NULL);
    Registry::flush(FALSE);
    $existing = $id ? Registry::get($id) : NULL;
    if ($id && !$existing) {
      throw new CRM_Core_Exception(E::ts('Derived field %1 not found.', [1 => $id]));
    }

    // Merge with stored values so partial updates (e.g. is_active) compile.
    $def = $params;
    if ($existing) {
      foreach (['name', 'label', 'entity', 'type', 'storage', 'expression', 'return_type', 'blank_mode', 'custom_field_id', 'is_active'] as $key) {
        if (!array_key_exists($key, $def)) {
          $def[$key] = $existing[$key];
        }
      }
      if (!array_key_exists('rollup_definition', $def)) {
        $def['rollup_definition'] = $existing['rollup'];
      }
      if ($def['entity'] !== $existing['entity'] || $def['name'] !== $existing['name']) {
        throw new CRM_Core_Exception(E::ts('The entity and machine name of a derived field cannot change. Create a new field instead.'));
      }
    }
    $def['id'] = $id;
    $def['entity'] = Util::normalizeEntity($def['entity'] ?? NULL);
    $def['type'] = $def['type'] ?? 'formula';
    $def['storage'] = $def['storage'] ?? 'virtual';
    $def['blank_mode'] = $def['blank_mode'] ?? 'propagate';
    if (is_string($def['rollup_definition'] ?? NULL)) {
      $def['rollup_definition'] = json_decode($def['rollup_definition'], TRUE);
    }

    if (empty($def['name']) && !empty($def['label'])) {
      $def['name'] = $params['name'] = Util::munge($def['label']);
    }
    if (!Util::isValidName($def['name'] ?? NULL)) {
      throw new CRM_Core_Exception(E::ts('Machine name must start with a lower-case letter and use only lower-case letters, digits and underscores (max 63).'));
    }
    if (empty($def['label'])) {
      throw new CRM_Core_Exception(E::ts('Label is required.'));
    }

    // The raw SQL type is an escape hatch, gated by setting and permission.
    if ($def['type'] === 'sql' && (!$existing || $existing['type'] !== 'sql' || ($existing['expression'] ?? '') !== ($def['expression'] ?? ''))) {
      if (!Civi::settings()->get('derivedfields_allow_raw_sql') || !CRM_Core_Permission::check('administer derivedfields raw sql')) {
        throw new CRM_Core_Exception(E::ts('Raw SQL fields need the "administer derivedfields raw sql" permission, which is only available when raw SQL is enabled in settings.'));
      }
    }

    // A name must not collide with a real field: formulas resolve derived
    // names first, so {source} would silently read the derived field instead
    // of the real one. Checked for every new field and every virtual save;
    // stored fields saved before this rule stay editable.
    if (!$existing || $def['storage'] === 'virtual') {
      $schema = new \Civi\DerivedFields\Api4Schema(FALSE, $id);
      if ($schema->getField($def['entity'], $def['name'])) {
        throw new CRM_Core_Exception(E::ts('%1 already has a field named "%2". Choose another machine name.', [1 => $def['entity'], 2 => $def['name']]));
      }
    }

    try {
      $compiled = FieldCompiler::compile($def);
    }
    catch (FormulaException $e) {
      throw new CRM_Core_Exception($e->getMessage(), 0, ['formula_error' => $e->toArray()], $e);
    }

    // Validate every target, including owned fields and inferred return types.
    if ($def['storage'] === 'stored' && !empty($def['custom_field_id'])) {
      CustomFieldManager::validateAdoption((int) $def['custom_field_id'], $def['entity'], $compiled['return_type'], $id);
    }

    $params['entity'] = $def['entity'];
    $params['return_type'] = $compiled['return_type'];
    $params['compiled_sql'] = json_encode($compiled['compiled']);
    $params['compiled_hash'] = $compiled['hash'];
    $params['is_time_relative'] = (int) $compiled['time_relative'];
    if ($def['type'] === 'rollup') {
      // Save the normalized definition.
      $params['rollup_definition'] = $compiled['compiled']['definition'];
      // Runtime metadata may contain local field IDs. Keep portable definitions
      // separate from compiled SQL and regenerate metadata on every save.
      unset($params['rollup_definition']['api_paths'], $params['rollup_definition']['compiled_expression']);
    }
    $isActive = (bool) ($def['is_active'] ?? TRUE);
    if ($def['storage'] === 'stored' && $isActive && (!$existing || $existing['compiled_hash'] !== $compiled['hash'] || $existing['storage'] !== 'stored' || !$existing['is_active'] || (int) $existing['custom_field_id'] !== (int) ($def['custom_field_id'] ?? 0))) {
      $params['needs_recompute'] = 1;
      self::$resetRunState[$id ?: 'new'] = TRUE;
    }
    self::$previous[$id ?: 'new'] = $existing;
    self::$compiled[$id ?: 'new'] = $compiled;
  }

  /**
   * Keep custom fields, dependencies and caches in step after writing.
   */
  public static function self_hook_civicrm_post(PostEvent $event): void {
    $id = (int) $event->id;
    if ($event->action === 'delete') {
      $previous = self::$previous[$id] ?? NULL;
      unset(self::$previous[$id]);
      if ($previous && $previous['storage'] === 'stored') {
        CustomFieldManager::release($previous['custom_field_id']);
      }
      Registry::flush();
      return;
    }
    if (!in_array($event->action, ['create', 'edit'], TRUE)) {
      return;
    }
    $key = ($event->action === 'create') ? 'new' : $id;
    $previous = self::$previous[$key] ?? NULL;
    $compiled = self::$compiled[$key] ?? NULL;
    $resetRunState = !empty(self::$resetRunState[$key]);
    unset(self::$previous[$key], self::$compiled[$key], self::$resetRunState[$key]);

    // Read back the saved row.
    $row = CRM_Core_DAO::executeQuery('SELECT * FROM civicrm_derived_field WHERE id = %1', [1 => [$id, 'Integer']]);
    if (!$row->fetch()) {
      return;
    }
    $def = $row->toArray();

    // Custom field.
    if ($def['storage'] === 'stored') {
      $cfId = CustomFieldManager::sync($def, $previous);
      if ((int) $def['custom_field_id'] !== $cfId) {
        CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field SET custom_field_id = %1 WHERE id = %2', [
          1 => [$cfId, 'Integer'],
          2 => [$id, 'Integer'],
        ]);
      }
    }
    elseif (!empty($def['custom_field_id'])) {
      // Switched from stored to virtual.
      CustomFieldManager::release((int) $def['custom_field_id']);
      CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field SET custom_field_id = NULL WHERE id = %1', [1 => [$id, 'Integer']]);
    }

    // A changed definition starts a new full pass from the first record.
    // Written directly: these columns are readonly in the API. Only once
    // upgrade 1002 has added them.
    if ($resetRunState && array_key_exists('full_run_cursor', $def)) {
      Util::withoutChangeLog(fn() => CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field SET full_run_cursor = NULL, time_key = NULL WHERE id = %1', [1 => [$id, 'Integer']]));
    }

    // Dependencies.
    if ($compiled) {
      CRM_Derivedfields_BAO_DerivedFieldDependency::replaceFor($id, $compiled['dependencies']);
    }

    Registry::flush();

    // Stored definition changed: schedule a full recompute.
    if (!empty($def['needs_recompute']) && $def['storage'] === 'stored' && $def['is_active']) {
      RecomputeQueue::enqueue([$id => NULL], 'save');
    }

    if ($previous && $previous['storage'] !== $def['storage']) {
      // References resolve to a custom-field path or a virtual API4 name.
      // Refresh the whole downstream chain after the new path is available.
      $dependents = [];
      $pending = \Civi\DerivedFields\DependencyGraph::dependents($id);
      while ($pending) {
        $dependent = array_pop($pending);
        if ($dependent !== $id && !isset($dependents[$dependent])) {
          $dependents[$dependent] = TRUE;
          $pending = array_merge($pending, \Civi\DerivedFields\DependencyGraph::dependents($dependent));
        }
      }
      if ($dependents) {
        \Civi\DerivedFields\DefinitionMigration::rebuild(array_keys($dependents));
      }
    }
  }

}
