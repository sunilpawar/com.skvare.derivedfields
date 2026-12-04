<?php

namespace Civi\DerivedFields;

use Civi\DerivedFields\Formula\Suggest;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Checks text compared with option fields, e.g. {status_id:name} = "Schedule"
 * or {status_id} = "Scheduled" (the plain field holds the option ID).
 *
 * A value that matches no option makes the comparison silently false, so the
 * editor shows a warning with the closest options.
 */
class OptionCheck {

  /**
   * @param array $checks
   *   From the formula compiler: entity, field, suffix, ref, value, line, column.
   *
   * @return array
   *   Warnings: message, hint, line, column.
   */
  public static function warnings(array $checks): array {
    $warnings = [];
    $cache = [];
    foreach ($checks as $check) {
      $key = $check['entity'] . '.' . $check['field'];
      if (!array_key_exists($key, $cache)) {
        $cache[$key] = self::loadOptions($check['entity'], $check['field']);
      }
      $info = $cache[$key];
      if (!$info || !$info['options']) {
        continue;
      }
      $suffix = $check['suffix'];
      if ($suffix === 'id') {
        $warning = self::idWarning($check, $info);
        if ($warning) {
          $warnings[] = $warning;
        }
        continue;
      }
      $other = ($suffix === 'name') ? 'label' : 'name';
      $values = array_values(array_filter(array_map(fn($o) => (string) ($o[$suffix] ?? ''), $info['options']), 'strlen'));
      $needle = mb_strtolower($check['value']);
      // MySQL compares text case-insensitively, so "completed" still matches.
      if (in_array($needle, array_map('mb_strtolower', $values), TRUE)) {
        continue;
      }

      $message = ($suffix === 'name')
        ? E::ts('"%1" is not an option name of %2 ({%3}), so this comparison is never true.', [1 => $check['value'], 2 => $info['label'], 3 => $check['ref']])
        : E::ts('"%1" is not an option label of %2 ({%3}), so this comparison is never true.', [1 => $check['value'], 2 => $info['label'], 3 => $check['ref']]);

      // The value may be right but for the other suffix (label vs name).
      $hint = NULL;
      foreach ($info['options'] as $option) {
        if (mb_strtolower((string) ($option[$other] ?? '')) === $needle && ($option[$suffix] ?? '') !== '') {
          $hint = E::ts('"%1" is the option %2. Write "%3" here, or use {%4:%5}.', [
            1 => $check['value'],
            2 => $other,
            3 => $option[$suffix],
            4 => preg_replace('/:(name|label)$/', '', $check['ref']),
            5 => $other,
          ]);
          break;
        }
      }
      if (!$hint) {
        $candidates = array_fill_keys($values, NULL);
        $close = Suggest::closest($check['value'], $candidates);
        $list = array_slice($values, 0, 8);
        $hint = $close
          ? E::ts('Did you mean %1?', [1 => Suggest::orList(array_map(fn($v) => '"' . $v . '"', $close))])
          : E::ts('Options: %1%2', [1 => implode(', ', array_map(fn($v) => '"' . $v . '"', $list)), 2 => count($values) > 8 ? ', ...' : '']);
      }
      $warnings[] = [
        'message' => $message,
        'hint' => $hint,
        'line' => $check['line'] ?? NULL,
        'column' => $check['column'] ?? NULL,
      ];
    }
    return $warnings;
  }

  /**
   * {status_id} = "Completed": the plain field holds the option ID, so text
   * that is not an ID never matches. Suggest :name (or :label).
   */
  private static function idWarning(array $check, array $info): ?array {
    $needle = mb_strtolower($check['value']);
    $match = NULL;
    foreach ($info['options'] as $option) {
      // Some option lists use text IDs (contact_type: "Individual").
      if (mb_strtolower((string) ($option['id'] ?? '')) === $needle) {
        return NULL;
      }
      if (!$match && (mb_strtolower((string) ($option['name'] ?? '')) === $needle || mb_strtolower((string) ($option['label'] ?? '')) === $needle)) {
        $match = $option;
      }
    }
    $ref = $check['ref'];
    if ($match) {
      $hint = E::ts('Compare the option name instead: {%1:name} = "%2" (ID %3).', [1 => $ref, 2 => $match['name'] ?? $match['label'], 3 => $match['id']]);
    }
    else {
      $names = array_values(array_filter(array_map(fn($o) => (string) ($o['name'] ?? ''), $info['options']), 'strlen'));
      $close = Suggest::closest($check['value'], array_fill_keys($names, NULL));
      $hint = $close
        ? E::ts('Compare the option name instead: {%1:name} = "%2".', [1 => $ref, 2 => $close[0]])
        : E::ts('Compare the option name instead, e.g. {%1:name} = "%2". Insert field › Values lists every option.', [1 => $ref, 2 => $names[0] ?? '']);
    }
    return [
      'message' => E::ts('{%1} holds the ID of the %2 option, not its name, so comparing it with "%3" is never true.', [1 => $ref, 2 => $info['label'], 3 => $check['value']]),
      'hint' => $hint,
      'line' => $check['line'] ?? NULL,
      'column' => $check['column'] ?? NULL,
    ];
  }

  /**
   * Options (id, name, label) and the field label, or NULL.
   */
  private static function loadOptions(string $entity, string $field): ?array {
    try {
      $result = civicrm_api4($entity, 'getFields', [
        'action' => 'get',
        'checkPermissions' => FALSE,
        'loadOptions' => ['id', 'name', 'label'],
        'where' => [['name', '=', $field]],
        'select' => ['name', 'label', 'options'],
      ])->first();
    }
    catch (\CRM_Core_Exception $e) {
      return NULL;
    }
    if (!$result || !is_array($result['options'] ?? NULL)) {
      return NULL;
    }
    return ['label' => $result['label'] ?: $field, 'options' => $result['options']];
  }

}
