<?php
/**
 * Run the formula compiler tests without PHPUnit or CiviCRM.
 *
 *   php tests/bin/run-formula-tests.php            # run all unit tests
 *   php tests/bin/run-formula-tests.php --update   # rewrite fixtures/golden.json
 *
 * The same test classes run under PHPUnit (tests/phpunit/Civi/DerivedFields/Formula).
 * This runner provides a minimal TestCase so they can also run anywhere PHP is.
 */

require dirname(__DIR__) . '/bootstrap-unit.php';

if (!class_exists('PHPUnit\Framework\TestCase')) {
  require __DIR__ . '/MiniTestCase.php';
}

use Civi\DerivedFields\Formula\GoldenRunner;

$update = in_array('--update', $argv, TRUE);

if ($update) {
  $results = GoldenRunner::runAll();
  GoldenRunner::saveGolden($results);
  $errors = count(array_filter($results, fn($r) => isset($r['error'])));
  printf("Wrote %d golden results (%d expected errors) to %s\n", count($results), $errors, GoldenRunner::goldenFile());
  exit(0);
}

$classes = [
  'Civi\DerivedFields\Formula\GoldenTest',
  'Civi\DerivedFields\Formula\CompilerTest',
  'Civi\DerivedFields\Formula\InjectionTest',
  'Civi\DerivedFields\Formula\GuideTest',
  'Civi\DerivedFields\TimeKeyTest',
];

$passed = 0;
$failures = [];
foreach ($classes as $class) {
  $reflection = new ReflectionClass($class);
  foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
    if (strpos($method->name, 'test') !== 0) {
      continue;
    }
    $sets = [[]];
    if (preg_match('/@dataProvider\s+(\w+)/', (string) $method->getDocComment(), $m)) {
      $sets = $class::{$m[1]}();
    }
    foreach ($sets as $label => $args) {
      $test = new $class();
      $name = $reflection->getShortName() . '::' . $method->name . (is_string($label) ? " [$label]" : '');
      try {
        $method->invokeArgs($test, $args);
        if (method_exists($test, 'verifyExpectedException')) {
          $test->verifyExpectedException();
        }
        $passed++;
      }
      catch (Throwable $e) {
        if (method_exists($test, 'matchesExpectedException') && $test->matchesExpectedException($e)) {
          $passed++;
          continue;
        }
        $failures[] = "$name\n    " . str_replace("\n", "\n    ", $e->getMessage());
      }
    }
  }
}

foreach ($failures as $failure) {
  echo "FAIL $failure\n";
}
printf("\n%d passed, %d failed (%d golden cases)\n", $passed, count($failures), count(GoldenRunner::cases()));
exit($failures ? 1 : 0);
