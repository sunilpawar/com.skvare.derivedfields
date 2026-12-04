<?php

namespace Civi\DerivedFields\Formula;

/**
 * "Did you mean" suggestions for misspelled names and values.
 */
class Suggest {

  /**
   * Closest candidates to a misspelled word.
   *
   * @param string $needle
   * @param array $candidates
   *   name => label (label may be NULL).
   * @param int $limit
   *
   * @return string[]
   *   Candidate names, best first.
   */
  public static function closest(string $needle, array $candidates, int $limit = 3): array {
    $n = strtolower($needle);
    if ($n === '') {
      return [];
    }
    $scores = [];
    foreach ($candidates as $name => $label) {
      $name = (string) $name;
      $lname = strtolower($name);
      $llabel = strtolower((string) $label);
      if ($lname === $n || $llabel === $n) {
        $score = 0;
      }
      elseif (strlen($n) >= 3 && (strpos($lname, $n) !== FALSE || ($llabel !== '' && strpos($llabel, $n) !== FALSE))) {
        // Partial words: "status" finds status_id and "Activity Status".
        $score = 1 + abs(strlen($lname) - strlen($n)) / 100;
      }
      else {
        $distance = min(levenshtein($n, $lname), $llabel === '' ? PHP_INT_MAX : levenshtein($n, $llabel));
        if ($distance > max(2, intdiv(strlen($n), 3))) {
          continue;
        }
        $score = 2 + $distance;
      }
      $scores[$name] = $score;
    }
    asort($scores);
    return array_slice(array_keys($scores), 0, $limit);
  }

  /**
   * "a", "a or b", "a, b or c".
   */
  public static function orList(array $items): string {
    if (count($items) <= 1) {
      return (string) reset($items);
    }
    $last = array_pop($items);
    return implode(', ', $items) . ' or ' . $last;
  }

}
