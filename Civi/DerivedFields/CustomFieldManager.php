<?php

namespace Civi\DerivedFields;

use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Owns the read-only custom fields that hold stored derived values.
 *
 * Each entity gets one custom group ("DerivedFields_<Entity>"). Every field
 * in it is view-only (is_view = 1). A stored field may instead "adopt" an
 * existing custom field so smart groups and reports using it keep working.
 */
class CustomFieldManager {

  /**
   * Find or create the owned custom group for an entity.
   */
  public static function ensureGroup(string $entity): int {
    $name = Util::ownedGroupName($entity);
    $existing = \Civi\Api4\CustomGroup::get(FALSE)
      ->addSelect('id')
      ->addWhere('name', '=', $name)
      ->execute()->first();
    if ($existing) {
      return (int) $existing['id'];
    }
    $labels = Util::entityOptions();
    $group = \Civi\Api4\CustomGroup::create(FALSE)
      ->addValue('name', $name)
      ->addValue('title', E::ts('Derived Fields (%1)', [1 => $labels[$entity] ?? $entity]))
      ->addValue('extends', Util::ENTITIES[$entity])
      ->addValue('style', self::groupStyle($entity))
      ->addValue('collapse_display', FALSE)
      ->addValue('is_active', TRUE)
      ->addValue('is_reserved', FALSE)
      ->addValue('is_public', FALSE)
      ->addValue('help_pre', E::ts('Calculated automatically by the Derived Fields extension. These values are read-only.'))
      ->execute()->first();
    return (int) $group['id'];
  }

  /**
   * Display style for an entity's owned group.
   *
   * Only contacts have custom data tabs; the view screens of other entities
   * show Inline groups only, so a Tab group there would be hidden.
   */
  public static function groupStyle(string $entity): string {
    return $entity === 'Contact' ? 'Tab' : 'Inline';
  }

  /**
   * Make existing owned groups unreserved (listed and editable under
   * Administer > Custom Data) and give each its display style.
   */
  public static function updateGroupDisplay(): void {
    $groups = \Civi\Api4\CustomGroup::get(FALSE)
      ->addSelect('id', 'name')
      ->addWhere('name', 'LIKE', Util::GROUP_PREFIX . '%')
      ->execute();
    foreach ($groups as $group) {
      $entity = substr($group['name'], strlen(Util::GROUP_PREFIX));
      \Civi\Api4\CustomGroup::update(FALSE)
        ->addWhere('id', '=', $group['id'])
        ->addValue('is_reserved', FALSE)
        ->addValue('style', self::groupStyle($entity))
        ->execute();
    }
  }

  public static function isOwnedField(int $customFieldId): bool {
    $field = \Civi\Api4\CustomField::get(FALSE)
      ->addSelect('custom_group_id.name')
      ->addWhere('id', '=', $customFieldId)
      ->execute()->first();
    return $field && Util::isOwnedGroupName($field['custom_group_id.name']);
  }

  /**
   * Check that an existing custom field can be adopted by a definition.
   *
   * @throws \CRM_Core_Exception
   */
  public static function validateAdoption(int $customFieldId, string $entity, string $returnType, ?int $selfId): array {
    $field = \Civi\Api4\CustomField::get(FALSE)
      ->addSelect('id', 'name', 'label', 'data_type', 'html_type', 'time_format', 'serialize', 'custom_group_id.name', 'custom_group_id.extends', 'custom_group_id.is_multiple')
      ->addWhere('id', '=', $customFieldId)
      ->execute()->first();
    if (!$field) {
      throw new \CRM_Core_Exception(E::ts('Custom field %1 does not exist.', [1 => $customFieldId]));
    }
    $extends = $field['custom_group_id.extends'];
    $entityOk = ($extends === Util::ENTITIES[$entity]) || ($entity === 'Contact' && in_array($extends, Util::CONTACT_TYPES, TRUE));
    if (!$entityOk) {
      throw new \CRM_Core_Exception(E::ts('Custom field "%1" belongs to %2 records, not %3.', [1 => $field['label'], 2 => $extends, 3 => $entity]));
    }
    if (!empty($field['custom_group_id.is_multiple']) || !empty($field['serialize'])) {
      throw new \CRM_Core_Exception(E::ts('Custom field "%1" holds multiple values and cannot store a derived value.', [1 => $field['label']]));
    }
    $fieldType = Util::typeFromCustomField($field);
    $current = $selfId ? Registry::get($selfId) : NULL;
    // sync() recreates this definition's own column when its type changes.
    // Adopted fields (and a new target on an existing definition) must fit.
    $canRetype = $current && $current['storage'] === 'stored'
      && $current['custom_field_id'] === $customFieldId
      && Util::isOwnedGroupName($field['custom_group_id.name']);
    if (!$canRetype && !Formula\Type::isAssignable($returnType, $fieldType)) {
      throw new \CRM_Core_Exception(E::ts('Custom field "%1" holds %2 values; this field returns %3.', [1 => $field['label'], 2 => $fieldType, 3 => $returnType]));
    }
    foreach (Registry::all() as $def) {
      if ($def['custom_field_id'] === $customFieldId && $def['id'] !== $selfId && $def['storage'] === 'stored') {
        throw new \CRM_Core_Exception(E::ts('Custom field "%1" is already used by derived field "%2".', [1 => $field['label'], 2 => $def['label']]));
      }
    }
    return $field;
  }

