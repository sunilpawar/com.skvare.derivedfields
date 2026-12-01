<?php

namespace Civi\DerivedFields\Integration;

use Civi\Api4\Contact;
use Civi\Api4\Contribution;
use Civi\Api4\DerivedField;
use Civi\DerivedFields\ChangeTracker;
use Civi\DerivedFields\DependencyGraph;
use Civi\DerivedFields\FieldCompiler;
use Civi\DerivedFields\Registry;
use Civi\DerivedFields\RecomputeQueue;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests on a bootstrapped development CiviCRM site.
 * Only uniquely named fixtures are removed; existing definitions are untouched.
 */
class RegressionTest extends TestCase {

  private $prefix;
  private $fields = [];
  private $contacts = [];
  private $groups = [];
  private $permissions;
  private $defer;

  public function prepare(): void {
    $this->prefix = 'dfreg_' . bin2hex(random_bytes(4));
    $this->permissions = \CRM_Core_Config::singleton()->userPermissionClass;
    \CRM_Core_Config::singleton()->userPermissionClass = new \CRM_Core_Permission_UnitTests();
    $this->defer = \Civi::$statics['derivedfields.defer'] ?? FALSE;
    ChangeTracker::defer(TRUE);
  }

  public function cleanup(): void {
    // Restore permissions before cleanup even when a permission assertion fails.
    \CRM_Core_Config::singleton()->userPermissionClass = new \CRM_Core_Permission_UnitTests();
    foreach (array_reverse($this->fields) as $id) {
      DerivedField::delete(FALSE)->addWhere('id', '=', $id)->execute();
    }
    foreach ($this->groups as $id) {
      \Civi\Api4\CustomGroup::delete(FALSE)->addWhere('id', '=', $id)->execute();
    }
    foreach ($this->contacts as $id) {
      Contribution::delete(FALSE)->addWhere('contact_id', '=', $id)->execute();
      Contact::delete(FALSE)->setUseTrash(FALSE)->addWhere('id', '=', $id)->execute();
    }
    $items = \CRM_Core_DAO::executeQuery('SELECT id, data FROM civicrm_queue_item WHERE queue_name IN (%1, %2)', [
      1 => [\Civi\DerivedFields\Util::QUEUE_NAME, 'String'],
      2 => [RecomputeQueue::FAILED_QUEUE, 'String'],
    ]);
    while ($items->fetch()) {
      $data = unserialize($items->data, ['allowed_classes' => FALSE]);
      // Work for our fields, or work that only names our (deleted) contacts.
      $onlyOurContacts = is_array($data) && !empty($data['ids']) && $this->contacts
        && (Registry::get((int) ($data['field_id'] ?? 0))['entity'] ?? NULL) === 'Contact'
        && !array_diff(array_map('intval', $data['ids']), $this->contacts);
      if (is_array($data) && (in_array((int) ($data['field_id'] ?? 0), $this->fields, TRUE) || $onlyOurContacts)) {
        \CRM_Core_DAO::executeQuery('DELETE FROM civicrm_queue_item WHERE id = %1', [1 => [$items->id, 'Integer']]);
      }
    }
    ChangeTracker::defer((bool) $this->defer);
    \CRM_Core_Config::singleton()->userPermissionClass = $this->permissions;
    Registry::flush();
  }

  protected function setUp(): void {
    $this->prepare();
  }

  protected function tearDown(): void {
    $this->cleanup();
  }

  private function field(string $suffix, array $values): array {
    $field = DerivedField::create(FALSE)->setValues($values + [
      'name' => $this->prefix . '_' . $suffix,
      'label' => 'Derived Fields regression ' . $suffix,
      'entity' => 'Contact',
      'storage' => 'virtual',
      'return_type' => 'Integer',
    ])->execute()->first();
    $this->fields[] = (int) $field['id'];
    Registry::flush();
    return Registry::get((int) $field['id']);
  }

  private function contact(): int {
    $row = Contact::create(FALSE)->setValues(['contact_type' => 'Individual', 'first_name' => $this->prefix, 'last_name' => 'Regression'])->execute()->first();
    $this->contacts[] = (int) $row['id'];
    return (int) $row['id'];
  }

  private function gift(int $contact, int $amount, string $date): int {
    return (int) Contribution::create(FALSE)->setValues([
      'contact_id' => $contact, 'total_amount' => $amount, 'receive_date' => $date,
      'financial_type_id:name' => 'Donation', 'contribution_status_id:name' => 'Completed',
    ])->execute()->first()['id'];
  }

