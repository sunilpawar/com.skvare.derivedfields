<?php

namespace Civi\DerivedFields;

use Civi\Api4\Query\Api4SelectQuery;
use Civi\Api4\Utils\CoreUtil;
use Civi\DerivedFields\Formula\Type;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Writes stored derived fields with set-based SQL.
 *
 * For each batch of IDs (keyed on the primary key, default 5,000 per batch):
 *  1. SELECT id, <compiled expression> through API4 into a temporary table
 *     (the same SQL the virtual field would use);
 *  2. UPDATE the custom value rows whose value changed;
 *  3. INSERT rows for records that have a value but no custom row yet.
 *
 * No per-record PHP loop, and unchanged rows are never rewritten.
 */
class StoredWriter {

  /**
   * Recompute a stored field.
   *
   * @param array $def
   *   Registry definition.
   * @param int[]|null $ids
   *   Records to recompute, or NULL for all records.
   * @param string $trigger
   *   save, change, cron, manual or queue.
   * @param bool $dryRun
   *   Count the rows that would change without writing.
   *
   * @return array
   *   rows_affected, batches, records, sql (of the first batch), status, run_id
   */
  public static function recompute(array $def, ?array $ids = NULL, string $trigger = 'manual', bool $dryRun = FALSE): array {
    if ($def['storage'] !== 'stored' || empty($def['table_name']) || empty($def['column_name'])) {
      throw new \CRM_Core_Exception(E::ts('Derived field "%1" is not stored, or its custom field is missing.', [1 => $def['label']]));
    }
    $batchSize = max(100, (int) (\Civi::settings()->get('derivedfields_batch_size') ?: 5000));
    $full = ($ids === NULL);
    $runId = $dryRun ? NULL : \CRM_Derivedfields_BAO_DerivedFieldRun::start($def['id'], $trigger, $full ? 'full' : 'partial', $full ? NULL : count($ids));
    $result = ['rows_affected' => 0, 'batches' => 0, 'records' => 0, 'sql' => NULL, 'status' => 'success', 'run_id' => $runId];

    try {
      foreach (self::batches($def['entity'], $ids, $batchSize) as $batch) {
        $selectSql = self::selectSql($def, $batch);
        if ($result['sql'] === NULL) {
          $result['sql'] = $selectSql;
        }
        $result['rows_affected'] += self::writeBatch($def, $selectSql, $dryRun);
        $result['batches']++;
        $result['records'] += count($batch);
      }
      if ($dryRun) {
        $result['status'] = 'dry_run';
      }
      else {
        \CRM_Derivedfields_BAO_DerivedFieldRun::finish($runId, 'success', $result['rows_affected']);
        self::markRun($def['id'], 'success', $result['rows_affected'], $full);
      }
    }
    catch (\Throwable $e) {
      $result['status'] = 'error';
      $result['error'] = $e->getMessage();
      if (!$dryRun) {
        \CRM_Derivedfields_BAO_DerivedFieldRun::finish($runId, 'error', $result['rows_affected'], $e->getMessage());
        self::markRun($def['id'], 'error', $result['rows_affected'], FALSE);
      }
      \Civi::log('derivedfields')->error('Derived field {name} recompute failed: {message}', [
        'name' => $def['name'],
        'message' => $e->getMessage(),
      ]);
      throw $e;
    }
    return $result;
  }

  /**
   * Split work into batches of primary keys.
   *
   * @return \Generator|int[][]
   */
  public static function batches(string $entity, ?array $ids, int $batchSize): \Generator {
    if ($ids !== NULL) {
      $ids = array_values(array_unique(array_map('intval', $ids)));
      sort($ids);
      foreach (array_chunk($ids, $batchSize) as $chunk) {
        yield $chunk;
      }
      return;
    }
    $table = CoreUtil::getTableName($entity);
    $last = 0;
    while (TRUE) {
      $chunk = \CRM_Core_DAO::executeQuery("SELECT id FROM `$table` WHERE id > %1 ORDER BY id LIMIT %2", [
        1 => [$last, 'Integer'],
        2 => [$batchSize, 'Integer'],
      ])->fetchMap('id', 'id');
      if (!$chunk) {
        return;
      }
      $chunk = array_map('intval', array_values($chunk));
      $last = end($chunk);
      yield $chunk;
    }
  }

