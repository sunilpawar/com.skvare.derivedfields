<?php

namespace Civi\Api4\Action\DerivedField;

use Civi\Api4\Generic\AbstractAction;
use Civi\Api4\Generic\Result;
use Civi\DerivedFields\Porter;
use CRM_Derivedfields_ExtensionUtil as E;

/**
 * Import definitions from JSON, matching existing fields by entity + name.
 *
 * Pass `json` (text), `fields` (array), or `pack` (a bundled starter pack,
 * e.g. "synopsis-defaults").
 *
 * @method $this setJson(string $json)
 * @method $this setFields(array $fields)
 * @method $this setPack(string $pack)
 * @method $this setUpdate(bool $update)
 * @method $this setDryRun(bool $dryRun)
 */
class Import extends AbstractAction {

  /**
   * Export JSON text.
   *
   * @var string|null
   */
  protected $json;

  /**
   * Definitions as an array (alternative to json).
   *
   * @var array|null
   */
  protected $fields;

  /**
   * Name of a bundled starter pack in the extension's starter/ directory.
   *
   * @var string|null
   */
  protected $pack;

  /**
   * Update fields that already exist (otherwise skip them).
   *
   * @var bool
   */
  protected $update = TRUE;

  /**
   * Validate only.
   *
   * @var bool
   */
  protected $dryRun = FALSE;

  public function _run(Result $result) {
    if ($this->pack) {
      if (!preg_match('/^[a-z0-9_-]+$/', $this->pack)) {
        throw new \CRM_Core_Exception(E::ts('Invalid pack name.'));
      }
      $file = E::path('starter/' . $this->pack . '.json');
      if (!is_readable($file)) {
        throw new \CRM_Core_Exception(E::ts('Starter pack "%1" not found.', [1 => $this->pack]));
      }
      $data = file_get_contents($file);
    }
    elseif ($this->fields !== NULL) {
      $data = ['fields' => $this->fields];
    }
    elseif ($this->json !== NULL) {
      $data = $this->json;
    }
    else {
      throw new \CRM_Core_Exception(E::ts('Provide json, fields or pack.'));
    }
    foreach (Porter::import($data, (bool) $this->update, (bool) $this->dryRun, $this->getCheckPermissions()) as $row) {
      $result[] = $row;
    }
  }

}