  private function mustFail(callable $action, string $message): void {
    try {
      $action();
    }
    catch (\CRM_Core_Exception $e) {
      $this->assertStringContainsString($message, $e->getMessage());
      return;
    }
    $this->fail('Expected failure: ' . $message);
  }

  public function testLiteralEditSchedulesRecompute(): void {
    $field = $this->field('literal', ['storage' => 'stored', 'expression' => '{id} * 2']);
    \Civi\DerivedFields\StoredWriter::markRun($field['id'], 'success', 0, TRUE);
    DerivedField::update(FALSE)->addWhere('id', '=', $field['id'])->addValue('expression', '{id} * 3')->execute();
    Registry::flush(FALSE);
    $after = Registry::get($field['id']);
    $this->assertFalse($field['compiled_hash'] === $after['compiled_hash']);
    $this->assertSame(1, (int) $after['needs_recompute']);
    $a = FieldCompiler::compile(['entity' => 'Contact', 'expression' => '"before"']);
    $b = FieldCompiler::compile(['entity' => 'Contact', 'expression' => '"after"']);
    $this->assertFalse($a['hash'] === $b['hash']);
  }

  public function testRollupDependencyPropagationAndCycle(): void {
    $contact = $this->contact();
    $gift = $this->gift($contact, 30, '2025-06-01');
    $net = $this->field('net', ['entity' => 'Contribution', 'storage' => 'stored', 'return_type' => 'Money', 'expression' => '{total_amount} / 2']);
    $total = $this->field('total', ['type' => 'rollup', 'storage' => 'stored', 'return_type' => 'Money', 'rollup_definition' => [
      'child' => 'Contribution', 'link' => 'contact_id', 'aggregate' => 'SUM', 'field' => $net['name'],
    ]]);
    $this->assertSame([$net['id'], $total['id']], DependencyGraph::topologicalOrder([$total['id'], $net['id']]));
    DerivedField::recompute(FALSE)->addWhere('id', '=', $net['id'])->setEntityIds([$gift])->execute();
    $row = Contact::get(FALSE)->addSelect($total['api_name'])->addWhere('id', '=', $contact)->execute()->first();
    $this->assertEquals(15, $row[$total['api_name']]);
    $this->mustFail(function () use ($net, $total) {
      DerivedField::update(FALSE)->addWhere('id', '=', $net['id'])->addValue('expression', '{contact_id.' . $total['name'] . '}')->execute();
    }, 'Circular reference');
  }

  public function testDistinctExpressionsAndExplanation(): void {
    $contact = $this->contact();
    $ids = [$this->gift($contact, 10, '2024-01-01'), $this->gift($contact, 20, '2024-06-01'), $this->gift($contact, 30, '2025-01-01')];
    $other = $this->contact();
    $this->gift($other, 999, '2023-01-01');
    $years = $this->field('years', ['type' => 'rollup', 'rollup_definition' => [
      'child' => 'Contribution', 'link' => 'contact_id', 'aggregate' => 'COUNT_DISTINCT', 'expression' => 'YEAR({receive_date})',
      'filters' => [['contribution_status_id:name', '=', 'Completed']],
    ]]);
    $value = DerivedField::test(FALSE)->setId($years['id'])->setEntityIds([$contact])->execute()->first();
    $this->assertEquals(2, $value['value']);
    $page = DerivedField::explainValue(FALSE)->setId($years['id'])->setEntityId($contact)->setLimit(2)->execute()->first();
    $this->assertEquals(2, $page['value']);
    $this->assertSame(array_slice($ids, 0, 2), array_column($page['records'], 'id'));
    $this->assertTrue($page['has_more']);
    $page = DerivedField::explainValue(FALSE)->setId($years['id'])->setEntityId($contact)->setLimit(2)->setOffset(2)->execute()->first();
    $this->assertSame([$ids[2]], array_column($page['records'], 'id'));
    $this->assertFalse($page['has_more']);
    DerivedField::update(FALSE)->addWhere('id', '=', $years['id'])->addValue('storage', 'stored')->execute();
    DerivedField::recompute(FALSE)->addWhere('id', '=', $years['id'])->setEntityIds([$contact])->execute();
    $stored = DerivedField::test(FALSE)->setId($years['id'])->setEntityIds([$contact])->execute()->first();
    $this->assertEquals(2, $stored['stored_value']);
    $empty = DerivedField::test(FALSE)->setId($years['id'])->setEntityIds([$this->contact()])->execute()->first();
    $this->assertEquals(0, $empty['value']);
  }

