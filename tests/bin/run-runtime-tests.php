<?php

/** Isolated failure-injection tests for the real queue and recompute classes. */
namespace Civi\DerivedFields {
  class Registry {
    public static $definitions = [];
    public static function all() { return self::$definitions; }
    public static function get($id) { return self::$definitions[$id] ?? NULL; }
    public static function isAvailable($def) { return $def['is_active']; }
  }
  class StoredWriter {
    public static $fail = [];
    public static $calls = [];
    public static function recompute($def, $ids, $trigger) {
      self::$calls[] = [$def['id'], $ids];
      if (in_array($def['id'], self::$fail, TRUE)) {
        throw new \RuntimeException('Injected database failure');
      }
      return ['rows_affected' => 1];
    }
  }
  class ChangeTracker {
    public static function affectedByDerived($source, $dependent, $ids) { return $ids; }
  }
}

namespace {
  class CRM_Utils_Time { public static function time() { return time(); } }
  class CRM_Queue_Queue {
    public $items = [];
    public $failCreate = FALSE;
    public function createItem($data, $options = []) {
      if ($this->failCreate) {
        throw new \RuntimeException('Cannot persist retry');
      }
      $this->items[] = (object) ['data' => $data, 'release' => $options['release_time'] ?? 0, 'claimed' => FALSE];
    }
    public function claimItem($lease) {
      $item = $this->items[0] ?? NULL;
      if (!$item || $item->claimed || $item->release > time()) { return NULL; }
      $item->claimed = TRUE;
      return $item;
    }
    public function deleteItem($item) {
      $this->items = array_values(array_filter($this->items, fn($candidate) => $candidate !== $item));
    }
    public function numberOfItems() { return count($this->items); }
  }
  class Civi {
    public static $queues = [];
    public static function queue($name, $options) { return self::$queues[$name] ??= new CRM_Queue_Queue(); }
    public static function settings() { return new class { public function get($name) { return NULL; } }; }
  }

  require dirname(__DIR__) . '/bootstrap-unit.php';
  use Civi\DerivedFields\Registry;
  use Civi\DerivedFields\Recomputer;
  use Civi\DerivedFields\RecomputeQueue;
  use Civi\DerivedFields\StoredWriter;

  $checks = 0;
  function check($condition, $message) {
    global $checks;
    if (!$condition) { throw new RuntimeException($message); }
    $checks++;
  }
  function resetScenario() {
    Civi::$queues = [];
    Registry::$definitions = [
      1 => ['id' => 1, 'is_active' => TRUE, 'storage' => 'stored', 'compiled' => ['derived_refs' => []]],
      2 => ['id' => 2, 'is_active' => TRUE, 'storage' => 'stored', 'compiled' => ['derived_refs' => [1]]],
    ];
    StoredWriter::$calls = [];
    StoredWriter::$fail = [];
  }
  resetScenario();
  StoredWriter::$fail = [1];
  RecomputeQueue::enqueue([1 => [17, 18]], 'change');
  $result = RecomputeQueue::drain(time() + 1);
  check($result['retried'] === 1 && count($result['errors']) === 1, 'Failure must be reported and retried');
  $item = RecomputeQueue::queue()->items[0];
  check($item->data['ids'] === [17, 18], 'Retry must retain original record IDs');
  check($item->release >= time() + 59, 'Retry must be delayed');
  for ($i = 1; $i < RecomputeQueue::MAX_ATTEMPTS; $i++) {
    RecomputeQueue::queue()->items[0]->release = 0;
    $result = RecomputeQueue::drain(time() + 1);
  }
  check(RecomputeQueue::count() === 0 && RecomputeQueue::failedQueue()->numberOfItems() === 1, 'Exhausted jobs must be retained separately');
  check(RecomputeQueue::failedQueue()->items[0]->data['attempts'] === 5, 'Retries must be bounded');
  StoredWriter::$fail = [];
  check(RecomputeQueue::retryFailed() === 1, 'Manual retry must restore failed work');
  check(RecomputeQueue::failedQueue()->numberOfItems() === 0, 'Manual retry must remove archived job after enqueue');
  $result = RecomputeQueue::drain(time() + 1);
  check($result['errors'] === [] && RecomputeQueue::count() === 0, 'Recovered jobs must complete');

  resetScenario();
  StoredWriter::$fail = [2];
  RecomputeQueue::enqueue([1 => [17]], 'change');
  $result = RecomputeQueue::drain(time() + 1);
  check($result['retried'] === 1, 'A propagated failure must retry its source work');
  check(RecomputeQueue::queue()->items[0]->data['field_id'] === 1, 'Propagation retries must preserve the source field');

  // A successful full source run does not mean its failed dependent finished.
  Registry::$definitions[1]['needs_recompute'] = FALSE;
  Registry::$definitions[1]['last_full_run_date'] = date('Y-m-d H:i:s');
  RecomputeQueue::queue()->items[0]->submit_time = date('Y-m-d H:i:s');
  RecomputeQueue::queue()->items[0]->data['ids'] = NULL;
  RecomputeQueue::queue()->items[0]->release = 0;
  StoredWriter::$calls = [];
  StoredWriter::$fail = [];
  RecomputeQueue::drain(time() + 1);
  check(array_column(StoredWriter::$calls, 0) === [1, 2], 'A retry must not be skipped based on a successful full source run');

  resetScenario();
  StoredWriter::$fail = [1];
  $result = Recomputer::run([2 => [17], 1 => [17]], 'manual');
  check(count(StoredWriter::$calls) === 1, 'Dependent must not write after upstream failure');
  check(isset($result[2]) && is_string($result[2]), 'Blocked dependent must report an error');

  resetScenario();
  StoredWriter::$fail = [1];
  RecomputeQueue::queue()->createItem(['field_id' => 1, 'ids' => NULL, 'attempts' => 4]);
  RecomputeQueue::failedQueue()->failCreate = TRUE;
  try {
    RecomputeQueue::drain(time() + 1);
    throw new RuntimeException('Expected persistence failure');
  }
  catch (RuntimeException $e) {
    check($e->getMessage() === 'Cannot persist retry', 'Expected archive persistence failure');
  }
  check(RecomputeQueue::count() === 1, 'Original work must survive when retry persistence fails');

  resetScenario();
  Recomputer::run([1 => [17, 18]], 'cron', time() - 1);
  check(StoredWriter::$calls === [], 'Expired cron budget must not start a field');
  check(RecomputeQueue::queue()->items[0]->data['ids'] === [17, 18], 'Deadline must preserve remaining work');
  echo "$checks runtime regression checks passed\n";
}
