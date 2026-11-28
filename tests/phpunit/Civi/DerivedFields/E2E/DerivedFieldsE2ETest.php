<?php

namespace Civi\DerivedFields\E2E;

use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\ContributionSoft;
use Civi\Api4\DerivedField;
use Civi\DerivedFields\ChangeTracker;
use Civi\DerivedFields\Registry;
use Civi\Test\HeadlessInterface;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end tests through APIv4 on a headless test database.
 *
 * Not transactional on purpose: stored fields recompute after
 * hook_civicrm_postCommit, which only fires on commit.
 *
 * Run with: phpunit --group e2e (needs a CiviCRM test site, e.g. buildkit).
 *
 * @group headless
 * @group e2e
 */
class DerivedFieldsE2ETest extends TestCase implements HeadlessInterface {

  private $contactIds = [];

  public function setUpHeadless() {
    return \Civi\Test::headless()->installMe(dirname(__DIR__, 5))->apply();
  }

  protected function setUp(): void {
    parent::setUp();
    ChangeTracker::reset();
    ChangeTracker::defer(FALSE);
    DerivedField::delete(FALSE)->addWhere('id', 'IS NOT NULL')->execute();
    Registry::flush();
  }

  protected function tearDown(): void {
    ChangeTracker::reset();
    DerivedField::delete(FALSE)->addWhere('id', 'IS NOT NULL')->execute();
    if ($this->contactIds) {
      Contribution::delete(FALSE)->addWhere('contact_id', 'IN', $this->contactIds)->execute();
      Contact::delete(FALSE)->setUseTrash(FALSE)->addWhere('id', 'IN', $this->contactIds)->execute();
    }
    parent::tearDown();
  }

  private function contact(string $name): int {
    $id = Contact::create(FALSE)->setValues(['contact_type' => 'Individual', 'first_name' => $name, 'last_name' => 'Test'])->execute()->first()['id'];
    $this->contactIds[] = $id;
    return $id;
  }

  private function contribute(int $contactId, float $amount, string $date = '2026-01-15', string $status = 'Completed'): int {
    return Contribution::create(FALSE)->setValues([
      'contact_id' => $contactId,
      'financial_type_id:name' => 'Donation',
      'total_amount' => $amount,
      'receive_date' => $date,
      'contribution_status_id:name' => $status,
    ])->execute()->first()['id'];
  }

  private function field(array $values): array {
    $saved = DerivedField::create(FALSE)->setValues($values)->execute()->first();
    Registry::flush();
    return $saved;
  }

  private function stored(string $name, int $contactId) {
    return Contact::get(FALSE)->addSelect("DerivedFields_Contact.$name")->addWhere('id', '=', $contactId)->execute()->first()["DerivedFields_Contact.$name"];
  }

  private function lifetimeRollup(string $storage = 'stored'): array {
    return $this->field([
      'label' => 'Lifetime',
      'name' => 'lifetime_' . $storage,
      'entity' => 'Contact',
      'type' => 'rollup',
      'storage' => $storage,
      'blank_mode' => 'zero',
      'return_type' => 'Money',
      'rollup_definition' => [
        'child' => 'Contribution',
        'link' => 'contact_id',
        'aggregate' => 'SUM',
        'field' => 'total_amount',
        'filters' => [['contribution_status_id:name', '=', 'Completed'], ['is_test', '=', FALSE]],
      ],
    ]);
  }

  public function testVirtualFormula(): void {
    $this->field([
      'label' => 'Net',
      'name' => 'net_calc',
      'entity' => 'Contribution',
      'expression' => '{total_amount} - BLANKVALUE({fee_amount}, 0)',
    ]);
    $cid = $this->contact('Virtual');
    $id = Contribution::create(FALSE)->setValues([
      'contact_id' => $cid,
      'financial_type_id:name' => 'Donation',
      'total_amount' => 100,
      'fee_amount' => 3.5,
      'receive_date' => '2026-01-01',
    ])->execute()->first()['id'];
    $row = Contribution::get(FALSE)->addSelect('net_calc', 'contact_id.first_name')->addWhere('id', '=', $id)->execute()->first();
    $this->assertEquals(96.5, $row['net_calc']);

    // Filter and sort on the virtual field, as SearchKit does.
    $count = Contribution::get(FALSE)->addWhere('net_calc', '>', 96)->addWhere('contact_id', '=', $cid)->execute()->count();
    $this->assertSame(1, $count);
  }