  public function testFormulaExplanationAndFirstLast(): void {
    $contact = $this->contact();
    $first = $this->gift($contact, 10, '2025-01-01');
    $last = $this->gift($contact, 20, '2025-01-01');
    $formula = $this->field('formula', ['expression' => '{id} + 5']);
    $detail = DerivedField::explainValue(FALSE)->setId($formula['id'])->setEntityId($contact)->execute()->first();
    $this->assertEquals($contact + 5, $detail['value']);
    $this->assertEquals($contact, $detail['inputs'][0]['value']);
    foreach (['FIRST' => $first, 'LAST' => $last] as $aggregate => $expected) {
      $field = $this->field(strtolower($aggregate), ['type' => 'rollup', 'return_type' => 'Money', 'rollup_definition' => [
        'child' => 'Contribution', 'link' => 'contact_id', 'aggregate' => $aggregate, 'field' => 'total_amount', 'order_by' => 'receive_date',
      ]]);
      $detail = DerivedField::explainValue(FALSE)->setId($field['id'])->setEntityId($contact)->execute()->first();
      $this->assertSame($expected, $detail['records'][0]['id']);
      $this->assertEquals($detail['value'], $detail['records'][0]['value']);
    }
  }

  public function testDistinctNullsFiltersAndWindow(): void {
    $contact = $this->contact();
    $this->gift($contact, 10, '2024-01-01');
    $this->gift($contact, 10, '2025-01-01');
    $this->gift($contact, 10, '2025-06-01');
    $this->gift($contact, 20, '2025-07-01');
    $def = ['child' => 'Contribution', 'link' => 'contact_id', 'aggregate' => 'COUNT_DISTINCT', 'field' => 'total_amount',
      'window' => ['field' => 'receive_date', 'period' => 'custom', 'from' => '2025-01-01', 'to' => '2025-12-31'],
      'filters' => [['OR', [['total_amount', '=', 10], ['total_amount', '=', 20]]]],
    ];
    $field = $this->field('distinct_field', ['type' => 'rollup', 'rollup_definition' => $def]);
    $row = DerivedField::explainValue(FALSE)->setId($field['id'])->setEntityId($contact)->execute()->first();
    $this->assertEquals(2, $row['value']);
    $this->assertSame(3, count($row['records']));
    unset($def['field']);
    $def['expression'] = 'IF({total_amount} = 10, NULL, {total_amount})';
    $field = $this->field('distinct_nulls', ['type' => 'rollup', 'rollup_definition' => $def]);
    $row = DerivedField::test(FALSE)->setId($field['id'])->setEntityIds([$contact])->execute()->first();
    $this->assertEquals(1, $row['value']);
    $export = DerivedField::export(FALSE)->setIds([$field['id']])->execute()->first()['fields'][0];
    $this->assertArrayNotHasKey('compiled_expression', $export['rollup_definition']);
    $this->assertArrayNotHasKey('api_paths', $export['rollup_definition']);
    $this->assertSame($def['expression'], $export['rollup_definition']['expression']);
  }

  public function testOwnedFieldCannotBeSharedOrCrossEntity(): void {
    $owned = $this->field('owned', ['storage' => 'stored', 'expression' => '{id}']);
    $this->mustFail(function () use ($owned) {
      $this->field('duplicate', ['storage' => 'stored', 'expression' => '{id}', 'custom_field_id' => $owned['custom_field_id']]);
    }, 'already used');
    $this->mustFail(function () use ($owned) {
      $this->field('wrong_entity', ['entity' => 'Contribution', 'storage' => 'stored', 'expression' => '{id}', 'custom_field_id' => $owned['custom_field_id']]);
    }, 'not');
  }

