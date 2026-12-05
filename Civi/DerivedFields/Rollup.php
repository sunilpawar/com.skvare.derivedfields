<?php

namespace Civi\DerivedFields;

use Civi\Api4\Query\Api4SelectQuery;
use Civi\Api4\Utils\CoreUtil;
use Civi\DerivedFields\Formula\FormulaException;
use Civi\DerivedFields\Formula\Compiler;
use Civi\DerivedFields\Formula\Resolver;
use Civi\DerivedFields\Formula\SchemaInterface;
use Civi\DerivedFields\Formula\Type;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Rollup fields: aggregate child records onto a parent record.
 *
 * Definition (JSON):
 *   {
 *     "child": "Contribution",          // API4 entity of the child records
 *     "link": "contact_id",             // child field pointing at the parent
 *     "aggregate": "SUM",               // SUM COUNT MIN MAX AVG FIRST LAST
 *     "field": "total_amount",          // child field to aggregate (not for COUNT)
 *     "order_by": "receive_date",       // FIRST/LAST order (default: window field)
 *     "filters": [["contribution_status_id:name", "=", "Completed"]],
 *     "window": {"field": "receive_date", "period": "current_fiscal_year"}
 *   }
 *
 * Filters use API4 where-clause syntax and are compiled by API4 itself, so
 * pseudo-constant suffixes, custom fields and joins all work, and values are
 * escaped by API4.
 */
class Rollup {

  const AGGREGATES = ['SUM', 'COUNT', 'COUNT_DISTINCT', 'MIN', 'MAX', 'AVG', 'FIRST', 'LAST'];

  const OPERATORS = ['=', '!=', '<>', '<', '>', '<=', '>=', 'IN', 'NOT IN', 'LIKE', 'NOT LIKE', 'IS NULL', 'IS NOT NULL', 'IS EMPTY', 'IS NOT EMPTY', 'BETWEEN', 'NOT BETWEEN', 'CONTAINS', 'NOT CONTAINS'];

  public static function aggregateOptions(): array {
    return [
      'SUM' => E::ts('Sum'),
      'COUNT' => E::ts('Count'),
      'COUNT_DISTINCT' => E::ts('Count distinct values'),
      'MIN' => E::ts('Minimum'),
      'MAX' => E::ts('Maximum'),
      'AVG' => E::ts('Average'),
      'FIRST' => E::ts('First (by order field)'),
      'LAST' => E::ts('Last (by order field)'),
    ];
  }

