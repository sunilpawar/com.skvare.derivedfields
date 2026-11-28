<?php
use CRM_Derivedfields_ExtensionUtil as E;

return [
  'type' => 'search',
  'title' => E::ts('Derived Field Runs'),
  'description' => E::ts('Log of stored derived field recomputes.'),
  'icon' => 'fa-history',
  'server_route' => 'civicrm/admin/derivedfields/runs',
  'permission' => ['administer derivedfields', 'view derivedfields runs'],
  'permission_operator' => 'OR',
];
