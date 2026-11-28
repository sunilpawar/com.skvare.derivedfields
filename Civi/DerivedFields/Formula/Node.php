<?php

namespace Civi\DerivedFields\Formula;

/**
 * AST node.
 *
 * Kinds:
 *  - number:  value = numeric string
 *  - string:  value = text
 *  - bool:    value = TRUE|FALSE
 *  - null
 *  - field:   value = API4 path as written, suffix = 'label'|'name'|NULL
 *  - unary:   value = operator ('-', '+', 'NOT'), args = [operand]
 *  - binary:  value = operator, args = [left, right]
 *  - between: args = [subject, low, high]
 *  - call:    value = upper-case function name, args = arguments
 *
 * The resolver annotates nodes with `type` (data type) and, for field nodes,
 * `path` (resolved API4 path) and `meta` (field metadata).
 */
class Node {

  /**
   * @var string
   */
  public $kind;

  /**
   * @var mixed
   */
  public $value;

  /**
   * @var Node[]
   */
  public $args = [];

  /**
   * @var string|null
   */
  public $suffix;

  /**
   * @var int
   */
  public $line;

  /**
   * @var int
   */
  public $column;

  /**
   * Inferred data type (set by the resolver).
   *
   * @var string|null
   */
  public $type;

  /**
   * Resolved API4 path for field nodes (set by the resolver).
   *
   * @var string|null
   */
  public $path;

  /**
   * Field metadata for field nodes (set by the resolver).
   *
   * @var array
   */
  public $meta = [];

  public function __construct(string $kind, $value, array $args, int $line, int $column) {
    $this->kind = $kind;
    $this->value = $value;
    $this->args = $args;
    $this->line = $line;
    $this->column = $column;
  }

  /**
   * Visit this node and all descendants, depth first.
   *
   * @param callable $fn
   *   function(Node $node): void
   */
  public function walk(callable $fn): void {
    $fn($this);
    foreach ($this->args as $arg) {
      $arg->walk($fn);
    }
  }

  /**
   * Plain-array form, used by tests and the "validate" API.
   */
  public function toArray(): array {
    $out = ['kind' => $this->kind];
    if ($this->value !== NULL) {
      $out['value'] = $this->value;
    }
    if ($this->suffix !== NULL) {
      $out['suffix'] = $this->suffix;
    }
    if ($this->args) {
      $out['args'] = array_map(function (Node $n) {
        return $n->toArray();
      }, $this->args);
    }
    return $out;
  }

  /**
   * Compact S-expression form, handy for golden tests.
   */
  public function toSexpr(): string {
    switch ($this->kind) {
      case 'number':
        return (string) $this->value;

      case 'string':
        return '"' . addcslashes($this->value, '"\\') . '"';

      case 'bool':
        return $this->value ? 'TRUE' : 'FALSE';

      case 'null':
        return 'NULL';

      case 'field':
        return '{' . $this->value . ($this->suffix ? ':' . $this->suffix : '') . '}';

      case 'between':
        return '(BETWEEN ' . implode(' ', array_map(fn($a) => $a->toSexpr(), $this->args)) . ')';

      default:
        return '(' . $this->value . ($this->args ? ' ' . implode(' ', array_map(fn($a) => $a->toSexpr(), $this->args)) : '') . ')';
    }
  }

}