  public function testRawPreviewRequiresDedicatedPermission(): void {
    \CRM_Core_Config::singleton()->userPermissionClass->permissions = ['access CiviCRM', 'administer derivedfields'];
    foreach (['test', 'explain', 'validate', 'explainValue'] as $action) {
      $request = DerivedField::$action(TRUE)->setValues(['entity' => 'Contact', 'type' => 'sql', 'expression' => '1', 'return_type' => 'Integer']);
      if ($action === 'test') {
        $request->setEntityIds([1]);
      }
      if ($action === 'explainValue') {
        $request->setEntityId(1);
      }
      if ($action === 'validate') {
        $result = $request->execute()->first();
        $this->assertFalse($result['valid']);
        $this->assertStringContainsString('administer derivedfields raw sql', $result['errors'][0]['message']);
      }
      else {
        $this->mustFail(fn() => $request->execute(), 'administer derivedfields raw sql');
      }
    }
  }

  public function testOwnedReturnTypeCanChangeButAdoptedTypeCannot(): void {
    $contact = $this->contact();
    $owned = $this->field('retype', ['storage' => 'stored', 'expression' => '{id}']);
    DerivedField::update(FALSE)->addWhere('id', '=', $owned['id'])
      ->addValue('expression', '"updated"')->addValue('return_type', 'String')->execute();
    $after = Registry::get($owned['id']);
    $this->assertFalse($owned['custom_field_id'] === $after['custom_field_id']);
    DerivedField::recompute(FALSE)->addWhere('id', '=', $owned['id'])->setEntityIds([$contact])->execute();
    $row = DerivedField::test(FALSE)->setId($owned['id'])->setEntityIds([$contact])->execute()->first();
    $this->assertSame('updated', $row['stored_value']);
    $this->assertSame('String', $row['return_type']);

    $group = \Civi\Api4\CustomGroup::create(FALSE)->setValues([
      'name' => $this->prefix . '_adopt', 'title' => $this->prefix, 'extends' => 'Contact',
    ])->execute()->first();
    $this->groups[] = (int) $group['id'];
    $custom = \Civi\Api4\CustomField::create(FALSE)->setValues([
      'custom_group_id' => $group['id'], 'name' => 'number', 'label' => 'Number', 'data_type' => 'Int', 'html_type' => 'Text',
    ])->execute()->first();
    $adopted = $this->field('adopted', ['storage' => 'stored', 'expression' => '{id}', 'custom_field_id' => $custom['id']]);
    $this->mustFail(function () use ($adopted) {
      DerivedField::update(FALSE)->addWhere('id', '=', $adopted['id'])
        ->addValue('expression', '"invalid"')->addValue('return_type', 'String')->execute();
    }, 'holds Integer values');
  }

  public function testExplanationPreservesPlaceholderLikeLiterals(): void {
    $contact = $this->contact();
    $ids = [$this->gift($contact, 10, '2025-01-01'), $this->gift($contact, 20, '2025-01-02')];
    Contribution::update(FALSE)->addWhere('id', 'IN', $ids)->addValue('source', 'promo%1x%2')->execute();
    $field = $this->field('literal_filter', ['type' => 'rollup', 'rollup_definition' => [
      'child' => 'Contribution', 'link' => 'contact_id', 'aggregate' => 'COUNT',
      'filters' => [['source', '=', 'promo%1x%2']],
    ]]);
    $page = DerivedField::explainValue(FALSE)->setId($field['id'])->setEntityId($contact)->setLimit(1)->execute()->first();
    $this->assertEquals(2, $page['value']);
    $this->assertSame([$ids[0]], array_column($page['records'], 'id'));
    $this->assertTrue($page['has_more']);
    $page = DerivedField::explainValue(FALSE)->setId($field['id'])->setEntityId($contact)->setLimit(1)->setOffset(1)->execute()->first();
    $this->assertSame([$ids[1]], array_column($page['records'], 'id'));
    $this->assertFalse($page['has_more']);
  }

