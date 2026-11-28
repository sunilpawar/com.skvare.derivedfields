<?php

namespace Civi\DerivedFields\Formula;

use PHPUnit\Framework\TestCase;

/**
 * Golden-file suite: formula -> SQL, type, flags and dependencies.
 *
 * Regenerate after an intended change with:
 *   php tests/bin/run-formula-tests.php --update
 * and review the diff of fixtures/golden.json.
 *
 * @group headless
 */
class GoldenTest extends TestCase {

  public static function goldenCases(): array {
    $golden = GoldenRunner::loadGolden();
    $out = [];
    foreach (GoldenRunner::cases() as $case) {
      $key = GoldenRunner::key($case);
      $out[$key] = [$case, $golden[$key] ?? NULL];
    }
    return $out;
  }

  public function testAtLeast200Cases(): void {
    $this->assertGreaterThanOrEqual(200, count(GoldenRunner::cases()));
  }

  /**
   * @dataProvider goldenCases
   */
  public function testGolden(array $case, ?array $expected): void {
    $this->assertNotNull($expected, 'No golden output recorded for: ' . GoldenRunner::key($case));
    $this->assertEquals($expected, GoldenRunner::run($case));
  }

}
