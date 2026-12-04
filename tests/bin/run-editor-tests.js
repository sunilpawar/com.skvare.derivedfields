#!/usr/bin/env node
'use strict';

// Exercise the editor's comparison without needing an Angular/browser runtime.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
let component;
vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../ang/crmDerivedfields/editor.component.js'), 'utf8'), {
  angular: {module: () => ({component: (name, definition) => { component = definition; }})},
  CRM: {ts: () => text => text, $: {}, _: {}}
});
const editor = {};
component.controller.call(editor, {}, {}, {}, {}, null, null, {meta: {}});
const cases = [
  ['Money', 1155.0, '1155.00', true],
  ['Money', 1155.01, '1155.00', false],
  ['Float', 1.5, '1.500', true],
  ['Integer', 42, '42', true],
  ['Boolean', false, '0', true],
  ['Boolean', true, '1', true],
  ['Money', null, null, true],
  ['Money', null, '0', false],
  ['Money', 0, null, false],
  ['Money', '', 0, false],
  ['Money', ' ', 0, false],
  ['String', '001', '1', false],
  ['String', 1155, '1155.00', false],
  ['String', '', null, false],
  ['String', 'same', 'same', true],
  ['Date', '2025-01-01', '2025-01-02', false]
];
for (const [return_type, stored_value, value, expected] of cases) {
  assert.equal(editor.valuesMatch({return_type, stored_value, value}), expected, JSON.stringify({return_type, stored_value, value}));
}
console.log(`${cases.length} editor comparison checks passed`);

// CiviCRM's CRM._ is lodash-compat 3.0.x. Lodash 4 additions throw at
// runtime there (e.g. _.uniqBy left the rollup child list empty).
const LODASH4_ONLY = ['uniqBy', 'sortedUniq', 'sortedUniqBy', 'flatMap', 'flatMapDeep', 'keyBy', 'sumBy', 'meanBy', 'maxBy', 'minBy',
  'differenceBy', 'differenceWith', 'intersectionBy', 'intersectionWith', 'unionBy', 'unionWith', 'xorBy', 'xorWith', 'pullAll', 'pullAllBy',
  'isNil', 'castArray', 'defaultTo', 'fromPairs', 'toPairs', 'toPairsIn', 'nth', 'invertBy', 'orderBy', 'conformsTo', 'stubTrue', 'stubFalse'];
const angDir = path.join(__dirname, '../../ang');
const jsFiles = [];
(function collect(dir) {
  for (const entry of fs.readdirSync(dir, {withFileTypes: true})) {
    const full = path.join(dir, entry.name);
    if (entry.isDirectory()) collect(full);
    else if (entry.name.endsWith('.js')) jsFiles.push(full);
  }
})(angDir);
const lodashProblems = [];
for (const file of jsFiles) {
  for (const [, fn] of fs.readFileSync(file, 'utf8').matchAll(/\b_\.([A-Za-z]+)\b/g)) {
    if (LODASH4_ONLY.includes(fn)) lodashProblems.push(`${path.relative(angDir, file)}: _.${fn}`);
  }
}
assert.deepEqual(lodashProblems, [], 'lodash 4-only functions are not available in CRM._ (lodash 3)');
console.log(`${jsFiles.length} Angular files use only lodash 3 functions`);