  /**
   * Validate and normalize a definition, and compute its metadata.
   *
   * @param array|string|null $definition
   * @param string $parentEntity
   * @param \Civi\DerivedFields\Formula\SchemaInterface $schema
   * @param string|null $returnType
   *
   * @return array
   *   ['definition' => normalized, 'return_type', 'time_relative',
   *    'dependencies' (relative to the child), 'derived_refs' => []]
   * @throws FormulaException
   */
  public static function compile($definition, string $parentEntity, SchemaInterface $schema, ?string $returnType = NULL): array {
    if (is_string($definition)) {
      $definition = json_decode($definition, TRUE);
    }
    if (!is_array($definition) || !$definition) {
      throw new FormulaException(E::ts('A rollup needs a definition: child entity, link field and aggregate.'));
    }
    $parentEntity = Util::normalizeEntity($parentEntity);
    $def = [
      'child' => trim((string) ($definition['child'] ?? '')),
      'link' => trim((string) ($definition['link'] ?? '')),
      'parent_key' => trim((string) ($definition['parent_key'] ?? 'id')) ?: 'id',
      'aggregate' => strtoupper(trim((string) ($definition['aggregate'] ?? ''))),
      'field' => trim((string) ($definition['field'] ?? '')) ?: NULL,
      'expression' => trim((string) ($definition['expression'] ?? '')) ?: NULL,
      'order_by' => trim((string) ($definition['order_by'] ?? '')) ?: NULL,
      'filters' => $definition['filters'] ?? [],
      'window' => NULL,
      'api_paths' => [],
    ];
    if (!empty($definition['entity']) && Util::normalizeEntity($definition['entity']) !== $parentEntity) {
      throw new FormulaException(E::ts('The rollup definition is for %1, but the field belongs to %2.', [1 => $definition['entity'], 2 => $parentEntity]));
    }
    if ($def['child'] === '' || !CoreUtil::entityExists($def['child'])) {
      throw new FormulaException(E::ts("Unknown child entity '%1'.", [1 => $def['child']]));
    }
    if (!in_array($def['aggregate'], self::AGGREGATES, TRUE)) {
      throw new FormulaException(E::ts('Aggregate must be one of: %1.', [1 => implode(', ', self::AGGREGATES)]));
    }
    if ($def['field'] && $def['expression']) {
      throw new FormulaException(E::ts('Choose a field or an expression to aggregate, not both.'));
    }
    if (!$def['field'] && !$def['expression'] && $def['aggregate'] !== 'COUNT') {
      throw new FormulaException(E::ts('%1 needs a field to aggregate.', [1 => $def['aggregate']]));
    }

    $resolver = new Resolver($schema);
    $deps = [];
    $derivedRefs = [];
    $timeRelative = FALSE;
    $addDeps = function (array $resolved) use (&$deps, &$derivedRefs, &$timeRelative) {
      foreach (Resolver::dependenciesFor($resolved) as $dep) {
        $deps[$dep['entity'] . '|' . $dep['field'] . '|' . $dep['via']] = $dep;
      }
      if (!empty($resolved['derived']['id'])) {
        $derivedRefs[] = (int) $resolved['derived']['id'];
        $timeRelative = $timeRelative || !empty($resolved['derived']['time_relative']);
      }
    };
    $resolve = function (string $path) use ($resolver, &$def, $addDeps): array {
      $resolved = $resolver->resolve($def['child'], $path);
      $def['api_paths'][$path] = $resolved['path'];
      $addDeps($resolved);
      return $resolved;
    };

    // Link: must point at the parent entity.
    if ($def['link'] === '') {
      throw new FormulaException(E::ts('Choose the child field that links to the %1.', [1 => $parentEntity]));
    }
    $link = $resolve($def['link']);
    $target = Util::normalizeEntity($link['field']['fk_entity'] ?? NULL);
    if ($target !== $parentEntity) {
      throw new FormulaException(E::ts("'%1' on %2 does not link to %3.", [1 => $def['link'], 2 => $def['child'], 3 => $parentEntity]));
    }
    // Aggregated field.
    $fieldType = Type::INTEGER;
    if ($def['field']) {
      $resolved = $resolve($def['field']);
      $fieldType = $resolved['type'];
      if (in_array($def['aggregate'], ['SUM', 'AVG'], TRUE) && !Type::isStrictlyNumeric($fieldType)) {
        throw new FormulaException(E::ts('%1 needs a number field; %2 is %3.', [1 => $def['aggregate'], 2 => $def['field'], 3 => $fieldType]));
      }
    }
    if ($def['expression']) {
      $compiled = Compiler::compileFormula($def['expression'], $def['child'], $schema);
      $def['compiled_expression'] = $compiled;
      $fieldType = $compiled['inferred_type'];
      if (in_array($def['aggregate'], ['SUM', 'AVG'], TRUE) && !Type::isStrictlyNumeric($fieldType)) {
        throw new FormulaException(E::ts('%1 needs a numeric expression.', [1 => $def['aggregate']]));
      }
      foreach ($compiled['dependencies'] as $dep) {
        $deps[$dep['entity'] . '|' . $dep['field'] . '|' . $dep['via']] = $dep;
      }
      $derivedRefs = array_merge($derivedRefs, $compiled['derived_refs']);
      $timeRelative = $timeRelative || $compiled['time_relative'];
    }

    // Window.
    $window = $definition['window'] ?? NULL;
    if (is_array($window) && ($window['period'] ?? 'all_time') !== 'all_time') {
      $periods = Window::periods();
      if (!isset($periods[$window['period']])) {
        throw new FormulaException(E::ts("Unknown date window '%1'.", [1 => $window['period']]));
      }
      if (empty($window['field'])) {
        throw new FormulaException(E::ts('Choose the date field for the window.'));
      }
      $resolved = $resolve($window['field']);
      if (!Type::isStrictlyDate($resolved['type'])) {
        throw new FormulaException(E::ts('The window field %1 is not a date.', [1 => $window['field']]));
      }
      $def['window'] = ['field' => $window['field'], 'period' => $window['period']];
      if ($window['period'] === 'custom') {
        foreach (['from', 'to'] as $key) {
          $value = $window[$key] ?? NULL;
          if ($value !== NULL && $value !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new FormulaException(E::ts('Custom window dates must be YYYY-MM-DD.'));
          }
          $def['window'][$key] = $value ?: NULL;
        }
        if (!$def['window']['from'] && !$def['window']['to']) {
          throw new FormulaException(E::ts('A custom window needs a start date, an end date, or both.'));
        }
      }
    }

    // Order for FIRST/LAST.
    if (in_array($def['aggregate'], ['FIRST', 'LAST'], TRUE)) {
      $def['order_by'] = $def['order_by'] ?: ($def['window']['field'] ?? 'id');
      $resolve($def['order_by']);
    }
    else {
      $def['order_by'] = NULL;
    }

    // Filters.
    if (!is_array($def['filters'])) {
      throw new FormulaException(E::ts('Rollup filters must be a list of API4 where clauses.'));
    }
    foreach (self::filterFields($def['filters']) as $path) {
      $resolve($path);
    }

    // Result type.
    switch ($def['aggregate']) {
      case 'COUNT':
      case 'COUNT_DISTINCT':
        $inferred = Type::INTEGER;
        break;

      case 'AVG':
        $inferred = ($fieldType === Type::MONEY) ? Type::MONEY : Type::FLOAT;
        break;

      default:
        $inferred = ($fieldType === Type::BOOLEAN && $def['aggregate'] === 'SUM') ? Type::INTEGER : $fieldType;
    }
    if ($returnType && !Type::isAssignable($inferred, $returnType)) {
      throw new FormulaException(E::ts('This rollup produces %1 but the field returns %2.', [1 => $inferred, 2 => $returnType]));
    }

    // Let API4 check the filters (operators, values, option names).
    self::innerSql($def, FALSE);

    return [
      'definition' => $def,
      'inferred_type' => $inferred,
      'return_type' => $returnType ?: (($inferred === Type::ANY) ? Type::STRING : $inferred),
      'time_relative' => $timeRelative || Window::isRelative($def['window']),
      'dependencies' => array_values($deps),
      'derived_refs' => array_values(array_unique($derivedRefs)),
    ];
  }

