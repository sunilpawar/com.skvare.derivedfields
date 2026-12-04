<?php

namespace Civi\DerivedFields\Formula;

/**
 * Whitelist of formula functions and their SQL dialect.
 *
 * Every function maps to a fixed SQL template built from compiled argument
 * fragments. No user text is ever placed in the template: literals become
 * bound parameters, identifiers come from the resolver.
 *
 * Argument kinds: Any, Numeric, Date, Text, Boolean, Field (a field reference
 * with an option list).
 */
class FunctionRegistry {

  /**
   * @var array|null
   */
  private static $definitions;

  /**
   * All function definitions keyed by upper-case name.
   */
  public static function all(): array {
    if (self::$definitions === NULL) {
      self::$definitions = self::build();
    }
    return self::$definitions;
  }

  public static function get(string $name): ?array {
    return self::all()[strtoupper($name)] ?? NULL;
  }

  /**
   * Function metadata for the editor palette (no callables).
   */
  public static function describe(): array {
    $out = [];
    foreach (self::all() as $name => $def) {
      $out[] = [
        'name' => $name,
        'category' => $def['category'],
        'signature' => $def['signature'],
        'description' => $def['description'],
        'example' => $def['example'] ?? NULL,
        'min_args' => $def['min'],
        'max_args' => $def['max'],
        'time_relative' => !empty($def['time_relative']),
      ];
    }
    return $out;
  }

  /**
   * Text cast that keeps dates readable and treats blank as empty.
   */
  public static function asText(string $sql, string $type, Compiler $c): string {
    switch ($type) {
      case Type::STRING:
        // A text literal is never blank-as-NULL.
        if (preg_match('/^\[\[p:\d+\]\]$/', $sql)) {
          return $sql;
        }
        return "COALESCE($sql, '')";

      case Type::DATE:
        return "COALESCE(DATE_FORMAT($sql, " . $c->literal('%Y-%m-%d', 'String') . "), '')";

      case Type::TIMESTAMP:
        return "COALESCE(DATE_FORMAT($sql, " . $c->literal('%Y-%m-%d %H:%i:%s', 'String') . "), '')";

      default:
        return "COALESCE(CAST($sql AS CHAR), '')";
    }
  }

  /**
   * SQL for the start date of the fiscal year containing $date.
   */
  private static function fiscalYearStartSql(string $date, Compiler $c): string {
    $startYear = "(YEAR($date) - (DATE_FORMAT($date, " . $c->literal('%m%d', 'String') . ") < " . $c->runtime('fy_mmdd') . "))";
    return "DATE_ADD(DATE_ADD(MAKEDATE($startYear, 1), INTERVAL " . $c->runtime('fy_month') . " - 1 MONTH), INTERVAL " . $c->runtime('fy_day') . " - 1 DAY)";
  }

