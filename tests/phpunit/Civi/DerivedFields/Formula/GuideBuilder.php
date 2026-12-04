<?php

namespace Civi\DerivedFields\Formula;

/**
 * Writes the generated parts of docs/FORMULAS.md (function reference and
 * ready-made formulas) from FunctionRegistry and Recipes, so the guide can't
 * drift from the code.
 *
 *   php tests/bin/build-formula-guide.php           # rewrite docs/FORMULAS.md
 *   php tests/bin/build-formula-guide.php --check   # exit 1 if it is out of date
 */
class GuideBuilder {

  public static function file(): string {
    return dirname(__DIR__, 5) . '/docs/FORMULAS.md';
  }

  /**
   * The document with every generated section rebuilt.
   */
  public static function apply(string $doc): string {
    foreach (['functions' => self::functions(), 'recipes' => self::recipes()] as $name => $body) {
      $begin = "<!-- BEGIN GENERATED: $name -->";
      $end = "<!-- END GENERATED: $name -->";
      $start = strpos($doc, $begin);
      $stop = strpos($doc, $end);
      if ($start === FALSE || $stop === FALSE || $stop < $start) {
        throw new \RuntimeException("Markers for '$name' are missing from " . self::file());
      }
      $doc = substr($doc, 0, $start + strlen($begin)) . "\n" . $body . substr($doc, $stop);
    }
    return $doc;
  }

  public static function functions(): string {
    $byCategory = [];
    foreach (FunctionRegistry::describe() as $fn) {
      $byCategory[$fn['category']][] = $fn;
    }
    $out = '';
    foreach ($byCategory as $category => $fns) {
      $out .= "### $category\n\n| Function | What it does | Example |\n| --- | --- | --- |\n";
      foreach ($fns as $fn) {
        $description = $fn['description'] . ($fn['time_relative'] ? ' *Time-relative.*' : '');
        $out .= '| ' . self::code($fn['signature']) . ' | ' . self::cell($description) . ' | ' . ($fn['example'] !== NULL ? self::code($fn['example']) : '') . " |\n";
      }
      $out .= "\n";
    }
    return $out;
  }

  public static function recipes(): string {
    $out = '';
    foreach (Recipes::all() as $entity => $recipes) {
      $out .= "### $entity\n\n| Field | Formula | Returns |\n| --- | --- | --- |\n";
      foreach ($recipes as $recipe) {
        $out .= '| **' . self::cell($recipe['label']) . '**<br>' . self::cell($recipe['description']) . ' | ' . self::code($recipe['expression']) . ' | ' . $recipe['return_type'] . " |\n";
      }
      $out .= "\n";
    }
    return $out;
  }

  private static function code(string $text): string {
    return '`' . str_replace('|', '\\|', $text) . '`';
  }

  private static function cell(string $text): string {
    return str_replace(['|', "\n"], ['\\|', ' '], $text);
  }

}
