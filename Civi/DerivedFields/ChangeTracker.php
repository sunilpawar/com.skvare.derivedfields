<?php

namespace Civi\DerivedFields;

/**
 * Turns record changes into recompute work for stored fields.
 *
 * Hooks feed it changed record IDs; it buffers and de-duplicates them for the
 * whole request (an import touching one contact 40 times queues it once),
 * then at the end of the request either recomputes inline (small batches) or
 * hands the work to the recompute queue.
 *
 * Set \Civi::$statics['derivedfields.defer'] = TRUE (or the
 * derivedfields_defer setting) to skip on-change work entirely and rely on
 * the scheduled job.
 */
class ChangeTracker {

  /**
   * More affected records than this for one change: recompute the whole
   * field instead of listing IDs.
   */
  const FULL_THRESHOLD = 50000;

  /**
   * @var array
   *   entity => [id => TRUE]
   */
  private static $changed = [];

  /**
   * Parent IDs captured before a child record was edited or deleted.
   *
   * @var array
   *   field ID => [parent id => TRUE]
   */
  private static $parents = [];

  /**
   * @var bool
   */
  private static $flushRegistered = FALSE;

  /**
   * Re-entrancy guard: recomputes must not feed back into the tracker.
   *
   * @var bool
   */
  private static $flushing = FALSE;

  /**
   * 'queue' while an import runs in this process and the
   * derivedfields_import_mode setting says to leave its work to the
   * scheduled job; NULL otherwise.
   *
   * @var string|null
   */
  private static $importMode = NULL;

  public static function isDeferred(): bool {
    return !empty(\Civi::$statics['derivedfields.defer']) || (bool) \Civi::settings()->get('derivedfields_defer');
  }

  /**
   * Turn deferral on or off for the rest of this request.
   */
  public static function defer(bool $defer = TRUE): void {
    \Civi::$statics['derivedfields.defer'] = $defer;
  }

  // ---------------------------------------------------------------- Imports

  /**
   * Treat changes from now on as part of an import, handled as the
   * derivedfields_import_mode setting says. CiviCRM's own imports do this
   * for every batch (see onQueueTaskStart()). Custom import code can call
   * it too, and must call endImport() when done.
   */
  public static function beginImport(): void {
    self::$importMode = (\Civi::settings()->get('derivedfields_import_mode') === 'immediate') ? NULL : 'queue';
  }

  /**
   * End of an import, or of one import batch: hand what it changed to the
   * recompute queue, then go back to the usual handling.
   */
  public static function endImport(): void {
    if (self::$importMode === NULL) {
      return;
    }
    try {
      self::flush(TRUE);
    }
    catch (\Throwable $e) {
      // Never fail the import over this; the scheduled full recompute catches up.
      \Civi::log('derivedfields')->error('Derived fields: could not queue import changes: {message}', ['message' => $e->getMessage()]);
    }
    finally {
      self::$importMode = NULL;
    }
  }

  public static function isImporting(): bool {
    return self::$importMode !== NULL;
  }

  /**
   * civi.queue.runTask.start: a batch of a CiviCRM import is starting.
   */
  public static function onQueueTaskStart($event): void {
    if (self::isImportTask($event->task ?? NULL)) {
      self::beginImport();
    }
  }

  /**
   * civi.queue.runTask.finally: the batch finished (or failed).
   */
  public static function onQueueTaskFinally($event): void {
    if (self::isImportTask($event->task ?? NULL)) {
      self::endImport();
    }
  }

  /**
   * Whether a queue task is a batch of a CiviCRM import. Every import type
   * (contacts, contributions, memberships, participants, activities, custom
   * data) runs as CRM_Import_Parser subclass::runJob tasks.
   */
  public static function isImportTask($task): bool {
    if (!($task instanceof \CRM_Queue_Task) || !is_array($task->callback) || count($task->callback) !== 2) {
      return FALSE;
    }
    [$class, $method] = array_values($task->callback);
    return $method === 'runJob' && is_string($class) && is_a($class, \CRM_Import_Parser::class, TRUE);
  }

