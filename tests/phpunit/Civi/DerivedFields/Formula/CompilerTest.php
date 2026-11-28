<?php

namespace Civi\DerivedFields\Formula;

use PHPUnit\Framework\TestCase;

/**
 * Hand-checked compiler behavior (independent of the golden file).
 *
 * @group headless
 */
class CompilerTest extends TestCase {

  private function sql(string $formula, string $entity = 'Contribution', array $options = []): string {
    $result = GoldenRunner::run([$entity, $formula, $options]);
    $this->assertArrayNotHasKey('error', $result, $result['error'] ?? '');
    return $result['sql'];
  }

  private function error(string $formula, string $entity = 'Contribution', array $options = []): string {
    $result = GoldenRunner::run([$entity, $formula, $options]);
    $this->assertArrayHasKey('error', $result, 'Expected an error for: ' . $formula);
    return $result['error'];
  }

  public function testPlanExamples(): void {
    $this->assertSame('(`a`.`total_amount` - COALESCE(`a`.`fee_amount`, 0))', $this->sql('{total_amount} - BLANKVALUE({fee_amount}, 0)'));
    $this->assertSame(
      "IF((`a`.`Giving.Lifetime_Total` >= 10000), 'Major', IF((`a`.`Giving.Lifetime_Total` >= 1000), 'Mid-level', 'General'))",
      $this->sql('IF({Giving.Lifetime_Total} >= 10000, "Major", IF({Giving.Lifetime_Total} >= 1000, "Mid-level", "General"))', 'Contact')
    );
    $this->assertSame(
      "((NOT (`a`.`end_date` IS NULL)) AND (DATEDIFF(`a`.`end_date`, CAST('2026-11-28' AS DATE)) BETWEEN 0 AND 30))",
      $this->sql('AND(NOT(ISBLANK({end_date})), DAYS_BETWEEN(TODAY(), {end_date}) BETWEEN 0 AND 30)', 'Membership')
    );
    $this->assertSame("TIMESTAMPDIFF(YEAR, `a`.`birth_date`, CAST('2026-11-28' AS DATE))", $this->sql('AGE({birth_date})', 'Contact'));
  }

  public function testPrecedence(): void {
    $this->assertSame('(1 + (2 * 3))', $this->sql('1 + 2 * 3'));
    $this->assertSame('((1 + 2) * 3)', $this->sql('(1 + 2) * 3'));
    $this->assertSame('((10 - 4) - 3)', $this->sql('10 - 4 - 3'));
    $this->assertSame('(1 OR (0 AND 0))', $this->sql('TRUE OR FALSE AND FALSE'));
    $this->assertSame('((NOT 1) AND 0)', $this->sql('NOT TRUE AND FALSE'));
    $this->assertSame('(NOT (`a`.`total_amount` > 5))', $this->sql('NOT {total_amount} > 5'));
    $this->assertSame('(2 * -3)', $this->sql('2 * -3'));
    $this->assertSame('(`a`.`total_amount` BETWEEN 10 AND 100)', $this->sql('{total_amount} BETWEEN 10 AND 100'));
  }

  public function testDivisionNeverErrors(): void {
    $this->assertSame('(10 / NULLIF(0, 0))', $this->sql('10 / 0'));
    $this->assertSame('MOD(`a`.`total_amount`, NULLIF(0, 0))', $this->sql('MOD({total_amount}, 0)'));
  }

  public function testNullComparisons(): void {
    $this->assertSame('(`a`.`source` IS NULL)', $this->sql('{source} = NULL'));
    $this->assertSame('(`a`.`source` IS NOT NULL)', $this->sql('{source} != NULL'));
  }

  public function testBlankHandling(): void {
    $this->assertSame("(`a`.`source` IS NULL OR `a`.`source` = '')", $this->sql('ISBLANK({source})'));
    $this->assertSame('(`a`.`fee_amount` IS NULL)', $this->sql('ISBLANK({fee_amount})'));
    $this->assertSame('(COALESCE(`a`.`total_amount`, 0) - COALESCE(`a`.`fee_amount`, 0))', $this->sql('{total_amount} - {fee_amount}', 'Contribution', ['blank_mode' => 'zero']));
  }

  public function testDateArithmetic(): void {
    $this->assertSame("DATEDIFF(CAST('2026-11-28' AS DATE), `a`.`DerivedFields_Contact.last_gift_date`)", $this->sql('TODAY() - {last_gift_date}', 'Contact'));
    $this->assertSame('DATE_ADD(`a`.`receive_date`, INTERVAL (7) DAY)', $this->sql('{receive_date} + 7'));
    $this->assertSame('DATE_SUB(`a`.`receive_date`, INTERVAL (7) DAY)', $this->sql('{receive_date} - 7'));
  }