  /**
   * Make sure a stored definition has its custom field, and that the field
   * matches the definition. Returns the custom field ID.
   *
   * @param array $def
   *   Saved definition values (id, name, label, entity, return_type,
   *   custom_field_id).
   * @param array|null $previous
   *   Values before the save, if it was an update.
   */
  public static function sync(array $def, ?array $previous = NULL): int {
    $cfId = !empty($def['custom_field_id']) ? (int) $def['custom_field_id'] : NULL;
    $spec = Util::customFieldSpec($def['return_type']);

    if ($cfId) {
      if (!self::isOwnedField($cfId)) {
        // Adopted field: lock it, leave everything else alone.
        \Civi\Api4\CustomField::update(FALSE)
          ->addWhere('id', '=', $cfId)
          ->addValue('is_view', TRUE)
          ->execute();
        return $cfId;
      }
      $current = \Civi\Api4\CustomField::get(FALSE)
        ->addSelect('data_type', 'time_format', 'label', 'is_active')
        ->addWhere('id', '=', $cfId)
        ->execute()->first();
      $typeChanged = $current['data_type'] !== $spec['data_type']
        || ((int) ($current['time_format'] ?? 0) > 0) !== !empty($spec['time_format']);
      if (!$typeChanged) {
        if ($current['label'] !== $def['label'] || !$current['is_active']) {
          \Civi\Api4\CustomField::update(FALSE)
            ->addWhere('id', '=', $cfId)
            ->addValue('label', $def['label'])
            ->addValue('is_active', TRUE)
            ->execute();
        }
        return $cfId;
      }
      // The return type changed: values are derived, so recreate the column.
      \Civi\Api4\CustomField::delete(FALSE)->addWhere('id', '=', $cfId)->execute();
    }

    $groupId = self::ensureGroup($def['entity']);
    // Reuse a field left behind by an earlier definition with the same name.
    $existing = \Civi\Api4\CustomField::get(FALSE)
      ->addSelect('id', 'data_type')
      ->addWhere('custom_group_id', '=', $groupId)
      ->addWhere('name', '=', $def['name'])
      ->execute()->first();
    if ($existing && $existing['data_type'] === $spec['data_type']) {
      \Civi\Api4\CustomField::update(FALSE)
        ->addWhere('id', '=', $existing['id'])
        ->addValue('label', $def['label'])
        ->addValue('is_active', TRUE)
        ->addValue('is_view', TRUE)
        ->execute();
      return (int) $existing['id'];
    }
    if ($existing) {
      \Civi\Api4\CustomField::delete(FALSE)->addWhere('id', '=', $existing['id'])->execute();
    }

    $values = $spec + [
      'custom_group_id' => $groupId,
      'name' => $def['name'],
      'label' => $def['label'],
      'is_view' => TRUE,
      'is_searchable' => TRUE,
      'is_search_range' => in_array($spec['data_type'], ['Money', 'Float', 'Int', 'Date'], TRUE),
      'is_required' => FALSE,
      'is_active' => TRUE,
      'help_post' => E::ts('Calculated by Derived Fields.'),
    ];
    $created = \Civi\Api4\CustomField::create(FALSE)->setValues($values)->execute()->first();
    return (int) $created['id'];
  }

  /**
   * Release the custom field of a definition that is deleted or no longer
   * stored. Owned fields are deleted; adopted fields become editable again.
   */
  public static function release(?int $customFieldId): void {
    if (!$customFieldId) {
      return;
    }
    $exists = \Civi\Api4\CustomField::get(FALSE)->addSelect('id')->addWhere('id', '=', $customFieldId)->execute()->count();
    if (!$exists) {
      return;
    }
    if (self::isOwnedField($customFieldId)) {
      \Civi\Api4\CustomField::delete(FALSE)->addWhere('id', '=', $customFieldId)->execute();
    }
    else {
      \Civi\Api4\CustomField::update(FALSE)
        ->addWhere('id', '=', $customFieldId)
        ->addValue('is_view', FALSE)
        ->execute();
    }
  }

  /**
   * Remove all owned custom groups (on uninstall).
   */
  public static function removeAll(): void {
    $groups = \Civi\Api4\CustomGroup::get(FALSE)
      ->addSelect('id')
      ->addWhere('name', 'LIKE', Util::GROUP_PREFIX . '%')
      ->execute();
    foreach ($groups as $group) {
      \Civi\Api4\CustomField::delete(FALSE)->addWhere('custom_group_id', '=', $group['id'])->execute();
      \Civi\Api4\CustomGroup::delete(FALSE)->addWhere('id', '=', $group['id'])->execute();
    }
  }

}
