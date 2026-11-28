<?php

use CRM_Derivedfields_ExtensionUtil as E;

class CRM_Derivedfields_BAO_DerivedFieldDependency extends CRM_Derivedfields_DAO_DerivedFieldDependency {

  /**
   * Replace the dependency rows of a derived field.
   *
   * @param int $fieldId
   * @param array $dependencies
   *   Each: ['entity' => E, 'field' => F, 'via' => path]
   */
  public static function replaceFor(int $fieldId, array $dependencies): void {
    CRM_Core_DAO::executeQuery('DELETE FROM civicrm_derived_field_dependency WHERE derived_field_id = %1', [1 => [$fieldId, 'Integer']]);
    $seen = [];
    foreach ($dependencies as $dep) {
      $entity = \Civi\DerivedFields\Util::normalizeEntity($dep['entity']);
      $key = $entity . '|' . $dep['field'] . '|' . $dep['via'];
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      CRM_Core_DAO::executeQuery('INSERT INTO civicrm_derived_field_dependency (derived_field_id, source_entity, source_field, via_path) VALUES (%1, %2, %3, %4)', [
        1 => [$fieldId, 'Integer'],
        2 => [$entity, 'String'],
        3 => [substr((string) $dep['field'], 0, 255), 'String'],
        4 => [substr((string) $dep['via'], 0, 255), 'String'],
      ]);
    }
  }

}
