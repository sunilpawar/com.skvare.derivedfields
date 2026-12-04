<?php

namespace Civi\DerivedFields\Formula;

/**
 * Pratt parser: formula text -> AST.
 *
 * Precedence (lowest to highest):
 *   OR < AND < NOT < comparison/BETWEEN < & < + - < * / < unary minus < call
 *
 * AND, OR and NOT may also be written as functions: AND(a, b), NOT(x).
 */
class Parser {

  const MAX_DEPTH = 64;

  const MAX_NODES = 2000;

  /**
   * Infix binding powers.
   */
  const INFIX = [
    'OR' => 10,
    'AND' => 20,
    '=' => 40,
    '!=' => 40,
    '<' => 40,
    '>' => 40,
    '<=' => 40,
    '>=' => 40,
    'BETWEEN' => 40,
    '&' => 50,
    '+' => 60,
    '-' => 60,
    '*' => 70,
    '/' => 70,
  ];

  const PREFIX_NOT = 30;

  const PREFIX_SIGN = 80;

  /**
   * @var Token[]
   */
  private $tokens = [];

  /**
   * @var int
   */
  private $pos = 0;

  /**
   * @var int
   */
  private $depth = 0;

  /**
   * @var int
   */
  private $nodeCount = 0;

  /**
   * Parse formula text into an AST.
   *
   * @throws FormulaException
   */
  public static function parse(string $text): Node {
    $parser = new self();
    $parser->tokens = Lexer::tokenize($text);
    if ($parser->peek()->is(Token::EOF)) {
      throw (new FormulaException('Formula is empty.', 1, 1))
        ->withHint('Start with a field such as {total_amount}, or pick one under Examples.');
    }
    $node = $parser->expression(0);
    $next = $parser->peek();
    if (!$next->is(Token::EOF)) {
      throw (new FormulaException('Unexpected ' . $next->describe() . '; expected an operator or end of formula', $next->line, $next->column))
        ->withHint($next->is(Token::RPAREN)
          ? 'There is a ) without a matching (. Remove it, or add the missing ( earlier.'
          : 'Two values are next to each other. Join them with an operator (+, -, &, =, AND...) or, inside a function, separate them with a comma.');
    }
    return $node;
  }

  private function peek(int $ahead = 0): Token {
    return $this->tokens[min($this->pos + $ahead, count($this->tokens) - 1)];
  }

  private function next(): Token {
    $token = $this->peek();
    if ($this->pos < count($this->tokens) - 1) {
      $this->pos++;
    }
    return $token;
  }

  private function expect(string $type, ?string $value = NULL, string $what = '', ?string $hint = NULL): Token {
    $token = $this->peek();
    if (!$token->is($type, $value)) {
      $wanted = $what ?: "'" . ($value ?? $type) . "'";
      throw (new FormulaException('Expected ' . $wanted . ' but found ' . $token->describe(), $token->line, $token->column))
        ->withHint($hint);
    }
    return $this->next();
  }

  private function node(string $kind, $value, array $args, Token $at): Node {
    if (++$this->nodeCount > self::MAX_NODES) {
      throw new FormulaException('Formula is too complex.', $at->line, $at->column);
    }
    return new Node($kind, $value, $args, $at->line, $at->column);
  }

  private function expression(int $minBp): Node {
    if (++$this->depth > self::MAX_DEPTH) {
      $t = $this->peek();
      throw new FormulaException('Formula is nested too deeply.', $t->line, $t->column);
    }
    $left = $this->prefix();
    while (TRUE) {
      $token = $this->peek();
      $op = $this->infixOperator($token);
      if ($op === NULL) {
        break;
      }
      $bp = self::INFIX[$op];
      if ($bp <= $minBp) {
        break;
      }
      $this->next();
      if ($op === 'BETWEEN') {
        // Bounds bind tighter than AND so that "x BETWEEN 1 AND 5" works.
        $low = $this->expression($bp);
        $this->expect(Token::KEYWORD, 'AND', "AND in BETWEEN ... AND ...", 'Write it as: value BETWEEN low AND high, e.g. {total_amount} BETWEEN 100 AND 500.');
        $high = $this->expression($bp);
        $left = $this->node('between', NULL, [$left, $low, $high], $token);
        continue;
      }
      $right = $this->expression($bp);
      $left = $this->node('binary', $op, [$left, $right], $token);
    }
    $this->depth--;
    return $left;
  }

