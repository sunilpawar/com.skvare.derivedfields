<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\RecomputeQueue;

/** Return up to 1,000 exhausted jobs to the pending queue for cron to retry. */
class RetryFailed extends AbstractAction {

  public function _run(Result $result) {
    $result[] = ['retried' => RecomputeQueue::retryFailed()] + RecomputeQueue::status();
  }

}
