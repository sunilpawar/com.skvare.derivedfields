<?php
use CRM_Derivedfields_ExtensionUtil as E;

return [
  'title' => E::ts('Derived Fields: Formula Guide'),
  'description' => E::ts('How to write formula fields, with examples and every function.'),
  'icon' => 'fa-book',
  'requires' => ['crmDerivedfields'],
  'server_route' => 'civicrm/admin/derivedfields/guide',
  'permission' => ['administer derivedfields'],
];
