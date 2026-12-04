<?php

namespace Civi\DerivedFields\Formula;

/**
 * Compiles a formula AST to a SQL template.
 *
 * The output is a portable template, not final SQL. It contains:
 *  - [[f:N]]   the SQL for field reference N, supplied at render time by the
 *              API4 query (which adds joins and ACL clauses)
 *  - [[o:N]]   an option-label CASE for field reference N
 *  - [[p:N]]   bound literal N
 *  - [[rt:X]]  a runtime value (today, now, fiscal year settings)
 *
 * The template itself only ever contains text from this class and the
 * function dialect table.
 */
class Compiler {

  const BLANK_PROPAGATE = 'propagate';

  const BLANK_ZERO = 'zero';

  /**
   * @var Resolver
   */
  private $resolver;

  /**
   * @var string
   */
  private $entity;

  /**
   * @var string
   */
  private $blankMode = self::BLANK_PROPAGATE;

  /**
   * Name of the derived field being compiled, to catch self-references.
   *
   * @var string|null
   */
  private $selfName;

  /**
   * @var array
   */
  private $fields = [];

  /**
   * @var array
   */
  private $options = [];

  /**
   * @var array
   */
  private $params = [];

  /**
   * @var array
   */
  private $runtime = [];

  /**
   * @var array
   */
  private $dependencies = [];

  /**
   * @var array
   */
  private $derivedRefs = [];

  /**
   * @var array
   */
  private $references = [];

  /**
   * Comparisons of an option field with a text value, checked against the
   * option list by the caller (see OptionCheck).
   *
   * @var array
   */
  private $optionChecks = [];

  /**
   * @var bool
   */
  private $timeRelative = FALSE;

  public function __construct(Resolver $resolver, string $entity, array $options = []) {
    $this->resolver = $resolver;
    $this->entity = $entity;
    $this->blankMode = $options['blank_mode'] ?? self::BLANK_PROPAGATE;
    $this->selfName = $options['self_name'] ?? NULL;
  }

  /**
   * Parse and compile a formula in one step.
   *
   * @param string $expression
   * @param string $entity
   * @param \Civi\DerivedFields\Formula\SchemaInterface $schema
   * @param array $options
   *   - blank_mode: 'propagate' (default) or 'zero'
   *   - return_type: declared return type; checked against the inferred type
   *   - self_name: name of the field being defined
   *
   * @return array
   *   Compiled formula (see self::result()).
   * @throws FormulaException
   */
  public static function compileFormula(string $expression, string $entity, SchemaInterface $schema, array $options = []): array {
    $ast = Parser::parse($expression);
    $compiler = new self(new Resolver($schema), $entity, $options);
    return $compiler->compile($ast, $options['return_type'] ?? NULL);
  }

  /**
   * @throws FormulaException
   */
  public function compile(Node $ast, ?string $returnType = NULL): array {
    [$sql, $type] = $this->node($ast);
    if ($returnType) {
      if (!in_array($returnType, Type::RETURN_TYPES, TRUE)) {
        throw new FormulaException("Unknown return type '$returnType'.");
      }
      if (!Type::isAssignable($type, $returnType)) {
        throw FormulaException::at("The formula produces $type but the field returns $returnType.", $ast)
          ->withHint("Set Returns to Automatic, or to a type that fits $type.");
      }
    }
    else {
      $returnType = ($type === Type::ANY) ? Type::STRING : $type;
    }
    return [
      'version' => 1,
      'sql' => $sql,
      'fields' => $this->fields,
      'options' => $this->options,
      'params' => $this->params,
      'runtime' => array_keys($this->runtime),
      'inferred_type' => $type,
      'return_type' => $returnType,
      'time_relative' => $this->timeRelative,
      'dependencies' => array_values($this->dependencies),
      'derived_refs' => array_values(array_unique($this->derivedRefs)),
      'references' => array_values($this->references),
      'option_checks' => $this->optionChecks,
    ];
  }

