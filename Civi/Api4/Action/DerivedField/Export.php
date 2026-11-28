<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\Porter;

/**
 * Export definitions as portable JSON (no site-specific IDs).
 *
 * Returns one row: {format, version, exported, fields: [...]}.
 *
 * @method $this setIds(array $ids)
 */
class Export extends AbstractAction {

  /**
   * Field IDs to export. Default: all.
   *
   * @var array|null
   */
  protected $ids;

  public function _run(Result $result) {
    $ids = $this->ids ? array_map('intval', (array) $this->ids) : NULL;
    $result[] = Porter::export($ids);
  }

}
