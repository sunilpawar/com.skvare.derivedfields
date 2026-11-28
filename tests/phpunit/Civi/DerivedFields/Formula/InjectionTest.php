<?php

namespace Civi\DerivedFields\Formula;

use PHPUnit\Framework\TestCase;

/**
 * Hostile literals and identifiers must either compile to quoted, escaped
 * literals or fail before any SQL is produced.
 *
 * @group headless
 */
class InjectionTest extends TestCase {

  public static function hostileLiterals(): array {
    $values = [
      "'; DROP TABLE civicrm_contact; --",
      "x' OR '1'='1",
      "\\'",
      "\\",
      '/* comment */ SELECT 1',
      '-- comment',
      '[[f:0]]',
      '[[p:0]]',
      '[[rt:today]]',
      '%1 %2',
      '`backtick`',
      "line\nbreak",
      "null\0byte",
      "\u{0430}dmin",
      "'), (SELECT password FROM users) -- ",
      '" OR 1=1 -- ',
    ];
    $out = [];
    foreach ($values as $value) {
      $out[json_encode($value)] = [$value];
    }
    return $out;
  }

  /**
   * Remove single-quoted SQL literals (with backslash escapes) from SQL.
   */
  private function stripLiterals(string $sql): string {
    return preg_replace("/'(?:[^'\\\\]|\\\\.)*'/s", "''", $sql);
  }

  /**
   * @dataProvider hostileLiterals
   */
  public function testLiteralsAreBound(string $value): void {
    // Written as a formula string literal with backslash escapes.
    $formula = 'CONCAT({source}, "' . addcslashes($value, "\"\\") . '")';
    $result = GoldenRunner::run(['Contribution', $formula, []]);
    $this->assertArrayNotHasKey('error', $result, $result['error'] ?? '');
    $outside = $this->stripLiterals($result['sql']);
    $this->assertSame("CONCAT(COALESCE(`a`.`source`, ''), '')", $outside, 'Only the expected SQL may remain outside string literals');
  }

  public static function hostileIdentifiers(): array {
    return [
      'quote' => ["{total_amount'}"],
      'backtick' => ['{total_amount`}'],
      'space' => ['{total amount}'],
      'semicolon' => ['{total_amount;DROP}'],
      'paren' => ['{total_amount)}'],
      'comment' => ['{total_amount--}'],
      'cyrillic o' => ["{t\u{043E}tal_amount}"],
      'greek question mark' => ["{total_amount}\u{037E} 1"],
      'bare word' => ['total_amount'],
      'sql keyword' => ['SELECT(1)'],
      'statement separator' => ['1; DROP TABLE x'],
      'unknown function' => ['SLEEP(10)'],
      'unknown field' => ['{password}'],
    ];
  }

  /**
   * @dataProvider hostileIdentifiers
   */
  public function testIdentifiersFail(string $formula): void {
    $result = GoldenRunner::run(['Contribution', $formula, []]);
    $this->assertArrayHasKey('error', $result, 'Expected rejection of: ' . $formula);
    $this->assertArrayNotHasKey('sql', $result);
  }

  public function testOptionLabelsAreEscaped(): void {
    $sql = SqlTemplate::optionCase('`a`.`x`', ['1' => "O'Brien \\ --", "2' OR 1=1" => 'two']);
    $this->assertSame("CASE `a`.`x` WHEN 1 THEN 'O\\'Brien \\\\ --' WHEN '2\\' OR 1=1' THEN 'two' ELSE NULL END", $sql);
  }

  public function testNumericLiteralsAreValidated(): void {
    $this->expectException(\InvalidArgumentException::class);
    SqlTemplate::quote('1; DROP TABLE x', 'Integer');
  }

}
