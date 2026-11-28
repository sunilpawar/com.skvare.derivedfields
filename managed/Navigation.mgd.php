<?php
use CRM_Derivedfields_ExtensionUtil as E;

return [
  [
    'name' => 'Navigation_DerivedFields',
    'entity' => 'Navigation',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'label' => E::ts('Derived Fields'),
        'name' => 'derived_fields',
        'url' => 'civicrm/admin/derivedfields',
        'icon' => 'crm-i fa-calculator',
        'permission' => ['administer derivedfields', 'view derivedfields runs'],
        'permission_operator' => 'OR',
        'parent_id.name' => 'Customize Data and Screens',
        'is_active' => TRUE,
        'has_separator' => 0,
        'weight' => 25,
      ],
      'match' => ['name', 'domain_id'],
    ],
  ],
];
