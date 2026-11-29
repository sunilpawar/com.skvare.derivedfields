<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\RecomputeQueue;

/** Pending and exhausted recompute jobs. */
class QueueStatus extends AbstractAction {

  public function _run(Result $result) {
    $result[] = RecomputeQueue::status();
  }

}
