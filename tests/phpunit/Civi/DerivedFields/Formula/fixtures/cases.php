<?php
/**
 * Golden-file inputs for the formula compiler.
 *
 * Each case: [entity, formula, options]. Expected output (SQL rendered with
 * the test renderer, type, flags, or error) lives in golden.json and is
 * regenerated with `php tests/bin/run-formula-tests.php --update` after
 * reviewing the diff.
 */

$c = [];
$add = function (string $entity, string $formula, array $options = []) use (&$c) {
  $c[] = [$entity, $formula, $options];
};

// ------------------------------------------------------------------ Literals
foreach (['42', '3.5', '.5', '0', '-7', '-2.25', '"text"', "'single'", '"say \\"hi\\""', '"a""b"', "'it\\'s'", 'TRUE', 'FALSE', 'NULL', 'true', 'null', '""'] as $lit) {
  $add('Contribution', $lit);
}

// ---------------------------------------------------------------- Precedence
foreach ([
  '1 + 2 * 3',
  '(1 + 2) * 3',
  '10 - 4 - 3',
  '10 / 2 / 5',
  '-{total_amount} * 2',
  '- (1 + 2)',
  '+5',
  '2 * -3',
  '1 + 2 = 3',
  '1 + 2 = 3 AND 4 > 2',
  'TRUE OR FALSE AND FALSE',
  '(TRUE OR FALSE) AND FALSE',
  'NOT TRUE AND FALSE',
  'NOT (TRUE AND FALSE)',
  'NOT {is_test}',
  'NOT {total_amount} > 5',
  '"a" & "b" = "ab"',
  '1 & 2 + 3',
  '{total_amount} > 10 OR {fee_amount} > 1 AND {is_test}',
  '1 < 2 < 3',
  '((((1))))',
  '{total_amount} * (1 - 0.05)',
  '{total_amount} - {fee_amount} - {non_deductible_amount}',
  '2 * 3 + 4 * 5 - 6 / 3',
] as $f) {
  $add('Contribution', $f);
}

// -------------------------------------------------------- Comparison / NULL
foreach ([
  '{total_amount} = 100',
  '{total_amount} == 100',
  '{total_amount} != 100',
  '{total_amount} <> 100',
  '{total_amount} >= 100',
  '{total_amount} <= 100',
  '{source} = "Web"',
  '{source} = NULL',
  '{source} != NULL',
  'NULL = {source}',
  '{total_amount} BETWEEN 10 AND 100',
  '{total_amount} BETWEEN 10 + 1 AND 100 * 2',
  '{receive_date} BETWEEN DATE(2026, 1, 1) AND DATE(2026, 12, 31)',
  '{receive_date} > DATE(2026, 1, 1)',
  '{receive_date} >= TODAY()',
  '{is_test} = TRUE',
] as $f) {
  $add('Contribution', $f);
}

// ------------------------------------------------------------- Field paths
foreach ([
  '{total_amount}',
  '{ total_amount }',
  '{contact_id}',
  '{contact_id.display_name}',
  '{contact_id.address_primary.city}',
  '{contact_id.address_primary.state_province_id.name}',
  '{contact_id.address_primary.state_province_id.country_id.iso_code}',
  '{contact_id.employer_id.display_name}',
  '{contact_id.employer_id.employer_id.employer_id.display_name}',
  '{contact_id.Giving.Lifetime_Total}',
  '{contact_id.Donor_Info.Tier}',
  '{contact_id.employer_id.Donor_Info.Score}',
  '{financial_type_id.name}',
  '{financial_type_id.is_deductible}',
  '{campaign_id.parent_id.title}',
  '{financial_type_id:label}',
  '{financial_type_id:name}',
  '{contribution_status_id:label}',
  '{contact_id.contact_type:label}',
  '{contact_id.Donor_Info.Tier:label}',
  '{tags}',
  '{contact_id.last_gift_date}',
  '{contact_id.lifetime_total}',
  '{contact_id.days_since_gift}',
] as $f) {
  $add('Contribution', $f);
}
foreach ([
  '{last_gift_date}',
  '{lifetime_total} * 2',
  '{days_since_gift} > 365',
  'TODAY() - {last_gift_date}',
  '{Giving.Lifetime_Total}',
  '{Donor_Info.Tier}',
  '{Donor_Info.Score} + 1',
  '{address_primary.city} & ", " & {address_primary.state_province_id.abbreviation}',
  '{email_primary.email}',
  '{employer_id.display_name}',
  '{birth_date}',
  '{created_date}',
  '{is_deceased}',
] as $f) {
  $add('Contact', $f);
}

