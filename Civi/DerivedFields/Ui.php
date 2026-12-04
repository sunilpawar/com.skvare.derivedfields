<?php

namespace Civi\DerivedFields;

use Civi\Api4\Utils\CoreUtil;
use Civi\DerivedFields\Formula\FunctionRegistry;
use Civi\DerivedFields\Formula\Recipes;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Client-side settings for the crmDerivedfields Angular module.
 */
class Ui {

  /**
   * Entities offered as rollup children.
   */
  const CHILD_CANDIDATES = [
    'Contribution', 'ContributionSoft', 'ContributionRecur', 'LineItem', 'Membership', 'Participant',
    'ActivityContact', 'Activity', 'Case', 'CaseContact', 'Pledge', 'PledgePayment', 'Grant',
    'Relationship', 'Note', 'Email', 'Phone', 'Address', 'EntityTag', 'GroupContact', 'Contact',
  ];

  public static function settings(): array {
    return [
      'entities' => self::options(Util::entityOptions()),
      'types' => self::options(\CRM_Derivedfields_BAO_DerivedField::typeOptions()),
      'storages' => self::options(\CRM_Derivedfields_BAO_DerivedField::storageOptions()),
      'returnTypes' => self::options(\CRM_Derivedfields_BAO_DerivedField::returnTypeOptions()),
      'blankModes' => self::options(\CRM_Derivedfields_BAO_DerivedField::blankModeOptions()),
      'aggregates' => self::options(Rollup::aggregateOptions()),
      'periods' => self::options(Window::periods()),
      'operators' => Rollup::OPERATORS,
      'functions' => FunctionRegistry::describe(),
      'recipes' => array_intersect_key(Recipes::all(), Util::entityOptions()),
      'rollupLinks' => self::rollupLinks(),
      'packs' => self::packs(),
      'allowRawSql' => (bool) \Civi::settings()->get('derivedfields_allow_raw_sql'),
      'canRawSql' => \CRM_Core_Permission::check('administer derivedfields raw sql'),
      'canAdminister' => \CRM_Core_Permission::check('administer derivedfields'),
      'listUrl' => \CRM_Utils_System::url('civicrm/admin/derivedfields', NULL, FALSE, NULL, FALSE),
      'editUrl' => \CRM_Utils_System::url('civicrm/admin/derivedfields/edit', NULL, FALSE, NULL, FALSE),
      'runsUrl' => \CRM_Utils_System::url('civicrm/admin/derivedfields/runs', NULL, FALSE, NULL, FALSE),
      'guideUrl' => \CRM_Utils_System::url('civicrm/admin/derivedfields/guide', NULL, FALSE, NULL, FALSE),
    ];
  }

  private static function options(array $map): array {
    $out = [];
    foreach ($map as $id => $label) {
      $out[] = ['id' => $id, 'label' => $label];
    }
    return $out;
  }

  /**
   * For each parent entity, the child entities and fields that link to it.
   *
   * @return array
   *   parent => [['child', 'child_label', 'link', 'link_label'], ...]
   */
  public static function rollupLinks(): array {
    $cacheKey = 'derivedfields_rollup_links_' . \CRM_Core_I18n::getLocale();
    $cached = \Civi::cache('metadata')->get($cacheKey);
    if (is_array($cached)) {
      return $cached;
    }
    $parents = array_keys(Util::entityOptions());
    $out = array_fill_keys($parents, []);
    foreach (self::CHILD_CANDIDATES as $child) {
      if (!CoreUtil::entityExists($child)) {
        continue;
      }
      try {
        $fields = civicrm_api4($child, 'getFields', [
          'action' => 'get',
          'checkPermissions' => FALSE,
          'select' => ['name', 'label', 'fk_entity'],
          'where' => [['fk_entity', 'IS NOT NULL']],
        ]);
      }
      catch (\CRM_Core_Exception $e) {
        continue;
      }
      $childLabel = CoreUtil::getInfoItem($child, 'title_plural') ?: $child;
      foreach ($fields as $field) {
        $target = Util::normalizeEntity($field['fk_entity']);
        if (!isset($out[$target]) || ($child === $target && $field['name'] === 'id')) {
          continue;
        }
        $out[$target][] = [
          'child' => $child,
          'child_label' => $childLabel,
          'link' => $field['name'],
          'link_label' => $field['label'] ?: $field['name'],
        ];
      }
    }
    \Civi::cache('metadata')->set($cacheKey, $out);
    return $out;
  }

  /**
   * Bundled starter packs.
   */
  public static function packs(): array {
    $out = [];
    foreach (glob(E::path('starter/*.json')) ?: [] as $file) {
      $data = json_decode((string) file_get_contents($file), TRUE);
      if (!is_array($data)) {
        continue;
      }
      $out[] = [
        'name' => basename($file, '.json'),
        'label' => $data['label'] ?? basename($file, '.json'),
        'description' => $data['description'] ?? '',
        'count' => count($data['fields'] ?? []),
      ];
    }
    return $out;
  }

}
