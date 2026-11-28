<?php

namespace Civi\DerivedFields;

use Civi\Api4\Event\ValidateValuesEvent;
use Civi\Core\Service\AutoSubscriber;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Rejects API4 writes to custom fields that hold stored derived values.
 *
 * The forms already show them read-only (is_view); this closes the API path.
 *
 * @service civi.derivedfields.events
 */
class Events extends AutoSubscriber {

  public static function getSubscribedEvents(): array {
    return [
      'civi.api4.validate' => ['onValidate', 0],
    ];
  }

  public function onValidate(ValidateValuesEvent $event): void {
    $entity = Util::normalizeEntity($event->getEntityName());
    if (!$entity || !isset(Util::ENTITIES[$entity])) {
      return;
    }
    $protected = [];
    foreach (Registry::forEntity($entity, 'stored') as $def) {
      $protected[$def['api_name']] = $def['label'];
      if (!empty($def['custom_field_id'])) {
        $protected['custom_' . $def['custom_field_id']] = $def['label'];
      }
    }
    if (!$protected) {
      return;
    }
    foreach ($event->records as $recordKey => $record) {
      foreach ($protected as $name => $label) {
        if (array_key_exists($name, (array) $record)) {
          $event->addError($recordKey, $name, 'derivedfields_readonly', E::ts('"%1" is calculated by Derived Fields and cannot be edited.', [1 => $label]));
        }
      }
    }
  }

}
