<?php

namespace Civi\DerivedFields\Formula;

/**
 * Turns formula text into tokens.
 *
 * Syntax summary:
 *  - numbers: 42, 3.5
 *  - text: "double" or 'single' quoted; backslash escapes the quote, and a
 *    doubled quote ("") is also accepted, spreadsheet style
 *  - field references: {total_amount}, {contact_id.display_name},
 *    {Donor_Info.Tier}, {financial_type_id:label}
 *  - keywords: TRUE FALSE NULL AND OR NOT BETWEEN (case-insensitive)
 *  - operators: + - * / & = == != <> < > <= >=
 */
class Lexer {

  const KEYWORDS = ['TRUE', 'FALSE', 'NULL', 'AND', 'OR', 'NOT', 'BETWEEN'];

  const MAX_LENGTH = 10000;

  /**
   * @param string $text
   * @return Token[]
   * @throws FormulaException
   */
  public static function tokenize(string $text): array {
    if (strlen($text) > self::MAX_LENGTH) {
      throw new FormulaException(sprintf('Formula is too long (maximum %d characters).', self::MAX_LENGTH));
    }
    // Normalize line endings so that columns are predictable.
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $tokens = [];
    $len = strlen($text);
    $pos = 0;
    $line = 1;
    $lineStart = 0;

    while ($pos < $len) {
      $ch = $text[$pos];
      $col = $pos - $lineStart + 1;

      // Whitespace.
      if ($ch === "\n") {
        $pos++;
        $line++;
        $lineStart = $pos;
        continue;
      }
      if ($ch === ' ' || $ch === "\t") {
        $pos++;
        continue;
      }

      // Numbers.
      if (ctype_digit($ch) || ($ch === '.' && $pos + 1 < $len && ctype_digit($text[$pos + 1]))) {
        if (!preg_match('/\G(\d*\.\d+|\d+(?:\.\d+)?)/', $text, $m, 0, $pos)) {
          throw new FormulaException('Invalid number', $line, $col);
        }
        $tokens[] = new Token(Token::NUMBER, $m[1], $line, $col);
        $pos += strlen($m[1]);
        if ($pos < $len && (ctype_alpha($text[$pos]) || $text[$pos] === '_')) {
          throw new FormulaException('Unexpected character after number', $line, $pos - $lineStart + 1);
        }
        continue;
      }

      // Text literals.
      if ($ch === '"' || $ch === "'") {
        $quote = $ch;
        $value = '';
        $pos++;
        $closed = FALSE;
        while ($pos < $len) {
          $c = $text[$pos];
          if ($c === '\\' && $pos + 1 < $len) {
            $next = $text[$pos + 1];
            $value .= ($next === 'n') ? "\n" : (($next === 't') ? "\t" : $next);
            $pos += 2;
            continue;
          }
          if ($c === $quote) {
            if ($pos + 1 < $len && $text[$pos + 1] === $quote) {
              $value .= $quote;
              $pos += 2;
              continue;
            }
            $pos++;
            $closed = TRUE;
            break;
          }
          if ($c === "\n") {
            $line++;
            $lineStart = $pos + 1;
          }
          $value .= $c;
          $pos++;
        }
        if (!$closed) {
          throw (new FormulaException('Unterminated text: missing closing ' . $quote, $line, $col))
            ->withHint('Text must start and end with the same quote, e.g. "Completed" or \'Completed\'.');
        }
        $tokens[] = new Token(Token::STRING, $value, $line, $col);
        continue;
      }

      // Field references.
      if ($ch === '{') {
        $end = strpos($text, '}', $pos);
        if ($end === FALSE) {
          throw (new FormulaException('Unterminated field reference: missing }', $line, $col))
            ->withHint('Close the field name with }, e.g. {total_amount}.');
        }
        $ref = trim(substr($text, $pos + 1, $end - $pos - 1));
        if ($ref === '') {
          throw (new FormulaException('Empty field reference {}', $line, $col))
            ->withHint('Put a field name between the braces, e.g. {total_amount}. Type { to search fields, or use Insert field.');
        }
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*(:(label|name))?$/', $ref)) {
          throw (new FormulaException('Invalid field reference {' . $ref . '}. Use letters, digits, underscores and dots, optionally ending in :label or :name', $line, $col))
            ->withHint(self::fieldReferenceHint($ref));
        }
        $tokens[] = new Token(Token::FIELD, $ref, $line, $col);
        $pos = $end + 1;
        continue;
      }

      // Identifiers and keywords.
      if (ctype_alpha($ch) || $ch === '_') {
        preg_match('/\G[A-Za-z_][A-Za-z0-9_]*/', $text, $m, 0, $pos);
        $word = $m[0];
        $upper = strtoupper($word);
        $type = in_array($upper, self::KEYWORDS, TRUE) ? Token::KEYWORD : Token::IDENT;
        $tokens[] = new Token($type, $upper, $line, $col, $word);
        $pos += strlen($word);
        continue;
      }

      // Two-character operators.
      $two = substr($text, $pos, 2);
      if (in_array($two, ['!=', '<>', '<=', '>=', '=='], TRUE)) {
        $op = ($two === '<>') ? '!=' : (($two === '==') ? '=' : $two);
        $tokens[] = new Token(Token::OPERATOR, $op, $line, $col);
        $pos += 2;
        continue;
      }

      // Single-character tokens.
      if (strpos('+-*/&=<>', $ch) !== FALSE) {
        $tokens[] = new Token(Token::OPERATOR, $ch, $line, $col);
        $pos++;
        continue;
      }
      if ($ch === '(') {
        $tokens[] = new Token(Token::LPAREN, '(', $line, $col);
        $pos++;
        continue;
      }
      if ($ch === ')') {
        $tokens[] = new Token(Token::RPAREN, ')', $line, $col);
        $pos++;
        continue;
      }
      if ($ch === ',') {
        $tokens[] = new Token(Token::COMMA, ',', $line, $col);
        $pos++;
        continue;
      }

      if (preg_match('/^[\x20-\x7E]$/', $ch)) {
        $display = "'$ch'";
      }
      elseif (preg_match('/\G./su', $text, $mb, 0, $pos) && function_exists('mb_ord')) {
        $display = sprintf("'%s' (U+%04X)", $mb[0], mb_ord($mb[0], 'UTF-8'));
      }
      else {
        $display = sprintf('byte 0x%02X', ord($ch));
      }
      throw (new FormulaException("Unexpected character $display. Only plain ASCII is allowed outside quotes", $line, $col))
        ->withHint(self::characterHint($text, $pos));
    }

