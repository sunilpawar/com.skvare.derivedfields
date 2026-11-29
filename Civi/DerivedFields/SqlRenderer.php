<?php

namespace Civi\DerivedFields;

use Civi\Api4\Query\Api4Query;
use Civi\Api4\Query\SqlExpression;
use Civi\DerivedFields\Formula\SqlTemplate;

/**
 * Renders derived fields into SQL inside an API4 query.
 *
 * Both storage modes go through here: virtual fields when API4 renders the
 * field, stored fields when the stored writer builds its SELECT. Field
 * references resolve through the API4 query, which adds the joins (and, when
 * permissions are checked, the viewer's ACL clauses).
 */
class SqlRenderer {

  const MAX_NESTING = 10;

  /**
   * @var int
   */
  private static $nesting = 0;

  /**
   * sqlRenderer callback registered on virtual fields by the SpecProvider.
   *
   * @param array $field
   *   API4 field spec, including sql_name, entity, implicit_join, explicit_join.
   * @param \Civi\Api4\Query\Api4Query $query
   */
  public static function renderSpecField(array $field, Api4Query $query): string {
    $def = Registry::getByName($field['entity'] ?? '', $field['name']);
    if (!$def) {
      return 'NULL';
    }
    $prefix = implode('.', array_filter([$field['explicit_join'] ?? NULL, $field['implicit_join'] ?? NULL]));
    return self::renderDefinition($def, $query, $prefix === '' ? '' : $prefix . '.');
  }

  /**
   * SQL computing a definition's value for the rows of $query.
   *
   * @param array $def
   *   Registry definition (or an unsaved definition with 'compiled').
   * @param \Civi\Api4\Query\Api4Query $query
   * @param string $prefix
   *   Join prefix ('' for the main entity, e.g. 'contact_id.' when the field
   *   is read through a join).
   */
  public static function renderDefinition(array $def, Api4Query $query, string $prefix = ''): string {
    if (self::$nesting >= self::MAX_NESTING) {
      throw new \CRM_Core_Exception('Derived fields are nested too deeply (possible reference cycle).');
    }
    self::$nesting++;
    try {
      switch ($def['type']) {
        case 'rollup':
          $rollup = $def['compiled']['definition'] ?? NULL;
          if (!$rollup) {
            return 'NULL';
          }
          $key = self::fieldSql($query, $prefix . ($rollup['parent_key'] ?? 'id'));
          return Rollup::render($rollup, $key, (bool) $query->getCheckPermissions(), $def['blank_mode'] ?? 'propagate', $def['return_type'] ?? NULL);

        case 'sql':
          if (!\Civi::settings()->get('derivedfields_allow_raw_sql')) {
            throw new \CRM_Core_Exception('Raw SQL fields are disabled.');
          }
          // Raw SQL (restricted). The only substitution is [id], the key of
          // the row being computed.
          $key = self::fieldSql($query, $prefix . 'id');
          return '(' . str_replace('[id]', $key, (string) $def['expression']) . ')';

        default:
          $compiled = $def['compiled'] ?? NULL;
          if (!$compiled || empty($compiled['sql'])) {
            return 'NULL';
          }
          $sql = SqlTemplate::render(
            $compiled,
            fn(string $path) => self::fieldSql($query, $prefix . $path),
            fn(string $path, string $valueSql, string $suffix) => self::optionSql($query, $prefix . $path, $valueSql, $suffix),
            Util::runtimeValues(),
            [Util::class, 'escape']
          );
          return '(' . $sql . ')';
      }
    }
    finally {
      self::$nesting--;
    }
  }

  /**
   * SQL for one field path, letting API4 add joins and render nested
   * calculated fields.
   */
  public static function fieldSql(Api4Query $query, string $path): string {
    return SqlExpression::convert($path)->render($query);
  }

  /**
   * CASE expression turning an option value into its label or name.
   */
  public static function optionSql(Api4Query $query, string $path, string $valueSql, string $suffix): string {
    $spec = $query->getField($path, TRUE);
    $options = self::getOptions($spec['entity'] ?? NULL, $spec['name'] ?? NULL, $suffix);
    return SqlTemplate::optionCase($valueSql, $options, [Util::class, 'escape']);
  }

  /**
   * Options for a field, cached per request.
   *
   * @return array
   *   value => label|name
   */
  public static function getOptions(?string $entity, ?string $fieldName, string $suffix = 'label'): array {
    if (!$entity || !$fieldName) {
      return [];
    }
    $cache = &\Civi::$statics[__CLASS__]['options'];
    $key = "$entity|$fieldName|$suffix";
    if (!isset($cache[$key])) {
      $cache[$key] = [];
      try {
        $field = civicrm_api4($entity, 'getFields', [
          'action' => 'get',
          'checkPermissions' => FALSE,
          'loadOptions' => ['id', 'name', 'label'],
          'where' => [['name', '=', $fieldName]],
        ])->first();
        foreach ($field['options'] ?? [] as $option) {
          $cache[$key][$option['id']] = ($suffix === 'name') ? ($option['name'] ?? $option['label']) : ($option['label'] ?? $option['name']);
        }
      }
      catch (\CRM_Core_Exception $e) {
        // Leave empty: the CASE renders NULL.
      }
    }
    return $cache[$key];
  }

}
