<?php

namespace Civi\DerivedFields\Formula;

/**
 * Data types used by the formula language. Names match API4 data_type values.
 */
class Type {

  const INTEGER = 'Integer';
  const FLOAT = 'Float';
  const MONEY = 'Money';
  const STRING = 'String';
  const DATE = 'Date';
  const TIMESTAMP = 'Timestamp';
  const BOOLEAN = 'Boolean';

  /**
   * Unknown or NULL; compatible with everything.
   */
  const ANY = 'Any';

  /**
   * Types a derived field may return.
   */
  const RETURN_TYPES = [
    self::MONEY,
    self::FLOAT,
    self::INTEGER,
    self::STRING,
    self::DATE,
    self::TIMESTAMP,
    self::BOOLEAN,
  ];

  /**
   * Map an API4 data_type to a formula type.
   */
  public static function fromDataType(?string $dataType, bool $serialized = FALSE): string {
    if ($serialized) {
      return self::STRING;
    }
    switch ($dataType) {
      case 'Integer':
      case 'Float':
      case 'Money':
      case 'Date':
      case 'Timestamp':
      case 'Boolean':
        return $dataType;

      case 'Datetime':
        return self::TIMESTAMP;

      case 'String':
      case 'Text':
      case 'Memo':
      case 'Link':
      case 'Email':
      case 'Url':
      case 'Blob':
      case 'Mediumblob':
        return self::STRING;

      default:
        return self::ANY;
    }
  }

  public static function isNumeric(?string $type): bool {
    return in_array($type, [self::INTEGER, self::FLOAT, self::MONEY, self::BOOLEAN, self::ANY], TRUE);
  }

  public static function isDate(?string $type): bool {
    return in_array($type, [self::DATE, self::TIMESTAMP, self::ANY], TRUE);
  }

  public static function isStrictlyNumeric(?string $type): bool {
    return in_array($type, [self::INTEGER, self::FLOAT, self::MONEY], TRUE);
  }

  public static function isStrictlyDate(?string $type): bool {
    return in_array($type, [self::DATE, self::TIMESTAMP], TRUE);
  }

  /**
   * Result type of arithmetic on two numeric operands.
   */
  public static function widenNumeric(string $a, string $b): string {
    if ($a === self::ANY || $b === self::ANY) {
      return ($a === self::ANY) ? ($b === self::ANY ? self::FLOAT : $b) : $a;
    }
    if ($a === self::MONEY || $b === self::MONEY) {
      return self::MONEY;
    }
    if ($a === self::FLOAT || $b === self::FLOAT) {
      return self::FLOAT;
    }
    return self::INTEGER;
  }

  /**
   * Common type for branches of IF/CASE/COALESCE.
   *
   * @param string[] $types
   */
  public static function common(array $types): string {
    $types = array_values(array_filter($types, fn($t) => $t !== self::ANY));
    if (!$types) {
      return self::ANY;
    }
    $unique = array_values(array_unique($types));
    if (count($unique) === 1) {
      return $unique[0];
    }
    if (count(array_filter($unique, [self::class, 'isStrictlyNumeric'])) === count($unique)) {
      return array_reduce($unique, [self::class, 'widenNumeric'], self::INTEGER);
    }
    if (count(array_filter($unique, [self::class, 'isStrictlyDate'])) === count($unique)) {
      return self::TIMESTAMP;
    }
    if (count(array_diff($unique, [self::BOOLEAN, self::INTEGER])) === 0) {
      return self::INTEGER;
    }
    return self::STRING;
  }

  /**
   * Whether a value of type $from can be stored in a field of type $to.
   */
  public static function isAssignable(string $from, string $to): bool {
    if ($from === self::ANY || $from === $to || $to === self::STRING) {
      return TRUE;
    }
    if (self::isStrictlyNumeric($to) && (self::isStrictlyNumeric($from) || $from === self::BOOLEAN)) {
      return TRUE;
    }
    if ($to === self::BOOLEAN && in_array($from, [self::INTEGER], TRUE)) {
      return TRUE;
    }
    if (self::isStrictlyDate($to) && self::isStrictlyDate($from)) {
      return TRUE;
    }
    return FALSE;
  }

}