  public function testStoredRollupFollowsChanges(): void {
    $this->lifetimeRollup();
    $cid = $this->contact('Stored');

    $first = $this->contribute($cid, 50);
    ChangeTracker::flush();
    $this->assertEquals(50, $this->stored('lifetime_stored', $cid));

    $this->contribute($cid, 25);
    ChangeTracker::flush();
    $this->assertEquals(75, $this->stored('lifetime_stored', $cid));

    // Refund: no longer Completed.
    Contribution::update(FALSE)->addWhere('id', '=', $first)->addValue('contribution_status_id:name', 'Refunded')->execute();
    ChangeTracker::flush();
    $this->assertEquals(25, $this->stored('lifetime_stored', $cid));

    // Delete: the parent is captured before the row disappears.
    Contribution::delete(FALSE)->addWhere('contact_id', '=', $cid)->execute();
    ChangeTracker::flush();
    $this->assertEquals(0, $this->stored('lifetime_stored', $cid));
  }

  public function testSoftCreditRollup(): void {
    $this->field([
      'label' => 'Soft credits',
      'name' => 'soft_total',
      'entity' => 'Contact',
      'type' => 'rollup',
      'storage' => 'stored',
      'return_type' => 'Money',
      'rollup_definition' => ['child' => 'ContributionSoft', 'link' => 'contact_id', 'aggregate' => 'SUM', 'field' => 'amount'],
    ]);
    $donor = $this->contact('Donor');
    $solicitor = $this->contact('Solicitor');
    $contribution = $this->contribute($donor, 40);
    ContributionSoft::create(FALSE)->setValues(['contribution_id' => $contribution, 'contact_id' => $solicitor, 'amount' => 40, 'soft_credit_type_id' => 1])->execute();
    ChangeTracker::flush();
    $this->assertEquals(40, $this->stored('soft_total', $solicitor));
  }

  public function testMergeRecomputesSurvivor(): void {
    $this->lifetimeRollup();
    $keep = $this->contact('Keep');
    $remove = $this->contact('Remove');
    $this->contribute($keep, 10);
    $this->contribute($remove, 15);
    ChangeTracker::flush();
    $this->assertEquals(10, $this->stored('lifetime_stored', $keep));

    civicrm_api3('Contact', 'merge', ['to_keep_id' => $keep, 'to_remove_id' => $remove, 'mode' => 'aggressive']);
    ChangeTracker::flush();
    $this->assertEquals(25, $this->stored('lifetime_stored', $keep));
  }

  public function testFormulaReadingStoredRollupPropagates(): void {
    $this->lifetimeRollup();
    $this->field([
      'label' => 'Tier',
      'name' => 'tier',
      'entity' => 'Contact',
      'storage' => 'stored',
      'expression' => 'IF({lifetime_stored} >= 100, "Major", "General")',
    ]);
    $cid = $this->contact('Tier');
    $this->contribute($cid, 60);
    ChangeTracker::flush();
    $this->assertSame('General', $this->stored('tier', $cid));
    $this->contribute($cid, 60);
    ChangeTracker::flush();
    $this->assertSame('Major', $this->stored('tier', $cid));
  }

