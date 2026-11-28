<?php
use CRM_Derivedfields_ExtensionUtil as E;

return [
  'name' => 'DerivedFieldRun',
  'table' => 'civicrm_derived_field_run',
  'class' => 'CRM_Derivedfields_DAO_DerivedFieldRun',
  'getInfo' => fn() => [
    'title' => E::ts('Derived Field Run'),
    'title_plural' => E::ts('Derived Field Runs'),
    'description' => E::ts('Log of stored-field recomputes.'),
    'log' => FALSE,
    'add' => '1.0',
  ],
  'getIndices' => fn() => [
    'index_field_started' => [
      'fields' => [
        'derived_field_id' => TRUE,
        'started' => TRUE,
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
    'run_trigger' => [
      'title' => E::ts('Trigger'),
      'sql_type' => 'varchar(16)',
      'input_type' => 'Select',
      'required' => TRUE,
      'description' => E::ts('What started the run (save, change, cron, manual, queue).'),
      'pseudoconstant' => [
        'callback' => ['CRM_Derivedfields_BAO_DerivedFieldRun', 'triggerOptions'],
      ],
    ],
    'scope' => [
      'title' => E::ts('Scope'),
      'sql_type' => 'varchar(16)',
      'input_type' => 'Select',
      'required' => TRUE,
      'default' => 'full',
      'pseudoconstant' => [
        'callback' => ['CRM_Derivedfields_BAO_DerivedFieldRun', 'scopeOptions'],
      ],
    ],
    'records_requested' => [
      'title' => E::ts('Records Requested'),
      'sql_type' => 'int unsigned',
      'input_type' => 'Number',
      'description' => E::ts('Number of record IDs passed in for a partial run.'),
    ],
    'started' => [
      'title' => E::ts('Started'),
      'sql_type' => 'datetime',
      'input_type' => 'Select Date',
      'required' => TRUE,
    ],
    'finished' => [
      'title' => E::ts('Finished'),
      'sql_type' => 'datetime',
      'input_type' => 'Select Date',
    ],
    'rows_affected' => [
      'title' => E::ts('Rows Changed'),
      'sql_type' => 'int unsigned',
      'input_type' => 'Number',
      'default' => 0,
    ],
    'status' => [
      'title' => E::ts('Status'),
      'sql_type' => 'varchar(16)',
      'input_type' => 'Select',
      'required' => TRUE,
      'default' => 'running',
      'pseudoconstant' => [
        'callback' => ['CRM_Derivedfields_BAO_DerivedFieldRun', 'statusOptions'],
      ],
    ],
    'error' => [
      'title' => E::ts('Error'),
      'sql_type' => 'text',
      'input_type' => 'TextArea',
    ],
  ],
];
