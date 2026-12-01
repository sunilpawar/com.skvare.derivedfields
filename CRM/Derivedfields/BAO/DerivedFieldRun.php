<?php

use CRM_Derivedfields_ExtensionUtil as E;

class CRM_Derivedfields_BAO_DerivedFieldRun extends CRM_Derivedfields_DAO_DerivedFieldRun {

  public static function triggerOptions(): array {
    return [
      'save' => E::ts('Definition saved'),
      'change' => E::ts('Record changed'),
      'queue' => E::ts('Queued change'),
      'cron' => E::ts('Scheduled'),
      'manual' => E::ts('Manual'),
    ];
  }

  public static function scopeOptions(): array {
    return [
      'full' => E::ts('All records'),
      'partial' => E::ts('Some records'),
    ];
  }

  public static function statusOptions(): array {
    return [
      'running' => E::ts('Running'),
      'success' => E::ts('Success'),
      'error' => E::ts('Error'),
    ];
  }

  /**
   * Log the start of a run. Written directly so that logging never fires
   * API hooks inside a recompute. The run log is its own record, so it is
   * kept out of CiviCRM's change log (as are finish() and prune()).
   */
  public static function start(int $fieldId, string $trigger, string $scope, ?int $records): int {
    return \Civi\DerivedFields\Util::withoutChangeLog(function () use ($fieldId, $trigger, $scope, $records): int {
      CRM_Core_DAO::executeQuery('INSERT INTO civicrm_derived_field_run (derived_field_id, run_trigger, scope, records_requested, started, status) VALUES (%1, %2, %3, %4, NOW(), %5)', [
        1 => [$fieldId, 'Integer'],
        2 => [$trigger, 'String'],
        3 => [$scope, 'String'],
        4 => [$records ?? 0, 'Integer'],
        5 => ['running', 'String'],
      ]);
      return (int) CRM_Core_DAO::singleValueQuery('SELECT LAST_INSERT_ID()');
    });
  }

  public static function finish(?int $runId, string $status, int $rows, ?string $error = NULL): void {
    if (!$runId) {
      return;
    }
    \Civi\DerivedFields\Util::withoutChangeLog(fn() => CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field_run SET finished = NOW(), status = %2, rows_affected = %3, error = %4 WHERE id = %1', [
      1 => [$runId, 'Integer'],
      2 => [$status, 'String'],
      3 => [$rows, 'Integer'],
      4 => [$error === NULL ? '' : mb_substr($error, 0, 60000), 'String'],
    ]));
  }

  /**
   * Delete log rows older than a number of days.
   */
  public static function prune(int $days): int {
    return \Civi\DerivedFields\Util::withoutChangeLog(fn() => (int) CRM_Core_DAO::executeQuery('DELETE FROM civicrm_derived_field_run WHERE started < DATE_SUB(NOW(), INTERVAL %1 DAY)', [
      1 => [$days, 'Integer'],
    ])->affectedRows());
  }

}
