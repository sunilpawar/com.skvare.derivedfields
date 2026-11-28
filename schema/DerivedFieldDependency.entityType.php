<?php
use CRM_Derivedfields_ExtensionUtil as E;

return [
  'name' => 'DerivedFieldDependency',
  'table' => 'civicrm_derived_field_dependency',
  'class' => 'CRM_Derivedfields_DAO_DerivedFieldDependency',
  'getInfo' => fn() => [
    'title' => E::ts('Derived Field Dependency'),
    'title_plural' => E::ts('Derived Field Dependencies'),
    'description' => E::ts('Which source fields each derived field reads. Maintained automatically on save.'),
    'log' => FALSE,
    'add' => '1.0',
  ],
  'getIndices' => fn() => [
    'index_source_entity' => [
      'fields' => [
        'source_entity' => TRUE,
      ],
      'add' => '1.0',
    ],
  ],
  'getFields' => fn() => [
    'id' => [
      'title' => E::ts('ID'),
      'sql_type' => 'int unsigned',
      'input_type' => 'Number',
      'required' => TRUE,
      'primary_key' => TRUE,
      'auto_increment' => TRUE,
    ],
    'derived_field_id' => [
      'title' => E::ts('Derived Field ID'),
      'sql_type' => 'int unsigned',
      'input_type' => 'EntityRef',
      'required' => TRUE,
      'entity_reference' => [
        'entity' => 'DerivedField',
        'key' => 'id',
        'on_delete' => 'CASCADE',
      ],
    ],
    'source_entity' => [
      'title' => E::ts('Source Entity'),
      'sql_type' => 'varchar(64)',
      'input_type' => 'Text',
      'required' => TRUE,
      'description' => E::ts('Entity whose changes affect the derived field.'),
    ],
    'source_field' => [
      'title' => E::ts('Source Field'),
      'sql_type' => 'varchar(255)',
      'input_type' => 'Text',
      'required' => TRUE,
    ],
    'via_path' => [
      'title' => E::ts('Via Path'),
      'sql_type' => 'varchar(255)',
      'input_type' => 'Text',
      'required' => TRUE,
      'default' => '',
      'description' => E::ts('API4 path from the derived field\'s entity (formula) or from the rollup child entity (rollup) to the source record. Empty for the record itself.'),
    ],
  ],
];
