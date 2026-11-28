<?php
/**
 * Minimal autoloader for the CiviCRM-free formula unit tests.
 *
 * Usage: php tests/bin/run-formula-tests.php
 * (PHPUnit users can point --bootstrap at this file as well.)
 */
spl_autoload_register(function ($class) {
  $prefix = 'Civi\\DerivedFields\\';
  if (strpos($class, $prefix) !== 0) {
    return;
  }
  $relative = str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
  foreach ([dirname(__DIR__) . '/Civi/DerivedFields/', __DIR__ . '/phpunit/Civi/DerivedFields/'] as $base) {
    if (file_exists($base . $relative)) {
      require_once $base . $relative;
      return;
    }
  }
});
