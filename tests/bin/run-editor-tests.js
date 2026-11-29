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