    $tokens[] = new Token(Token::EOF, '', $line, $pos - $lineStart + 1);
    return $tokens;
  }

  /**
   * How to fix an invalid {field reference}.
   */
  private static function fieldReferenceHint(string $ref): string {
    if (preg_match('/\s/', $ref)) {
      return 'Field references use the API name, not the label: {first_name}, not {First Name}. Insert field shows each API name.';
    }
    if (preg_match('/:(\w+)$/', $ref, $m)) {
      return "Only :name and :label can follow a field name; ':{$m[1]}' is not supported. Example: {status_id:name}.";
    }
    return 'Examples: {total_amount}, {contact_id.display_name}, {Donor_Info.Tier}, {status_id:name}.';
  }

  /**
   * How to fix an unexpected character outside quotes.
   */
  private static function characterHint(string $text, int $pos): string {
    $rest = substr($text, $pos, 3);
    foreach (["\u{201C}", "\u{201D}", "\u{2018}", "\u{2019}", "\u{201E}"] as $curly) {
      if (strpos($rest, $curly) === 0) {
        return 'Curly quotes (often added by word processors) are not allowed. Type straight quotes instead: "Completed".';
      }
    }
    switch ($text[$pos]) {
      case ';':
        return 'Separate function arguments with commas, e.g. IF({total_amount} > 100, "Large", "Small").';

      case '[':
      case ']':
        return 'Field references go in braces, not brackets: {total_amount}.';

      case '"':
      case "'":
        return 'Text goes in matching straight quotes: "Completed".';
    }
    return 'Put words and symbols that are part of your text inside quotes, e.g. "50% off".';
  }

}
