<?php

require_once 'derivedfields.civix.php';

use Civi\DerivedFields\ChangeTracker;
use Civi\DerivedFields\Registry;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Implements hook_civicrm_config().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_config/
 */
function derivedfields_civicrm_config(&$config): void {
  _derivedfields_civix_civicrm_config($config);
  if (isset(Civi::$statics[__FUNCTION__])) {
    return;
  }
  Civi::$statics[__FUNCTION__] = 1;
  // Each batch of a CiviCRM import runs as a queue task: let the tracker
  // know, so imports can leave their recomputes to the scheduled job.
  Civi::dispatcher()->addListener('civi.queue.runTask.start', [ChangeTracker::class, 'onQueueTaskStart']);
  Civi::dispatcher()->addListener('civi.queue.runTask.finally', [ChangeTracker::class, 'onQueueTaskFinally']);
}

/**
 * Implements hook_civicrm_install().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_install
 */
function derivedfields_civicrm_install(): void {
  _derivedfields_civix_civicrm_install();
}

/**
 * Implements hook_civicrm_enable().
 *
 * @link https://docs.civicrm.org/dev/en/latest/hooks/hook_civicrm_enable
 */
function derivedfields_civicrm_enable(): void {
  _derivedfields_civix_civicrm_enable();
}

/**
 * Implements hook_civicrm_permission().
 *
 * The raw-SQL permission only exists while raw SQL is enabled in settings,
 * so it cannot be granted otherwise.
 */
function derivedfields_civicrm_permission(&$permissions): void {
  $permissions['administer derivedfields'] = [
    'label' => E::ts('Derived Fields: administer'),
    'description' => E::ts('Create, edit and disable derived fields, change settings, and run recomputes.'),
  ];
  $permissions['view derivedfields runs'] = [
    'label' => E::ts('Derived Fields: view run log'),
    'description' => E::ts('Read derived field definitions, the recompute log and errors.'),
  ];
  if (Civi::settings()->get('derivedfields_allow_raw_sql')) {
    $permissions['administer derivedfields raw sql'] = [
      'label' => E::ts('Derived Fields: write raw SQL fields'),
      'description' => E::ts('Create derived fields from raw SQL. Raw SQL is not validated and can expose or damage data. Grant only to developers.'),
    ];
  }
}

/**
 * Implements hook_civicrm_pre().
 *
 * Captures the parent of rollup child records before they move or vanish.
 */
function derivedfields_civicrm_pre($op, $objectName, $id, &$params): void {
  if (strpos((string) $objectName, 'DerivedField') === 0) {
    return;
  }
  ChangeTracker::onPre((string) $op, $objectName, $id, $params);
}

/**
 * Implements hook_civicrm_postCommit().
 *
 * Runs after the transaction commits, so recomputes never see half-written
 * financial records.
 */
function derivedfields_civicrm_postCommit($op, $objectName, $objectId, $objectRef = NULL): void {
  if (strpos((string) $objectName, 'DerivedField') === 0) {
    return;
  }
  ChangeTracker::onPostCommit((string) $op, $objectName, $objectId);
}

/**
 * Implements hook_civicrm_custom().
 */
function derivedfields_civicrm_custom($op, $groupID, $entityID, &$params): void {
  ChangeTracker::onCustom((string) $op, (int) $groupID, (int) $entityID);
}

/**
 * Implements hook_civicrm_merge().
 *
 * Belongings move by SQL during a merge, so recompute the survivor.
 */
function derivedfields_civicrm_merge($type, &$data, $mainId = NULL, $otherId = NULL, $tables = NULL): void {
  if ($type === 'sqls' && $mainId) {
    ChangeTracker::recomputeAllFor('Contact', [(int) $mainId]);
  }
  // Batch ("safe mode") merges skip pairs whose fields conflict. Stored
  // derived values always differ between duplicates and are recomputed for
  // the survivor, so they must never count as a conflict.
  if ($type === 'batch' && !empty($data['fields_in_conflict'])) {
    foreach (Registry::forEntity('Contact', 'stored') as $def) {
      if (!empty($def['custom_field_id'])) {
        unset($data['fields_in_conflict']['move_custom_' . $def['custom_field_id']]);
      }
    }
  }
}

/**
 * Implements hook_civicrm_buildForm().
 *
 * Hides stored derived fields from the merge screen: they are recomputed
 * for the surviving contact anyway.
 */
function derivedfields_civicrm_buildForm($formName, &$form): void {
  if ($formName !== 'CRM_Contact_Form_Merge') {
    return;
  }
  $ids = [];
  foreach (Registry::forEntity('Contact', 'stored') as $def) {
    if (!empty($def['custom_field_id'])) {
      $ids[] = (int) $def['custom_field_id'];
    }
  }
  if (!$ids) {
    return;
  }
  $rows = $form->get_template_vars('rows');
  foreach ($ids as $cfId) {
    $key = 'move_custom_' . $cfId;
    unset($rows[$key]);
    if ($form->elementExists($key)) {
      $form->removeElement($key);
    }
  }
  if (is_array($rows)) {
    $form->assign('rows', $rows);
  }
}

/**
 * Implements hook_civicrm_searchKitTasks().
 *
 * Adds "Recompute" to the bulk actions of DerivedField search displays.
 */
function derivedfields_civicrm_searchKitTasks(array &$tasks, bool $checkPermissions, ?int $userID): void {
  if ($checkPermissions && !CRM_Core_Permission::check('administer derivedfields')) {
    return;
  }
  $tasks['DerivedField']['recompute'] = [
    'title' => E::ts('Recompute Stored Values'),
    'icon' => 'fa-refresh',
    'apiBatch' => [
      'action' => 'recompute',
      'params' => NULL,
      'confirmMsg' => E::ts('Recompute %1 derived field(s) for all records now? Large tables can take several minutes.'),
      'runMsg' => E::ts('Recomputing %1 %2...'),
      'successMsg' => E::ts('Recomputed %1 %2.'),
      'errorMsg' => E::ts('An error occurred while recomputing %1 %2.'),
    ],
  ];
}
