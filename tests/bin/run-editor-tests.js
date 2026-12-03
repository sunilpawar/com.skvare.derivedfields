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
