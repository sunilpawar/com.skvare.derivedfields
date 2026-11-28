<?php
namespace Civi\Api4;

/**
 * Source fields each derived field reads. Maintained automatically.
 *
 * Provided by the com.skvare.derivedfields extension.
 *
 * @searchable none
 * @since 1.0
 * @package Civi\Api4
 */
class DerivedFieldDependency extends Generic\DAOEntity {

  public static function permissions(): array {
    return [
      'meta' => ['access CiviCRM'],
      'default' => ['administer derivedfields'],
      'get' => [['administer derivedfields', 'view derivedfields runs']],
    ];
  }

}
