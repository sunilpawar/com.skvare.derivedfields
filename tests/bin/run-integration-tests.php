<?php

/**
 * Run after bootstrapping CiviCRM on a development site, e.g. with cv php:script.
 * Explicit opt-in: DERIVEDFIELDS_TEST_SITE=1. Creates and removes test fixtures.
 * Does not install/reset CiviCRM or delete pre-existing definitions or contacts.
 */
if (getenv('DERIVEDFIELDS_TEST_SITE') !== '1' || !class_exists('Civi') || !defined('CIVICRM_UF')) {
  throw new RuntimeException('Bootstrap a development CiviCRM site and set DERIVEDFIELDS_TEST_SITE=1 first.');
}
require_once dirname(__DIR__) . '/bootstrap-unit.php';
if (!class_exists('PHPUnit\Framework\TestCase')) {
  require __DIR__ . '/MiniTestCase.php';
}
$class = \Civi\DerivedFields\Integration\RegressionTest::class;
$failed = 0;
$passed = 0;
foreach (get_class_methods($class) as $method) {
  if (strpos($method, 'test') !== 0) {
    continue;
  }
  $test = new $class();
  try {
    $test->prepare();
    $test->$method();
    echo "PASS $method\n";
    $passed++;
  }
  catch (Throwable $e) {
    echo "FAIL $method: {$e->getMessage()}\n{$e->getTraceAsString()}\n";
    $failed++;
  }
  finally {
    $test->cleanup();
  }
}
printf("%d integration tests passed, %d failed\n", $passed, $failed);
exit($failed ? 1 : 0);