// ------------------------------------------------------- Plan examples
$add('Contribution', '{total_amount} - BLANKVALUE({fee_amount}, 0)', ['return_type' => 'Money']);
$add('Contact', 'IF({Giving.Lifetime_Total} >= 10000, "Major", IF({Giving.Lifetime_Total} >= 1000, "Mid-level", "General"))', ['return_type' => 'String']);
$add('Membership', 'AND(NOT(ISBLANK({end_date})), DAYS_BETWEEN(TODAY(), {end_date}) BETWEEN 0 AND 30)', ['return_type' => 'Boolean']);
$add('Contribution', '"FY" & TEXT(FISCAL_YEAR({receive_date}))', ['return_type' => 'String']);
$add('Contact', 'AGE({birth_date})', ['return_type' => 'Integer']);

// ---------------------------------------------------------------- Functions
foreach ([
  // Logic
  'IF({total_amount} > 100, "big", "small")',
  'IF({total_amount} > 100, 1)',
  'IF({is_test}, {total_amount}, 0)',
  'IF({total_amount} > 100, {total_amount}, {fee_amount})',
  'CASE({financial_type_id}, 1, "Donation", 2, "Dues", "Other")',
  'CASE({financial_type_id}, 1, "Donation", 2, "Dues")',
  'CASE({source}, "Web", 1, "Mail", 2, 0)',
  'AND({total_amount} > 1, {fee_amount} > 0)',
  'AND({is_test})',
  'AND({total_amount} > 1, {fee_amount} > 0, NOT {is_test})',
  'OR({total_amount} > 1, {fee_amount} > 0)',
  'NOT({is_test})',
  'ISBLANK({source})',
  'ISBLANK({fee_amount})',
  'ISBLANK({receive_date})',
  'BLANKVALUE({source}, "unknown")',
  'BLANKVALUE({fee_amount}, 0)',
  'BLANKVALUE({receive_date}, TODAY())',
  'COALESCE({fee_amount}, {non_deductible_amount}, 0)',
  'COALESCE({source})',
  // Number
  'ROUND({total_amount})',
  'ROUND({total_amount}, 2)',
  'ROUND({total_amount} * 0.05, 2)',
  'ROUND(3.14159, 3)',
  'ROUND(7 / 2)',
  'FLOOR({total_amount})',
  'CEILING({total_amount} / 10)',
  'ABS({fee_amount} - {total_amount})',
  'MOD({id}, 2)',
  'MOD({total_amount}, 0)',
  'POWER(2, 10)',
  'POWER({total_amount}, 0.5)',
  'MIN({total_amount}, 100)',
  'MAX({total_amount}, {fee_amount}, 1)',
  'MIN({receive_date}, TODAY())',
  // Text
  'CONCAT("a", "b")',
  'CONCAT({source}, " - ", {total_amount})',
  'CONCAT({receive_date})',
  'CONCAT({is_test}, {id})',
  'UPPER({source})',
  'LOWER({contact_id.display_name})',
  'LEFT({source}, 3)',
  'RIGHT({source}, 2)',
  'LEN({source})',
  'LEN({source}) > 10',
  'TRIM({source})',
  'CONTAINS({source}, "web")',
  'CONTAINS({contact_id.email_primary.email}, "@example.org")',
  'TEXT({total_amount})',
  'TEXT({receive_date})',
  'TEXT({contact_id.birth_date})',
  'TEXT({source})',
  'TEXT(42)',
  '{source} & {total_amount}',
  '{source} & {receive_date}',
  // Date
  'TODAY()',
  'NOW()',
  'DATE(2026, 4, 1)',
  'DATE(YEAR(TODAY()), 1, 1)',
  'YEAR({receive_date})',
  'MONTH({receive_date})',
  'DAY({receive_date})',
  'DAYS_BETWEEN({receive_date}, TODAY())',
  'DAYS_BETWEEN(DATE(2026, 1, 1), DATE(2026, 12, 31))',
  'ADD_DAYS({receive_date}, 30)',
  'ADD_DAYS(TODAY(), -7)',
  'ADD_MONTHS({receive_date}, 12)',
  'ADD_MONTHS({contact_id.birth_date}, -1)',
  'FISCAL_YEAR({receive_date})',
  'FISCAL_YEAR(TODAY())',
  'AGE({contact_id.birth_date})',
  'AGE({contact_id.birth_date}, {receive_date})',
  '{receive_date} + 7',
  '7 + {receive_date}',
  '{receive_date} - 7',
  'TODAY() - {receive_date}',
  '{receive_date} - {contact_id.birth_date}',
  // CiviCRM
  'OPTION_LABEL({financial_type_id})',
  'OPTION_LABEL({contribution_status_id}) & " (" & TEXT({total_amount}) & ")"',
  'FISCAL_YEAR_START()',
  'FISCAL_YEAR_START({receive_date})',
  'FISCAL_YEAR_END()',
  'FISCAL_YEAR_END({receive_date})',
  '{receive_date} BETWEEN FISCAL_YEAR_START() AND FISCAL_YEAR_END()',
  // Mixed case function names
  'if({total_amount} > 1, "y", "n")',
  'Round({total_amount}, 1)',
  'today()',
] as $f) {
  $add('Contribution', $f);
}

