<?php

namespace Civi\DerivedFields\Formula;

/**
 * Error raised while parsing, resolving or compiling a formula.
 *
 * Carries the line and column (both 1-based) of the offending token so the
 * editor can underline it.
 */
class FormulaException extends \Exception {

  /**
   * @var int|null
   */
  protected $formulaLine;

  /**
   * @var int|null
   */
  protected $formulaColumn;

  /**
   * How to fix it, shown under the message in the editor.
   *
   * @var string|null
   */
  protected $hint;

  public function __construct(string $message, ?int $line = NULL, ?int $column = NULL, ?\Throwable $previous = NULL) {
    $this->formulaLine = $line;
    $this->formulaColumn = $column;
    if ($line !== NULL) {
      $message .= sprintf(' (line %d, column %d)', $line, $column);
    }
    parent::__construct($message, 0, $previous);
  }

  public static function at(string $message, ?Node $node): self {
    return new self($message, $node ? $node->line : NULL, $node ? $node->column : NULL);
  }

  /**
   * Attach a "how to fix" hint.
   *
   * @return $this
   */
  public function withHint(?string $hint): self {
    $this->hint = ($hint === '') ? NULL : $hint;
    return $this;
  }

  public function getHint(): ?string {
    return $this->hint;
  }

  public function getFormulaLine(): ?int {
    return $this->formulaLine;
  }

  public function getFormulaColumn(): ?int {
    return $this->formulaColumn;
  }

  /**
   * Message without the position suffix.
   */
  public function getPlainMessage(): string {
    return preg_replace('/ \(line \d+, column \d+\)$/', '', $this->getMessage());
  }

  public function toArray(): array {
    return [
      'message' => $this->getPlainMessage(),
      'line' => $this->formulaLine,
      'column' => $this->formulaColumn,
      'hint' => $this->hint,
    ];
  }

}
