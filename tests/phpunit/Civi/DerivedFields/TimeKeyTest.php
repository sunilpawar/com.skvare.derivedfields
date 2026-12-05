<?php

namespace Civi\DerivedFields;

use PHPUnit\Framework\TestCase;

/**
 * When the scheduled job recomputes a time-relative field.
 *
 * CiviCRM-free: runs under PHPUnit or tests/bin/run-formula-tests.php.
 *
 * @group headless
 */
class TimeKeyTest extends TestCase {

  private static function runtime(string $today, int $fyMonth = 7, int $fyDay = 1): array {
    return [
      'today' => $today,
      'now' => "$today 10:15:00",
      'fy_mmdd' => sprintf('%02d%02d', $fyMonth, $fyDay),
      'fy_month' => $fyMonth,
      'fy_day' => $fyDay,
      'fy_label_offset' => 0,
    ];
  }

  private static function formula(string $sql, array $extra = []): array {
    return $extra + [
      'id' => 1,
      'type' => 'formula',
      'is_time_relative' => 1,
      'compiled' => ['sql' => $sql, 'derived_refs' => []],
    ];
  }

  private static function rollup(string $period, array $extra = []): array {
    return $extra + [
      'id' => 2,
      'type' => 'rollup',
      'is_time_relative' => 1,
      'compiled' => [
        'sql' => 'SUM(child.total_amount)',
        'derived_refs' => [],
        'definition' => [
          'child' => 'Contribution',
          'link' => 'contact_id',
          'aggregate' => 'SUM',
          'field' => 'total_amount',
          'window' => ['period' => $period, 'field' => 'receive_date'],
        ],
      ],
    ];
  }

  public function testNotTimeRelativeHasNoKey(): void {
    $def = self::formula("'[[rt:today]]'", ['is_time_relative' => 0]);
    $this->assertNull(TimeKey::forDefinition($def, self::runtime('2026-12-05')));
  }

  public function testNowHasNoKey(): void {
    $def = self::formula("TIMESTAMPDIFF(HOUR, a.created_date, '[[rt:now]]')");
    $this->assertNull(TimeKey::forDefinition($def, self::runtime('2026-12-05')));
  }

  public function testRawSqlHasNoKey(): void {
    $def = self::formula("'[[rt:today]]'", ['type' => 'sql']);
    $this->assertNull(TimeKey::forDefinition($def, self::runtime('2026-12-05')));
  }

  public function testReadingAnotherDerivedFieldHasNoKey(): void {
    $def = self::formula("'[[rt:today]]'");
    $def['compiled']['derived_refs'] = [7];
    $this->assertNull(TimeKey::forDefinition($def, self::runtime('2026-12-05')));
  }

  public function testTodayChangesOncePerDay(): void {
    $def = self::formula("TIMESTAMPDIFF(YEAR, a.birth_date, '[[rt:today]]')");
    $morning = TimeKey::forDefinition($def, self::runtime('2026-12-05'));
    $this->assertNotNull($morning);
    $evening = self::runtime('2026-12-05');
    $evening['now'] = '2026-12-05 23:59:00';
    $this->assertSame($morning, TimeKey::forDefinition($def, $evening));
    $this->assertTrue($morning !== TimeKey::forDefinition($def, self::runtime('2026-12-06')));
  }

  public function testFiscalYearWindowChangesOncePerYear(): void {
    $def = self::rollup('current_fiscal_year');
    $key = TimeKey::forDefinition($def, self::runtime('2026-12-05'));
    $this->assertNotNull($key);
    $this->assertStringContainsString('2026-07-01', $key);
    $this->assertSame($key, TimeKey::forDefinition($def, self::runtime('2027-06-30')));
    $next = TimeKey::forDefinition($def, self::runtime('2027-07-01'));
    $this->assertStringContainsString('2027-07-01', $next);
  }

  public function testFiscalYearSettingChangesKey(): void {
    $def = self::rollup('current_fiscal_year');
    $this->assertTrue(TimeKey::forDefinition($def, self::runtime('2026-12-05', 7)) !== TimeKey::forDefinition($def, self::runtime('2026-12-05', 1)));
  }

  public function testLast30DaysWindowChangesDaily(): void {
    $def = self::rollup('last_30_days');
    $this->assertTrue(TimeKey::forDefinition($def, self::runtime('2026-12-05')) !== TimeKey::forDefinition($def, self::runtime('2026-12-06')));
  }

  public function testFixedWindowsAreNotKeyedByWindow(): void {
    foreach (['all_time', 'custom'] as $period) {
      $def = self::rollup($period);
      $this->assertNull(TimeKey::forDefinition($def, self::runtime('2026-12-05')), $period);
    }
  }

  public function testLongKeyIsHashed(): void {
    $tokens = [];
    for ($i = 0; $i < 40; $i++) {
      $tokens[] = "'[[rt:token_$i]]'";
    }
    $runtime = self::runtime('2026-12-05');
    for ($i = 0; $i < 40; $i++) {
      $runtime["token_$i"] = str_repeat('x', 10);
    }
    $key = TimeKey::forDefinition(self::formula(implode(', ', $tokens)), $runtime);
    $this->assertSame(0, strpos($key, 'sha1:'));
    $this->assertTrue(strlen($key) <= 255);
  }

  public function testIsDueComparesStoredKey(): void {
    $runtime = self::runtime('2026-12-05');
    $def = self::rollup('current_fiscal_year');
    $def['time_key'] = TimeKey::forDefinition($def, $runtime);
    // Same dates as its last full recompute: not due, however long ago.
    $this->assertFalse(TimeKey::isDue($def, 500.0, 1, $runtime));
    // The fiscal year moved on: due, however recent.
    $this->assertTrue(TimeKey::isDue($def, 0.1, 1, self::runtime('2027-07-01')));
    // Never recomputed with a key (new field, or after an error).
    $def['time_key'] = NULL;
    $this->assertTrue(TimeKey::isDue($def, 0.1, 1, $runtime));
  }

  public function testIsDueFallsBackToInterval(): void {
    $runtime = self::runtime('2026-12-05');
    // Uses NOW(): every interval.
    $def = self::formula("'[[rt:now]]'", ['time_key' => NULL]);
    $this->assertFalse(TimeKey::isDue($def, 0.5, 1, $runtime));
    $this->assertTrue(TimeKey::isDue($def, 1.0, 1, $runtime));
    // Before upgrade 1002 adds the column: every interval.
    $def = self::rollup('current_fiscal_year');
    $this->assertFalse(TimeKey::isDue($def, 0.5, 1, $runtime));
    $this->assertTrue(TimeKey::isDue($def, 2.0, 1, $runtime));
  }

}