  /**
   * Field paths used by an API4 where clause (without :suffixes).
   *
   * @throws FormulaException
   */
  public static function filterFields(array $clauses): array {
    $fields = [];
    foreach ($clauses as $clause) {
      if (!is_array($clause) || !$clause) {
        throw new FormulaException(E::ts('Each rollup filter must be [field, operator, value].'));
      }
      if (in_array($clause[0], ['AND', 'OR', 'NOT'], TRUE)) {
        if (!isset($clause[1]) || !is_array($clause[1])) {
          throw new FormulaException(E::ts('A %1 group needs a list of clauses.', [1 => $clause[0]]));
        }
        $fields = array_merge($fields, self::filterFields($clause[1]));
        continue;
      }
      if (!is_string($clause[0]) || !isset($clause[1]) || !is_string($clause[1])) {
        throw new FormulaException(E::ts('Each rollup filter must be [field, operator, value].'));
      }
      if (!in_array(strtoupper($clause[1]), self::OPERATORS, TRUE)) {
        throw new FormulaException(E::ts("Operator '%1' is not allowed in rollup filters.", [1 => $clause[1]]));
      }
      if (count($clause) > 3) {
        throw new FormulaException(E::ts('Rollup filters compare a field with a value; field-to-field comparisons are not supported.'));
      }
      if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*(:(label|name|abbr|description|id))?$/', $clause[0])) {
        throw new FormulaException(E::ts("Invalid filter field '%1'.", [1 => $clause[0]]));
      }
      $fields[] = explode(':', $clause[0])[0];
    }
    return array_values(array_unique($fields));
  }

  /**
   * Build the API4 query selecting the child rows that feed a rollup.
   *
   * @param array $def
   *   Normalized definition.
   * @param bool $checkPermissions
   * @param array $extraWhere
   *   Additional API4 where clauses.
   *
   * @return string
   *   SQL selecting columns aliased by their API4 field names.
   */
  public static function innerSql(array $def, bool $checkPermissions, array $extraWhere = []): string {
    $runtime = Util::runtimeValues();
    $where = array_merge(
      $def['filters'] ?? [],
      Window::whereClauses($def['window'] ?? NULL, Util::today(), $runtime['fy_month'], $runtime['fy_day']),
      $extraWhere
    );
    $select = array_values(array_unique(array_filter([$def['link'], $def['field'] ?? NULL, $def['order_by'] ?? NULL, 'id'])));
    try {
      $api = \Civi\API\Request::create($def['child'], 'get', [
        'version' => 4,
        'checkPermissions' => $checkPermissions,
        'select' => ['id'],
        'where' => self::mapFilters($where, $def['api_paths'] ?? []),
      ]);
      $query = new Api4SelectQuery($api);
      // Preserve public field names as aliases while resolving stored derived
      // references to their API4 custom-field paths.
      foreach ($select as $path) {
        if ($path !== 'id') {
          $sql = SqlRenderer::fieldSql($query, $def['api_paths'][$path] ?? $path);
          $alias = str_replace('`', '``', $path);
          $query->getQuery()->select("$sql AS `$alias`");
        }
      }
      if (!empty($def['compiled_expression'])) {
        $sql = SqlRenderer::renderDefinition(['type' => 'formula', 'compiled' => $def['compiled_expression']], $query);
        $query->getQuery()->select("$sql AS `__df_rollup_value`");
      }
      return $query->getSql();
    }
    catch (\Exception $e) {
      throw new FormulaException(E::ts('Invalid rollup: %1', [1 => $e->getMessage()]), NULL, NULL, $e);
    }
  }

  public static function valueColumn(array $def): ?string {
    return !empty($def['compiled_expression']) ? '__df_rollup_value' : ($def['field'] ?? NULL);
  }

  private static function mapFilters(array $clauses, array $paths): array {
    foreach ($clauses as &$clause) {
      if (in_array($clause[0], ['AND', 'OR', 'NOT'], TRUE)) {
        $clause[1] = self::mapFilters($clause[1], $paths);
      }
      else {
        $parts = explode(':', $clause[0], 2);
        $clause[0] = ($paths[$parts[0]] ?? $parts[0]) . (isset($parts[1]) ? ':' . $parts[1] : '');
      }
    }
    return $clauses;
  }

  /**
   * SQL expression computing the rollup for the parent row whose key is
   * $parentKeySql.
   *
   * This is a correlated subquery over a derived table of matching child
   * rows. MySQL merges the derived table, so the lookup uses the child's
   * index on the link column.
   */
  public static function render(array $def, string $parentKeySql, bool $checkPermissions, string $blankMode = 'propagate', ?string $returnType = NULL): string {
    $inner = self::innerSql($def, $checkPermissions);
    $col = fn(string $name) => 'r.`' . str_replace('`', '``', $name) . '`';
    $link = $col($def['link']);
    $from = "FROM ($inner) r WHERE $link = $parentKeySql";
    // MERGE(r): without it, MySQL 8.0 materializes r in full (every child
    // row that passes the filters, for every parent) whenever this subquery
    // runs inside CREATE TABLE ... AS SELECT or INSERT ... SELECT, which is
    // how StoredWriter writes values. A plain SELECT already merges it.
    // Measured on 1.3M contacts: 10 s per batch of 5,000 became 0.65 s, and
    // 8.9 s for one contact became 0.002 s, with the same values.
    $select = '(SELECT /*+ MERGE(r) */ ';
    $value = self::valueColumn($def);
    switch ($def['aggregate']) {
      case 'COUNT':
        $sql = $select . 'COUNT(' . ($value ? $col($value) : '*') . ") $from)";
        break;

      case 'COUNT_DISTINCT':
        $sql = $select . 'COUNT(DISTINCT ' . $col($value) . ") $from)";
        break;

      case 'FIRST':
      case 'LAST':
        $dir = ($def['aggregate'] === 'FIRST') ? 'ASC' : 'DESC';
        $order = $col($def['order_by']);
        $sql = $select . $col($value) . " $from ORDER BY ($order IS NULL), $order $dir, r.`id` $dir LIMIT 1)";
        break;

      default:
        $sql = $select . $def['aggregate'] . '(' . $col($value) . ") $from)";
    }
    if ($blankMode === 'zero' && Type::isStrictlyNumeric($returnType)) {
      $sql = "COALESCE($sql, 0)";
    }
    return $sql;
  }

}
