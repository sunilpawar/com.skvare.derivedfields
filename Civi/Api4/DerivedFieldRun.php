<?php
namespace Civi\Api4;

/**
 * Log of stored derived field recomputes.
 *
 * Provided by the com.skvare.derivedfields extension.
 *
 * @searchable secondary
 * @since 1.0
 * @package Civi\Api4
 */
class DerivedFieldRun extends Generic\DAOEntity {

  public static function permissions(): array {
    return [
      'meta' => ['access CiviCRM'],
      'default' => ['administer derivedfields'],
      'get' => [['administer derivedfields', 'view derivedfields runs']],
    ];
  }

}
