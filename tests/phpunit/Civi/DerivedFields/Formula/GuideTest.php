<?php

namespace Civi\DerivedFields\Formula;

use PHPUnit\Framework\TestCase;

/**
 * The help people see: function examples, ready-made formulas, the formula
 * guide, and the "how to fix it" hints on errors.
 *
 * @group headless
 */
class GuideTest extends TestCase {

  public function testEveryFunctionHasDescriptionAndExample(): void {
    foreach (FunctionRegistry::describe() as $fn) {
      $this->assertNotEmpty($fn['description'], "$fn[name] has no description");
      $this->assertNotEmpty($fn['example'], "$fn[name] has no example");
      $this->assertStringContainsString($fn['name'] . '(', $fn['example'], "The example for $fn[name] doesn't use it");
    }
  }

  public function testFunctionExamplesParse(): void {
    foreach (FunctionRegistry::describe() as $fn) {
      try {
        Parser::parse($fn['example']);
      }
      catch (FormulaException $e) {
        $this->fail("The example for $fn[name] doesn't parse: " . $e->getMessage());
      }
      $this->addToAssertionCount(1);
    }
  }

  public function testRecipesParse(): void {
    $types = ['String', 'Integer', 'Float', 'Money', 'Boolean', 'Date', 'Timestamp'];
    foreach (Recipes::all() as $entity => $recipes) {
      $this->assertNotEmpty($recipes, "No recipes for $entity");
      foreach ($recipes as $recipe) {
        $this->assertNotEmpty($recipe['label']);
        $this->assertNotEmpty($recipe['description'], "$entity recipe $recipe[label] has no description");
        $this->assertContains($recipe['return_type'], $types, "$entity recipe $recipe[label]");
        try {
          Parser::parse($recipe['expression']);
        }
        catch (FormulaException $e) {
          $this->fail("$entity recipe '$recipe[label]' doesn't parse: " . $e->getMessage());
        }
      }
    }
    $this->assertSame(Recipes::all()['Contact'], Recipes::forEntity('Individual'));
  }

  public function testGuideIsCurrent(): void {
    $doc = file_get_contents(GuideBuilder::file());
    $this->assertSame(GuideBuilder::apply($doc), $doc, 'docs/FORMULAS.md is out of date: run php tests/bin/build-formula-guide.php');
  }

  public function testGuideMistakesTableIsRight(): void {
    // Each "You wrote" from the Common mistakes table fails, and its fix compiles.
    $rows = [
      ['{Total Amount}', '{total_amount}'],
      ['{contribution_status_id:name} = Completed', '{contribution_status_id:name} = "Completed"'],
      ["\u{201C}Completed\u{201D}", '"Completed"'],
      ['IF({total_amount} > 100; "Big"; "Small")', 'IF({total_amount} > 100, "Big", "Small")'],
      ['TODAY', 'TODAY()'],
      ['{total_amount} + "10"', '{total_amount} + 10'],
      ['{contact_id.first_name} + " " + {source}', '{contact_id.first_name} & " " & {source}'],
    ];
    foreach ($rows as [$wrong, $right]) {
      $this->assertNotNull($this->hint($wrong), "Expected an error with a hint for: $wrong");
      $this->assertNull($this->hint($right), "Expected no error for: $right");
    }
  }

  public function testHints(): void {
    $this->assertStringContainsString('put it in quotes: "Scheduled"', $this->hint('{contribution_status_id:name} = Scheduled'));
    $this->assertStringContainsString('TODAY is a function', $this->hint('TODAY'));
    $this->assertStringContainsString('Curly quotes', $this->hint("{source} = \u{201C}x\u{201D}"));
    $this->assertStringContainsString('commas', $this->hint('IF(TRUE; 1; 2)'));
    $this->assertStringContainsString('API name, not the label', $this->hint('{Total Amount}'));
    $this->assertStringContainsString("':nmae' is not supported", $this->hint('{contribution_status_id:nmae}'));
    $this->assertStringContainsString('Did you mean {total_amount}', $this->hint('{totl_amount}'));
    $this->assertStringContainsString('Did you mean {contact_id.display_name}?', $this->hint('{contact_id.display_nme}'));
    $this->assertStringContainsString('Did you mean ROUND()?', $this->hint('ROUDN({total_amount})'));
    $this->assertStringContainsString('Remove the quotes', $this->hint('ROUND("5")'));
    $this->assertStringContainsString('Example: IF(', $this->hint('IF({total_amount} > 5)'));
    $this->assertStringContainsString('Remove the suffix', $this->hint('{total_amount:label}'));
  }

  public function testOptionChecksRecorded(): void {
    $out = Compiler::compileFormula('AND({contribution_status_id:name} = "Completed", "Pending" != {contribution_status_id:label}, CASE({financial_type_id:name}, "Donation", "a", "b") = "a")', 'Contribution', new ArraySchema());
    $checks = array_map(fn($c) => [$c['entity'], $c['field'], $c['suffix'], $c['value']], $out['option_checks']);
    $this->assertSame([
      ['Contribution', 'contribution_status_id', 'name', 'Completed'],
      ['Contribution', 'contribution_status_id', 'label', 'Pending'],
      ['Contribution', 'financial_type_id', 'name', 'Donation'],
    ], $checks);

    $linked = Compiler::compileFormula('{contact_id.contact_type:name} = "Individual"', 'Contribution', new ArraySchema());
    $this->assertSame('Contact', $linked['option_checks'][0]['entity']);
    $this->assertSame('contact_type', $linked['option_checks'][0]['field']);

    // The plain field holds the ID: text that isn't a number is checked too.
    $id = Compiler::compileFormula('{contribution_status_id} = "Completed"', 'Contribution', new ArraySchema());
    $this->assertSame('id', $id['option_checks'][0]['suffix']);
    $this->assertSame('contribution_status_id', $id['option_checks'][0]['ref']);

    // Fields without options, IDs and non-literal comparisons are not checked.
    $none = Compiler::compileFormula('AND({source} = "x", {contribution_status_id:name} = {source}, {contribution_status_id} = 1, {contribution_status_id} = "2")', 'Contribution', new ArraySchema());
    $this->assertSame([], $none['option_checks']);
  }

  public function testSuggest(): void {
    $fields = ['total_amount' => 'Total Amount', 'fee_amount' => 'Fee Amount', 'receive_date' => 'Date Received'];
    $this->assertSame(['total_amount'], Suggest::closest('totl_amount', $fields));
    $this->assertSame(['receive_date'], Suggest::closest('Date Received', $fields));
    $this->assertSame([], Suggest::closest('zzz', $fields));
    $this->assertSame('{a}, {b} or {c}', Suggest::orList(['{a}', '{b}', '{c}']));
  }

  /**
   * The hint of the error a formula raises, or NULL when it compiles.
   */
  private function hint(string $formula, string $entity = 'Contribution'): ?string {
    try {
      Compiler::compileFormula($formula, $entity, new ArraySchema());
      return NULL;
    }
    catch (FormulaException $e) {
      $this->assertNotEmpty($e->getHint(), "No hint for '$formula': " . $e->getMessage());
      return $e->getHint();
    }
  }

}