  /**
   * Register a bound literal and return its placeholder.
   *
   * @param mixed $value
   * @param string $type
   *   'String', 'Integer' or 'Float'.
   */
  public function literal($value, string $type): string {
    $key = count($this->params);
    $this->params[$key] = ['value' => $value, 'type' => $type];
    return "[[p:$key]]";
  }

  /**
   * Placeholder for a value supplied at render time.
   */
  public function runtime(string $name): string {
    $this->runtime[$name] = TRUE;
    if (in_array($name, ['today', 'now'], TRUE)) {
      $this->timeRelative = TRUE;
    }
    return "[[rt:$name]]";
  }

  /**
   * Placeholder for an option label lookup.
   *
   * @throws FormulaException
   */
  public function optionLabel(Node $fieldNode, string $suffix): string {
    if ($fieldNode->kind !== 'field') {
      throw FormulaException::at('OPTION_LABEL() needs a field reference, e.g. OPTION_LABEL({financial_type_id}).', $fieldNode)
        ->withHint('Or add :label to the field instead: {financial_type_id:label}.');
    }
    $resolved = $this->resolveField($fieldNode);
    if (empty($resolved['field']['has_options'])) {
      throw FormulaException::at("{" . $fieldNode->value . "} has no option list, so it has no labels.", $fieldNode)
        ->withHint('Only fields with a list of choices (statuses, types...) have :name and :label. Remove the suffix: {' . $fieldNode->value . '}.');
    }
    $fieldKey = $this->fieldKey($resolved['path']);
    $key = count($this->options);
    $this->options[$key] = ['field' => $fieldKey, 'suffix' => $suffix];
    return "[[o:$key]]";
  }

  private function fieldKey(string $path): int {
    $key = array_search($path, $this->fields, TRUE);
    if ($key === FALSE) {
      $key = count($this->fields);
      $this->fields[$key] = $path;
    }
    return $key;
  }

  private function resolveField(Node $node): array {
    if ($this->selfName !== NULL && $node->value === $this->selfName) {
      throw FormulaException::at("A field cannot reference itself ({" . $node->value . "}).", $node)
        ->withHint('Use the fields this value is calculated from instead.');
    }
    $resolved = $this->resolver->resolve($this->entity, $node->value, $node);
    $node->path = $resolved['path'];
    $node->meta = $resolved['field'];
    foreach (Resolver::dependenciesFor($resolved) as $dep) {
      $this->dependencies[$dep['entity'] . '|' . $dep['field'] . '|' . $dep['via']] = $dep;
    }
    if ($resolved['derived']) {
      $this->derivedRefs[] = (int) $resolved['derived']['id'];
      if (!empty($resolved['derived']['time_relative'])) {
        $this->timeRelative = TRUE;
      }
    }
    $this->references[$resolved['path']] = [
      'ref' => $node->value,
      'path' => $resolved['path'],
      'type' => $resolved['type'],
      'entity' => $resolved['entity'],
      'derived_field_id' => $resolved['derived']['id'] ?? NULL,
    ];
    return $resolved;
  }

  /**
   * Compile one node.
   *
   * @return array
   *   [sql, type]
   * @throws FormulaException
   */
  private function node(Node $node): array {
    switch ($node->kind) {
      case 'number':
        $isInt = (strpos((string) $node->value, '.') === FALSE);
        $node->type = $isInt ? Type::INTEGER : Type::FLOAT;
        return [$this->literal($node->value, $isInt ? 'Integer' : 'Float'), $node->type];

      case 'string':
        $node->type = Type::STRING;
        return [$this->literal($node->value, 'String'), Type::STRING];

      case 'bool':
        $node->type = Type::BOOLEAN;
        return [$node->value ? '1' : '0', Type::BOOLEAN];

      case 'null':
        $node->type = Type::ANY;
        return ['NULL', Type::ANY];

      case 'field':
        return $this->field($node);

      case 'unary':
        return $this->unary($node);

      case 'binary':
        return $this->binary($node);

      case 'between':
        return $this->between($node);

      case 'call':
        return $this->call($node);
    }
    throw FormulaException::at('Unsupported expression', $node);
  }