  /**
   * Dependency rows grouped by source entity (cached per request).
   */
  public static function dependencyMap(): array {
    $map = &\Civi::$statics[__CLASS__]['deps'];
    if ($map === NULL) {
      $map = [];
      if (!\CRM_Core_DAO::checkTableExists('civicrm_derived_field_dependency')) {
        return $map;
      }
      $dao = \CRM_Core_DAO::executeQuery('
        SELECT d.derived_field_id, d.source_entity, d.source_field, d.via_path
        FROM civicrm_derived_field_dependency d
        INNER JOIN civicrm_derived_field f ON f.id = d.derived_field_id AND f.is_active = 1');
      while ($dao->fetch()) {
        $map[$dao->source_entity][] = [
          'field_id' => (int) $dao->derived_field_id,
          'source_field' => $dao->source_field,
          'via' => (string) $dao->via_path,
        ];
      }
    }
    return $map;
  }

  /**
   * Whether any active field depends on an entity.
   */
  public static function isTracked(string $entity): bool {
    return !empty(self::dependencyMap()[$entity]);
  }

  // ----------------------------------------------------------------- Hooks

  /**
   * hook_civicrm_pre: remember the parents a rollup counts a record under
   * before it is edited (it may move to another parent) or deleted
   * (afterwards it can no longer be looked up). They are recomputed with
   * the rest of the request's changes.
   *
   * - The rollup's own child (e.g. a line item): its current parent.
   * - A record the child's link passes through (e.g. the contribution in
   *   LineItem "contribution_id.contact_id"): the parents of its children.
   *   On edit only when the next part of the link is being saved (e.g.
   *   contact_id): nothing else can move them.
   *
   * @param string $op
   * @param string|null $objectName
   * @param int|null $id
   * @param array|null $params
   *   The values being saved; on delete, usually the record.
   */
  public static function onPre(string $op, ?string $objectName, $id, $params = []): void {
    if (self::$flushing || !$id || !in_array($op, ['edit', 'delete'], TRUE) || self::isDeferred()) {
      return;
    }
    $entity = Util::normalizeEntity($objectName);
    if (!$entity || !self::isTracked($entity)) {
      return;
    }
    $params = is_array($params) ? $params : [];
    $seen = [];
    foreach (self::dependencyMap()[$entity] as $dep) {
      $key = $dep['field_id'] . '|' . $dep['via'];
      if (isset($seen[$key])) {
        continue;
      }
      $seen[$key] = TRUE;
      $def = Registry::get($dep['field_id']);
      if (!$def || $def['type'] !== 'rollup' || empty($def['compiled']['definition'])) {
        continue;
      }
      $rollup = $def['compiled']['definition'];
      if ($dep['via'] === '') {
        if ($rollup['child'] !== $entity) {
          continue;
        }
        $childIds = self::childIdsBeforeWrite($entity, $op, (int) $id, $params);
      }
      else {
        $childIds = self::childIdsThroughLink($rollup, $dep['via'], $op, (int) $id, $params);
        if ($childIds === NULL) {
          // Too many children to list: recompute every record of the field.
          RecomputeQueue::enqueue([(int) $def['id'] => NULL], 'change');
          continue;
        }
      }
      if (!$childIds) {
        continue;
      }
      foreach (self::linkValues($rollup['child'], $rollup['link'], $childIds) as $parentId) {
        self::$parents[$def['id']][$parentId] = TRUE;
      }
      self::registerFlush();
    }
  }

  /**
   * IDs of the rollup child records about to be written.
   *
   * CRM_Price_BAO_LineItem::deleteLineItems() calls the delete hook with
   * the ID of the contribution, membership or participant whose line items
   * it then deletes in one query (and calls no post hook). The line items
   * it is about to delete are those with that entity_id.
   *
   * @return int[]
   */
  private static function childIdsBeforeWrite(string $entity, string $op, int $id, array $params): array {
    $ids = [$id];
    if ($entity === 'LineItem' && $op === 'delete' && empty($params['id'])) {
      $dao = \CRM_Core_DAO::executeQuery("SELECT id FROM civicrm_line_item WHERE entity_id = %1 AND entity_table IN ('civicrm_contribution', 'civicrm_membership', 'civicrm_participant')", [
        1 => [$id, 'Integer'],
      ]);
      while ($dao->fetch()) {
        $ids[] = (int) $dao->id;
      }
    }
    return array_values(array_unique($ids));
  }

  /**
   * IDs of rollup children whose link passes through a record about to be
   * written, when the write can change the parent they link to.
   *
   * @param array $rollup
   *   Compiled rollup definition.
   * @param string $via
   *   Path from the child to the record (e.g. contribution_id).
   *
   * @return int[]|null
   *   NULL when too many to list.
   */
  private static function childIdsThroughLink(array $rollup, string $via, string $op, int $id, array $params): ?array {
    if (strpos($rollup['link'], $via . '.') !== 0) {
      // The record supplies a value being aggregated, not the link: the
      // child keeps its parent, and the post-write recompute covers it.
      return [];
    }
    if ($op === 'edit') {
      $next = explode('.', substr($rollup['link'], strlen($via) + 1))[0];
      if (!array_key_exists($next, $params)) {
        return [];
      }
    }
    return self::lookup($rollup['child'], $via, [$id]);
  }

  /**
   * hook_civicrm_postCommit.
   */
  public static function onPostCommit(string $op, ?string $objectName, $id): void {
    if (self::$flushing || !$id || self::isDeferred()) {
      return;
    }
    $entity = Util::normalizeEntity($objectName);
    if (!$entity) {
      return;
    }
    if ($op === 'merge' && $entity === 'Contact') {
      // Belongings moved by SQL: recompute everything on the survivor.
      self::recomputeAllFor('Contact', [(int) $id]);
      return;
    }
    if (in_array($op, ['create', 'edit', 'delete', 'restore', 'update'], TRUE)) {
      self::changed($entity, [(int) $id]);
    }
  }

  /**
   * hook_civicrm_custom: custom values changed on a record.
   */
  public static function onCustom(string $op, int $groupId, int $entityId): void {
    if (self::$flushing || !$entityId || self::isDeferred()) {
      return;
    }
    $groups = &\Civi::$statics[__CLASS__]['groups'];
    if (!isset($groups[$groupId])) {
      $group = \CRM_Core_DAO::executeQuery('SELECT name, extends FROM civicrm_custom_group WHERE id = %1', [1 => [$groupId, 'Integer']]);
      $groups[$groupId] = $group->fetch() ? ['name' => $group->name, 'extends' => $group->extends] : NULL;
    }
    $group = $groups[$groupId];
    if (!$group || Util::isOwnedGroupName($group['name'])) {
      return;
    }
    $extends = $group['extends'];
    $entity = (in_array($extends, Util::CONTACT_TYPES, TRUE) || $extends === 'Contact') ? 'Contact' : $extends;
    self::changed($entity, [$entityId]);
  }

  /**
   * Record that records of an entity changed.
   */
  public static function changed(string $entity, array $ids): void {
    if (!self::isTracked($entity)) {
      return;
    }
    foreach ($ids as $id) {
      self::$changed[$entity][(int) $id] = TRUE;
    }
    self::registerFlush();
    // Long-running processes (imports): don't let the buffer grow forever.
    if (count(self::$changed[$entity]) >= 5000) {
      self::flush(TRUE);
    }
  }

  /**
   * Recompute every stored field of an entity for some records.
   */
  public static function recomputeAllFor(string $entity, array $ids): void {
    foreach (Registry::forEntity($entity) as $def) {
      foreach ($ids as $id) {
        self::$parents[$def['id']][(int) $id] = TRUE;
      }
    }
    self::changed($entity, $ids);
    self::registerFlush();
  }

  private static function registerFlush(): void {
    if (!self::$flushRegistered) {
      self::$flushRegistered = TRUE;
      register_shutdown_function([self::class, 'flushAtShutdown']);
    }
  }

  public static function flushAtShutdown(): void {
    try {
      self::flush();
    }
    catch (\Throwable $e) {
      \Civi::log('derivedfields')->error('Derived fields: on-change recompute failed: {message}', ['message' => $e->getMessage()]);
    }
  }

  /**
   * Process buffered changes now.
   *
   * @param bool $forceQueue
   *   Queue the work instead of recomputing inline.
   *
   * @return array
   *   field ID => int[] IDs (or NULL for all) that were processed or queued
   */
  public static function flush(bool $forceQueue = FALSE): array {
    if (self::$flushing || (!self::$changed && !self::$parents)) {
      return [];
    }
    $changed = self::$changed;
    $parents = self::$parents;
    self::$changed = self::$parents = [];

    self::$flushing = TRUE;
    try {
      $work = self::resolve($changed, $parents);
      if (!$work) {
        return [];
      }
      $total = 0;
      foreach ($work as $ids) {
        $total += ($ids === NULL) ? PHP_INT_MAX / 2 : count($ids);
      }
      $inlineLimit = (int) (\Civi::settings()->get('derivedfields_inline_limit') ?? 200);
      if ($forceQueue || self::$importMode === 'queue' || $total > $inlineLimit) {
        RecomputeQueue::enqueue($work, 'change');
      }
      else {
        $results = Recomputer::run($work, 'change');
        if (array_filter($results, 'is_string')) {
          // Keep the original work (including propagation) after an inline
          // failure so a transient problem can recover through cron.
          RecomputeQueue::enqueue($work, 'change');
        }
      }
      return $work;
    }
    finally {
      self::$flushing = FALSE;
    }
  }

  /**
   * Discard buffered changes (used by tests and dry runs).
   */
  public static function reset(): void {
    self::$changed = self::$parents = [];
  }

  /**
   * Work implied by changed records.
   *
   * @return array
   *   field ID => int[] record IDs or NULL (all records)
   */
  public static function resolve(array $changed, array $parents): array {
    $work = [];
    $add = function (int $fieldId, ?array $ids) use (&$work) {
      if (array_key_exists($fieldId, $work) && $work[$fieldId] === NULL) {
        return;
      }
      if ($ids === NULL) {
        $work[$fieldId] = NULL;
        return;
      }
      if ($ids) {
        $work[$fieldId] = array_values(array_unique(array_merge($work[$fieldId] ?? [], $ids)));
      }
    };
    $map = self::dependencyMap();
    foreach ($changed as $entity => $idSet) {
      $ids = array_keys($idSet);
      $seen = [];
      foreach ($map[$entity] ?? [] as $dep) {
        $key = $dep['field_id'] . '|' . $dep['via'];
        if (isset($seen[$key])) {
          continue;
        }
        $seen[$key] = TRUE;
        $def = Registry::get($dep['field_id']);
        if (!$def || !$def['is_active']) {
          continue;
        }
        $add($def['id'], self::affected($def, $dep['via'], $ids));
      }
    }
    foreach ($parents as $fieldId => $idSet) {
      $add((int) $fieldId, array_keys($idSet));
    }
    return $work;
  }

  /**
   * Records of a field affected by changes to source records reached via
   * a path.
   *
   * @return int[]|null
   *   NULL when too many to list (recompute everything).
   */
  public static function affected(array $def, string $via, array $sourceIds): ?array {
    if ($def['type'] === 'rollup') {
      $rollup = $def['compiled']['definition'] ?? NULL;
      if (!$rollup) {
        return [];
      }
      $childIds = ($via === '') ? $sourceIds : self::lookup($rollup['child'], $via, $sourceIds);
      if ($childIds === NULL) {
        return NULL;
      }
      return self::linkValues($rollup['child'], $rollup['link'], $childIds);
    }
    if ($def['type'] === 'sql') {
      // Raw SQL fields have no known dependencies; the scheduled job owns them.
      return [];
    }
    return ($via === '') ? $sourceIds : self::lookup($def['entity'], $via, $sourceIds);
  }

  /**
   * Records of $dependentId affected when derived field $source changed for
   * $ids.
   */
  public static function affectedByDerived(array $source, int $dependentId, array $ids): ?array {
    $dependent = Registry::get($dependentId);
    if (!$dependent) {
      return [];
    }
    $out = [];
    foreach (self::dependencyMap()[$source['entity']] ?? [] as $dep) {
      if ($dep['field_id'] !== $dependentId || $dep['source_field'] !== $source['api_name']) {
        continue;
      }
      $affected = self::affected($dependent, $dep['via'], $ids);
      if ($affected === NULL) {
        return NULL;
      }
      $out = array_merge($out, $affected);
    }
    return array_values(array_unique($out));
  }

  /**
   * IDs of $entity records whose $via path points at one of $ids.
   *
   * @return int[]|null
   */
  public static function lookup(string $entity, string $via, array $ids): ?array {
    $out = [];
    foreach (array_chunk($ids, 1000) as $chunk) {
      $rows = civicrm_api4($entity, 'get', [
        'checkPermissions' => FALSE,
        'select' => ['id'],
        'where' => [[$via, 'IN', $chunk]],
        'limit' => self::FULL_THRESHOLD + 1,
      ]);
      foreach ($rows as $row) {
        $out[(int) $row['id']] = TRUE;
      }
      if (count($out) > self::FULL_THRESHOLD) {
        return NULL;
      }
    }
    return array_keys($out);
  }

  /**
   * Values of a child's link field (the parent IDs).
   *
   * @return int[]
   */
  public static function linkValues(string $child, string $link, array $childIds): array {
    $out = [];
    foreach (array_chunk($childIds, 1000) as $chunk) {
      $rows = civicrm_api4($child, 'get', [
        'checkPermissions' => FALSE,
        'select' => [$link],
        'where' => [['id', 'IN', $chunk]],
      ]);
      foreach ($rows as $row) {
        if (!empty($row[$link])) {
          $out[(int) $row[$link]] = TRUE;
        }
      }
    }
    return array_keys($out);
  }

}
