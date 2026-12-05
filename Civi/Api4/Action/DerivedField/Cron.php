<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\RecomputeQueue;
use Civi\DerivedFields\Recomputer;
use Civi\DerivedFields\Registry;
use Civi\DerivedFields\TimeKey;

/**
 * Scheduled job for stored derived fields.
 *
 * 1. Drain the recompute queue (on-change work too large to do inline).
 * 2. Continue full recomputes that ran out of time on an earlier run.
 * 3. Fully recompute fields whose definition changed.
 * 4. Recompute time-relative fields when the dates they use change: a
 *    "this fiscal year" window once a year, TODAY() or AGE() once a day.
 *    Fields using NOW(), raw SQL, or reading another derived field, are
 *    recomputed every `derivedfields_time_relative_interval` hours
 *    (default 1). See \Civi\DerivedFields\TimeKey.
 * 5. Recompute every stored field every `derivedfields_full_interval` hours
 *    (default 24), catching anything on-change tracking cannot see.
 *
 * Work stops at the time limit, between batches: a full recompute saves
 * where it stopped and the next run continues from there. Only one run at
 * a time: a run that starts while another is working does nothing.
 *
 * @method $this setTimeLimit(int $timeLimit)
 */
class Cron extends AbstractAction {

  /**
   * Seconds to spend before stopping (checked between batches).
   *
   * @var int
   */
  protected $timeLimit = 240;

  public function _run(Result $result) {
    $start = time();
    $deadline = $start + max(10, (int) $this->timeLimit);
    $summary = ['queue' => NULL, 'recomputed' => [], 'skipped' => 0, 'resumed' => []];

    $lock = \Civi::lockManager()->acquire('worker.derivedfields.cron', 0);
    if (!$lock->isAcquired()) {
      $summary['locked'] = TRUE;
      $result[] = $summary;
      return;
    }
    try {
      // 1. Queue: up to half the budget.
      $summary['queue'] = RecomputeQueue::drain($start + (int) ceil(($deadline - $start) / 2));

      // 2-5. Scheduled full recomputes.
      Registry::flush(FALSE);
      $timeRelativeHours = max(1, (int) (\Civi::settings()->get('derivedfields_time_relative_interval') ?: 1));
      $fullHours = max(1, (int) (\Civi::settings()->get('derivedfields_full_interval') ?: 24));
      $now = time();
      $due = [];
      $resume = [];
      foreach (Registry::stored() as $id => $def) {
        $last = $def['last_full_run_date'] ? strtotime($def['last_full_run_date']) : 0;
        $age = ($now - $last) / 3600;
        if (($def['full_run_cursor'] ?? NULL) !== NULL) {
          $due[$id] = 'resume';
          $resume[$id] = (int) $def['full_run_cursor'];
        }
        elseif (!empty($def['needs_recompute'])) {
          $due[$id] = 'save';
        }
        elseif ($def['is_time_relative'] && TimeKey::isDue($def, $age, $timeRelativeHours)) {
          $due[$id] = 'cron';
        }
        elseif ($age >= $fullHours) {
          $due[$id] = 'cron';
        }
      }
      $summary['resumed'] = array_keys($resume);
      // Use the same propagation and upstream-failure handling as manual and
      // queued runs. Dependencies may need refresh even when not themselves due.
      $summary['recomputed'] = Recomputer::run(array_fill_keys(array_keys($due), NULL), 'cron', $deadline, $resume);
      $summary['skipped'] = count(array_diff(array_keys($due), array_keys($summary['recomputed'])));

      // Keep the run log to a sensible size.
      $days = (int) (\Civi::settings()->get('derivedfields_run_log_days') ?: 90);
      $summary['pruned_runs'] = \CRM_Derivedfields_BAO_DerivedFieldRun::prune($days);
    }
    finally {
      $lock->release();
    }
    $summary['seconds'] = time() - $start;
    $result[] = $summary;
  }

}