  private function field(Node $node): array {
    if ($node->suffix) {
      $node->type = Type::STRING;
      return [$this->optionLabel($node, $node->suffix), Type::STRING];
    }
    $resolved = $this->resolveField($node);
    $type = $resolved['type'];
    $sql = '[[f:' . $this->fieldKey($resolved['path']) . ']]';
    if ($this->blankMode === self::BLANK_ZERO) {
      if (Type::isStrictlyNumeric($type)) {
        $sql = "COALESCE($sql, 0)";
      }
      elseif ($type === Type::STRING) {
        $sql = "COALESCE($sql, '')";
      }
    }
    $node->type = $type;
    return [$sql, $type];
  }

  private function unary(Node $node): array {
    [$sql, $type] = $this->node($node->args[0]);
    if ($node->value === 'NOT') {
      $node->type = Type::BOOLEAN;
      return ["(NOT $sql)", Type::BOOLEAN];
    }
    if (!Type::isNumeric($type)) {
      throw FormulaException::at("Cannot negate a $type value.", $node);
    }
    $node->type = ($type === Type::BOOLEAN) ? Type::INTEGER : $type;
    return ["(-$sql)", $node->type];
  }

  private function binary(Node $node): array {
    $op = $node->value;
    [$l, $lt] = $this->node($node->args[0]);
    [$r, $rt] = $this->node($node->args[1]);

    switch ($op) {
      case 'AND':
      case 'OR':
        $node->type = Type::BOOLEAN;
        return ["($l $op $r)", Type::BOOLEAN];

      case '&':
        $node->type = Type::STRING;
        return ['CONCAT(' . FunctionRegistry::asText($l, $lt, $this) . ', ' . FunctionRegistry::asText($r, $rt, $this) . ')', Type::STRING];

      case '=':
      case '!=':
        if ($node->args[1]->kind === 'null' || $node->args[0]->kind === 'null') {
          $subject = ($node->args[1]->kind === 'null') ? $l : $r;
          $node->type = Type::BOOLEAN;
          return ["($subject IS " . ($op === '=' ? '' : 'NOT ') . 'NULL)', Type::BOOLEAN];
        }
        // Fall through.
      case '<':
      case '>':
      case '<=':
      case '>=':
        $this->checkComparable($lt, $rt, $node);
        if ($op === '=' || $op === '!=') {
          $this->recordOptionCheck($node->args[0], $node->args[1]);
          $this->recordOptionCheck($node->args[1], $node->args[0]);
        }
        $node->type = Type::BOOLEAN;
        $sqlOp = ($op === '!=') ? '<>' : $op;
        return ["($l $sqlOp $r)", Type::BOOLEAN];

      case '+':
        if (Type::isStrictlyDate($lt) && Type::isNumeric($rt)) {
          $node->type = $lt;
          return ["DATE_ADD($l, INTERVAL ($r) DAY)", $lt];
        }
        if (Type::isNumeric($lt) && Type::isStrictlyDate($rt)) {
          $node->type = $rt;
          return ["DATE_ADD($r, INTERVAL ($l) DAY)", $rt];
        }
        $this->requireNumeric($lt, $rt, $node, "Use & to join text.");
        $node->type = Type::widenNumeric($lt, $rt);
        return ["($l + $r)", $node->type];

      case '-':
        if (Type::isStrictlyDate($lt) && Type::isStrictlyDate($rt)) {
          $node->type = Type::INTEGER;
          return ["DATEDIFF($l, $r)", Type::INTEGER];
        }
        if (Type::isStrictlyDate($lt) && Type::isNumeric($rt)) {
          $node->type = $lt;
          return ["DATE_SUB($l, INTERVAL ($r) DAY)", $lt];
        }
        $this->requireNumeric($lt, $rt, $node);
        $node->type = Type::widenNumeric($lt, $rt);
        return ["($l - $r)", $node->type];

      case '*':
        $this->requireNumeric($lt, $rt, $node);
        $node->type = Type::widenNumeric($lt, $rt);
        return ["($l * $r)", $node->type];

      case '/':
        $this->requireNumeric($lt, $rt, $node);
        $node->type = ($lt === Type::MONEY || $rt === Type::MONEY) ? Type::MONEY : Type::FLOAT;
        // NULLIF avoids division-by-zero errors in strict SQL mode.
        return ["($l / NULLIF($r, 0))", $node->type];
    }
    throw FormulaException::at("Unknown operator '$op'", $node);
  }

