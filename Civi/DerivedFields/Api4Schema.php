<?php

namespace Civi\DerivedFields;

use Civi\DerivedFields\Formula\SchemaInterface;

/**
 * Resolver schema backed by API4 getFields.
 *
 * With $checkPermissions, field-level permissions of the current user apply,
 * so an admin cannot build a formula over fields they cannot see.
 */
class Api4Schema implements SchemaInterface {

  /**
   * @var bool
   */
  private $checkPermissions;

  /**
   * ID of the definition being compiled; it is never offered as a reference
   * target, and it is excluded from the virtual fields API4 reports.
   *
   * @var int|null
   */
  private $selfId;

  /**
   * Definitions to resolve against instead of the saved registry, keyed by
   * "Entity.name" (used while importing several fields at once).
   *
   * @var array
   */
  private $pending = [];

  /**
   * @var array
   */
  private $cache = [];

  public function __construct(bool $checkPermissions = TRUE, ?int $selfId = NULL) {
    $this->checkPermissions = $checkPermissions;
    $this->selfId = $selfId;
  }

  /**
   * Schema that applies the logged-in user's field permissions; system
   * contexts (cron, CLI without a user) are not restricted.
   */
  public static function forCurrentUser(?int $selfId = NULL): self {
    return new self((bool) \CRM_Core_Session::getLoggedInContactID(), $selfId);
  }

  public function addPending(array $def): void {
    $this->pending[Util::normalizeEntity($def['entity']) . '.' . $def['name']] = $def;
  }

  /**
   * @inheritDoc
   */
  public function getField(string $entity, string $name): ?array {
    $fields = $this->getFields($entity);
    return $fields[$name] ?? NULL;
  }

  /**
   * All fields of an entity, keyed by name.
   */
  public function getFields(string $entity): array {
    if (!isset($this->cache[$entity])) {
      $this->cache[$entity] = [];
      try {
        $result = civicrm_api4($entity, 'getFields', [
          'action' => 'get',
          'checkPermissions' => $this->checkPermissions,
          'select' => ['name', 'label', 'title', 'data_type', 'fk_entity', 'options', 'serialize', 'type', 'input_type', 'entity'],
        ]);
      }
      catch (\Civi\API\Exception\UnauthorizedException $e) {
        throw new Formula\FormulaException(\CRM_Derivedfields_ExtensionUtil::ts('You do not have permission to read %1 records.', [1 => $entity]));
      }
      catch (\CRM_Core_Exception $e) {
        return [];
      }
      // Hide derived fields from plain lookups: references to them go
      // through getDerivedField() so they are tracked as dependencies.
      $derivedNames = [];
      foreach (Registry::all() as $def) {
        if (Util::normalizeEntity($entity) === $def['entity'] && $def['storage'] === 'virtual') {
          $derivedNames[$def['name']] = TRUE;
        }
      }
      foreach ($result as $field) {
        // Stored derived values are referenced by the derived field's name
        // ({last_gift_date}), not by their custom field, so the dependency
        // graph sees the link.
        if (isset($derivedNames[$field['name']]) || Util::isOwnedGroupName($field['name'])) {
          continue;
        }
        $this->cache[$entity][$field['name']] = [
          'name' => $field['name'],
          'label' => $field['label'] ?? $field['title'] ?? $field['name'],
          'data_type' => $field['data_type'] ?? NULL,
          'fk_entity' => $field['fk_entity'] ?? NULL,
          'has_options' => !empty($field['options']),
          'serialize' => !empty($field['serialize']),
          'input_type' => $field['input_type'] ?? NULL,
          'type' => $field['type'] ?? NULL,
        ];
      }
    }
    return $this->cache[$entity];
  }

  /**
   * @inheritDoc
   */
  public function listFields(string $entity): array {
    $out = [];
    foreach ($this->getFields($entity) as $name => $field) {
      $out[$name] = $field['label'];
    }
    $normalized = Util::normalizeEntity($entity);
    foreach (Registry::all() as $def) {
      if ($def['entity'] === $normalized && !empty($def['is_active'])) {
        $out[$def['name']] = $def['label'] ?? $def['name'];
      }
    }
    return $out;
  }

  /**
   * @inheritDoc
   */
  public function getDerivedField(string $entity, string $name): ?array {
    $entity = Util::normalizeEntity($entity);
    $def = $this->pending["$entity.$name"] ?? Registry::getByName($entity, $name, FALSE);
    if (!$def) {
      return NULL;
    }
    if ($this->selfId && !empty($def['id']) && (int) $def['id'] === $this->selfId) {
      return NULL;
    }
    if (empty($def['is_active']) && empty($def['pending'])) {
      throw new Formula\FormulaException("Derived field '$name' on $entity is disabled.");
    }
    return [
      'id' => $def['id'] ?? 0,
      'name' => $def['name'],
      'label' => $def['label'] ?? $def['name'],
      'entity' => $entity,
      'storage' => $def['storage'],
      'api_name' => $def['api_name'] ?? Registry::apiName($def),
      'return_type' => $def['return_type'],
      'time_relative' => !empty($def['is_time_relative']),
    ];
  }

}