  private static function build(): array {
    $same = fn(int $i) => fn(array $t) => $t[$i] ?? Type::ANY;
    $common = fn(array $idx) => fn(array $t) => Type::common(array_map(fn($i) => $t[$i] ?? Type::ANY, $idx));

    return [
      // ---------------------------------------------------------------- Logic
      'IF' => [
        'category' => 'Logic',
        'signature' => 'IF(condition, value_if_true, [value_if_false])',
        'description' => 'Returns one value if the condition is true and another if it is false or blank.',
        'example' => 'IF({total_amount} >= 1000, "Major", "General")',
        'min' => 2,
        'max' => 3,
        'args' => ['Boolean', 'Any', 'Any'],
        'returns' => $common([1, 2]),
        'sql' => fn($a) => 'IF(' . $a[0] . ', ' . $a[1] . ', ' . ($a[2] ?? 'NULL') . ')',
      ],
      'CASE' => [
        'category' => 'Logic',
        'signature' => 'CASE(expression, value1, result1, [value2, result2, ...], [else_result])',
        'description' => 'Compares an expression to each value and returns the matching result, or the optional else result.',
        'example' => 'CASE({contact_type}, "Individual", "Person", "Organization", "Org", "Other")',
        'min' => 3,
        'max' => 99,
        'args' => ['Any'],
        'returns' => function (array $t) {
          $results = [];
          $n = count($t);
          for ($i = 2; $i < $n; $i += 2) {
            $results[] = $t[$i];
          }
          if ($n % 2 === 0) {
            $results[] = $t[$n - 1];
          }
          return Type::common($results);
        },
        'sql' => function (array $a) {
          $n = count($a);
          $sql = 'CASE ' . $a[0];
          for ($i = 1; $i + 1 < $n; $i += 2) {
            $sql .= ' WHEN ' . $a[$i] . ' THEN ' . $a[$i + 1];
          }
          if ($n % 2 === 0) {
            $sql .= ' ELSE ' . $a[$n - 1];
          }
          return $sql . ' END';
        },
      ],
      'AND' => [
        'category' => 'Logic',
        'signature' => 'AND(condition1, condition2, ...)',
        'description' => 'True when every condition is true. Also usable as an operator: a AND b.',
        'example' => 'AND({contribution_status_id:name} = "Completed", {total_amount} >= 100)',
        'min' => 1,
        'max' => 99,
        'args' => ['Boolean'],
        'returns' => Type::BOOLEAN,
        'sql' => fn($a) => '(' . implode(' AND ', $a) . ')',
      ],
      'OR' => [
        'category' => 'Logic',
        'signature' => 'OR(condition1, condition2, ...)',
        'description' => 'True when any condition is true. Also usable as an operator: a OR b.',
        'example' => 'OR({status_id:name} = "Scheduled", {status_id:name} = "Left Message")',
        'min' => 1,
        'max' => 99,
        'args' => ['Boolean'],
        'returns' => Type::BOOLEAN,
        'sql' => fn($a) => '(' . implode(' OR ', $a) . ')',
      ],
      'NOT' => [
        'category' => 'Logic',
        'signature' => 'NOT(condition)',
        'description' => 'Reverses a condition.',
        'example' => 'NOT(ISBLANK({end_date}))',
        'min' => 1,
        'max' => 1,
        'args' => ['Boolean'],
        'returns' => Type::BOOLEAN,
        'sql' => fn($a) => '(NOT ' . $a[0] . ')',
      ],
      'ISBLANK' => [
        'category' => 'Logic',
        'signature' => 'ISBLANK(value)',
        'description' => 'True when the value is blank (NULL, or empty text).',
        'example' => 'ISBLANK({end_date})',
        'min' => 1,
        'max' => 1,
        'args' => ['Any'],
        'returns' => Type::BOOLEAN,
        'sql' => fn($a, $t) => ($t[0] === Type::STRING) ? "({$a[0]} IS NULL OR {$a[0]} = '')" : "({$a[0]} IS NULL)",
      ],
      'BLANKVALUE' => [
        'category' => 'Logic',
        'signature' => 'BLANKVALUE(value, substitute)',
        'description' => 'Returns the substitute when the value is blank, otherwise the value.',
        'example' => 'BLANKVALUE({fee_amount}, 0)',
        'min' => 2,
        'max' => 2,
        'args' => ['Any', 'Any'],
        'returns' => $common([0, 1]),
        'sql' => fn($a, $t) => ($t[0] === Type::STRING) ? "COALESCE(NULLIF({$a[0]}, ''), {$a[1]})" : "COALESCE({$a[0]}, {$a[1]})",
      ],
      'COALESCE' => [
        'category' => 'Logic',
        'signature' => 'COALESCE(value1, value2, ...)',
        'description' => 'Returns the first value that is not NULL.',
        'example' => 'COALESCE({nick_name}, {first_name}, "Friend")',
        'min' => 1,
        'max' => 99,
        'args' => ['Any'],
        'returns' => fn(array $t) => Type::common($t),
        'sql' => fn($a) => 'COALESCE(' . implode(', ', $a) . ')',
      ],

      // --------------------------------------------------------------- Number
      'ROUND' => [
        'category' => 'Number',
        'signature' => 'ROUND(number, [digits])',
        'description' => 'Rounds a number to the given number of decimal places (default 0).',
        'example' => 'ROUND({total_amount} * 0.05, 2)',
        'min' => 1,
        'max' => 2,
        'args' => ['Numeric', 'Numeric'],
        'returns' => fn(array $t) => count($t) === 1 && $t[0] !== Type::MONEY ? Type::INTEGER : (($t[0] === Type::ANY) ? Type::FLOAT : $t[0]),
        'sql' => fn($a) => 'ROUND(' . implode(', ', $a) . ')',
      ],
      'FLOOR' => [
        'category' => 'Number',
        'signature' => 'FLOOR(number)',
        'description' => 'Rounds a number down to the nearest integer.',
        'example' => 'FLOOR({total_amount} / 100)',
        'min' => 1,
        'max' => 1,
        'args' => ['Numeric'],
        'returns' => Type::INTEGER,
        'sql' => fn($a) => "FLOOR({$a[0]})",
      ],
      'CEILING' => [
        'category' => 'Number',
        'signature' => 'CEILING(number)',
        'description' => 'Rounds a number up to the nearest integer.',
        'example' => 'CEILING({duration} / 60)',
        'min' => 1,
        'max' => 1,
        'args' => ['Numeric'],
        'returns' => Type::INTEGER,
        'sql' => fn($a) => "CEILING({$a[0]})",
      ],
      'ABS' => [
        'category' => 'Number',
        'signature' => 'ABS(number)',
        'description' => 'Absolute value of a number.',
        'example' => 'ABS(DAYS_BETWEEN(TODAY(), {end_date}))',
        'min' => 1,
        'max' => 1,
        'args' => ['Numeric'],
        'returns' => $same(0),
        'sql' => fn($a) => "ABS({$a[0]})",
      ],
      'MOD' => [
        'category' => 'Number',
        'signature' => 'MOD(number, divisor)',
        'description' => 'Remainder after division. Blank when the divisor is 0.',
        'example' => 'MOD(YEAR({receive_date}), 2) = 0',
        'min' => 2,
        'max' => 2,
        'args' => ['Numeric', 'Numeric'],
        'returns' => fn(array $t) => Type::widenNumeric($t[0], $t[1]),
        'sql' => fn($a) => "MOD({$a[0]}, NULLIF({$a[1]}, 0))",
      ],
      'POWER' => [
        'category' => 'Number',
        'signature' => 'POWER(number, exponent)',
        'description' => 'Raises a number to a power.',
        'example' => 'ROUND({total_amount} * POWER(1.03, 5), 2)',
        'min' => 2,
        'max' => 2,
        'args' => ['Numeric', 'Numeric'],
        'returns' => Type::FLOAT,
        'sql' => fn($a) => "POWER({$a[0]}, {$a[1]})",
      ],
      'MIN' => [
        'category' => 'Number',
        'signature' => 'MIN(value1, value2, ...)',
        'description' => 'Smallest of the given values (not an aggregate; use a rollup field to aggregate records).',
        'example' => 'MIN({total_amount}, 1000)',
        'min' => 2,
        'max' => 99,
        'args' => ['Any'],
        'returns' => fn(array $t) => Type::common($t),
        'sql' => fn($a) => 'LEAST(' . implode(', ', $a) . ')',
      ],
      'MAX' => [
        'category' => 'Number',
        'signature' => 'MAX(value1, value2, ...)',
        'description' => 'Largest of the given values (not an aggregate; use a rollup field to aggregate records).',
        'example' => 'MAX({total_amount} - BLANKVALUE({fee_amount}, 0), 0)',
        'min' => 2,
        'max' => 99,
        'args' => ['Any'],
        'returns' => fn(array $t) => Type::common($t),
        'sql' => fn($a) => 'GREATEST(' . implode(', ', $a) . ')',
      ],

      // ----------------------------------------------------------------- Text
      'CONCAT' => [
        'category' => 'Text',
        'signature' => 'CONCAT(text1, text2, ...)',
        'description' => 'Joins values into one text. Blank values count as empty text. Same as the & operator.',
        'example' => 'CONCAT({first_name}, " ", {last_name})',
        'min' => 1,
        'max' => 99,
        'args' => ['Text'],
        'returns' => Type::STRING,
        'sql' => function ($a, $t, Compiler $c) {
          $parts = [];
          foreach ($a as $i => $sql) {
            $parts[] = self::asText($sql, $t[$i], $c);
          }
          return 'CONCAT(' . implode(', ', $parts) . ')';
        },
      ],
      'UPPER' => [
        'category' => 'Text',
        'signature' => 'UPPER(text)',
        'description' => 'Converts text to upper case.',
        'example' => 'UPPER({last_name})',
        'min' => 1,
        'max' => 1,
        'args' => ['Text'],
        'returns' => Type::STRING,
        'sql' => fn($a) => "UPPER({$a[0]})",
      ],
      'LOWER' => [
        'category' => 'Text',
        'signature' => 'LOWER(text)',
        'description' => 'Converts text to lower case.',
        'example' => 'LOWER({email_primary.email})',
        'min' => 1,
        'max' => 1,
        'args' => ['Text'],
        'returns' => Type::STRING,
        'sql' => fn($a) => "LOWER({$a[0]})",
      ],
      'LEFT' => [
        'category' => 'Text',
        'signature' => 'LEFT(text, count)',
        'description' => 'The first count characters of the text.',
        'example' => 'LEFT({first_name}, 1) & ". " & {last_name}',
        'min' => 2,
        'max' => 2,
        'args' => ['Text', 'Numeric'],
        'returns' => Type::STRING,
        'sql' => fn($a) => "LEFT({$a[0]}, {$a[1]})",
      ],
      'RIGHT' => [
        'category' => 'Text',
        'signature' => 'RIGHT(text, count)',
        'description' => 'The last count characters of the text.',
        'example' => 'RIGHT({phone_primary.phone}, 4)',
        'min' => 2,
        'max' => 2,
        'args' => ['Text', 'Numeric'],
        'returns' => Type::STRING,
        'sql' => fn($a) => "RIGHT({$a[0]}, {$a[1]})",
      ],
      'LEN' => [
        'category' => 'Text',
        'signature' => 'LEN(text)',
        'description' => 'Number of characters in the text.',
        'example' => 'LEN({display_name})',
        'min' => 1,
        'max' => 1,
        'args' => ['Text'],
        'returns' => Type::INTEGER,
        'sql' => fn($a) => "CHAR_LENGTH({$a[0]})",
      ],
      'TRIM' => [
        'category' => 'Text',
        'signature' => 'TRIM(text)',
        'description' => 'Removes leading and trailing spaces.',
        'example' => 'TRIM({first_name}) & " " & TRIM({last_name})',
        'min' => 1,
        'max' => 1,
        'args' => ['Text'],
        'returns' => Type::STRING,
        'sql' => fn($a) => "TRIM({$a[0]})",
      ],
      'CONTAINS' => [
        'category' => 'Text',
        'signature' => 'CONTAINS(text, search)',
        'description' => 'True when the text contains the search text (case follows the database collation, normally case-insensitive).',
        'example' => 'CONTAINS({email_primary.email}, "@example.org")',
        'min' => 2,
        'max' => 2,
        'args' => ['Text', 'Text'],
        'returns' => Type::BOOLEAN,
        'sql' => fn($a) => "(LOCATE({$a[1]}, {$a[0]}) > 0)",
      ],
      'TEXT' => [
        'category' => 'Text',
        'signature' => 'TEXT(value)',
        'description' => 'Converts a number or date to text. Dates use YYYY-MM-DD.',
        'example' => '"FY" & TEXT(FISCAL_YEAR({receive_date}))',
        'min' => 1,
        'max' => 1,
        'args' => ['Any'],
        'returns' => Type::STRING,
        'sql' => function ($a, $t, Compiler $c) {
          switch ($t[0]) {
            case Type::STRING:
              return $a[0];

            case Type::DATE:
              return "DATE_FORMAT({$a[0]}, " . $c->literal('%Y-%m-%d', 'String') . ')';

            case Type::TIMESTAMP:
              return "DATE_FORMAT({$a[0]}, " . $c->literal('%Y-%m-%d %H:%i:%s', 'String') . ')';

            default:
              return "CAST({$a[0]} AS CHAR)";
          }
        },
      ],

      // ----------------------------------------------------------------- Date
      'TODAY' => [
        'category' => 'Date',
        'signature' => 'TODAY()',
        'description' => "Today's date in the site's time zone. Fields using it are recomputed on schedule.",
        'example' => 'DAYS_BETWEEN({receive_date}, TODAY())',
        'min' => 0,
        'max' => 0,
        'args' => [],
        'returns' => Type::DATE,
        'time_relative' => TRUE,
        'sql' => fn($a, $t, Compiler $c) => 'CAST(' . $c->runtime('today') . ' AS DATE)',
      ],
      'NOW' => [
        'category' => 'Date',
        'signature' => 'NOW()',
        'description' => "The current date and time in the site's time zone. Fields using it are recomputed on schedule.",
        'example' => '{activity_date_time} < NOW()',
        'min' => 0,
        'max' => 0,
        'args' => [],
        'returns' => Type::TIMESTAMP,
        'time_relative' => TRUE,
        'sql' => fn($a, $t, Compiler $c) => 'CAST(' . $c->runtime('now') . ' AS DATETIME)',
      ],
      'DATE' => [
        'category' => 'Date',
        'signature' => 'DATE(year, month, day)',
        'description' => 'Builds a date from numbers.',
        'example' => 'DATE(2026, 4, 1)',
        'min' => 3,
        'max' => 3,
        'args' => ['Numeric', 'Numeric', 'Numeric'],
        'returns' => Type::DATE,
        'sql' => fn($a) => "DATE_ADD(DATE_ADD(MAKEDATE({$a[0]}, 1), INTERVAL ({$a[1]}) - 1 MONTH), INTERVAL ({$a[2]}) - 1 DAY)",
      ],
      'YEAR' => [
        'category' => 'Date',
        'signature' => 'YEAR(date)',
        'description' => 'The year of a date.',
        'example' => 'YEAR({receive_date})',
        'min' => 1,
        'max' => 1,
        'args' => ['Date'],
        'returns' => Type::INTEGER,
        'sql' => fn($a) => "YEAR({$a[0]})",
      ],
      'MONTH' => [
        'category' => 'Date',
        'signature' => 'MONTH(date)',
        'description' => 'The month (1-12) of a date.',
        'example' => 'MONTH({birth_date}) = MONTH(TODAY())',
        'min' => 1,
        'max' => 1,
        'args' => ['Date'],
        'returns' => Type::INTEGER,
        'sql' => fn($a) => "MONTH({$a[0]})",
      ],
      'DAY' => [
        'category' => 'Date',
        'signature' => 'DAY(date)',
        'description' => 'The day of the month (1-31) of a date.',
        'example' => 'DAY({birth_date})',
        'min' => 1,
        'max' => 1,
        'args' => ['Date'],
        'returns' => Type::INTEGER,
        'sql' => fn($a) => "DAYOFMONTH({$a[0]})",
      ],
      'DAYS_BETWEEN' => [
        'category' => 'Date',
        'signature' => 'DAYS_BETWEEN(start_date, end_date)',
        'description' => 'Number of days from the start date to the end date (negative if the end is earlier).',
        'example' => 'DAYS_BETWEEN(TODAY(), {end_date})',
        'min' => 2,
        'max' => 2,
        'args' => ['Date', 'Date'],
        'returns' => Type::INTEGER,
        'sql' => fn($a) => "DATEDIFF({$a[1]}, {$a[0]})",
      ],
      'ADD_DAYS' => [
        'category' => 'Date',
        'signature' => 'ADD_DAYS(date, days)',
        'description' => 'Adds a number of days (may be negative) to a date.',
        'example' => 'ADD_DAYS({receive_date}, 30)',
        'min' => 2,
        'max' => 2,
        'args' => ['Date', 'Numeric'],
        'returns' => fn(array $t) => ($t[0] === Type::ANY) ? Type::DATE : $t[0],
        'sql' => fn($a) => "DATE_ADD({$a[0]}, INTERVAL ({$a[1]}) DAY)",
      ],
      'ADD_MONTHS' => [
        'category' => 'Date',
        'signature' => 'ADD_MONTHS(date, months)',
        'description' => 'Adds a number of months (may be negative) to a date.',
        'example' => 'ADD_MONTHS({join_date}, 12)',
        'min' => 2,
        'max' => 2,
        'args' => ['Date', 'Numeric'],
        'returns' => fn(array $t) => ($t[0] === Type::ANY) ? Type::DATE : $t[0],
        'sql' => fn($a) => "DATE_ADD({$a[0]}, INTERVAL ({$a[1]}) MONTH)",
      ],
      'FISCAL_YEAR' => [
        'category' => 'Date',
        'signature' => 'FISCAL_YEAR(date)',
        'description' => "The fiscal year a date falls in, using the site's fiscal year start setting.",
        'example' => 'FISCAL_YEAR({receive_date})',
        'min' => 1,
        'max' => 1,
        'args' => ['Date'],
        'returns' => Type::INTEGER,
        'sql' => fn($a, $t, Compiler $c) => "(YEAR({$a[0]}) - (DATE_FORMAT({$a[0]}, " . $c->literal('%m%d', 'String') . ') < ' . $c->runtime('fy_mmdd') . ') + ' . $c->runtime('fy_label_offset') . ')',
      ],
      'AGE' => [
        'category' => 'Date',
        'signature' => 'AGE(birth_date, [as_of_date])',
        'description' => 'Whole years between a date and today (or the given date).',
        'example' => 'AGE({birth_date})',
        'min' => 1,
        'max' => 2,
        'args' => ['Date', 'Date'],
        'returns' => Type::INTEGER,
        'time_relative' => fn(array $args) => count($args) < 2,
        'sql' => fn($a, $t, Compiler $c) => "TIMESTAMPDIFF(YEAR, {$a[0]}, " . ($a[1] ?? 'CAST(' . $c->runtime('today') . ' AS DATE)') . ')',
      ],

      // -------------------------------------------------------------- CiviCRM
      'OPTION_LABEL' => [
        'category' => 'CiviCRM',
        'signature' => 'OPTION_LABEL({field})',
        'description' => 'The label of an option field\'s value, e.g. the financial type name. Same as {field:label}.',
        'example' => 'OPTION_LABEL({financial_type_id})',
        'min' => 1,
        'max' => 1,
        'args' => ['Field'],
        'returns' => Type::STRING,
        'sql' => fn($a, $t, Compiler $c, Node $node) => $c->optionLabel($node->args[0], 'label'),
      ],
      'FISCAL_YEAR_START' => [
        'category' => 'CiviCRM',
        'signature' => 'FISCAL_YEAR_START([date])',
        'description' => "First day of the fiscal year containing the date (default today), from the site's fiscal year setting.",
        'example' => '{receive_date} >= FISCAL_YEAR_START()',
        'min' => 0,
        'max' => 1,
        'args' => ['Date'],
        'returns' => Type::DATE,
        'time_relative' => fn(array $args) => count($args) === 0,
        'sql' => fn($a, $t, Compiler $c) => self::fiscalYearStartSql($a[0] ?? 'CAST(' . $c->runtime('today') . ' AS DATE)', $c),
      ],
      'FISCAL_YEAR_END' => [
        'category' => 'CiviCRM',
        'signature' => 'FISCAL_YEAR_END([date])',
        'description' => "Last day of the fiscal year containing the date (default today), from the site's fiscal year setting.",
        'example' => 'DAYS_BETWEEN(TODAY(), FISCAL_YEAR_END())',
        'min' => 0,
        'max' => 1,
        'args' => ['Date'],
        'returns' => Type::DATE,
        'time_relative' => fn(array $args) => count($args) === 0,
        'sql' => fn($a, $t, Compiler $c) => 'DATE_SUB(DATE_ADD(' . self::fiscalYearStartSql($a[0] ?? 'CAST(' . $c->runtime('today') . ' AS DATE)', $c) . ', INTERVAL 1 YEAR), INTERVAL 1 DAY)',
      ],
    ];
  }

}
