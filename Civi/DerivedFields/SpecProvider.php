<?php

namespace Civi\DerivedFields;

use Civi\Api4\Service\Spec\FieldSpec;
use Civi\Api4\Service\Spec\Provider\Generic\SpecProviderInterface;
use Civi\Api4\Service\Spec\RequestSpec;
use Civi\Core\Service\AutoService;
use Civi\DerivedFields\Formula\Type;

/**
 * Registers active virtual derived fields as API4 calculated fields.
 *
 * SearchKit, smart groups built on SearchKit, and any API4 consumer can then
 * select, filter and sort on them. The SQL comes from SqlRenderer.
 *
 * @service civi.derivedfields.spec_provider
 */
class SpecProvider extends AutoService implements SpecProviderInterface {

  /**
   * @inheritDoc
   */
  public function applies(string $entity, string $action): bool {
    if ($action !== 'get') {
      return FALSE;
    }
    $entity = Util::normalizeEntity($entity);
    if (!isset(Util::ENTITIES[$entity])) {
      return FALSE;
    }
    return (bool) Registry::forEntity($entity, 'virtual');
  }

  /**
   * @inheritDoc
   */
  public function modifySpec(RequestSpec $spec): void {
    foreach (Registry::forEntity($spec->getEntity(), 'virtual') as $def) {
      if ($spec->getFieldByName($def['name'])) {
        // Never shadow a real field.
        continue;
      }
      $returnType = $def['return_type'] ?: Type::STRING;
      $field = new FieldSpec($def['name'], $spec->getEntity(), $returnType);
      $field->setLabel($def['label'])
        ->setTitle($def['label'])
        ->setDescription($def['description'] ?: NULL)
        ->setType('Extra')
        ->setColumnName('id')
        ->setReadonly(TRUE)
        ->setInputType(self::inputType($returnType))
        ->setSqlRenderer([SqlRenderer::class, 'renderSpecField']);
      $spec->addFieldSpec($field);
    }
  }

  public static function inputType(string $returnType): string {
    switch ($returnType) {
      case Type::MONEY:
      case Type::FLOAT:
      case Type::INTEGER:
        return 'Number';

      case Type::DATE:
      case Type::TIMESTAMP:
        return 'Date';

      case Type::BOOLEAN:
        return 'Toggle';

      default:
        return 'Text';
    }
  }

}