  public function testRawSqlSwitchHidesDefinitionsAndSkipsQueuedWork(): void {
    $original = \Civi::settings()->get('derivedfields_allow_raw_sql');
    try {
      \Civi::settings()->set('derivedfields_allow_raw_sql', TRUE);
      $virtual = $this->field('raw_virtual', ['type' => 'sql', 'expression' => '1']);
      $stored = $this->field('raw_stored', ['type' => 'sql', 'storage' => 'stored', 'expression' => '1']);
      $this->assertTrue(isset(Registry::forEntity('Contact')[$virtual['id']]));
      $this->assertTrue(isset(Registry::stored()[$stored['id']]));
      $this->assertSame(1, Contact::getFields(FALSE)->addWhere('name', '=', $virtual['name'])->execute()->count());
      \Civi::settings()->set('derivedfields_allow_raw_sql', FALSE);
      $this->assertFalse(isset(Registry::forEntity('Contact')[$virtual['id']]));
      $this->assertFalse(isset(Registry::stored()[$stored['id']]));
      $this->assertSame(0, Contact::getFields(FALSE)->addWhere('name', '=', $virtual['name'])->execute()->count());
      $this->assertTrue(isset(Registry::all()[$virtual['id']]));
      $this->assertSame([], \Civi\DerivedFields\Recomputer::run([$stored['id'] => NULL], 'queue'));
      \Civi::settings()->set('derivedfields_allow_raw_sql', TRUE);
      $this->assertSame(1, Contact::getFields(FALSE)->addWhere('name', '=', $virtual['name'])->execute()->count());
      $this->assertTrue(isset(Registry::stored()[$stored['id']]));
    }
    finally {
      \Civi::settings()->set('derivedfields_allow_raw_sql', $original);
    }
  }