  private function between(Node $node): array {
    [$s, $st] = $this->node($node->args[0]);
    [$lo, $lot] = $this->node($node->args[1]);
    [$hi, $hit] = $this->node($node->args[2]);
    $this->checkComparable($st, $lot, $node);
    $this->checkComparable($st, $hit, $node);
    $node->type = Type::BOOLEAN;
    return ["($s BETWEEN $lo AND $hi)", Type::BOOLEAN];
  }

  private function call(Node $node): array {
    $def = FunctionRegistry::get($node->value);
    if (!$def) {
      $known = implode(', ', array_keys(FunctionRegistry::all()));
      $close = Suggest::closest($node->value, array_fill_keys(array_keys(FunctionRegistry::all()), NULL), 2);
      throw FormulaException::at("Unknown function {$node->value}(). Available functions: $known", $node)
        ->withHint($close ? 'Did you mean ' . Suggest::orList(array_map(fn($n) => "$n()", $close)) . '? The Functions list shows each one with an example.' : 'The Functions list shows every function with an example.');
    }
    $count = count($node->args);
    if ($count < $def['min'] || $count > $def['max']) {
      if ($def['min'] === $def['max']) {
        $expect = $def['min'] === 0 ? 'no arguments' : sprintf('%d argument%s', $def['min'], $def['min'] === 1 ? '' : 's');
      }
      elseif ($def['max'] >= 99) {
        $expect = sprintf('at least %d arguments', $def['min']);
      }
      else {
        $expect = sprintf('%d to %d arguments', $def['min'], $def['max']);
      }
      throw FormulaException::at("{$node->value}() takes $expect; got $count. Usage: {$def['signature']}", $node)
        ->withHint(isset($def['example']) ? "Example: {$def['example']}" : NULL);
    }

    $sql = [];
    $types = [];
    foreach ($node->args as $i => $arg) {
      $kind = $def['args'][$i] ?? end($def['args']) ?: 'Any';
      if ($kind === 'Field') {
        // Compiled by the function itself (e.g. OPTION_LABEL).
        $sql[] = '';
        $types[] = Type::ANY;
        continue;
      }
      [$argSql, $argType] = $this->node($arg);
      $this->checkArgument($kind, $argType, $arg, $node->value, $i + 1);
      $sql[] = $argSql;
      $types[] = $argType;
    }

    $timeRelative = $def['time_relative'] ?? FALSE;
    if ($timeRelative instanceof \Closure) {
      $timeRelative = $timeRelative($node->args);
    }
    if ($timeRelative) {
      $this->timeRelative = TRUE;
    }

    if ($node->value === 'CASE' && count($node->args) >= 3) {
      // CASE(expression, value1, result1, value2, result2, ..., [else])
      for ($i = 1; $i + 1 < count($node->args); $i += 2) {
        $this->recordOptionCheck($node->args[0], $node->args[$i]);
      }
    }

    $returns = $def['returns'];
    $type = ($returns instanceof \Closure) ? $returns($types) : $returns;
    $node->type = $type;
    return [$def['sql']($sql, $types, $this, $node), $type];
  }

