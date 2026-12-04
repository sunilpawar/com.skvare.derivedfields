<?php

namespace Civi\DerivedFields\Formula;

/**
 * Resolves `{reference}` paths against entity metadata.
 *
 * A path walks foreign keys from the base entity, e.g. on Contribution
 * `contact_id.address_primary.city` hops Contribution -> Contact -> Address.
 * Custom fields keep their `Group.field` form and may appear at any level.
 * A derived field may be referenced by its name on the entity it belongs to.
 */
class Resolver {

  const MAX_DEPTH = 5;

  const MAX_JOINS = 10;

  /**
   * @var SchemaInterface
   */
  private $schema;

  /**
   * @var int
   */
  private $maxDepth;

  /**
   * @var int
   */
  private $maxJoins;

  /**
   * Join prefixes used so far, for the unique-join limit.
   *
   * @var array
   */
  private $joins = [];

  public function __construct(SchemaInterface $schema, int $maxDepth = self::MAX_DEPTH, int $maxJoins = self::MAX_JOINS) {
    $this->schema = $schema;
    $this->maxDepth = $maxDepth;
    $this->maxJoins = $maxJoins;
  }

  public function getSchema(): SchemaInterface {
    return $this->schema;
  }

  /**
   * Resolve a path relative to an entity.
   *
   * @param string $entity
   *   Base entity, e.g. 'Contribution'.
   * @param string $ref
   *   Path as written, without braces or :suffix.
   * @param \Civi\DerivedFields\Formula\Node|null $node
   *   For error positions.
   *
   * @return array
   *   - path: API4 path to read the value (derived fields mapped to their
   *     custom field when stored)
   *   - type: formula data type
   *   - entity: entity the leaf field belongs to
   *   - field: leaf field metadata
   *   - hops: list of ['entity' => E, 'field' => fkFieldName, 'via' => prefix]
   *   - derived: derived-field info when the leaf is a derived field
   *
   * @throws FormulaException
   */
  public function resolve(string $entity, string $ref, ?Node $node = NULL): array {
    $segments = explode('.', $ref);
    $current = $entity;
    $hops = [];
    $apiParts = [];
    $i = 0;
    $n = count($segments);
    while ($i < $n) {
      $remaining = $n - $i;

      // A derived field referenced by name.
      if ($remaining === 1) {
        $derived = $this->schema->getDerivedField($current, $segments[$i]);
        if ($derived) {
          $apiParts[] = $derived['api_name'];
          return $this->result($entity, $current, $hops, $apiParts, [
            'name' => $derived['api_name'],
            'data_type' => $derived['return_type'],
            'fk_entity' => NULL,
            'has_options' => FALSE,
            'serialize' => FALSE,
            'label' => $derived['label'] ?? $derived['name'],
          ], $derived);
        }
      }

      // Longest match first: custom fields are "Group.field".
      $field = NULL;
      $len = 0;
      for ($try = min(2, $remaining); $try >= 1; $try--) {
        $name = implode('.', array_slice($segments, $i, $try));
        $field = $this->schema->getField($current, $name);
        if ($field) {
          $len = $try;
          break;
        }
      }
      if (!$field) {
        $where = ($current === $entity) ? $entity : "$current (via " . implode('.', $apiParts) . ")";
        throw FormulaException::at("Unknown field '" . $segments[$i] . "' on $where", $node)
          ->withHint($this->unknownFieldHint($current, $segments[$i], array_slice($segments, 0, $i)));
      }
      $i += $len;
      $apiParts[] = $field['name'];

      if ($i < $n) {
        if (empty($field['fk_entity'])) {
          throw FormulaException::at("'" . $field['name'] . "' on $current is not a link to another record, so '" . implode('.', array_slice($segments, $i)) . "' cannot follow it", $node)
            ->withHint('Only link fields (shown with a link icon in Insert field) can be followed by a dot, e.g. {contact_id.display_name}.');
        }
        $via = implode('.', $apiParts);
        $hops[] = ['entity' => $current, 'field' => $field['name'], 'via' => $via, 'target' => $field['fk_entity']];
        if (count($hops) > $this->maxDepth) {
          throw FormulaException::at(sprintf('Too many levels of links in {%s} (maximum %d).', $ref, $this->maxDepth), $node);
        }
        $this->joins[$via] = TRUE;
        if (count($this->joins) > $this->maxJoins) {
          throw FormulaException::at(sprintf('Too many different linked records (maximum %d per formula).', $this->maxJoins), $node);
        }
        $current = $field['fk_entity'];
      }
    }
    return $this->result($entity, $current, $hops, $apiParts, $field, NULL);
  }

  /**
   * "Did you mean" for an unknown field.
   */
  private function unknownFieldHint(string $entity, string $name, array $prefix): string {
    $close = Suggest::closest($name, $this->schema->listFields($entity));
    $path = $prefix ? implode('.', $prefix) . '.' : '';
    $browse = "Insert field lists the fields of $entity.";
    if (!$close) {
      return "Use the API name, not the label. $browse";
    }
    return 'Did you mean ' . Suggest::orList(array_map(fn($c) => '{' . $path . $c . '}', $close)) . "? $browse";
  }

  private function result(string $baseEntity, string $leafEntity, array $hops, array $apiParts, array $field, ?array $derived): array {
    return [
      'path' => implode('.', $apiParts),
      'type' => Type::fromDataType($field['data_type'] ?? NULL, !empty($field['serialize'])),
      'entity' => $leafEntity,
      'base_entity' => $baseEntity,
      'field' => $field,
      'hops' => $hops,
      'via' => $hops ? end($hops)['via'] : '',
      'derived' => $derived,
    ];
  }

  /**
   * Dependency rows implied by a resolved path.
   *
   * Each row says: when a record of `entity` changes, records of the base
   * entity reachable through `via` must be recomputed.
   *
   * @return array[]
   *   Each: ['entity' => E, 'field' => F, 'via' => path from base to E]
   */
  public static function dependenciesFor(array $resolved): array {
    $deps = [];
    $prevVia = '';
    foreach ($resolved['hops'] as $hop) {
      $deps[] = ['entity' => $hop['entity'], 'field' => $hop['field'], 'via' => $prevVia];
      $prevVia = $hop['via'];
    }
    $deps[] = ['entity' => $resolved['entity'], 'field' => $resolved['field']['name'], 'via' => $prevVia];
    return $deps;
  }

}
