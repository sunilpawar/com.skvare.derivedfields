<?php

namespace Civi\DerivedFields;

use Civi\Api4\Utils\CoreUtil;
use Civi\DerivedFields\Formula\Type;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Shared constants and small helpers.
 */
class Util {

  /**
   * Entities that may carry derived fields, with the custom-data "extends"
   * value used for stored fields.
   */
  const ENTITIES = [
    'Contact' => 'Contact',
    'Contribution' => 'Contribution',
    'Membership' => 'Membership',
    'Participant' => 'Participant',
    'Activity' => 'Activity',
    'Case' => 'Case',
  ];

  const CONTACT_TYPES = ['Individual', 'Household', 'Organization'];

  /**
   * Prefix for the custom groups owned by this extension.
   */
  const GROUP_PREFIX = 'DerivedFields_';

  const QUEUE_NAME = 'derivedfields_recompute';

  /**
   * Entities available on this site (components may be disabled).
   *
   * @return array
   *   name => label
   */
  public static function entityOptions(): array {
    $labels = [
      'Contact' => E::ts('Contact'),
      'Contribution' => E::ts('Contribution'),
      'Membership' => E::ts('Membership'),
      'Participant' => E::ts('Participant (Event Registration)'),
      'Activity' => E::ts('Activity'),
      'Case' => E::ts('Case'),
    ];
    $out = [];
    foreach ($labels as $entity => $label) {
      if (CoreUtil::entityExists($entity)) {
        $out[$entity] = $label;
      }
    }
    return $out;
  }

  /**
   * Map hook object names and contact-type entities onto supported names.
   */
  public static function normalizeEntity(?string $name): ?string {
    if (!$name) {
      return NULL;
    }
    if (in_array($name, self::CONTACT_TYPES, TRUE)) {
      return 'Contact';
    }
    return $name;
  }

  public static function ownedGroupName(string $entity): string {
    return self::GROUP_PREFIX . $entity;
  }

  public static function isOwnedGroupName(?string $name): bool {
    return $name && strpos($name, self::GROUP_PREFIX) === 0;
  }

  /**
   * Custom field settings for a return type.
   */
  public static function customFieldSpec(string $returnType): array {
    switch ($returnType) {
      case Type::MONEY:
        return ['data_type' => 'Money', 'html_type' => 'Text'];

      case Type::FLOAT:
        return ['data_type' => 'Float', 'html_type' => 'Text'];

      case Type::INTEGER:
        return ['data_type' => 'Int', 'html_type' => 'Text'];

      case Type::DATE:
        return ['data_type' => 'Date', 'html_type' => 'Select Date', 'date_format' => 'yy-mm-dd'];

      case Type::TIMESTAMP:
        return ['data_type' => 'Date', 'html_type' => 'Select Date', 'date_format' => 'yy-mm-dd', 'time_format' => 2];

      case Type::BOOLEAN:
        return ['data_type' => 'Boolean', 'html_type' => 'Radio'];

      default:
        return ['data_type' => 'String', 'html_type' => 'Text', 'text_length' => 255];
    }
  }

  /**
   * Formula type of an existing custom field, for "adopt existing field".
   */
  public static function typeFromCustomField(array $customField): string {
    switch ($customField['data_type']) {
      case 'Money':
        return Type::MONEY;

      case 'Float':
        return Type::FLOAT;

      case 'Int':
        return Type::INTEGER;

      case 'Boolean':
        return Type::BOOLEAN;

      case 'Date':
        return empty($customField['time_format']) ? Type::DATE : Type::TIMESTAMP;

      default:
        return Type::STRING;
    }
  }

  /**
   * Values for the runtime placeholders in compiled formulas.
   *
   * TODAY() and NOW() are bound from PHP in the site's time zone rather than
   * using CURDATE(), so PHP/MySQL time zone differences can't shift a date.
   */
  public static function runtimeValues(): array {
    $static = &\Civi::$statics[__CLASS__]['runtime'];
    if ($static !== NULL) {
      return $static;
    }
    $fy = \Civi::settings()->get('fiscalYearStart') ?: ['M' => 1, 'd' => 1];
    $month = max(1, min(12, (int) ($fy['M'] ?? 1)));
    $day = max(1, min(31, (int) ($fy['d'] ?? 1)));
    $labelEnd = \Civi::settings()->get('derivedfields_fiscal_year_label') === 'end';
    $now = new \DateTime('now', new \DateTimeZone(\CRM_Core_Config::singleton()->userSystem->getTimeZoneString() ?: date_default_timezone_get()));
    $static = [
      'today' => $now->format('Y-m-d'),
      'now' => $now->format('Y-m-d H:i:s'),
      'fy_mmdd' => sprintf('%02d%02d', $month, $day),
      'fy_month' => $month,
      'fy_day' => $day,
      'fy_label_offset' => ($labelEnd && ($month !== 1 || $day !== 1)) ? 1 : 0,
    ];
    return $static;
  }

  /**
   * The current date in the site's time zone.
   */
  public static function today(): \DateTimeImmutable {
    return new \DateTimeImmutable(self::runtimeValues()['today']);
  }

  /**
   * Escape a string for a single-quoted SQL literal.
   */
  public static function escape(string $value): string {
    return \CRM_Core_DAO::escapeString($value);
  }

  /**
   * Machine name rules: lower-case letters, digits and underscores.
   */
  public static function isValidName(?string $name): bool {
    return (bool) preg_match('/^[a-z][a-z0-9_]{0,62}$/', (string) $name);
  }

  /**
   * Make a machine name from a label.
   */
  public static function munge(string $label): string {
    $name = strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', $label));
    $name = trim($name, '_');
    if ($name === '' || !ctype_alpha($name[0])) {
      $name = 'field_' . $name;
    }
    return substr($name, 0, 63);
  }

  /**
   * Run database writes without adding rows to CiviCRM's change log.
   *
   * Uses core's per-connection switch (@civicrm_disable_logging), so only
   * statements run inside $fn are affected, and puts back whatever value
   * the switch had before. Does nothing extra when logging is off.
   *
   * @return mixed
   *   What $fn returns.
   */
  public static function withoutChangeLog(callable $fn) {
    if (!\CRM_Core_Config::singleton()->logging) {
      return $fn();
    }
    $previous = \CRM_Core_DAO::singleValueQuery('SELECT @civicrm_disable_logging');
    \CRM_Core_DAO::executeQuery('SET @civicrm_disable_logging = 1');
    try {
      return $fn();
    }
    finally {
      if ($previous === NULL || $previous === '') {
        \CRM_Core_DAO::executeQuery('SET @civicrm_disable_logging = NULL');
      }
      else {
        \CRM_Core_DAO::executeQuery('SET @civicrm_disable_logging = %1', [1 => [(int) $previous, 'Integer']]);
      }
    }
  }

  /**
   * Run writes of stored values: kept out of the change log unless the
   * derivedfields_log_values setting asks for them. The values can always be
   * recomputed from their source records, which are logged as usual.
   *
   * @return mixed
   *   What $fn returns.
   */
  public static function writeValues(callable $fn) {
    if (\Civi::settings()->get('derivedfields_log_values')) {
      return $fn();
    }
    return self::withoutChangeLog($fn);
  }

}
