<?php

namespace Civi\DerivedFields;

use CRM_Derivedfields_ExtensionUtil as E;

/**
 * JSON export and import of definitions.
 *
 * `name` (with `entity`) is the stable key. Site-specific IDs (id,
 * custom_field_id) and generated columns are stripped on export.
 */
class Porter {

  const FORMAT = 'com.skvare.derivedfields';

  const PORTABLE = ['name', 'label', 'description', 'entity', 'type', 'storage', 'expression', 'rollup_definition', 'return_type', 'blank_mode', 'is_active', 'weight'];

  /**
   * @param int[]|null $ids
   */
  public static function export(?array $ids = NULL): array {
    $get = \Civi\Api4\DerivedField::get(FALSE)
      ->setSelect(self::PORTABLE)
      ->addOrderBy('weight')
      ->addOrderBy('id');
    if ($ids) {
      $get->addWhere('id', 'IN', $ids);
    }
    $fields = [];
    foreach ($get->execute() as $row) {
      $fields[] = array_filter($row, fn($v) => $v !== NULL && $v !== '');
    }
    return [
      'format' => self::FORMAT,
      'version' => 1,
      'exported' => date('c'),
      'fields' => $fields,
    ];
  }

  /**
   * Import definitions, creating or updating by entity + name.
   *
   * Fields are saved in dependency order: a field that references another
   * imported field by name is saved after it.
   *
   * @param array|string $data
   * @param bool $update
   *   Update existing fields with the same name (otherwise skip them).
   * @param bool $dryRun
   *   Validate only.
   * @param bool $checkPermissions
   *   Apply API permissions when saving.
   *
   * @return array
   *   List of ['name', 'entity', 'action' (created|updated|skipped|error|valid), 'message', 'id']
   */
  public static function import($data, bool $update = TRUE, bool $dryRun = FALSE, bool $checkPermissions = TRUE): array {
    if (is_string($data)) {
      $data = json_decode($data, TRUE);
      if (!is_array($data)) {
        throw new \CRM_Core_Exception(E::ts('The import is not valid JSON.'));
      }
    }
    $fields = $data['fields'] ?? (isset($data[0]) ? $data : NULL);
    if (!is_array($fields)) {
      throw new \CRM_Core_Exception(E::ts('The import has no "fields" list.'));
    }

    $pending = [];
    foreach ($fields as $i => $field) {
      $field = array_intersect_key((array) $field, array_flip(self::PORTABLE));
      if (empty($field['name']) || empty($field['entity'])) {
        throw new \CRM_Core_Exception(E::ts('Field #%1 needs a name and an entity.', [1 => $i + 1]));
      }
      $field['entity'] = Util::normalizeEntity($field['entity']);
      $field['label'] = $field['label'] ?? $field['name'];
      $pending[$field['entity'] . '.' . $field['name']] = $field;
    }

    $results = [];
    foreach (self::orderByReferences($pending) as $key) {
      $field = $pending[$key];
      $existing = Registry::getByName($field['entity'], $field['name'], FALSE);
      $row = ['name' => $field['name'], 'entity' => $field['entity'], 'id' => $existing['id'] ?? NULL];
      if ($existing && !$update) {
        $results[] = $row + ['action' => 'skipped', 'message' => E::ts('A field with this name already exists.')];
        continue;
      }
      try {
        if ($dryRun) {
          $schema = Api4Schema::forCurrentUser($existing['id'] ?? NULL);
          foreach ($pending as $other) {
            $schema->addPending($other + ['pending' => TRUE, 'is_active' => TRUE, 'api_name' => self::expectedApiName($other)]);
          }
          FieldCompiler::compile($field + ['id' => $existing['id'] ?? NULL], $schema);
          $results[] = $row + ['action' => 'valid', 'message' => ''];
          continue;
        }
        $saved = \Civi\Api4\DerivedField::save($checkPermissions)
          ->addRecord($field + ($existing ? ['id' => $existing['id']] : []))
          ->setMatch(['entity', 'name'])
          ->execute()->first();
        Registry::flush(FALSE);
        $results[] = ['id' => $saved['id']] + $row + ['action' => $existing ? 'updated' : 'created', 'message' => ''];
      }
      catch (\Exception $e) {
        $results[] = $row + ['action' => 'error', 'message' => $e->getMessage()];
      }
    }
    return $results;
  }

  private static function expectedApiName(array $field): string {
    return (($field['storage'] ?? 'virtual') === 'stored') ? Util::ownedGroupName($field['entity']) . '.' . $field['name'] : $field['name'];
  }

  /**
   * Order keys so that referenced fields come first.
   */
  private static function orderByReferences(array $pending): array {
    $edges = [];
    foreach ($pending as $key => $field) {
      $edges[$key] = [];
      $text = (string) ($field['expression'] ?? '') . ' ' . json_encode($field['rollup_definition'] ?? NULL);
      foreach ($pending as $otherKey => $other) {
        if ($otherKey !== $key && preg_match('/\b' . preg_quote($other['name'], '/') . '\b/', $text)) {
          $edges[$key][] = $otherKey;
        }
      }
    }
    $order = [];
    $state = [];
    $visit = function ($key) use (&$visit, &$order, &$state, $edges) {
      if (isset($state[$key])) {
        return;
      }
      $state[$key] = TRUE;
      foreach ($edges[$key] as $dep) {
        $visit($dep);
      }
      $order[] = $key;
    };
    foreach (array_keys($pending) as $key) {
      $visit($key);
    }
    return $order;
  }

}