  private function infixOperator(Token $token): ?string {
    if ($token->type === Token::OPERATOR && isset(self::INFIX[$token->value])) {
      return $token->value;
    }
    if ($token->type === Token::KEYWORD && in_array($token->value, ['AND', 'OR', 'BETWEEN'], TRUE)) {
      return $token->value;
    }
    return NULL;
  }

  private function prefix(): Node {
    $token = $this->next();
    switch ($token->type) {
      case Token::NUMBER:
        return $this->node('number', $token->value, [], $token);

      case Token::STRING:
        return $this->node('string', $token->value, [], $token);

      case Token::FIELD:
        $parts = explode(':', $token->value, 2);
        $node = $this->node('field', $parts[0], [], $token);
        $node->suffix = $parts[1] ?? NULL;
        return $node;

      case Token::LPAREN:
        $inner = $this->expression(0);
        $this->expect(Token::RPAREN, ')', "')'", 'Every ( needs a matching ).');
        return $inner;

      case Token::OPERATOR:
        if ($token->value === '-' || $token->value === '+') {
          $operand = $this->expression(self::PREFIX_SIGN);
          if ($token->value === '+') {
            return $operand;
          }
          // Fold negative number literals.
          if ($operand->kind === 'number' && $operand->line === $token->line) {
            $operand->value = '-' . $operand->value;
            $operand->column = $token->column;
            return $operand;
          }
          return $this->node('unary', '-', [$operand], $token);
        }
        break;

      case Token::KEYWORD:
        switch ($token->value) {
          case 'TRUE':
          case 'FALSE':
            return $this->node('bool', $token->value === 'TRUE', [], $token);

          case 'NULL':
            return $this->node('null', NULL, [], $token);

          case 'NOT':
            if ($this->peek()->is(Token::LPAREN)) {
              return $this->call($token);
            }
            $operand = $this->expression(self::PREFIX_NOT);
            return $this->node('unary', 'NOT', [$operand], $token);

          case 'AND':
          case 'OR':
            if ($this->peek()->is(Token::LPAREN)) {
              return $this->call($token);
            }
            break;
        }
        break;

      case Token::IDENT:
        if ($this->peek()->is(Token::LPAREN)) {
          return $this->call($token);
        }
        throw (new FormulaException("Unknown name '{$token->raw}'. Field references go in braces, e.g. {" . $token->raw . "}; functions need parentheses, e.g. {$token->value}()", $token->line, $token->column))
          ->withHint(FunctionRegistry::get($token->value)
            ? "{$token->value} is a function: add parentheses, e.g. " . FunctionRegistry::get($token->value)['signature'] . '.'
            : "If this is text, put it in quotes: \"{$token->raw}\". If it is a field, put its API name in braces, e.g. {" . strtolower($token->raw) . "}.");

      case Token::EOF:
        throw (new FormulaException('Unexpected end of formula; expected a value', $token->line, $token->column))
          ->withHint('The formula ends too early. Finish the last part, or remove a trailing operator or comma.');
    }
    throw (new FormulaException('Unexpected ' . $token->describe() . '; expected a value', $token->line, $token->column))
      ->withHint('A value goes here: a field like {total_amount}, text in quotes, a number, or a function such as TODAY().');
  }

  private function call(Token $nameToken): Node {
    $this->expect(Token::LPAREN, '(');
    $args = [];
    if (!$this->peek()->is(Token::RPAREN)) {
      do {
        $args[] = $this->expression(0);
        if ($this->peek()->is(Token::COMMA)) {
          $this->next();
          continue;
        }
        break;
      } while (TRUE);
    }
    $this->expect(Token::RPAREN, ')', "',' or ')' to close {$nameToken->value}(", "Separate the arguments of {$nameToken->value}() with commas and close it with ). Usage: " . (FunctionRegistry::get($nameToken->value)['signature'] ?? $nameToken->value . '(...)'));
    return $this->node('call', $nameToken->value, $args, $nameToken);
  }

}