  private function checkArgument(string $kind, string $type, Node $arg, string $fn, int $position): void {
    switch ($kind) {
      case 'Numeric':
        if (!Type::isNumeric($type)) {
          throw FormulaException::at("Argument $position of $fn() must be a number; got $type.", $arg)
            ->withHint(($arg->kind === 'string' && is_numeric($arg->value)) ? "Remove the quotes: $arg->value, not \"$arg->value\"." : 'Use a number, a number field such as {total_amount}, or a calculation.');
        }
        break;

      case 'Date':
        if (!Type::isDate($type)) {
          $hint = ($arg->kind === 'string') ? ' Write date literals as DATE(year, month, day).' : '';
          throw FormulaException::at("Argument $position of $fn() must be a date; got $type.$hint", $arg)
            ->withHint('Use a date field such as {receive_date}, TODAY(), or DATE(2026, 1, 31).');
        }
        break;

      case 'Boolean':
        if (!(Type::isNumeric($type))) {
          throw FormulaException::at("Argument $position of $fn() must be a condition; got $type.", $arg)
            ->withHint('Use a comparison such as {total_amount} > 100 or {status_id:name} = "Completed", or a Yes/No field.');
        }
        break;
    }
  }

  private function requireNumeric(string $lt, string $rt, Node $node, string $hint = ''): void {
    if (!Type::isNumeric($lt) || !Type::isNumeric($rt)) {
      throw FormulaException::at(trim("Operator {$node->value} needs numbers; got $lt and $rt. $hint"), $node)
        ->withHint(($lt === Type::STRING || $rt === Type::STRING) ? 'To join text use &, e.g. {first_name} & " " & {last_name}. A number in quotes is text: write 100, not "100".' : NULL);
    }
  }

  private function checkComparable(string $a, string $b, Node $node): void {
    if ($a === Type::ANY || $b === Type::ANY || $a === $b) {
      return;
    }
    if (Type::isNumeric($a) && Type::isNumeric($b)) {
      return;
    }
    if (Type::isStrictlyDate($a) && Type::isStrictlyDate($b)) {
      return;
    }
    if (($a === Type::STRING) !== ($b === Type::STRING) && (Type::isStrictlyDate($a) || Type::isStrictlyDate($b))) {
      throw FormulaException::at("Cannot compare $a with $b. Write date literals as DATE(year, month, day).", $node)
        ->withHint('Example: {receive_date} >= DATE(2026, 1, 1).');
    }
    if (Type::isStrictlyDate($a) !== Type::isStrictlyDate($b)) {
      throw FormulaException::at("Cannot compare $a with $b.", $node)
        ->withHint('Compare like with like: numbers with numbers, text with text, dates with dates.');
    }
  }

  /**
   * Remember {field:name} = "value" so the value can be checked against the
   * field's options (unknown values make the comparison silently false).
   * Also {status_id} = "Completed": the plain field holds the option ID
   * (suffix 'id'), so text that isn't an ID never matches.
   */
  private function recordOptionCheck(Node $field, Node $value): void {
    if ($field->kind !== 'field' || $value->kind !== 'string' || empty($field->path)) {
      return;
    }
    $suffix = $field->suffix;
    if ($suffix === NULL && !empty($field->meta['has_options']) && !is_numeric($value->value)) {
      $suffix = 'id';
    }
    if (!in_array($suffix, ['name', 'label', 'id'], TRUE)) {
      return;
    }
    $this->optionChecks[] = [
      'entity' => $this->references[$field->path]['entity'] ?? $this->entity,
      'field' => $field->meta['name'] ?? $field->path,
      'suffix' => $suffix,
      'ref' => $field->value . ($field->suffix ? ':' . $field->suffix : ''),
      'value' => (string) $value->value,
      'line' => $value->line,
      'column' => $value->column,
    ];
  }

}
