<?php

namespace Civi\DerivedFields\Formula;

/**
 * A lexical token.
 */
class Token {

  const NUMBER = 'number';
  const STRING = 'string';
  const FIELD = 'field';
  const IDENT = 'ident';
  const KEYWORD = 'keyword';
  const OPERATOR = 'operator';
  const LPAREN = '(';
  const RPAREN = ')';
  const COMMA = ',';
  const EOF = 'eof';

  /**
   * @var string
   */
  public $type;

  /**
   * Normalized value: keywords are upper-cased, field references trimmed.
   *
   * @var string
   */
  public $value;

  /**
   * @var int
   */
  public $line;

  /**
   * @var int
   */
  public $column;

  /**
   * Text as written (identifiers keep their original case).
   *
   * @var string
   */
  public $raw;

  public function __construct(string $type, string $value, int $line, int $column, ?string $raw = NULL) {
    $this->type = $type;
    $this->value = $value;
    $this->line = $line;
    $this->column = $column;
    $this->raw = $raw ?? $value;
  }

  public function is(string $type, ?string $value = NULL): bool {
    return $this->type === $type && ($value === NULL || $this->value === $value);
  }

  public function describe(): string {
    switch ($this->type) {
      case self::EOF:
        return 'end of formula';

      case self::STRING:
        return 'text "' . $this->value . '"';

      case self::FIELD:
        return '{' . $this->value . '}';

      default:
        return "'" . $this->value . "'";
    }
  }

}
