<?php

namespace Civi\DerivedFields;

/**
 * The dates a time-relative field's values depend on.
 *
 * A time-relative field changes with the clock as well as with its records.
 * Most of them only follow the date: TODAY(), AGE(), FISCAL_YEAR_START() and
 * rollup date windows all work in whole days, and a window such as "this
 * fiscal year" only moves once a year. Recomputing such a field every hour
 * cannot change a value 23 times out of 24 (and 8,759 out of 8,760 for a
 * fiscal-year window). The key captures exactly those inputs; the scheduled
 * job recomputes the field when the key differs from the one its last full
 * recompute used (stored in civicrm_derived_field.time_key).
 *
 * NULL means the field can change at any moment (it uses NOW()), or its time
 * dependence cannot be pinned down here (raw SQL, or it reads another
 * derived field): the scheduled job then recomputes it every
 * derivedfields_time_relative_interval hours, as before.
 */
class TimeKey {

  /**
   * @param array $def
   *   Registry definition (with 'compiled' decoded).
   * @param array|null $runtime
   *   Runtime values as Util::runtimeValues() gives them (for tests).
   *
   * @return string|null
   */
  public static function forDefinition(array $def, ?array $runtime = NULL): ?string {
    if (empty($def['is_time_relative']) || ($def['type'] ?? '') === 'sql') {
      return NULL;
    }
    $compiled = $def['compiled'] ?? NULL;
    if (!is_array($compiled) || !empty($compiled['derived_refs'])) {
      return NULL;
    }
    $json = json_encode($compiled);
    if ($json === FALSE || strpos($json, '[[rt:now]]') !== FALSE) {
      return NULL;
    }
    $runtime = $runtime ?? Util::runtimeValues();
    $parts = [];
    if (preg_match_all('/\[\[rt:(\w+)\]\]/', $json, $matches)) {
      $names = array_unique($matches[1]);
      sort($names);
      foreach ($names as $name) {
        $parts['rt'][$name] = $runtime[$name] ?? NULL;
      }
    }
    $window = $compiled['definition']['window'] ?? NULL;
    if (($def['type'] ?? '') === 'rollup' && Window::isRelative($window)) {
      $parts['window'] = Window::range($window, new \DateTimeImmutable($runtime['today']), (int) $runtime['fy_month'], (int) $runtime['fy_day']);
    }
    if (!$parts) {
      return NULL;
    }
    $key = json_encode($parts);
    // The column is varchar(255).
    return strlen($key) <= 255 ? $key : 'sha1:' . sha1($key);
  }

  /**
   * Whether the scheduled job should recompute a time-relative field now.
   *
   * @param array $def
   *   Registry definition, with time_key as stored. Before upgrade 1002 adds
   *   the column, rows have no time_key and the interval applies.
   * @param float $ageHours
   *   Hours since its last full recompute.
   * @param int $intervalHours
   *   derivedfields_time_relative_interval.
   * @param array|null $runtime
   */
  public static function isDue(array $def, float $ageHours, int $intervalHours, ?array $runtime = NULL): bool {
    $key = array_key_exists('time_key', $def) ? self::forDefinition($def, $runtime) : NULL;
    if ($key === NULL) {
      return $ageHours >= $intervalHours;
    }
    return $key !== $def['time_key'];
  }

}