// -------------------------------------------------------------- Blank mode
foreach ([
  '{total_amount} - {fee_amount}',
  '{source} & "!"',
  '{receive_date}',
  'IF({fee_amount} > 0, {fee_amount}, NULL)',
  '{contact_id.Giving.Lifetime_Total} + 1',
] as $f) {
  $add('Contribution', $f, ['blank_mode' => 'zero']);
}

// ------------------------------------------------------- Return type checks
$add('Contribution', '{total_amount}', ['return_type' => 'Integer']);
$add('Contribution', '{total_amount}', ['return_type' => 'String']);
$add('Contribution', '{total_amount} > 1', ['return_type' => 'Integer']);
$add('Contribution', '{receive_date}', ['return_type' => 'Date']);
$add('Contribution', '{source}', ['return_type' => 'Money']);
$add('Contribution', '{receive_date}', ['return_type' => 'Integer']);
$add('Contribution', 'NULL', ['return_type' => 'Date']);
$add('Contribution', '1', ['return_type' => 'Nonsense']);

// ------------------------------------------------------------------ Errors
foreach ([
  '',
  '   ',
  '1 +',
  '(1 + 2',
  '1 + 2)',
  '1 2',
  'IF(1, 2',
  'IF(1 2)',
  'FOO(1)',
  'total_amount + 1',
  '{nope}',
  '{contact_id.nope}',
  '{contact_id.display_name.foo}',
  '{total_amount.foo}',
  '{}',
  '{total_amount',
  '"unterminated',
  "'unterminated",
  '{1abc}',
  '{total amount}',
  '{total_amount:color}',
  '{total_amount:label}',
  'OPTION_LABEL({total_amount})',
  'OPTION_LABEL("x")',
  'IF(1)',
  'IF(1, 2, 3, 4)',
  'TODAY(1)',
  'DATE(2026, 1)',
  'ROUND()',
  'MOD(1)',
  'MIN(1)',
  'CASE(1, 2)',
  'YEAR(42)',
  'YEAR("2026-01-01")',
  'ADD_DAYS({receive_date}, "x")',
  '{receive_date} * 2',
  '{source} + 1',
  '"a" - "b"',
  '-{source}',
  '{receive_date} > "2026-01-01"',
  '{receive_date} = 5',
  'x BETWEEN 1',
  '{total_amount} BETWEEN 1 OR 2',
  '1 = = 2',
  '$5',
  '1; DROP TABLE civicrm_contact',
  '{contact_id.employer_id.employer_id.employer_id.employer_id.employer_id.display_name}',
  '{contact_id.employer_id.employer_id.employer_id.employer_id.display_name}',
  '5abc',
  '@x',
] as $f) {
  $add('Contribution', $f);
}
$add('Contact', '{lifetime_total} + 1', ['self_name' => 'lifetime_total']);

// --------------------------------------------------------------- Injection
foreach ([
  '"\'; DROP TABLE civicrm_contact; --"',
  '"x\' OR \'1\'=\'1"',
  '"\\\\\'"',
  '"/* comment */"',
  '"-- comment"',
  '"[[f:0]]"',
  '"[[p:0]]"',
  '"[[rt:today]]"',
  '"%1 %2"',
  '"`backtick`"',
  '"line\nbreak"',
  '"null\\0byte"',
  "\"\u{0430}dmin\"",
  "{t\u{043E}tal_amount}",
  '{total_amount`}',
  '{total_amount); DROP TABLE x; --}',
  "{total_amount}\u{037E} 1",
  'CONCAT("a", "\'), (SELECT password FROM users) -- ")',
  'IF({source} = "x\\" OR 1=1 -- ", 1, 0)',
] as $f) {
  $add('Contribution', $f);
}

return $c;
