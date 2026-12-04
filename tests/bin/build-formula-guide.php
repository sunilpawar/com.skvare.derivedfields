<?php
/**
 * Rebuild the generated sections of docs/FORMULAS.md (functions, ready-made
 * formulas) from the code.
 *
 *   php tests/bin/build-formula-guide.php           # rewrite docs/FORMULAS.md
 *   php tests/bin/build-formula-guide.php --check   # exit 1 if it is out of date
 */

require dirname(__DIR__) . '/bootstrap-unit.php';

use Civi\DerivedFields\Formula\GuideBuilder;

$file = GuideBuilder::file();
$current = file_get_contents($file);
$built = GuideBuilder::apply($current);

if (in_array('--check', $argv, TRUE)) {
  if ($built !== $current) {
    fwrite(STDERR, "$file is out of date: run php tests/bin/build-formula-guide.php\n");
    exit(1);
  }
  echo "$file is up to date\n";
  exit(0);
}

if ($built === $current) {
  echo "$file is already up to date\n";
}
else {
  file_put_contents($file, $built);
  echo "Rebuilt $file\n";
}
