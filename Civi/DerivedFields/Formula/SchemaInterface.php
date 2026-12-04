<?php

namespace Civi\DerivedFields\Formula;

/**
 * Field metadata source for the resolver.
 *
 * The production implementation reads API4 getFields; tests use an array.
 */
interface SchemaInterface {

  /**
   * Look up one field of an entity by its API4 name.
   *
   * @param string $entity
   * @param string $name
   *   API4 field name, e.g. 'total_amount' or 'Donor_Info.Tier'.
   *
   * @return array|null
   *   Keys: name, data_type, fk_entity (or NULL), has_options (bool),
   *   serialize (bool), label.
   */
  public function getField(string $entity, string $name): ?array;

  /**
   * Look up a derived field defined on an entity.
   *
   * @return array|null
   *   Keys: id, name, entity, storage ('virtual'|'stored'), api_name (the
   *   path to read it through API4), return_type.
   */
  public function getDerivedField(string $entity, string $name): ?array;

  /**
   * Names and labels of an entity's fields and derived fields, used for
   * "did you mean" suggestions.
   *
   * @return array
   *   name => label
   */
  public function listFields(string $entity): array;

}
