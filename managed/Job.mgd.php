<?php
use CRM_Derivedfields_ExtensionUtil as E;

// Drains the recompute queue on every cron run; heavier scheduled
// recomputes are paced internally by the interval settings.
return [
  [
    'name' => 'Job_DerivedFields_Cron',
    'entity' => 'Job',
    'cleanup' => 'always',
    'update' => 'unmodified',
    'params' => [
      'version' => 4,
      'values' => [
        'name' => E::ts('Derived Fields: recompute stored values'),
        'description' => E::ts('Processes queued recomputes, recomputes time-relative fields hourly and all stored fields daily (configurable in Derived Fields settings).'),
        'run_frequency' => 'Always',
        'api_entity' => 'DerivedField',
        'api_action' => 'cron',
        'parameters' => 'time_limit=240',
        'is_active' => TRUE,
      ],
      'match' => ['api_entity', 'api_action'],
    ],
  ],
];
