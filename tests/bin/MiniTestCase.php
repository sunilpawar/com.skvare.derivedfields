<?php
// phpcs:ignoreFile
/**
 * Just enough of PHPUnit's TestCase for tests/bin/run-formula-tests.php.
 * Not loaded when PHPUnit is available.
 */

namespace PHPUnit\Framework;

class AssertionFailedError extends \Exception {}

abstract class TestCase {

  private $expectedException;

  private $expectedMessageRegex;

  protected function fail(string $message): void {
    throw new AssertionFailedError($message);
  }

  public function assertSame($expected, $actual, string $message = ''): void {
    if ($expected !== $actual) {
      $this->fail(trim($message . "\nExpected: " . var_export($expected, TRUE) . "\nActual:   " . var_export($actual, TRUE)));
    }
  }

  public function assertEquals($expected, $actual, string $message = ''): void {
    if ($expected != $actual) {
      $this->fail(trim($message . "\nExpected: " . json_encode($expected, JSON_UNESCAPED_SLASHES) . "\nActual:   " . json_encode($actual, JSON_UNESCAPED_SLASHES)));
    }
  }

  public function assertTrue($value, string $message = ''): void {
    $this->assertSame(TRUE, $value, $message);
  }

  public function assertFalse($value, string $message = ''): void {
    $this->assertSame(FALSE, $value, $message);
  }

  public function assertNotNull($value, string $message = ''): void {
    if ($value === NULL) {
      $this->fail($message ?: 'Value is NULL');
    }
  }

  public function assertNull($value, string $message = ''): void {
    if ($value !== NULL) {
      $this->fail($message ?: 'Value is not NULL: ' . var_export($value, TRUE));
    }
  }

  public function assertNotEmpty($value, string $message = ''): void {
    if (empty($value)) {
      $this->fail($message ?: 'Value is empty');
    }
  }

  public function assertContains($needle, iterable $haystack, string $message = ''): void {
    foreach ($haystack as $item) {
      if ($item === $needle) {
        return;
      }
    }
    $this->fail($message ?: var_export($needle, TRUE) . ' not found');
  }

  public function addToAssertionCount(int $count): void {
  }

  public function assertGreaterThanOrEqual($expected, $actual, string $message = ''): void {
    if (!($actual >= $expected)) {
      $this->fail($message ?: "$actual is not >= $expected");
    }
  }

  public function assertArrayHasKey($key, array $array, string $message = ''): void {
    if (!array_key_exists($key, $array)) {
      $this->fail($message ?: "Missing key $key");
    }
  }

  public function assertArrayNotHasKey($key, array $array, string $message = ''): void {
    if (array_key_exists($key, $array)) {
      $this->fail($message ?: "Unexpected key $key");
    }
  }

  public function assertStringContainsString(string $needle, string $haystack, string $message = ''): void {
    if (strpos($haystack, $needle) === FALSE) {
      $this->fail($message ?: "'$haystack' does not contain '$needle'");
    }
  }

  public function expectException(string $class): void {
    $this->expectedException = $class;
  }

  public function expectExceptionMessageMatches(string $regex): void {
    $this->expectedMessageRegex = $regex;
  }

  public function matchesExpectedException(\Throwable $e): bool {
    if (!$this->expectedException || !($e instanceof $this->expectedException)) {
      return FALSE;
    }
    return !$this->expectedMessageRegex || preg_match($this->expectedMessageRegex, $e->getMessage());
  }

  public function verifyExpectedException(): void {
    if ($this->expectedException) {
      $this->fail("Expected exception {$this->expectedException} was not thrown");
    }
  }

}
