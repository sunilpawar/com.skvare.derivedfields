<?php
use CRM_Derivedfields_ExtensionUtil as E;

return [
  'type' => 'search',
  'title' => E::ts('Derived Fields'),
  'description' => E::ts('Formula and rollup fields defined with the Derived Fields extension.'),
  'icon' => 'fa-calculator',
  'server_route' => 'civicrm/admin/derivedfields',
  'permission' => ['administer derivedfields', 'view derivedfields runs'],
  'permission_operator' => 'OR',
];
