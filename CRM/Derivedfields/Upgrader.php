<?php
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Install, uninstall and upgrade steps.
 *
 * Tables are created from schema/*.entityType.php by the automatic upgrader.
 */
class CRM_Derivedfields_Upgrader extends \CRM_Extension_Upgrader_Base {

  /** Rebuild alpha1 hashes and missing rollup dependency metadata. */
  public function upgrade_1001(): bool {
    \Civi\DerivedFields\DefinitionMigration::rebuild();
    return TRUE;
  }

  /**
   * Add full_run_cursor (resumable full recomputes) and time_key (recompute
   * time-relative fields when their dates change, not every hour).
   */
  public function upgrade_1002(): bool {
    $this->ctx->log->info('Adding full_run_cursor and time_key to civicrm_derived_field');
    $fields = (include E::path('schema/DerivedField.entityType.php'))['getFields']();
    E::schema()->alterSchemaField('DerivedField', 'full_run_cursor', $fields['full_run_cursor'], 'AFTER `last_full_run_date`');
    E::schema()->alterSchemaField('DerivedField', 'time_key', $fields['time_key'], 'AFTER `full_run_cursor`');
    return TRUE;
  }

  /**
   * Unreserve the owned custom groups so they are listed under Administer >
   * Custom Data, and show the contact group as a tab on the contact summary.
   */
  public function upgrade_1003(): bool {
    $this->ctx->log->info('Unreserving Derived Fields custom groups; contact group shown as a tab');
    \Civi\DerivedFields\CustomFieldManager::updateGroupDisplay();
    return TRUE;
  }

  /**
   * Remove the custom groups holding stored values, and the queue.
   *
   * Adopted custom fields (outside the owned groups) are made editable again.
   */
  public function uninstall(): void {
    if (CRM_Core_DAO::checkTableExists('civicrm_derived_field')) {
      $adopted = CRM_Core_DAO::executeQuery("
        SELECT df.custom_field_id FROM civicrm_derived_field df
        INNER JOIN civicrm_custom_field cf ON cf.id = df.custom_field_id
        INNER JOIN civicrm_custom_group cg ON cg.id = cf.custom_group_id
        WHERE df.storage = 'stored' AND cg.name NOT LIKE 'DerivedFields\\_%'")->fetchMap('custom_field_id', 'custom_field_id');
      foreach ($adopted as $cfId) {
        \Civi\Api4\CustomField::update(FALSE)->addWhere('id', '=', $cfId)->addValue('is_view', FALSE)->execute();
      }
    }
    \Civi\DerivedFields\CustomFieldManager::removeAll();
    // deleteQueue() clears the items; the queue record itself goes too.
    \Civi::queue(\Civi\DerivedFields\Util::QUEUE_NAME, ['type' => 'Sql'])->deleteQueue();
    \Civi\Api4\Queue::delete(FALSE)->addWhere('name', '=', \Civi\DerivedFields\Util::QUEUE_NAME)->execute();
    \Civi\DerivedFields\RecomputeQueue::failedQueue()->deleteQueue();
    \Civi\Api4\Queue::delete(FALSE)->addWhere('name', '=', \Civi\DerivedFields\RecomputeQueue::FAILED_QUEUE)->execute();
  }

  /**
   * Re-register virtual fields after enabling.
   */
  public function enable(): void {
    \Civi::cache('metadata')->clear();
  }

  public function disable(): void {
    \Civi::cache('metadata')->clear();
  }

}
