<?php

namespace Civi\DerivedFields;

/**
 * In-request cache of derived field definitions.
 *
 * Definitions are read straight from SQL (not API4) because the registry is
 * consulted while API4 itself is gathering field specs.
 */
class Registry {

  /**
   * @var array|null
   */
  private static $all;

  /**
   * All definitions, keyed by ID.
   *
   * Each definition carries its row plus:
   *  - compiled: decoded compiled form (array) or NULL
   *  - rollup: decoded rollup definition (array) or NULL
   *  - api_name: path to read the value through API4
   *  - custom_group_name, custom_field_name, table_name, column_name
   */
  public static function all(): array {
    if (self::$all !== NULL) {
      return self::$all;
    }
    self::$all = [];
    if (!\CRM_Core_DAO::checkTableExists('civicrm_derived_field')) {
      return self::$all;
    }
    $dao = \CRM_Core_DAO::executeQuery('
      SELECT df.*, cf.name AS custom_field_name, cf.column_name, cf.is_active AS custom_field_active,
        cg.name AS custom_group_name, cg.table_name
      FROM civicrm_derived_field df
      LEFT JOIN civicrm_custom_field cf ON cf.id = df.custom_field_id
      LEFT JOIN civicrm_custom_group cg ON cg.id = cf.custom_group_id
      ORDER BY df.weight, df.id');
    while ($dao->fetch()) {
      $row = $dao->toArray();
      $row['id'] = (int) $row['id'];
      $row['is_active'] = (bool) $row['is_active'];
      $row['is_time_relative'] = (bool) $row['is_time_relative'];
      // Columns added by upgrade 1002 (absent until it runs). DAO rows give
      // '' for SQL NULL.
      if (array_key_exists('full_run_cursor', $row)) {
        $row['full_run_cursor'] = ($row['full_run_cursor'] === '' || $row['full_run_cursor'] === NULL) ? NULL : (int) $row['full_run_cursor'];
      }
      if (array_key_exists('time_key', $row) && $row['time_key'] === '') {
        $row['time_key'] = NULL;
      }
      $row['custom_field_id'] = $row['custom_field_id'] ? (int) $row['custom_field_id'] : NULL;
      $row['compiled'] = $row['compiled_sql'] ? json_decode($row['compiled_sql'], TRUE) : NULL;
      $row['rollup'] = $row['rollup_definition'] ? json_decode($row['rollup_definition'], TRUE) : NULL;
      $row['api_name'] = self::apiName($row);
      self::$all[$row['id']] = $row;
    }
    return self::$all;
  }

  /**
   * Path for reading a definition's value through API4.
   */
  public static function apiName(array $def): string {
    if (($def['storage'] ?? '') === 'stored' && !empty($def['custom_group_name']) && !empty($def['custom_field_name'])) {
      return $def['custom_group_name'] . '.' . $def['custom_field_name'];
    }
    return $def['name'];
  }

  public static function get(int $id): ?array {
    return self::all()[$id] ?? NULL;
  }

  /** Whether a definition is enabled for discovery and recomputation. */
  public static function isAvailable(array $def): bool {
    return $def['is_active'] && ($def['type'] !== 'sql' || \Civi::settings()->get('derivedfields_allow_raw_sql'));
  }

  /** Setting callback: cached API4 specs must follow the raw SQL switch. */
  public static function onRawSqlChange(): void {
    self::flush();
  }

  /**
   * Active definitions for an entity.
   *
   * @param string $entity
   * @param string|null $storage
   *   Limit to 'virtual' or 'stored'.
   */
  public static function forEntity(string $entity, ?string $storage = NULL): array {
    $entity = Util::normalizeEntity($entity);
    return array_filter(self::all(), function ($def) use ($entity, $storage) {
      return self::isAvailable($def) && $def['entity'] === $entity && ($storage === NULL || $def['storage'] === $storage);
    });
  }

  public static function getByName(string $entity, string $name, bool $activeOnly = TRUE): ?array {
    $entity = Util::normalizeEntity($entity);
    foreach (self::all() as $def) {
      if ($def['entity'] === $entity && $def['name'] === $name && (!$activeOnly || self::isAvailable($def))) {
        return $def;
      }
    }
    return NULL;
  }

  /**
   * Active stored definitions.
   */
  public static function stored(): array {
    return array_filter(self::all(), fn($def) => self::isAvailable($def) && $def['storage'] === 'stored' && !empty($def['table_name']));
  }

  /**
   * Whether the custom field belongs to a derived field (any storage).
   */
  public static function ownsCustomField(int $customFieldId): bool {
    foreach (self::all() as $def) {
      if ($def['custom_field_id'] === $customFieldId && $def['storage'] === 'stored') {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Forget cached definitions and API4 field specs.
   */
  public static function flush(bool $metadata = TRUE): void {
    self::$all = NULL;
    unset(\Civi::$statics[DependencyGraph::class]);
    unset(\Civi::$statics[ChangeTracker::class]['deps']);
    if ($metadata) {
      // Clears API4 spec caches so virtual fields appear/disappear at once.
      \Civi::cache('metadata')->clear();
      \Civi::$statics['Api4EntityFields'] = [];
    }
  }

}
