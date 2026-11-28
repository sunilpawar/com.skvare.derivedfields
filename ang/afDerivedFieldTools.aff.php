<?php
use CRM_Derivedfields_ExtensionUtil as E;

return [
  'title' => E::ts('Derived Fields: Import / Export'),
  'description' => E::ts('Export and import derived field definitions, install starter packs, and run recomputes.'),
  'icon' => 'fa-exchange',
  'requires' => ['crmDerivedfields'],
  'server_route' => 'civicrm/admin/derivedfields/tools',
  'permission' => ['administer derivedfields'],
];
