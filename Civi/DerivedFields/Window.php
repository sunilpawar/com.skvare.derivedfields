<?php

namespace Civi\DerivedFields;

use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Date windows for rollups.
 */
class Window {

  public static function periods(): array {
    return [
      'all_time' => E::ts('All time'),
      'last_30_days' => E::ts('Last 30 days'),
      'last_90_days' => E::ts('Last 90 days'),
      'last_12_months' => E::ts('Last 12 months'),
      'current_year' => E::ts('This calendar year'),
      'last_year' => E::ts('Last calendar year'),
      'current_fiscal_year' => E::ts('This fiscal year'),
      'last_fiscal_year' => E::ts('Last fiscal year'),
      'prior_fiscal_year' => E::ts('Fiscal year before last'),
      'custom' => E::ts('Custom dates'),
    ];
  }

  /**
   * Whether the period moves with the current date.
   */
  public static function isRelative(?array $window): bool {
    $period = $window['period'] ?? 'all_time';
    return !in_array($period, ['all_time', 'custom'], TRUE);
  }

  /**
   * Inclusive date range for a window.
   *
   * @param array|null $window
   * @param \DateTimeImmutable $today
   * @param int $fyMonth
   * @param int $fyDay
   *
   * @return array|null
   *   [from 'Y-m-d' or NULL, to 'Y-m-d' or NULL], or NULL for all time.
   */
  public static function range(?array $window, \DateTimeImmutable $today, int $fyMonth = 1, int $fyDay = 1): ?array {
    $period = $window['period'] ?? 'all_time';
    $ymd = fn(\DateTimeImmutable $d) => $d->format('Y-m-d');
    switch ($period) {
      case 'all_time':
        return NULL;

      case 'last_30_days':
        return [$ymd($today->modify('-29 days')), $ymd($today)];

      case 'last_90_days':
        return [$ymd($today->modify('-89 days')), $ymd($today)];

      case 'last_12_months':
        return [$ymd($today->modify('-1 year')->modify('+1 day')), $ymd($today)];

      case 'current_year':
        $y = (int) $today->format('Y');
        return ["$y-01-01", "$y-12-31"];

      case 'last_year':
        $y = (int) $today->format('Y') - 1;
        return ["$y-01-01", "$y-12-31"];

      case 'current_fiscal_year':
      case 'last_fiscal_year':
      case 'prior_fiscal_year':
        $start = self::fiscalYearStart($today, $fyMonth, $fyDay);
        $back = ['current_fiscal_year' => 0, 'last_fiscal_year' => 1, 'prior_fiscal_year' => 2][$period];
        if ($back) {
          $start = $start->modify("-$back year");
        }
        return [$ymd($start), $ymd($start->modify('+1 year')->modify('-1 day'))];

      case 'custom':
        return [$window['from'] ?? NULL, $window['to'] ?? NULL];
    }
    throw new \CRM_Core_Exception("Unknown date window '$period'");
  }

  public static function fiscalYearStart(\DateTimeImmutable $date, int $month, int $day): \DateTimeImmutable {
    $year = (int) $date->format('Y');
    $day = min($day, (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->format('t'));
    $start = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
    if ($date < $start) {
      $start = $start->modify('-1 year');
    }
    return $start;
  }

  /**
   * API4 where clauses for a window over $field.
   */
  public static function whereClauses(?array $window, \DateTimeImmutable $today, int $fyMonth, int $fyDay): array {
    $range = self::range($window, $today, $fyMonth, $fyDay);
    if (!$range || empty($window['field'])) {
      return [];
    }
    $clauses = [];
    if ($range[0]) {
      $clauses[] = [$window['field'], '>=', $range[0] . ' 00:00:00'];
    }
    if ($range[1]) {
      $end = (new \DateTimeImmutable($range[1]))->modify('+1 day')->format('Y-m-d');
      $clauses[] = [$window['field'], '<', $end . ' 00:00:00'];
    }
    return $clauses;
  }

}
