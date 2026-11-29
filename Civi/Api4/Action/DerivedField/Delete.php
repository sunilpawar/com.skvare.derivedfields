<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\DAODeleteAction;
use Civi\DerivedFields\DependencyGraph;

/**
 * Delete derived fields.
 *
 * A field that other fields read can only be deleted together with them.
 * Fields selected in one request are deleted dependents-first.
 */
class Delete extends DAODeleteAction {

  protected function deleteObjects($items) {
    $ids = array_map('intval', array_column($items, 'id'));
    // Topological order lists sources first; delete in reverse.
    $position = array_flip(array_reverse(DependencyGraph::topologicalOrder($ids)));
    usort($items, fn($a, $b) => ($position[(int) $a['id']] ?? PHP_INT_MAX) <=> ($position[(int) $b['id']] ?? PHP_INT_MAX));
    return \CRM_Derivedfields_BAO_DerivedField::deleteTogether($ids, fn() => parent::deleteObjects($items));
  }

}
