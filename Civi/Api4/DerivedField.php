<?php
namespace Civi\Api4;

use Civi\Api4\Action\DerivedField\Cron;
use Civi\Api4\Action\DerivedField\Explain;
use Civi\Api4\Action\DerivedField\Export;
use Civi\Api4\Action\DerivedField\GetFunctions;
use Civi\Api4\Action\DerivedField\Import;
use Civi\Api4\Action\DerivedField\Recompute;
use Civi\Api4\Action\DerivedField\Test;
use Civi\Api4\Action\DerivedField\Validate;

/**
 * Derived fields: calculated fields defined with a spreadsheet-style formula
 * (on a record and its parents) or as a rollup of child records.
 *
 * Provided by the com.skvare.derivedfields extension.
 *
 * @searchable secondary
 * @since 1.0
 * @package Civi\Api4
 */
class DerivedField extends Generic\DAOEntity {

  /**
   * Check a definition without saving it.
   *
   * @param bool $checkPermissions
   * @return \Civi\Api4\Action\DerivedField\Validate
   */
  public static function validate($checkPermissions = TRUE) {
    return (new Validate(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  /**
   * Compute a (possibly unsaved) definition for some records.
   *
   * @param bool $checkPermissions
   * @return \Civi\Api4\Action\DerivedField\Test
   */
  public static function test($checkPermissions = TRUE) {
    return (new Test(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  /**
   * Recompute stored fields.
   *
   * @param bool $checkPermissions
   * @return \Civi\Api4\Action\DerivedField\Recompute
   */
  public static function recompute($checkPermissions = TRUE) {
    return (new Recompute(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  /**
   * EXPLAIN the SQL of a definition.
   *
   * @param bool $checkPermissions
   * @return \Civi\Api4\Action\DerivedField\Explain
   */
  public static function explain($checkPermissions = TRUE) {
    return (new Explain(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  /**
   * Export definitions as portable JSON.
   *
   * @param bool $checkPermissions
   * @return \Civi\Api4\Action\DerivedField\Export
   */
  public static function export($checkPermissions = TRUE) {
    return (new Export(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  /**
   * Import definitions from JSON.
   *
   * @param bool $checkPermissions
   * @return \Civi\Api4\Action\DerivedField\Import
   */
  public static function import($checkPermissions = TRUE) {
    return (new Import(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  /**
   * List the formula functions (for the editor palette).
   *
   * @param bool $checkPermissions
   * @return \Civi\Api4\Action\DerivedField\GetFunctions
   */
  public static function getFunctions($checkPermissions = TRUE) {
    return (new GetFunctions(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  /**
   * Scheduled job: drain the queue and run scheduled recomputes.
   *
   * @param bool $checkPermissions
   * @return \Civi\Api4\Action\DerivedField\Cron
   */
  public static function cron($checkPermissions = TRUE) {
    return (new Cron(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  /**
   * Delete derived fields. A field that other fields read can only be
   * deleted together with them.
   *
   * @param bool $checkPermissions
   * @return \Civi\Api4\Action\DerivedField\Delete
   */
  public static function delete($checkPermissions = TRUE) {
    return (new Action\DerivedField\Delete(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  public static function permissions(): array {
    return [
      'meta' => ['access CiviCRM'],
      'default' => ['administer derivedfields'],
      'get' => [['administer derivedfields', 'view derivedfields runs']],
      'getFunctions' => ['access CiviCRM'],
    ];
  }

  public static function queueStatus($checkPermissions = TRUE) {
    return (new Action\DerivedField\QueueStatus(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  public static function explainValue($checkPermissions = TRUE) {
    return (new Action\DerivedField\ExplainValue(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

  public static function retryFailed($checkPermissions = TRUE) {
    return (new Action\DerivedField\RetryFailed(__CLASS__, __FUNCTION__))->setCheckPermissions($checkPermissions);
  }

}
