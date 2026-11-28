<?php

/**
 * DerivedField.Cron: APIv3 entry point for the scheduled job.
 *
 * A thin shim over APIv4 DerivedField.cron, because scheduled jobs call APIv3.
 *
 * @param array $params
 * @return array
 */
function civicrm_api3_derived_field_cron($params) {
  $result = \Civi\Api4\DerivedField::cron(FALSE)
    ->setTimeLimit((int) ($params['time_limit'] ?? 240))
    ->execute()
    ->first();
  return civicrm_api3_create_success([$result], $params, 'DerivedField', 'cron');
}

/**
 * @param array $spec
 */
function _civicrm_api3_derived_field_cron_spec(&$spec) {
  $spec['time_limit'] = [
    'title' => 'Time limit (seconds)',
    'description' => 'Stop starting new recomputes after this many seconds.',
    'type' => CRM_Utils_Type::T_INT,
    'api.default' => 240,
  ];
}