// Formula editor helpers (ang/crmDerivedfields/formulaHelpers.js), run with
// CiviCRM's own lodash-compat 3 when it can be found.
function findLodashCompat() {
  const candidates = [];
  if (process.env.CIVICRM_ROOT) candidates.push(process.env.CIVICRM_ROOT);
  for (let dir = path.resolve(__dirname, '../..'); dir !== path.dirname(dir); dir = path.dirname(dir)) {
    candidates.push(path.join(dir, 'civicrm'), path.join(dir, 'all/modules/civicrm'), path.join(dir, 'sites/all/modules/civicrm'),
      path.join(dir, 'vendor/civicrm/civicrm-core'), path.join(dir, 'core'));
  }
  return candidates.map(root => path.join(root, 'bower_components/lodash-compat/lodash.js')).find(file => fs.existsSync(file));
}
const lodashFile = findLodashCompat();
if (!lodashFile) {
  console.log('Skipped formula helper checks: set CIVICRM_ROOT to find bower_components/lodash-compat');
}
else {
  const lodashContext = {};
  vm.runInNewContext(fs.readFileSync(lodashFile, 'utf8'), lodashContext);
  let factory;
  vm.runInNewContext(fs.readFileSync(path.join(__dirname, '../../ang/crmDerivedfields/formulaHelpers.js'), 'utf8'), {
    angular: {module: () => ({factory: (name, fn) => { factory = fn; }})},
    CRM: {$: {}, _: lodashContext._}
  });
  const f = factory();
  let checks = 0;
  // Values made in the sandbox have its own Object prototype; compare as JSON.
  const eq = (actual, expected, label) => { assert.deepEqual(JSON.parse(JSON.stringify(actual === undefined ? null : actual)), expected, label); checks++; };
  const at = (text) => f.functionContext(text, text.length);

  eq(at('IF({total_amount} > 1, '), {name: 'IF', arg: 1}, 'second IF argument');
  eq(at('IF("a, (b", '), {name: 'IF', arg: 1}, 'commas and parentheses in text are ignored');
  eq(at('IF("a, '), {name: 'IF', arg: 0}, 'caret inside text');
  eq(at('IF(AND({a} = 1, '), {name: 'AND', arg: 1}, 'innermost call');
  eq(at('IF((1 + 2) * 3, 4, '), {name: 'IF', arg: 2}, 'grouping parentheses');
  eq(at('round ( '), {name: 'ROUND', arg: 0}, 'lower case and spaces');
  eq(at('ROUND(1) + '), null, 'after the call');
  eq(at('(1 + '), null, 'grouping only');
  eq(at('IF({stat'), null, 'typing a field reference');
  eq(at('IF({a,b}, '), {name: 'IF', arg: 1}, 'commas in braces are ignored');

  eq(f.signatureArgs('IF(condition, value_if_true, [value_if_false])'), ['condition', 'value_if_true', '[value_if_false]'], 'IF args');
  eq(f.signatureArgs('CASE(expression, value1, result1, [value2, result2, ...], [else_result])'),
    ['expression', 'value1', 'result1', '[value2, result2, ...]', '[else_result]'], 'bracketed groups stay together');
  eq(f.signatureArgs('TODAY()'), [], 'no args');

  const andFn = {name: 'AND', signature: 'AND(condition1, condition2, ...)'};
  const current = (r) => r.parts.filter(p => p.current).map(p => p.text);
  eq(current(f.signatureParts(andFn, 0)), ['condition1'], 'AND first');
  eq(current(f.signatureParts(andFn, 5)), ['...'], 'extra AND args map to ...');
  eq(f.signatureParts(andFn, 5).tooMany, false, 'AND takes any number');
  const ifFn = {name: 'IF', signature: 'IF(condition, value_if_true, [value_if_false])'};
  eq(f.signatureParts(ifFn, 3).tooMany, true, 'a fourth IF argument is too many');
  eq(f.signatureParts(ifFn, 1).parts.map(p => p.text).join(''), 'IF(condition, value_if_true, [value_if_false])', 'parts join to the signature');

  eq(f.valueContext('AND({status_id:name} = "Sch'), {path: 'status_id', suffix: 'name', partial: 'Sch', start: 23}, 'partial quoted value');
  eq(f.valueContext('{contact_id.contact_type:label} != '), {path: 'contact_id.contact_type', suffix: 'label', partial: '', start: 35}, 'after !=');
  eq(f.valueContext('{status_id}='), {path: 'status_id', suffix: null, partial: '', start: 12}, 'no suffix, no spaces');
  eq(f.valueContext('{status_id:name} = "Done" '), null, 'value already closed');
  eq(f.valueContext('{total_amount} + '), null, 'not a comparison');

  eq(f.quote('say "hi" \\o/'), '"say \\"hi\\" \\\\o/"', 'quote escapes');
  eq(f.optionLiteral({id: 3, name: 'Completed', label: 'Done'}, null), '3', 'numeric ID');
  eq(f.optionLiteral({id: '3', name: 'Completed'}, null), '3', 'numeric ID as text');
  eq(f.optionLiteral({id: 'Individual', name: 'Individual'}, null), '"Individual"', 'text ID');
  eq(f.optionLiteral({id: 3, name: 'Completed', label: 'Done'}, 'label'), '"Done"', 'label');

  const status = {name: 'status_id', label: 'Activity Status', data_type: 'Integer', options: [{id: 1, name: 'Scheduled', label: 'Scheduled'}, {id: 2, name: 'Completed', label: 'Completed'}, {id: 3, name: 'Cancelled', label: 'Cancelled'}]};
  const ex = f.exampleFields([
    {name: 'id', data_type: 'Integer'},
    {name: 'activity_type_id', data_type: 'Integer', options: [{id: 1, name: 'Meeting', label: 'Meeting'}, {id: 2, name: 'Phone Call', label: 'Phone Call'}]},
    status,
    {name: 'subject', data_type: 'String'},
    {name: 'activity_date_time', data_type: 'Timestamp'},
    {name: 'duration', data_type: 'Integer'},
    {name: 'phone_id', data_type: 'Integer', fk_entity: 'Phone'},
    {name: 'parent_id', data_type: 'Integer', fk_entity: 'Activity'},
    {name: 'source_contact_id', data_type: 'Integer', fk_entity: 'Contact'},
    {name: 'Files.Upload', type: 'Custom', data_type: 'Integer', fk_entity: 'File', input_type: 'File'},
    {name: 'is_test', data_type: 'Boolean'},
    {name: 'Extra.Notes', type: 'Custom', data_type: 'String'},
    {name: 'days_overdue', derived: true, data_type: 'Integer'}
  ]);
  eq(ex.option.name, 'status_id', 'status_id is preferred');
  eq(ex.optionValues.map(o => o.name), ['Scheduled', 'Completed'], 'first two options');
  eq(ex.text.name, 'subject', 'text');
  eq(ex.number.name, 'duration', 'number');
  eq(ex.date.name, 'activity_date_time', 'date');
  eq(ex.bool.name, 'is_test', 'yes/no');
  eq(ex.link.path, 'source_contact_id.display_name', 'preferred link');
  eq(f.exampleFields([{name: 'parent_id', fk_entity: 'Activity'}, {name: 'phone_id', fk_entity: 'Phone'}]).link.path, 'phone_id.phone', 'first link with a readable field');
  eq(f.exampleFields([{name: 'parent_id', fk_entity: 'Activity'}]).link, null, 'no useful link');
  eq(ex.custom.name, 'Extra.Notes', 'custom field with a value, not a file');
  eq(ex.derived.name, 'days_overdue', 'derived');
  const none = f.exampleFields([{name: 'id', data_type: 'Integer'}]);
  eq([none.option, none.text, none.number, none.date, none.link, none.optionValues], [null, null, null, null, null, []], 'nothing to show');
  console.log(`${checks} formula helper checks passed (lodash ${lodashContext._.VERSION})`);
}
