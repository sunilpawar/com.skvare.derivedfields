<?php

namespace Civi\DerivedFields\Formula;

/**
 * Compiles the golden cases with a deterministic renderer.
 *
 * Shared by the PHPUnit test and the standalone runner.
 */
class GoldenRunner {

  const RUNTIME = [
    'today' => '2026-11-28',
    'now' => '2026-11-28 10:15:00',
    'fy_mmdd' => '0701',
    'fy_month' => 7,
    'fy_day' => 1,
    'fy_label_offset' => 0,
  ];

  public static function casesFile(): string {
    return __DIR__ . '/fixtures/cases.php';
  }

  public static function goldenFile(): string {
    return __DIR__ . '/fixtures/golden.json';
  }

  /**
   * @return array
   *   List of [entity, formula, options].
   */
  public static function cases(): array {
    return require self::casesFile();
  }

  public static function key(array $case): string {
    return $case[0] . ' | ' . $case[1] . ($case[2] ? ' | ' . json_encode($case[2]) : '');
  }

  /**
   * Compile one case to a comparable result.
   */
  public static function run(array $case, ?SchemaInterface $schema = NULL): array {
    [$entity, $formula, $options] = $case;
    $schema = $schema ?: new ArraySchema();
    try {
      $compiled = Compiler::compileFormula($formula, $entity, $schema, $options);
      $sql = SqlTemplate::render(
        $compiled,
        fn(string $path) => '`a`.`' . $path . '`',
        fn(string $path, string $valueSql, string $suffix) => SqlTemplate::optionCase($valueSql, ['1' => 'One ' . $suffix, '2' => "Two's " . $suffix]),
        self::RUNTIME
      );
      return [
        'sql' => $sql,
        'type' => $compiled['return_type'],
        'time_relative' => $compiled['time_relative'],
        'deps' => array_map(fn($d) => $d['entity'] . '.' . $d['field'] . ($d['via'] !== '' ? ' via ' . $d['via'] : ''), $compiled['dependencies']),
        'derived' => $compiled['derived_refs'],
      ];
    }
    catch (FormulaException $e) {
      return ['error' => $e->getMessage()];
    }
  }

  /**
   * Run every case.
   *
   * @return array
   *   key => result
   */
  public static function runAll(): array {
    $out = [];
    $schema = new ArraySchema();
    foreach (self::cases() as $case) {
      $out[self::key($case)] = self::run($case, $schema);
    }
    return $out;
  }

  public static function loadGolden(): array {
    $file = self::goldenFile();
    return is_readable($file) ? json_decode(file_get_contents($file), TRUE) : [];
  }

  public static function saveGolden(array $results): void {
    file_put_contents(self::goldenFile(), json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
  }

}
