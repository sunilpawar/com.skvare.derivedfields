<?php

namespace Civi\DerivedFields\Formula;

/**
 * Turns a compiled template into final SQL.
 *
 * All placeholders are replaced in a single pass (strtr), so text inserted
 * for one placeholder is never scanned again: a string literal containing
 * "[[f:0]]" or "%1" stays inert.
 */
class SqlTemplate {

  /**
   * @param array $compiled
   *   Output of Compiler::compile().
   * @param callable $fieldSql
   *   function(string $apiPath): string — SQL for a field reference.
   * @param callable $optionSql
   *   function(string $apiPath, string $fieldSql, string $suffix): string —
   *   SQL turning an option value into its label or name.
   * @param array $runtime
   *   Runtime values keyed by name (today, now, fy_mmdd, fy_month, fy_day,
   *   fy_label_offset).
   * @param callable|null $escapeString
   *   function(string): string — escapes a string for a single-quoted SQL
   *   literal. Defaults to a conservative escaper for tests.
   *
   * @return string
   */
  public static function render(array $compiled, callable $fieldSql, callable $optionSql, array $runtime, ?callable $escapeString = NULL): string {
    $escapeString = $escapeString ?: [self::class, 'defaultEscape'];
    $map = [];
    $fieldCache = [];
    foreach ($compiled['fields'] as $key => $path) {
      $fieldCache[$key] = $fieldSql($path);
      $map["[[f:$key]]"] = $fieldCache[$key];
    }
    foreach ($compiled['options'] as $key => $opt) {
      $path = $compiled['fields'][$opt['field']];
      $map["[[o:$key]]"] = $optionSql($path, $fieldCache[$opt['field']], $opt['suffix']);
    }
    foreach ($compiled['params'] as $key => $param) {
      $map["[[p:$key]]"] = self::quote($param['value'], $param['type'], $escapeString);
    }
    foreach ($compiled['runtime'] as $name) {
      if (!array_key_exists($name, $runtime)) {
        throw new \RuntimeException("Missing runtime value '$name'");
      }
      $value = $runtime[$name];
      $map["[[rt:$name]]"] = is_int($value) ? (string) $value : self::quote((string) $value, 'String', $escapeString);
    }
    return strtr($compiled['sql'], $map);
  }

  /**
   * Quote a literal for SQL.
   */
  public static function quote($value, string $type, ?callable $escapeString = NULL): string {
    $escapeString = $escapeString ?: [self::class, 'defaultEscape'];
    switch ($type) {
      case 'Integer':
        if (!preg_match('/^-?\d+$/', (string) $value)) {
          throw new \InvalidArgumentException('Invalid integer literal');
        }
        return (string) $value;

      case 'Float':
        if (!preg_match('/^-?(\d+\.?\d*|\.\d+)$/', (string) $value)) {
          throw new \InvalidArgumentException('Invalid number literal');
        }
        return (string) $value;

      default:
        return "'" . $escapeString((string) $value) . "'";
    }
  }

  /**
   * Escaper used when no database connection is available (unit tests).
   */
  public static function defaultEscape(string $value): string {
    return strtr($value, [
      '\\' => '\\\\',
      "'" => "\\'",
      '"' => '\\"',
      "\0" => '\\0',
      "\n" => '\\n',
      "\r" => '\\r',
      "\x1a" => '\\Z',
    ]);
  }

  /**
   * Build a CASE expression mapping option values to labels.
   *
   * @param string $valueSql
   * @param array $options
   *   value => label
   * @param callable|null $escapeString
   */
  public static function optionCase(string $valueSql, array $options, ?callable $escapeString = NULL): string {
    if (!$options) {
      return 'NULL';
    }
    $sql = "CASE $valueSql";
    foreach ($options as $value => $label) {
      $key = preg_match('/^-?\d+$/', (string) $value) ? (string) $value : self::quote((string) $value, 'String', $escapeString);
      $sql .= ' WHEN ' . $key . ' THEN ' . self::quote((string) $label, 'String', $escapeString);
    }
    return $sql . ' ELSE NULL END';
  }

}
