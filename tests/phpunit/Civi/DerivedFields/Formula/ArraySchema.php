<?php

namespace Civi\DerivedFields\Formula;

/**
 * In-memory schema for compiler unit tests.
 */
class ArraySchema implements SchemaInterface {

  /**
   * @var array
   */
  private $fields;

  /**
   * @var array
   */
  private $derived;

  public function __construct(?array $fields = NULL, ?array $derived = NULL) {
    $this->fields = $fields ?? self::defaultFields();
    $this->derived = $derived ?? self::defaultDerived();
  }

  public function getField(string $entity, string $name): ?array {
    $field = $this->fields[$entity][$name] ?? NULL;
    if (!$field) {
      return NULL;
    }
    return $field + [
      'name' => $name,
      'fk_entity' => NULL,
      'has_options' => FALSE,
      'serialize' => FALSE,
      'label' => $name,
    ];
  }

  public function getDerivedField(string $entity, string $name): ?array {
    return $this->derived[$entity][$name] ?? NULL;
  }

  public function listFields(string $entity): array {
    $out = [];
    foreach ($this->fields[$entity] ?? [] as $name => $field) {
      $out[$name] = $field['label'] ?? $name;
    }
    foreach ($this->derived[$entity] ?? [] as $name => $def) {
      $out[$name] = $def['label'] ?? $name;
    }
    return $out;
  }

  public static function defaultFields(): array {
    $f = fn($type, $extra = []) => ['data_type' => $type] + $extra;
    return [
      'Contact' => [
        'id' => $f('Integer'),
        'display_name' => $f('String'),
        'first_name' => $f('String'),
        'last_name' => $f('String'),
        'contact_type' => $f('String', ['has_options' => TRUE]),
        'birth_date' => $f('Date'),
        'created_date' => $f('Timestamp'),
        'is_deceased' => $f('Boolean'),
        'employer_id' => $f('Integer', ['fk_entity' => 'Contact']),
        'address_primary' => $f('Integer', ['fk_entity' => 'Address']),
        'email_primary' => $f('Integer', ['fk_entity' => 'Email']),
        'Giving.Lifetime_Total' => $f('Money'),
        'Donor_Info.Tier' => $f('String', ['has_options' => TRUE]),
        'Donor_Info.Score' => $f('Integer'),
        'DerivedFields_Contact.last_gift_date' => $f('Date'),
      ],
      'Address' => [
        'id' => $f('Integer'),
        'city' => $f('String'),
        'postal_code' => $f('String'),
        'state_province_id' => $f('Integer', ['fk_entity' => 'StateProvince', 'has_options' => TRUE]),
        'contact_id' => $f('Integer', ['fk_entity' => 'Contact']),
      ],
      'StateProvince' => [
        'id' => $f('Integer'),
        'name' => $f('String'),
        'abbreviation' => $f('String'),
        'country_id' => $f('Integer', ['fk_entity' => 'Country']),
      ],
      'Country' => [
        'id' => $f('Integer'),
        'name' => $f('String'),
        'iso_code' => $f('String'),
      ],
      'Email' => [
        'id' => $f('Integer'),
        'email' => $f('String'),
        'contact_id' => $f('Integer', ['fk_entity' => 'Contact']),
      ],
      'Contribution' => [
        'id' => $f('Integer'),
        'contact_id' => $f('Integer', ['fk_entity' => 'Contact']),
        'total_amount' => $f('Money'),
        'fee_amount' => $f('Money'),
        'net_amount' => $f('Money'),
        'non_deductible_amount' => $f('Money'),
        'receive_date' => $f('Timestamp'),
        'financial_type_id' => $f('Integer', ['fk_entity' => 'FinancialType', 'has_options' => TRUE]),
        'contribution_status_id' => $f('Integer', ['has_options' => TRUE]),
        'campaign_id' => $f('Integer', ['fk_entity' => 'Campaign', 'has_options' => TRUE]),
        'source' => $f('String'),
        'is_test' => $f('Boolean'),
        'tags' => $f('Integer', ['serialize' => TRUE]),
      ],
      'FinancialType' => [
        'id' => $f('Integer'),
        'name' => $f('String'),
        'is_deductible' => $f('Boolean'),
      ],
      'Campaign' => [
        'id' => $f('Integer'),
        'title' => $f('String'),
        'parent_id' => $f('Integer', ['fk_entity' => 'Campaign']),
      ],
      'Membership' => [
        'id' => $f('Integer'),
        'contact_id' => $f('Integer', ['fk_entity' => 'Contact']),
        'start_date' => $f('Date'),
        'end_date' => $f('Date'),
        'join_date' => $f('Date'),
        'status_id' => $f('Integer', ['has_options' => TRUE]),
        'membership_type_id' => $f('Integer', ['has_options' => TRUE]),
      ],
    ];
  }

  public static function defaultDerived(): array {
    return [
      'Contact' => [
        'last_gift_date' => [
          'id' => 7,
          'name' => 'last_gift_date',
          'entity' => 'Contact',
          'storage' => 'stored',
          'api_name' => 'DerivedFields_Contact.last_gift_date',
          'return_type' => 'Date',
        ],
        'lifetime_total' => [
          'id' => 8,
          'name' => 'lifetime_total',
          'entity' => 'Contact',
          'storage' => 'virtual',
          'api_name' => 'lifetime_total',
          'return_type' => 'Money',
        ],
        'days_since_gift' => [
          'id' => 9,
          'name' => 'days_since_gift',
          'entity' => 'Contact',
          'storage' => 'virtual',
          'api_name' => 'days_since_gift',
          'return_type' => 'Integer',
          'time_relative' => TRUE,
        ],
      ],
    ];
  }

}