  /**
   * SELECT id, derived_value for a batch, built through API4.
   */
  public static function selectSql(array $def, array $ids): string {
    $api = \Civi\API\Request::create($def['entity'], 'get', [
      'version' => 4,
      'checkPermissions' => FALSE,
      'select' => ['id'],
      'where' => [['id', 'IN', $ids]],
    ]);
    $query = new Api4SelectQuery($api);
    $expr = self::castForStorage(SqlRenderer::renderDefinition($def, $query, ''), $def['return_type']);
    $query->getQuery()->select("$expr AS `derived_value`");
    return $query->getSql();
  }

  /**
   * Coerce a value to its column type, so comparisons with the stored value
   * are exact and over-long text cannot break the write.
   */
  public static function castForStorage(string $sql, string $returnType): string {
    switch ($returnType) {
      case Type::MONEY:
        return "CAST($sql AS DECIMAL(20,2))";

      case Type::INTEGER:
        return "CAST($sql AS SIGNED)";

      case Type::DATE:
        return "CAST($sql AS DATE)";

      case Type::TIMESTAMP:
        return "CAST($sql AS DATETIME)";

      case Type::BOOLEAN:
        return "(($sql) <> 0)";

      case Type::STRING:
        return "LEFT(CAST($sql AS CHAR), 255)";

      default:
        return $sql;
    }
  }

  /**
   * Apply one batch. Returns the number of rows changed (or that would
   * change, in a dry run).
   */
  private static function writeBatch(array $def, string $selectSql, bool $dryRun): int {
    $table = '`' . $def['table_name'] . '`';
    $col = '`' . $def['column_name'] . '`';
    $tmp = \CRM_Utils_SQL_TempTable::build()->setCategory('dfield')->setDurable(FALSE)->createWithQuery($selectSql);
    $tmpName = '`' . $tmp->getName() . '`';
    // Text is compared byte for byte: the temporary table's collation can
    // differ from the custom field's (MySQL error 1267), and a change of
    // case should still be written.
    $same = ($def['return_type'] === Type::STRING)
      ? "CAST(cur.$col AS BINARY) <=> CAST(s.derived_value AS BINARY)"
      : "cur.$col <=> s.derived_value";
    try {
      if ($dryRun) {
        return (int) \CRM_Core_DAO::singleValueQuery("
          SELECT COUNT(*) FROM $tmpName s
          LEFT JOIN $table cur ON cur.entity_id = s.id
          WHERE (cur.id IS NULL AND s.derived_value IS NOT NULL)
             OR (cur.id IS NOT NULL AND NOT ($same))");
      }
      return Util::writeValues(function () use ($table, $col, $tmpName, $same): int {
        $updated = \CRM_Core_DAO::executeQuery("
          UPDATE $table cur
          INNER JOIN $tmpName s ON s.id = cur.entity_id
          SET cur.$col = s.derived_value
          WHERE NOT ($same)")->affectedRows();
        $inserted = \CRM_Core_DAO::executeQuery("
          INSERT INTO $table (entity_id, $col)
          SELECT s.id, s.derived_value FROM $tmpName s
          LEFT JOIN $table cur ON cur.entity_id = s.id
          WHERE cur.id IS NULL AND s.derived_value IS NOT NULL")->affectedRows();
        return (int) $updated + (int) $inserted;
      });
    }
    finally {
      $tmp->drop();
    }
  }

  /**
   * Record the outcome of a run on the definition.
   */
  public static function markRun(int $fieldId, string $status, int $rows, bool $full): void {
    $sets = 'last_run_date = NOW(), last_run_status = %2, last_run_rows = %3';
    if ($full && $status === 'success') {
      $sets .= ', last_full_run_date = NOW(), needs_recompute = 0';
    }
    // Bookkeeping, not a change to the definition: keep it out of the change log.
    Util::withoutChangeLog(fn() => \CRM_Core_DAO::executeQuery("UPDATE civicrm_derived_field SET $sets WHERE id = %1", [
      1 => [$fieldId, 'Integer'],
      2 => [$status, 'String'],
      3 => [$rows, 'Integer'],
    ]));
  }

}