  public function testTypesAndFlags(): void {
    $r = GoldenRunner::run(['Contribution', '{total_amount} * 2', []]);
    $this->assertSame('Money', $r['type']);
    $this->assertFalse($r['time_relative']);
    $r = GoldenRunner::run(['Contribution', '{total_amount} / 3', []]);
    $this->assertSame('Money', $r['type']);
    $r = GoldenRunner::run(['Contribution', '{id} / 3', []]);
    $this->assertSame('Float', $r['type']);
    $r = GoldenRunner::run(['Contribution', 'YEAR(TODAY())', []]);
    $this->assertSame('Integer', $r['type']);
    $this->assertTrue($r['time_relative']);
    $r = GoldenRunner::run(['Contribution', 'AGE({contact_id.birth_date}, {receive_date})', []]);
    $this->assertFalse($r['time_relative'], 'AGE with an explicit date is not time-relative');
    $r = GoldenRunner::run(['Contact', '{days_since_gift} > 1', []]);
    $this->assertTrue($r['time_relative'], 'Reading a time-relative derived field is time-relative');
  }

  public function testDependencies(): void {
    $r = GoldenRunner::run(['Contribution', '{contact_id.address_primary.city}', []]);
    $this->assertSame([
      'Contribution.contact_id',
      'Contact.address_primary via contact_id',
      'Address.city via contact_id.address_primary',
    ], $r['deps']);
    $r = GoldenRunner::run(['Contact', '{last_gift_date}', []]);
    $this->assertSame([7], $r['derived']);
    $this->assertSame(['Contact.DerivedFields_Contact.last_gift_date'], $r['deps']);
  }

  public function testOptionLabels(): void {
    $this->assertSame("CASE `a`.`financial_type_id` WHEN 1 THEN 'One label' WHEN 2 THEN 'Two\\'s label' ELSE NULL END", $this->sql('{financial_type_id:label}'));
    $this->assertSame($this->sql('{financial_type_id:label}'), $this->sql('OPTION_LABEL({financial_type_id})'));
  }

  public function testErrorsCarryPosition(): void {
    $e = NULL;
    try {
      Compiler::compileFormula("IF({total_amount} > 1,\n  \"a\" \"b\")", 'Contribution', new ArraySchema());
    }
    catch (FormulaException $ex) {
      $e = $ex;
    }
    $this->assertNotNull($e);
    $this->assertSame(2, $e->getFormulaLine());
    $this->assertSame(7, $e->getFormulaColumn());
  }

  public function testErrorMessages(): void {
    $this->assertStringContainsString("Unknown field 'nope' on Contribution", $this->error('{nope}'));
    $this->assertStringContainsString('Unknown function FOO()', $this->error('FOO(1)'));
    $this->assertStringContainsString('is not a link to another record', $this->error('{total_amount.foo}'));
    $this->assertStringContainsString('Too many levels of links', $this->error('{contact_id.employer_id.employer_id.employer_id.employer_id.employer_id.display_name}'));
    $this->assertStringContainsString('takes 2 to 3 arguments', $this->error('IF(1)'));
    $this->assertStringContainsString('Write date literals as DATE(year, month, day)', $this->error('YEAR("2026-01-01")'));
    $this->assertStringContainsString('cannot reference itself', $this->error('{lifetime_total} + 1', 'Contact', ['self_name' => 'lifetime_total']));
    $this->assertStringContainsString('produces Timestamp but the field returns Integer', $this->error('{receive_date}', 'Contribution', ['return_type' => 'Integer']));
  }

  public function testTooManyJoins(): void {
    // 11 distinct linked records.
    $fields = [];
    $schema = ['Base' => ['id' => ['data_type' => 'Integer']]];
    for ($i = 1; $i <= 11; $i++) {
      $schema['Base']["link$i"] = ['data_type' => 'Integer', 'fk_entity' => 'Target'];
      $fields[] = "{link$i.name}";
    }
    $schema['Target'] = ['name' => ['data_type' => 'String']];
    $this->expectException(FormulaException::class);
    $this->expectExceptionMessageMatches('/Too many different linked records/');
    Compiler::compileFormula(implode(' & ', $fields), 'Base', new ArraySchema($schema, []));
  }

}
