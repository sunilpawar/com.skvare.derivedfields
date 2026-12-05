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
   * A change-driven recompute this slow or slower is written to the run log
   * even when it succeeds.
   */
  const SLOW_CHANGE_SECONDS = 2;

  /**
   * Recompute a stored field.
   *
   * A full recompute (all records) given a deadline stops between batches
   * once the deadline has passed, after at least one batch. It saves the
   * last record ID it wrote (full_run_cursor); the scheduled job continues
   * after it, so a large site finishes a full pass over several runs instead
   * of starting again each time.
   *
   * Change-driven recomputes of some records ('change', after every save)
   * are only written to the run log, and to the definition's last-run
   * columns, when they fail or are slow. Writing three bookkeeping rows per
   * field for every saved record made every save update the same
   * civicrm_derived_field rows.
   *
   * @param array $def
   *   Registry definition.
   * @param int[]|null $ids
   *   Records to recompute, or NULL for all records.
   * @param string $trigger
   *   save, change, cron, manual or queue.
   * @param bool $dryRun
   *   Count the rows that would change without writing.
   * @param int|null $deadline
   *   Unix time. Full recomputes only: stop between batches after it.
   * @param int|null $afterId
   *   Full recomputes only: continue an unfinished pass after this record ID.
   *
   * @return array
   *   rows_affected, batches, records, sql (of the first batch), status,
   *   run_id, complete (FALSE when a full recompute stopped at the deadline),
   *   last_id
   */
  public static function recompute(array $def, ?array $ids = NULL, string $trigger = 'manual', bool $dryRun = FALSE, ?int $deadline = NULL, ?int $afterId = NULL): array {
    if ($def['storage'] !== 'stored' || empty($def['table_name']) || empty($def['column_name'])) {
      throw new \CRM_Core_Exception(E::ts('Derived field "%1" is not stored, or its custom field is missing.', [1 => $def['label']]));
    }
    $batchSize = max(100, (int) (\Civi::settings()->get('derivedfields_batch_size') ?: 5000));
    $full = ($ids === NULL);
    // A full pass is always logged, and updates last_full_run_date.
    $quiet = ($trigger === 'change' && !$dryRun && !$full);
    $started = microtime(TRUE);
    $runId = ($dryRun || $quiet) ? NULL : \CRM_Derivedfields_BAO_DerivedFieldRun::start($def['id'], $trigger, $full ? 'full' : 'partial', $full ? NULL : count($ids));
    $result = ['rows_affected' => 0, 'batches' => 0, 'records' => 0, 'sql' => NULL, 'status' => 'success', 'run_id' => $runId, 'complete' => TRUE, 'last_id' => NULL];
    if ($full && !$dryRun && $afterId === NULL) {
      self::startFullPass($def);
    }

    try {
      foreach (self::batches($def['entity'], $ids, $batchSize, $full ? (int) $afterId : 0) as $batch) {
        if ($full && $deadline !== NULL && $result['batches'] > 0 && time() >= $deadline) {
          $result['complete'] = FALSE;
          break;
        }
        $selectSql = self::selectSql($def, $batch);
        if ($result['sql'] === NULL) {
          $result['sql'] = $selectSql;
        }
        $result['rows_affected'] += self::writeBatch($def, $selectSql, $dryRun);
        $result['batches']++;
        $result['records'] += count($batch);
        $result['last_id'] = (int) end($batch);
      }
      if ($dryRun) {
        $result['status'] = 'dry_run';
      }
      else {
        if (!$result['complete']) {
          $result['status'] = 'partial';
          self::saveCursor($def, $result['last_id']);
        }
        if ($runId) {
          \CRM_Derivedfields_BAO_DerivedFieldRun::finish($runId, $result['status'], $result['rows_affected']);
        }
        elseif (microtime(TRUE) - $started >= self::SLOW_CHANGE_SECONDS) {
          $result['run_id'] = \CRM_Derivedfields_BAO_DerivedFieldRun::record($def['id'], $trigger, $full ? 'full' : 'partial', $full ? NULL : count($ids), 'success', $result['rows_affected'], (int) ceil(microtime(TRUE) - $started));
        }
        if (!$quiet) {
          self::markRun($def['id'], $result['status'], $result['rows_affected'], $full && $result['complete'], $def['compiled_hash'] ?? NULL);
        }
      }
    }
    catch (\Throwable $e) {
      $result['status'] = 'error';
      $result['error'] = $e->getMessage();
      if (!$dryRun) {
        if ($runId) {
          \CRM_Derivedfields_BAO_DerivedFieldRun::finish($runId, 'error', $result['rows_affected'], $e->getMessage());
        }
        else {
          \CRM_Derivedfields_BAO_DerivedFieldRun::record($def['id'], $trigger, $full ? 'full' : 'partial', $full ? NULL : count($ids), 'error', $result['rows_affected'], (int) ceil(microtime(TRUE) - $started), $e->getMessage());
        }
        self::markRun($def['id'], 'error', $result['rows_affected'], FALSE);
        if ($full) {
          // Let the scheduled job try a time-relative field again.
          self::setRunState($def, ['time_key' => NULL]);
        }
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
   * A full pass starts from the first record: remember the dates it uses.
   *
   * Saved before the pass rather than after: if the dates change while a
   * long pass runs (e.g. over midnight on the first day of the fiscal year),
   * the stored key no longer matches and the next scheduled run recomputes.
   */
  protected static function startFullPass(array $def): void {
    if (!empty($def['is_time_relative'])) {
      self::setRunState($def, ['time_key' => TimeKey::forDefinition($def)]);
    }
  }

  /**
   * A full pass stopped at its deadline: where to continue.
   *
   * Only while the definition is unchanged: a saved definition needs a new
   * pass from the start (CRM_Derivedfields_BAO_DerivedField clears it).
   */
  protected static function saveCursor(array $def, ?int $lastId): void {
    if ($lastId !== NULL && !empty($def['compiled_hash'])) {
      self::setRunState($def, ['full_run_cursor' => $lastId], $def['compiled_hash']);
    }
  }

  /**
   * Write full_run_cursor / time_key, once upgrade 1002 has added them.
   *
   * @param array $def
   * @param array $values
   *   column => value (NULL allowed)
   * @param string|null $hash
   *   Only if the definition still has this compiled hash.
   */
  protected static function setRunState(array $def, array $values, ?string $hash = NULL): void {
    if (empty($def['id'])) {
      return;
    }
    $sets = [];
    $params = [1 => [(int) $def['id'], 'Integer']];
    $n = 2;
    foreach ($values as $column => $value) {
      // Registry rows carry the columns only once they exist.
      if (!array_key_exists($column, $def)) {
        continue;
      }
      if ($value === NULL) {
        $sets[] = "`$column` = NULL";
      }
      else {
        $sets[] = "`$column` = %$n";
        $params[$n++] = [$value, is_int($value) ? 'Integer' : 'String'];
      }
    }
    if (!$sets) {
      return;
    }
    $where = 'id = %1';
    if ($hash !== NULL) {
      $where .= " AND compiled_hash = %$n";
      $params[$n] = [$hash, 'String'];
    }
    Util::withoutChangeLog(fn() => \CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field SET ' . implode(', ', $sets) . " WHERE $where", $params));
  }

  /**
   * Split work into batches of primary keys.
   *
   * @param string $entity
   * @param int[]|null $ids
   *   NULL for every record.
   * @param int $batchSize
   * @param int $afterId
   *   Every record: start after this ID.
   *
   * @return \Generator|int[][]
   */
  public static function batches(string $entity, ?array $ids, int $batchSize, int $afterId = 0): \Generator {
    if ($ids !== NULL) {
      $ids = array_values(array_unique(array_map('intval', $ids)));
      sort($ids);
      foreach (array_chunk($ids, $batchSize) as $chunk) {
        yield $chunk;
      }
      return;
    }
    $table = CoreUtil::getTableName($entity);
    $last = $afterId;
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
  public static function markRun(int $fieldId, string $status, int $rows, bool $full, ?string $hash = NULL): void {
    $sets = 'last_run_date = NOW(), last_run_status = %2, last_run_rows = %3';
    $params = [
      1 => [$fieldId, 'Integer'],
      2 => [$status, 'String'],
      3 => [$rows, 'Integer'],
    ];
    if ($full && $status === 'success') {
      if ($hash === NULL) {
        $sets .= ', last_full_run_date = NOW(), needs_recompute = 0';
      }
      else {
        // A definition saved while this pass ran (it can span several cron
        // runs) still needs its own full recompute.
        $sets .= ', last_full_run_date = IF(compiled_hash = %4, NOW(), last_full_run_date), needs_recompute = IF(compiled_hash = %4, 0, needs_recompute)';
        $params[4] = [$hash, 'String'];
      }
      $def = Registry::get($fieldId);
      if ($def && array_key_exists('full_run_cursor', $def)) {
        $sets .= ', full_run_cursor = NULL';
      }
    }
    // Bookkeeping, not a change to the definition: keep it out of the change log.
    Util::withoutChangeLog(fn() => \CRM_Core_DAO::executeQuery("UPDATE civicrm_derived_field SET $sets WHERE id = %1", $params));
  }

}
