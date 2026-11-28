<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\DependencyGraph;
use Civi\DerivedFields\RecomputeQueue;
use Civi\DerivedFields\Recomputer;
use Civi\DerivedFields\Registry;
use Civi\DerivedFields\StoredWriter;

/**
 * Scheduled job for stored derived fields.
 *
 * 1. Drain the recompute queue (on-change work too large to do inline).
 * 2. Fully recompute fields whose definition changed.
 * 3. Recompute time-relative fields (TODAY(), NOW(), AGE(), date windows)
 *    every `derivedfields_time_relative_interval` hours (default 1).
 * 4. Recompute every stored field every `derivedfields_full_interval` hours
 *    (default 24), catching anything on-change tracking cannot see.
 *
 * Work stops starting new fields once the time limit is reached; the rest
 * runs next time.
 *
 * @method $this setTimeLimit(int $timeLimit)
 */
class Cron extends AbstractAction {

  /**
   * Seconds to spend before stopping (a field already started finishes).
   *
   * @var int
   */
  protected $timeLimit = 240;

  public function _run(Result $result) {
    $start = time();
    $deadline = $start + max(10, (int) $this->timeLimit);
    $summary = ['queue' => NULL, 'recomputed' => [], 'skipped' => 0];

    // 1. Queue: up to half the budget.
    $summary['queue'] = RecomputeQueue::drain($start + (int) ceil(($deadline - $start) / 2));

    // 2-4. Scheduled full recomputes.
    Registry::flush(FALSE);
    $timeRelativeHours = max(1, (int) (\Civi::settings()->get('derivedfields_time_relative_interval') ?: 1));
    $fullHours = max(1, (int) (\Civi::settings()->get('derivedfields_full_interval') ?: 24));
    $now = time();
    $due = [];
    foreach (Registry::stored() as $id => $def) {
      $last = $def['last_full_run_date'] ? strtotime($def['last_full_run_date']) : 0;
      $age = ($now - $last) / 3600;
      if (!empty($def['needs_recompute'])) {
        $due[$id] = 'save';
      }
      elseif ($def['is_time_relative'] && $age >= $timeRelativeHours) {
        $due[$id] = 'cron';
      }
      elseif ($age >= $fullHours) {
        $due[$id] = 'cron';
      }
    }
    foreach (DependencyGraph::topologicalOrder(array_keys($due)) as $id) {
      if (time() >= $deadline) {
        $summary['skipped']++;
        continue;
      }
      try {
        $res = StoredWriter::recompute(Registry::get($id), NULL, $due[$id]);
        $summary['recomputed'][$id] = $res['rows_affected'];
      }
      catch (\Throwable $e) {
        $summary['recomputed'][$id] = 'error: ' . $e->getMessage();
      }
    }

    // Keep the run log to a sensible size.
    $days = (int) (\Civi::settings()->get('derivedfields_run_log_days') ?: 90);
    $summary['pruned_runs'] = \CRM_Derivedfields_BAO_DerivedFieldRun::prune($days);
    $summary['seconds'] = time() - $start;
    $result[] = $summary;
  }

}
