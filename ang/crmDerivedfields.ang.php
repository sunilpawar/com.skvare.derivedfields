<?php
// Admin UI for Derived Fields: formula editor, rollup builder, import/export.
// Loaded by the Afform pages in this directory (see "requires" in *.aff.php).
return [
  'js' => [
    'ang/crmDerivedfields.js',
    'ang/crmDerivedfields/*.js',
  ],
  'css' => [
    'css/crmDerivedfields.css',
  ],
  'partials' => [
    'ang/crmDerivedfields',
  ],
  'requires' => ['crmUi', 'crmUtil', 'api4'],
  'settingsFactory' => ['Civi\DerivedFields\Ui', 'settings'],
  'permissions' => ['administer derivedfields'],
  'exports' => [
    'crm-derivedfields-editor' => 'E',
    'crm-derivedfields-tools' => 'E',
    'crm-derivedfields-guide' => 'E',
  ],
];
