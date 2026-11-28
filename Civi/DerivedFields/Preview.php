<?php

namespace Civi\DerivedFields;

use Civi\Api4\Query\Api4SelectQuery;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Runs a (possibly unsaved) definition against real records: test values,
 * compiled SQL and EXPLAIN output for the editor.
 */
class Preview {

  /**
   * Build the SELECT that computes a definition, as a virtual field would.
   *
   * @param array $def
   *   Definition with 'compiled' (from FieldCompiler).
   * @param int[]|null $ids
   *   Limit to these records.
   * @param bool $checkPermissions
   * @param int $limit
   */
  public static function selectSql(array $def, ?array $ids, bool $checkPermissions, int $limit = 0): string {
    $params = [
      'version' => 4,
      'checkPermissions' => $checkPermissions,
      'select' => ['id'],
      'limit' => $limit,
    ];
    if ($ids !== NULL) {
      $params['where'] = [['id', 'IN', $ids ?: [0]]];
    }
    $api = \Civi\API\Request::create($def['entity'], 'get', $params);
    $query = new Api4SelectQuery($api);
    $expr = SqlRenderer::renderDefinition($def, $query, '');
    if (($def['storage'] ?? NULL) === 'stored') {
      // Show what would be written, so live and stored values compare.
      $expr = StoredWriter::castForStorage($expr, $def['return_type']);
    }
    $query->getQuery()->select("$expr AS `derived_value`");
    return $query->getSql();
  }

  /**
   * Compute values for some records.
   *
   * @return array
   *   ['sql' => string, 'values' => [id => value]]
   */
  public static function test(array $def, array $ids, bool $checkPermissions = TRUE): array {
    $sql = self::selectSql($def, $ids, $checkPermissions);
    $values = [];
    $dao = \CRM_Core_DAO::executeQuery($sql);
    while ($dao->fetch()) {
      $values[$dao->id] = $dao->derived_value;
    }
    return ['sql' => $sql, 'values' => $values];
  }

  /**
   * EXPLAIN the virtual SQL over the whole table and flag full scans.
   *
   * @return array
   *   ['sql', 'explain' => rows, 'warnings' => string[]]
   */
  public static function explain(array $def, bool $checkPermissions = TRUE): array {
    $sql = self::selectSql($def, NULL, $checkPermissions, 25);
    $rows = [];
    $warnings = [];
    $threshold = (int) (\Civi::settings()->get('derivedfields_explain_warn_rows') ?: 100000);
    $dao = \CRM_Core_DAO::executeQuery('EXPLAIN ' . $sql);
    while ($dao->fetch()) {
      $row = [];
      foreach (['id', 'select_type', 'table', 'type', 'possible_keys', 'key', 'rows', 'filtered', 'Extra'] as $col) {
        $row[$col] = $dao->$col ?? NULL;
      }
      $rows[] = $row;
      // A full scan in a dependent subquery runs once per outer row.
      if (($row['type'] ?? '') === 'ALL' && (int) $row['rows'] > $threshold) {
        $warnings[] = E::ts('Full scan of %1 (about %2 rows) in a %3 query. Consider stored mode or an index.', [
          1 => $row['table'],
          2 => number_format((int) $row['rows']),
          3 => $row['select_type'],
        ]);
      }
    }
    if ($def['type'] === 'rollup' && $def['storage'] === 'virtual') {
      $warnings[] = E::ts('Virtual rollups run a subquery for every row displayed. Stored mode is recommended for large tables.');
    }
    return ['sql' => $sql, 'explain' => $rows, 'warnings' => $warnings];
  }

}