  public function testCronCatchesTimeRelativeDrift(): void {
    $field = $this->field([
      'label' => 'Days since joined',
      'name' => 'days_since_created',
      'entity' => 'Contact',
      'storage' => 'stored',
      'expression' => 'TODAY() - {created_date}',
      'return_type' => 'Integer',
    ]);
    $this->assertTrue((bool) $field['is_time_relative']);
    $cid = $this->contact('Drift');
    DerivedField::recompute(FALSE)->addWhere('id', '=', $field['id'])->execute();
    $before = $this->stored('days_since_created', $cid);

    // Change the source behind CiviCRM's back and pretend the last full run
    // was two days ago.
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_contact SET created_date = DATE_SUB(created_date, INTERVAL 10 DAY) WHERE id = %1', [1 => [$cid, 'Integer']]);
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field SET last_full_run_date = DATE_SUB(NOW(), INTERVAL 2 DAY) WHERE id = %1', [1 => [$field['id'], 'Integer']]);
    Registry::flush(FALSE);

    DerivedField::cron(FALSE)->execute();
    $this->assertEquals($before + 10, $this->stored('days_since_created', $cid));
  }

  public function testVirtualAndStoredAgree(): void {
    $this->lifetimeRollup('stored');
    $this->lifetimeRollup('virtual');
    $ids = [];
    foreach ([[10, 20], [5], []] as $i => $amounts) {
      $cid = $this->contact("Agree$i");
      $ids[] = $cid;
      foreach ($amounts as $amount) {
        $this->contribute($cid, $amount);
      }
    }
    ChangeTracker::flush();
    $rows = Contact::get(FALSE)->addSelect('id', 'lifetime_virtual', 'DerivedFields_Contact.lifetime_stored')->addWhere('id', 'IN', $ids)->execute();
    foreach ($rows as $row) {
      $this->assertEquals((float) $row['lifetime_virtual'], (float) $row['DerivedFields_Contact.lifetime_stored'], 'Contact ' . $row['id']);
    }
  }

  public function testGuards(): void {
    $this->lifetimeRollup();
    $cid = $this->contact('Guard');

    // Direct writes to stored values are rejected.
    try {
      Contact::update(FALSE)->addWhere('id', '=', $cid)->addValue('DerivedFields_Contact.lifetime_stored', 1)->execute();
      $this->fail('Write to a stored derived field should be rejected');
    }
    catch (\CRM_Core_Exception $e) {
      $this->assertStringContainsString('cannot be edited', $e->getMessage());
    }

    // Cycles are rejected.
    $this->field(['label' => 'A', 'name' => 'cyc_a', 'entity' => 'Contact', 'expression' => '{id} + 1', 'return_type' => 'Integer']);
    $this->field(['label' => 'B', 'name' => 'cyc_b', 'entity' => 'Contact', 'expression' => '{cyc_a} + 1', 'return_type' => 'Integer']);
    try {
      DerivedField::update(FALSE)->addWhere('name', '=', 'cyc_a')->addValue('expression', '{cyc_b} + 1')->execute();
      $this->fail('A reference cycle should be rejected');
    }
    catch (\CRM_Core_Exception $e) {
      $this->assertStringContainsString('Circular reference', $e->getMessage());
    }
  }

  public function testExportImportRoundTrip(): void {
    $this->lifetimeRollup();
    $export = DerivedField::export(FALSE)->execute()->first();
    $this->assertArrayNotHasKey('id', $export['fields'][0]);
    $this->assertArrayNotHasKey('custom_field_id', $export['fields'][0]);

    DerivedField::delete(FALSE)->addWhere('id', 'IS NOT NULL')->execute();
    Registry::flush();
    $result = DerivedField::import(FALSE)->setJson(json_encode($export))->execute();
    $this->assertSame(['created'], $result->column('action'));
  }

  public function testStarterPackInstalls(): void {
    $result = DerivedField::import(FALSE)->setPack('synopsis-defaults')->execute();
    $this->assertCount(24, $result);
    $this->assertSame([], array_values(array_filter($result->column('action'), fn($a) => $a !== 'created')));
    $recompute = DerivedField::recompute(FALSE)->addWhere('storage', '=', 'stored')->execute();
    $this->assertSame([], array_values(array_filter($recompute->column('status'), fn($s) => $s !== 'success')));
  }

}
