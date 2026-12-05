<?php
use CRM_Derivedfields_ExtensionUtil as E;

// Admin list of derived fields and the recompute log.
if (!CRM_Extension_System::singleton()->getMapper()->isActiveModule('search_kit')) {
  return [];
}

$link = fn(array $props) => $props + [
  'path' => '',
  'task' => '',
  'entity' => '',
  'action' => '',
  'join' => '',
  'target' => '',
  'style' => 'default',
  'condition' => [],
];
$column = fn(string $key, string $label, array $extra = []) => $extra + [
  'type' => 'field',
  'key' => $key,
  'label' => $label,
  'sortable' => TRUE,
];

return [
  [
    'name' => 'SavedSearch_DerivedFields_List',
    'entity' => 'SavedSearch',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'DerivedFields_List',
        'label' => E::ts('Derived Fields'),
        'api_entity' => 'DerivedField',
        'api_params' => [
          'version' => 4,
          'select' => [
            'id',
            'label',
            'name',
            'entity:label',
            'type:label',
            'storage:label',
            'return_type:label',
            'is_time_relative',
            'is_active',
            'needs_recompute',
            'last_run_date',
            'last_run_status:label',
            'last_run_rows',
            'storage',
          ],
          'orderBy' => [],
          'where' => [],
          'groupBy' => [],
          'join' => [],
          'having' => [],
        ],
      ],
      'match' => ['name'],
    ],
  ],
  [
    'name' => 'SavedSearch_DerivedFields_List_Table',
    'entity' => 'SearchDisplay',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'DerivedFields_List_Table',
        'label' => E::ts('Derived Fields'),
        'saved_search_id.name' => 'DerivedFields_List',
        'type' => 'table',
        'settings' => [
          'description' => NULL,
          'sort' => [['entity:label', 'ASC'], ['label', 'ASC']],
          'limit' => 50,
          'pager' => ['show_count' => TRUE, 'expose_limit' => TRUE, 'hide_single' => TRUE],
          'placeholder' => 5,
          'actions' => TRUE,
          'classes' => ['table', 'table-striped'],
          'headerCount' => TRUE,
          'cssRules' => [['disabled', 'is_active', '=', FALSE]],
          'columns' => [
            $column('label', E::ts('Label'), [
              'link' => $link(['path' => 'civicrm/admin/derivedfields/edit#?id=[id]']),
              'title' => E::ts('Edit'),
            ]),
            $column('name', E::ts('Machine Name')),
            $column('entity:label', E::ts('Entity')),
            $column('type:label', E::ts('Type')),
            $column('storage:label', E::ts('Storage')),
            $column('return_type:label', E::ts('Returns')),
            $column('is_time_relative', E::ts('Time Relative')),
            $column('last_run_date', E::ts('Last Run')),
            $column('last_run_status:label', E::ts('Status'), [
              'cssRules' => [
                ['bg-danger', 'last_run_status:name', '=', 'error'],
                ['bg-warning', 'last_run_status:name', '=', 'partial'],
                ['bg-success', 'last_run_status:name', '=', 'success'],
              ],
            ]),
            $column('last_run_rows', E::ts('Rows Changed')),
            $column('needs_recompute', E::ts('Needs Recompute')),
            $column('is_active', E::ts('Enabled'), ['editable' => TRUE]),
            [
              'type' => 'buttons',
              'alignment' => 'text-right',
              'size' => 'btn-xs',
              'links' => [
                $link([
                  'path' => 'civicrm/admin/derivedfields/edit#?id=[id]',
                  'icon' => 'fa-pencil',
                  'text' => E::ts('Edit'),
                ]),
                $link([
                  'task' => 'recompute',
                  'entity' => 'DerivedField',
                  'target' => 'crm-popup',
                  'icon' => 'fa-refresh',
                  'text' => E::ts('Recompute'),
                  'condition' => ['storage', '=', 'stored'],
                ]),
                $link([
                  'path' => 'civicrm/admin/derivedfields/runs#?derived_field_id=[id]',
                  'icon' => 'fa-history',
                  'text' => E::ts('Runs'),
                  'condition' => ['storage', '=', 'stored'],
                ]),
                $link([
                  'task' => 'delete',
                  'entity' => 'DerivedField',
                  'target' => 'crm-popup',
                  'icon' => 'fa-trash',
                  'text' => E::ts('Delete'),
                  'style' => 'danger',
                ]),
              ],
            ],
          ],
          'toolbar' => [
            $link([
              'path' => 'civicrm/admin/derivedfields/edit',
              'text' => E::ts('New Derived Field'),
              'icon' => 'fa-plus',
              'style' => 'primary',
            ]),
            $link([
              'path' => 'civicrm/admin/derivedfields/tools',
              'text' => E::ts('Import / Export'),
              'icon' => 'fa-exchange',
            ]),
            $link([
              'path' => 'civicrm/admin/derivedfields/guide',
              'text' => E::ts('Formula Guide'),
              'icon' => 'fa-book',
            ]),
            $link([
              'path' => 'civicrm/admin/derivedfields/runs',
              'text' => E::ts('Run Log'),
              'icon' => 'fa-history',
            ]),
            $link([
              'path' => 'civicrm/admin/setting/derivedfields',
              'text' => E::ts('Settings'),
              'icon' => 'fa-cog',
            ]),
          ],
        ],
      ],
      'match' => ['saved_search_id', 'name'],
    ],
  ],
  [
    'name' => 'SavedSearch_DerivedFields_Runs',
    'entity' => 'SavedSearch',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'DerivedFields_Runs',
        'label' => E::ts('Derived Field Runs'),
        'api_entity' => 'DerivedFieldRun',
        'api_params' => [
          'version' => 4,
          'select' => [
            'id',
            'derived_field_id.label',
            'derived_field_id.entity:label',
            'run_trigger:label',
            'scope:label',
            'records_requested',
            'started',
            'finished',
            'rows_affected',
            'status:label',
            'error',
            'derived_field_id',
          ],
          'orderBy' => [],
          'where' => [],
          'groupBy' => [],
          'join' => [],
          'having' => [],
        ],
      ],
      'match' => ['name'],
    ],
  ],
  [
    'name' => 'SavedSearch_DerivedFields_Runs_Table',
    'entity' => 'SearchDisplay',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => 'DerivedFields_Runs_Table',
        'label' => E::ts('Derived Field Runs'),
        'saved_search_id.name' => 'DerivedFields_Runs',
        'type' => 'table',
        'settings' => [
          'description' => NULL,
          'sort' => [['started', 'DESC']],
          'limit' => 50,
          'pager' => ['show_count' => TRUE, 'expose_limit' => TRUE],
          'placeholder' => 5,
          'actions' => FALSE,
          'classes' => ['table', 'table-striped'],
          'cssRules' => [
            ['bg-danger', 'status:name', '=', 'error'],
            ['bg-warning', 'status:name', '=', 'partial'],
          ],
          'columns' => [
            $column('derived_field_id.label', E::ts('Field'), [
              'link' => $link(['path' => 'civicrm/admin/derivedfields/edit#?id=[derived_field_id]']),
            ]),
            $column('derived_field_id.entity:label', E::ts('Entity')),
            $column('run_trigger:label', E::ts('Trigger')),
            $column('scope:label', E::ts('Scope')),
            $column('records_requested', E::ts('Records Requested')),
            $column('started', E::ts('Started')),
            $column('finished', E::ts('Finished')),
            $column('rows_affected', E::ts('Rows Changed')),
            $column('status:label', E::ts('Status')),
            $column('error', E::ts('Error')),
          ],
        ],
      ],
      'match' => ['saved_search_id', 'name'],
    ],
  ],
];