  public function testMigrationSkipsBrokenDefinitionsAndTheirDependents(): void {
    $broken = $this->field('broken', ['expression' => '{id}']);
    $dependent = $this->field('broken_dependent', ['expression' => '{' . $broken['name'] . '} + 1']);
    $healthy = $this->field('healthy', ['storage' => 'stored', 'expression' => '{id}']);
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field SET expression = %1 WHERE id = %2', [
      1 => ['{df_missing_deleted_field}', 'String'], 2 => [$broken['id'], 'Integer'],
    ]);
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field SET compiled_hash = %1, needs_recompute = 0 WHERE id = %2', [
      1 => ['legacy', 'String'], 2 => [$healthy['id'], 'Integer'],
    ]);
    // Exercise the same nesting used when invoked by an upgrade transaction.
    $transaction = new \CRM_Core_Transaction();
    $errors = \Civi\DerivedFields\DefinitionMigration::rebuild([$broken['id'], $dependent['id'], $healthy['id']]);
    $transaction->commit();
    $this->assertTrue(isset($errors[$broken['id']]));
    $this->assertTrue(isset($errors[$dependent['id']]));
    $this->assertFalse(isset($errors[$healthy['id']]));
    $this->assertSame($broken['compiled_hash'], Registry::get($broken['id'])['compiled_hash']);
    $this->assertSame($healthy['compiled_hash'], Registry::get($healthy['id'])['compiled_hash']);
    $this->assertSame($healthy['custom_field_id'], Registry::get($healthy['id'])['custom_field_id']);
    $this->assertSame(1, (int) Registry::get($healthy['id'])['needs_recompute']);
  }

  public function testStorageChangesRefreshFormulaAndRollupReferences(): void {
    $contact = $this->contact();
    $gift = $this->gift($contact, 30, '2025-01-01');
    $source = $this->field('switch_source', ['entity' => 'Contribution', 'expression' => '{total_amount} / 2', 'return_type' => 'Money']);
    $formula = $this->field('switch_formula', ['entity' => 'Contribution', 'expression' => '{' . $source['name'] . '} * 2', 'return_type' => 'Money']);
    $direct = $this->field('switch_rollup', ['type' => 'rollup', 'return_type' => 'Money', 'rollup_definition' => [
      'child' => 'Contribution', 'link' => 'contact_id', 'aggregate' => 'SUM', 'field' => $source['name'],
    ]]);
    $indirect = $this->field('switch_indirect', ['type' => 'rollup', 'storage' => 'stored', 'return_type' => 'Money', 'rollup_definition' => [
      'child' => 'Contribution', 'link' => 'contact_id', 'aggregate' => 'SUM', 'expression' => '{' . $formula['name'] . '} + 1',
    ]]);
    foreach (['stored', 'virtual'] as $storage) {
      \Civi\DerivedFields\StoredWriter::markRun($indirect['id'], 'success', 0, TRUE);
      DerivedField::update(FALSE)->addWhere('id', '=', $source['id'])->addValue('storage', $storage)->execute();
      $this->assertSame(1, (int) Registry::get($indirect['id'])['needs_recompute']);
      $expectedPath = Registry::get($source['id'])['api_name'];
      $this->assertSame($expectedPath, Registry::get($direct['id'])['compiled']['definition']['api_paths'][$source['name']]);
      DerivedField::recompute(FALSE)->addWhere('id', '=', $source['id'])->setEntityIds([$gift])->execute();
      // Read the saved compiled definitions through API4, not Test's fresh compile.
      $row = Contribution::get(FALSE)->addSelect($formula['name'])->addWhere('id', '=', $gift)->execute()->first();
      $this->assertEquals(30, $row[$formula['name']]);
      $row = Contact::get(FALSE)->addSelect($direct['name'], $indirect['api_name'])->addWhere('id', '=', $contact)->execute()->first();
      $this->assertEquals(15, $row[$direct['name']]);
      $this->assertEquals(31, $row[$indirect['api_name']]);
    }
  }

  public function testDeleteBlockedWhileReferenced(): void {
    $source = $this->field('del_source', ['storage' => 'stored', 'expression' => '{id} * 2']);
    $reader = $this->field('del_reader', ['expression' => '{' . $source['name'] . '} + 1']);
    $this->mustFail(fn() => DerivedField::delete(FALSE)->addWhere('id', '=', $source['id'])->execute(), $reader['name']);

    // Definitions compiled before rollup references reached the graph are
    // still caught through their dependency rows.
    $compiled = $reader['compiled'];
    $compiled['derived_refs'] = [];
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field SET compiled_sql = %1 WHERE id = %2', [
      1 => [json_encode($compiled), 'String'], 2 => [$reader['id'], 'Integer'],
    ]);
    Registry::flush(FALSE);
    $this->mustFail(fn() => DerivedField::delete(FALSE)->addWhere('id', '=', $source['id'])->execute(), 'is used by');

    // A disabled reader would break when re-enabled, so it counts too.
    DerivedField::update(FALSE)->addWhere('id', '=', $reader['id'])->addValue('is_active', FALSE)->execute();
    $this->mustFail(fn() => DerivedField::delete(FALSE)->addWhere('id', '=', $source['id'])->execute(), 'is used by');

    // Deleting the field and its readers together works, in either order.
    $deleted = DerivedField::delete(FALSE)->addWhere('id', 'IN', [$source['id'], $reader['id']])->addOrderBy('id')->execute();
    $this->assertSame(2, $deleted->count());
    $this->assertSame(0, DerivedField::get(FALSE)->addWhere('id', 'IN', [$source['id'], $reader['id']])->execute()->count());
  }

  public function testStoredNameCannotShadowRealField(): void {
    // Unprefixed on purpose: the name must collide with a real Contribution field.
    // field() tracks it for cleanup should the create ever succeed.
    $this->mustFail(fn() => $this->field('shadow', [
      'name' => 'source', 'entity' => 'Contribution', 'storage' => 'stored',
      'expression' => '"x"', 'return_type' => 'String',
    ]), 'already has a field named "source"');
  }

  public function testHiddenRecordDoesNotExposeStoredValue(): void {
    $contact = $this->contact();
    $field = $this->field('private', ['storage' => 'stored', 'expression' => '{id} + 42']);
    DerivedField::recompute(FALSE)->addWhere('id', '=', $field['id'])->setEntityIds([$contact])->execute();
    $listener = function ($event) use ($contact) {
      if ($event->entity === 'Contact') {
        $event->clauses['id'][] = '!= ' . $contact;
      }
    };
    \Civi::dispatcher()->addListener('hook_civicrm_selectWhereClause', $listener);
    try {
      $row = DerivedField::test(TRUE)->setId($field['id'])->setEntityIds([$contact])->execute()->first();
      $this->assertFalse($row['found']);
      $this->assertSame(NULL, $row['stored_value']);
      $this->mustFail(fn() => DerivedField::explainValue(TRUE)->setId($field['id'])->setEntityId($contact)->execute(), 'not visible');
    }
    finally {
      \Civi::dispatcher()->removeListener('hook_civicrm_selectWhereClause', $listener);
    }
  }

  public function testExplanationRespectsChildPermissions(): void {
    $contact = $this->contact();
    $visible = $this->gift($contact, 10, '2025-01-01');
    $hidden = $this->gift($contact, 90, '2025-01-01');
    $field = $this->field('visible_giving', ['type' => 'rollup', 'return_type' => 'Money', 'rollup_definition' => [
      'child' => 'Contribution', 'link' => 'contact_id', 'aggregate' => 'SUM', 'field' => 'total_amount',
    ]]);
    $listener = function ($event) use ($hidden) {
      if ($event->entity === 'Contribution') {
        $event->clauses['id'][] = '!= ' . $hidden;
      }
    };
    \Civi::dispatcher()->addListener('hook_civicrm_selectWhereClause', $listener);
    try {
      $row = DerivedField::explainValue(TRUE)->setId($field['id'])->setEntityId($contact)->execute()->first();
      $this->assertEquals(10, $row['value']);
      $this->assertSame([$visible], array_column($row['records'], 'id'));
    }
    finally {
      \Civi::dispatcher()->removeListener('hook_civicrm_selectWhereClause', $listener);
    }
  }

  public function testUpgradePreservesCustomFieldsAndRepairsMetadata(): void {
    $source = $this->field('source', ['entity' => 'Contribution', 'storage' => 'stored', 'return_type' => 'Money', 'expression' => '{total_amount}']);
    $target = $this->field('target', ['type' => 'rollup', 'storage' => 'stored', 'return_type' => 'Money', 'rollup_definition' => [
      'child' => 'Contribution', 'link' => 'contact_id', 'aggregate' => 'SUM', 'field' => $source['name'],
    ]]);
    $legacy = ['version' => 1, 'definition' => $target['rollup']];
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_derived_field SET compiled_sql = %1 WHERE id = %2', [
      1 => [json_encode($legacy), 'String'], 2 => [$target['id'], 'Integer'],
    ]);
    \Civi\DerivedFields\DefinitionMigration::rebuild([$source['id'], $target['id']]);
    $after = Registry::get($target['id']);
    $this->assertSame($target['custom_field_id'], $after['custom_field_id']);
    $this->assertSame([$source['id']], $after['compiled']['derived_refs']);
    $this->assertSame(1, (int) $after['needs_recompute']);
    $export = DerivedField::export(FALSE)->setIds([$target['id']])->execute()->first()['fields'][0];
    $this->assertArrayNotHasKey('api_paths', $export['rollup_definition']);
    $this->assertArrayNotHasKey('compiled_expression', $export['rollup_definition']);
  }

  public function testImportBatchQueuesInsteadOfRecomputing(): void {
    $contact = $this->contact();
    $total = $this->field('import_total', ['type' => 'rollup', 'storage' => 'stored', 'return_type' => 'Money', 'rollup_definition' => [
      'child' => 'Contribution', 'link' => 'contact_id', 'aggregate' => 'SUM', 'field' => 'total_amount',
    ]]);
    $importTask = new \CRM_Queue_Task([\CRM_Import_Parser::class, 'runJob'], []);
    $otherTask = new \CRM_Queue_Task(['CRM_Utils_String', 'munge'], []);
    $this->assertTrue(ChangeTracker::isImportTask($importTask));
    $this->assertFalse(ChangeTracker::isImportTask($otherTask));

    $previous = \Civi::settings()->get('derivedfields_import_mode');
    $explicit = \Civi::settings()->hasExplicit('derivedfields_import_mode');
    // The events CRM_Queue_Task::run() fires around every import batch.
    // Other listeners read the context's queue; an in-memory one is enough.
    $taskCtx = new \CRM_Queue_TaskContext();
    $taskCtx->queue = new \CRM_Queue_Queue_Memory(['name' => $this->prefix . '_import']);
    $start = function ($task) use ($taskCtx) {
      \Civi::dispatcher()->dispatch('civi.queue.runTask.start', \Civi\Core\Event\GenericHookEvent::create(['task' => $task, 'taskCtx' => $taskCtx]));
    };
    $finally = function ($task) use ($taskCtx) {
      \Civi::dispatcher()->dispatch('civi.queue.runTask.finally', \Civi\Core\Event\GenericHookEvent::create(['task' => $task, 'taskCtx' => $taskCtx]));
    };
    // prepare() defers on-change work; imports need it on.
    ChangeTracker::defer(FALSE);
    ChangeTracker::reset();
    try {
      \Civi::settings()->set('derivedfields_import_mode', 'immediate');
      $start($importTask);
      $this->assertFalse(ChangeTracker::isImporting(), 'Immediate mode handles imports like any edit');
      $finally($importTask);

      $start($otherTask);
      $this->assertFalse(ChangeTracker::isImporting(), 'Other queue tasks are not imports');
      $finally($otherTask);

      \Civi::settings()->set('derivedfields_import_mode', 'queue');
      $start($importTask);
      $this->assertTrue(ChangeTracker::isImporting());
      $this->gift($contact, 40, '2025-06-01');
      $finally($importTask);
      $this->assertFalse(ChangeTracker::isImporting());
    }
    finally {
      $this->restoreSetting('derivedfields_import_mode', $explicit, $previous);
      ChangeTracker::defer(TRUE);
      ChangeTracker::reset();
    }

    // Nothing recomputed during the import batch...
    $inline = \CRM_Core_DAO::singleValueQuery("SELECT COUNT(*) FROM civicrm_derived_field_run WHERE derived_field_id = %1 AND run_trigger = 'change'", [
      1 => [$total['id'], 'Integer'],
    ]);
    $this->assertEquals(0, $inline);
    $row = Contact::get(FALSE)->addSelect($total['api_name'])->addWhere('id', '=', $contact)->execute()->first();
    $this->assertSame(NULL, $row[$total['api_name']]);

    // ...the contact was queued for the scheduled job instead.
    $queued = [];
    $items = \CRM_Core_DAO::executeQuery('SELECT data FROM civicrm_queue_item WHERE queue_name = %1', [1 => [\Civi\DerivedFields\Util::QUEUE_NAME, 'String']]);
    while ($items->fetch()) {
      $data = unserialize($items->data, ['allowed_classes' => FALSE]);
      if (is_array($data) && (int) $data['field_id'] === $total['id'] && is_array($data['ids'])) {
        $queued = array_merge($queued, $data['ids']);
      }
    }
    $this->assertSame([$contact], array_values(array_unique(array_map('intval', $queued))));

    // Running the queued work gives the right value.
    \Civi\DerivedFields\Recomputer::run([$total['id'] => $queued], 'queue');
    $row = Contact::get(FALSE)->addSelect($total['api_name'])->addWhere('id', '=', $contact)->execute()->first();
    $this->assertEquals(40, $row[$total['api_name']]);
  }

  public function testChangeLogSwitchIsRestored(): void {
    $config = \CRM_Core_Config::singleton();
    $logging = $config->logging;
    $read = fn() => \CRM_Core_DAO::singleValueQuery('SELECT @civicrm_disable_logging');
    // Only the in-memory flag: no log tables or triggers are touched.
    $config->logging = TRUE;
    try {
      \CRM_Core_DAO::executeQuery('SET @civicrm_disable_logging = NULL');
      $this->assertEquals(1, \Civi\DerivedFields\Util::withoutChangeLog($read));
      $this->assertSame(NULL, $read());

      \CRM_Core_DAO::executeQuery('SET @civicrm_disable_logging = 1');
      \Civi\DerivedFields\Util::withoutChangeLog(fn() => NULL);
      $this->assertEquals(1, $read(), 'Logging already off stays off');

      \CRM_Core_DAO::executeQuery('SET @civicrm_disable_logging = 0');
      try {
        \Civi\DerivedFields\Util::withoutChangeLog(function () {
          throw new \RuntimeException('write failed');
        });
      }
      catch (\RuntimeException $e) {
      }
      $after = $read();
      $this->assertTrue($after !== NULL && (int) $after === 0, 'Restored after a failed write');

      $previous = \Civi::settings()->get('derivedfields_log_values');
      $explicit = \Civi::settings()->hasExplicit('derivedfields_log_values');
      \CRM_Core_DAO::executeQuery('SET @civicrm_disable_logging = NULL');
      try {
        \Civi::settings()->set('derivedfields_log_values', TRUE);
        $this->assertSame(NULL, \Civi\DerivedFields\Util::writeValues($read), 'Values are logged when the setting asks');
        \Civi::settings()->set('derivedfields_log_values', FALSE);
        $this->assertEquals(1, \Civi\DerivedFields\Util::writeValues($read));
      }
      finally {
        $this->restoreSetting('derivedfields_log_values', $explicit, $previous);
      }
    }
    finally {
      $config->logging = $logging;
      \CRM_Core_DAO::executeQuery('SET @civicrm_disable_logging = NULL');
    }
  }

  /**
   * Put a setting back: its earlier value if one was saved, else the default.
   */
  private function restoreSetting(string $key, bool $explicit, $value): void {
    if ($explicit) {
      \Civi::settings()->set($key, $value);
    }
    else {
      \Civi::settings()->revert($key);
    }
  }

}
