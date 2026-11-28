<?php
use CRM_Derivedfields_ExtensionUtil as E;

return [
  'title' => E::ts('Derived Field'),
  'description' => E::ts('Create or edit a derived field.'),
  'icon' => 'fa-calculator',
  'requires' => ['crmDerivedfields'],
  'server_route' => 'civicrm/admin/derivedfields/edit',
  'permission' => ['administer derivedfields'],
];
