# Derived Fields (com.skvare.derivedfields)

Calculated fields for CiviCRM, defined with a spreadsheet-style formula language instead of SQL. It brings Salesforce-style formula fields and roll-up summary fields to CiviCRM.

- **Formula fields** compute from the same record and its parents: a contribution's net amount, the donor's city shown on a contribution, a membership "expires within 30 days" flag.
- **Rollup fields** aggregate child records onto a parent with SUM, COUNT, COUNT DISTINCT, MIN, MAX, AVG, FIRST or LAST, with filters and a date window: completed contributions this fiscal year, last gift date, largest gift's campaign.

Every field is **virtual** (computed when read, always fresh) or **stored** (written to a read-only custom field, usable everywhere). Both modes share the calculation engine. Stored values additionally follow their custom-field type: Money is rounded to two decimals, dates lose the time component, and text is limited to 255 characters.

The design is in [docs/PLAN.md](docs/PLAN.md), including what this release covers. For how it differs from Summary Fields and Synopsis, and when to choose which, see [docs/COMPARISON.md](docs/COMPARISON.md).

## Requirements

- CiviCRM 6.0 or later (developed on 6.19)
- SearchKit and Form Builder (Afform), both core extensions
- MySQL 5.7+ / 8.0, or MariaDB 10.4+

## Installation

```bash
cv en derivedfields
```

or **Administer » System Settings » Extensions**. Installing creates three tables, a scheduled job ("Derived Fields: recompute stored values", runs on every cron), the admin pages, and a menu item under **Administer » Customize Data and Screens » Derived Fields**.

Grant **Derived Fields: administer** (`administer derivedfields`) to the people who define fields.

## Quick start

1. Go to **Administer » Customize Data and Screens » Derived Fields** and click **New Derived Field**.
2. Pick the entity (e.g. Contribution), keep **Formula** and **Virtual**, and type:

   ```
   {total_amount} - BLANKVALUE({fee_amount}, 0)
   ```

   Typing `{` offers field names; **Insert field** browses linked records; **Functions** lists every function. Errors are underlined as you type.
3. Enter a record ID under **Test against records** to see the value and the SQL, then **Save**.
4. In SearchKit, the field appears on Contribution under its label. APIv4 can select, filter and sort on it by its machine name.

Ready-made sets are on the **Import / Export** page. Nothing is installed automatically:

| Pack | Fields | Contents |
|---|---|---|
| Contact giving statistics (`starter/synopsis-defaults.json`) | 24 | Similar to Synopsis: lifetime and 12-month totals and counts, fiscal-year totals, deductible totals, first/last/largest gift amount, date and campaign, averages, last membership payment |
| Common statistics (`starter/common-statistics.json`) | 15 | The statistics mapped in [docs/COMPARISON.md](docs/COMPARISON.md): giving, soft credits, latest membership end date, event registrations, attendance and attendance rate, last attended event, email opens |
| Examples (`starter/examples.json`) | 22 | One of each kind of field (prefixed `demo_`), for learning; not meant for production |

Giving fields shared by the first two packs have the same machine names, so installing both adds each field once. Install from the command line with `cv api4 DerivedField.import '{"pack":"common-statistics"}'`.

## Concepts

|  | Virtual | Stored |
| --- | --- | --- |
| **Formula** (same record + parents) | APIv4 calculated field; SQL rendered per query. Always fresh. | Read-only custom field, recomputed on change and by cron. |
| **Rollup** (children onto parent) | Correlated subquery per row. Fine for small tables; warned as slow on large ones. | Read-only custom field, recomputed when a child changes. **Recommended.** |

**Virtual** fields are visible in SearchKit, SearchKit-based smart groups, Form Builder and APIv4. Legacy reports, Advanced Search and some token contexts don't see them. Virtual fields respect the viewer's permissions and ACLs, including financial ACLs on rollups over contributions.

**Stored** fields are ordinary custom fields in a custom group called "Derived Fields (*Entity*)". On contacts the group is a tab on the contact summary; on other records it shows inline on the view screen. Everything in CiviCRM sees them: smart groups, reports, tokens, exports, CiviRules. The cost is recompute work and possible brief staleness. A stored rollup aggregates across all financial types; to restrict who sees the value, use custom group permissions.

A formula can read a rollup and vice versa. For example, `TODAY() - {giving_last_date}` reads the stored rollup `giving_last_date`. Stored fields are always recomputed in dependency order.

A field that other fields read can't be deleted on its own, because they would stop working. The error names them; delete them together (select them all in the field list and use the bulk Delete action), or change them first. Switching a field between stored and virtual updates the fields that read it automatically.

## Formula language

New to formulas? Read **[docs/FORMULAS.md](docs/FORMULAS.md)**, or open **Formula Guide** on the Derived Fields page (`civicrm/admin/derivedfields/guide`), which shows the same guide with examples built from your own fields. In the editor, the buttons above the formula box help as you write:

- **Insert field** lists fields with their API names. Fields with a list of choices offer `:name`, `:label` and **Values**, which inserts a ready comparison such as `{status_id:name} = "Completed"`.
- **Functions** lists every function with an example; inserting one puts the caret inside the parentheses, and a hint shows which argument comes next.
- **Examples** offers ready-made formulas for the record type; **Help** explains fields, values, conditions, dates and blanks using the record type's real fields.
- Errors say how to fix them ("Did you mean {total_amount}?", "put it in quotes"), and amber warnings flag text compared with an option field that matches no option, which would never be true.

Field references use **APIv4 names in braces**, so anyone who knows SearchKit already knows them:

| Syntax | Example |
| --- | --- |
| Field | `{total_amount}` |
| Parent record (up to 5 links, 10 linked records per formula) | `{contact_id.display_name}`, `{contact_id.address_primary.city}` |
| Custom field | `{Donor_Info.Tier}`, `{contact_id.Donor_Info.Tier}` |
| Option label / name | `{financial_type_id:label}`, `{contribution_status_id:name}` |
| Another derived field | `{giving_lifetime_total}` |
| Text, numbers, booleans | `"Major"`, `'single quotes'`, `42`, `3.5`, `TRUE`, `FALSE`, `NULL` |
| Dates | `DATE(2026, 4, 1)`, `TODAY()`, `NOW()` |
| Operators | `+ - * /`, `&` (join text), `= != <> < > <= >=`, `AND OR NOT`, `x BETWEEN a AND b` |

Rules worth knowing:

- Subtracting two dates gives days; date ± number adds or subtracts days.
- Division by zero gives blank, not an error.
- `&` and `CONCAT()` treat blank values as empty text.
- `{field} = NULL` means "is blank".
- **Blank handling** per field: *propagate* (default: a blank input gives a blank result) or *zero* (blank numbers count as 0, blank text as empty).

### Functions

| Category | Functions |
| --- | --- |
| Logic | `IF`, `CASE`, `AND`, `OR`, `NOT`, `ISBLANK`, `BLANKVALUE`, `COALESCE` |
| Number | `ROUND`, `FLOOR`, `CEILING`, `ABS`, `MOD`, `POWER`, `MIN`, `MAX` |
| Text | `CONCAT`, `UPPER`, `LOWER`, `LEFT`, `RIGHT`, `LEN`, `TRIM`, `CONTAINS`, `TEXT` |
| Date | `TODAY`, `NOW`, `DATE`, `YEAR`, `MONTH`, `DAY`, `DAYS_BETWEEN`, `ADD_DAYS`, `ADD_MONTHS`, `FISCAL_YEAR`, `AGE` |
| CiviCRM | `OPTION_LABEL`, `FISCAL_YEAR_START`, `FISCAL_YEAR_END` |

Signatures, descriptions and an example for each are in the editor's function palette and [docs/FORMULAS.md](docs/FORMULAS.md#functions), or from `cv api4 DerivedField.getFunctions`. Fiscal-year functions use the fiscal year start under **Administer » Localization » Date Formats**.

### Examples

```
Contribution, Money:    {total_amount} - BLANKVALUE({fee_amount}, 0)
Contact, Text:          IF({giving_lifetime_total} >= 10000, "Major",
                          IF({giving_lifetime_total} >= 1000, "Mid-level", "General"))
Membership, Yes/No:     AND(NOT(ISBLANK({end_date})), DAYS_BETWEEN(TODAY(), {end_date}) BETWEEN 0 AND 30)
Contribution, Text:     "FY" & TEXT(FISCAL_YEAR({receive_date}))
Contact, Number:        AGE({birth_date})
Contribution, Text:     {contact_id.display_name} & " / " & {financial_type_id:label}
```

Fields using `TODAY()`, `NOW()`, `AGE()` without a second date, or a rollup date window are marked **time-relative** automatically, and the scheduled job refreshes them when the dates they use change: once a day for `TODAY()` or `AGE()`, once a year for a "this fiscal year" window. Fields using `NOW()` are refreshed every hour (configurable).

## Rollups

The rollup builder writes a JSON definition, which you can also send through the API:

```json
{
  "child": "Contribution",
  "link": "contact_id",
  "aggregate": "SUM",
  "field": "total_amount",
  "filters": [["contribution_status_id:name", "=", "Completed"], ["is_test", "=", false]],
  "window": {"field": "receive_date", "period": "current_fiscal_year"}
}
```

- **child / link**: the child entity and its field pointing at this record. Any APIv4 entity with such a field works: Contribution, ContributionSoft, Membership, Participant, ActivityContact, LineItem, Pledge, and so on.
- **aggregate**: `SUM`, `COUNT`, `COUNT_DISTINCT`, `MIN`, `MAX`, `AVG`, `FIRST`, `LAST`. COUNT DISTINCT ignores NULL values and counts each distinct value once; an empty string counts as a value. FIRST/LAST take `field` from the child with the lowest/highest `order_by` value (default: the window date field). For example, order by `total_amount` with LAST to get the date of the largest gift.
- **filters**: APIv4 where clauses, compiled by APIv4 itself. Pseudo-constant suffixes (`:name`), custom fields, joins (`financial_type_id.is_deductible`) and nested `AND`/`OR` groups all work.
- **window**: `all_time`, `last_30_days`, `last_90_days`, `last_12_months`, `current_year`, `last_year`, `current_fiscal_year`, `last_fiscal_year`, `prior_fiscal_year`, or `custom` with `from`/`to` (YYYY-MM-DD).

A rollup can aggregate a formula instead of a field. Use `expression` and omit `field`, for example:

```json
{
  "child": "Contribution",
  "link": "contact_id",
  "aggregate": "COUNT_DISTINCT",
  "expression": "YEAR({receive_date})",
  "filters": [["contribution_status_id:name", "=", "Completed"], ["is_test", "=", false]]
}
```

This counts calendar years with gifts. A separate formula can divide lifetime giving by that rollup to calculate average giving per active giving year. Expressions use the same formula compiler, permissions, dependencies, and time-relative tracking as formula fields.

## Explain this value

Test records in the editor, then click **Explain this value** beside a result. Formula explanations show input fields and values. Rollup explanations show the filters, resolved date window, and matching source IDs and values in pages of 50. FIRST/LAST results show the winning record first; COUNT DISTINCT lists matching records, including repeated values.

The calculated result uses the viewer's permissions. Stored values are read through permission-checked APIv4 and can reflect a broader source dataset than the viewer can inspect. Run timestamps describe the field's last run/full recompute, not an individual record's refresh. SQL performance analysis remains a separate **Check performance (EXPLAIN)** action.

```bash
cv api4 DerivedField.explainValue '{"id": 5, "entityId": 12, "limit": 50, "offset": 0}'
```

## Keeping stored values current

| Trigger | When | Scope |
| --- | --- | --- |
| On change | After the transaction commits (`hook_civicrm_postCommit`), for any source record in the dependency graph, plus `hook_civicrm_custom` and contact merges | The changed records' dependents; for rollups, the parent records (captured before a child is edited or deleted, or before a record the child links through is moved or deleted) |
| Scheduled | Every cron run drains the queue, continues unfinished full recomputes and recomputes changed definitions; time-relative fields when their dates change; every stored field every 24 hours | Whole table, in batches |
| On demand | **Recompute** in the field list or editor, **Save and Recompute**, `DerivedField.recompute` | One field, several, or all; optionally specific records; `dryRun` reports the SQL and the rows that would change |

Changes are de-duplicated per request: an import touching one contact 40 times recomputes it once. Up to 200 affected values (configurable) are recomputed at the end of the request; larger changes go to the queue for the scheduled job. Fields that read other derived fields are updated afterwards, in dependency order.

Switching a field between stored and virtual automatically rebuilds its dependent formulas and rollups, including indirect dependents, and queues stored dependents for recalculation.

Recomputes are set-based. Each batch of 5,000 IDs runs one SELECT through APIv4 into a temporary table, then one UPDATE of changed rows and one INSERT of new ones. Unchanged rows are never rewritten.

**Time limit and resuming.** The scheduled job stops at its time limit (240 seconds by default), between batches. A full recompute that runs out of time saves the last record it wrote (*Full Recompute Progress* on the definition, shown in the editor) and the next run continues from there, so a field over a million records finishes in a few cron runs instead of starting again each time. Its dependent fields are recomputed once it completes. Saving the definition starts a new pass from the first record. Only one scheduled run works at a time: a run that starts while another is still working does nothing.

**When time-relative fields are recomputed.** Each full recompute of a time-relative field records the dates it used (*Dates Used*: the date for `TODAY()` and `AGE()`, the fiscal year settings, the range of a rollup date window). The scheduled job recomputes the field when those change. Fields using `NOW()`, raw SQL fields, and fields reading other derived fields have no such key and are recomputed every *Time-relative recompute interval* as before.

**Run log.** Scheduled, queued, manual and definition-save recomputes are logged. Recomputes of a few records after every save are logged only when they fail or take longer than 2 seconds, so saving a record does not also write three bookkeeping rows per field. An unfinished full recompute is logged as *Unfinished (continues on the next scheduled run)*.

Failed queue jobs are retried with increasing delays (60, 120, 240, and 480 seconds). After five failed attempts, work is retained in a failed-job queue. The **Import / Export** page shows the failed count and a **Retry failed jobs** button; the run log contains the calculation errors. Manual retry moves up to 1,000 jobs back to the scheduled queue. A dependent is not written after an upstream failure in the same recompute run.

**Imports:** by default (**During imports** = *Queue for the scheduled job*), each batch of a CiviCRM import only notes which records changed and adds them to the recompute queue. The import runs without recomputing anything, and the scheduled job updates those records on the next cron runs (half of each run's time limit goes to the queue; run `cv api4 DerivedField.cron timeLimit=3600` to catch up faster after a very large import). This covers every import type, because they all run as `CRM_Import_Parser::runJob` queue tasks. Custom bulk-load code can do the same with `ChangeTracker::beginImport()` … `ChangeTracker::endImport()`. To skip on-change work entirely, for every kind of change, set `derivedfields_defer`, or `\Civi::$statics['derivedfields.defer'] = TRUE;` for one process; the next scheduled full recompute then catches up.

**Change logging:** when CiviCRM's detailed logging is on, writes of stored values are kept out of the `log_*` tables by default. The values can always be recomputed from their source records, which are logged as usual. Turn on **Record stored values in the change log** to log them. The run log and the run bookkeeping on each definition are never written to the change log. This uses core's per-connection `@civicrm_disable_logging` switch around those statements only, and puts its previous value back afterwards. Note that, as with any custom data on contacts, a changed stored contact value still updates the contact's modified date (a core trigger).

## API

All features are available through APIv4 (`DerivedField`, `DerivedFieldRun`, `DerivedFieldDependency`).

```bash
# Create a virtual formula field
cv api4 DerivedField.create '{"values": {"label": "Net amount", "name": "net_amount", "entity": "Contribution", "expression": "{total_amount} - BLANKVALUE({fee_amount}, 0)"}}'

# Check a formula without saving (errors include line and column)
cv api4 DerivedField.validate '{"values": {"entity": "Contribution", "expression": "{total_amount} * "}}'

# Compute a definition for some records
cv api4 DerivedField.test '{"id": 5, "entityIds": [12, 13]}'

# Recompute: one field, all stored fields, specific contacts, or a dry run
cv api4 DerivedField.recompute +w id=5
cv api4 DerivedField.recompute +w storage=stored
cv api4 DerivedField.recompute '{"where": [["id", "=", 5]], "contactIds": [12, 13]}'
cv api4 DerivedField.recompute '{"where": [["id", "=", 5]], "dryRun": true}'

# EXPLAIN the virtual SQL (warns about full scans over 100,000 rows)
cv api4 DerivedField.explain '{"id": 5}'

# Export / import (matched by entity + name; IDs are not exported)
cv api4 DerivedField.export > fields.json
cv api4 DerivedField.import '{"pack": "synopsis-defaults"}'

# Run the scheduled job now
cv api4 DerivedField.cron
```

Virtual fields are ordinary APIv4 fields on their entity: `Contribution.get` with `select: ["net_amount"]`, `where: [["net_amount", ">", 100]]`. Stored fields are custom fields: `Contact.get` with `select: ["DerivedFields_Contact.giving_last_date"]`.

## Upgrading from alpha1

Run the extension database upgrades after updating the code (`cv updb`, or the Extensions upgrade screen). Revision 1002 adds the columns for resuming full recomputes and for when time-relative fields are due; until it runs, the scheduled job works as before. Revision 1001 rebuilds active formula/rollup metadata and queues stored fields for recalculation. Custom field IDs and existing references are preserved. Disabled definitions are recompiled when enabled; raw SQL definitions are left unchanged.

If a definition cannot compile (for example, a referenced custom field was deleted), the upgrade logs its ID, name and error in the CiviCRM log and continues with independent definitions. The broken definition and any dependents that cannot be rebuilt retain their previous metadata. Repair and re-save those definitions before recomputing them.

## Adopting an existing custom field

A stored field can take over an existing custom field instead of creating a new one. Pick it under **Custom field** in the editor, or pass `custom_field_id` when creating. Smart groups, reports and profiles that use the field keep working, and it becomes read-only. If the derived field is deleted later, the adopted field becomes editable again and keeps its last values. This is how sites move from Synopsis or SumFields fields without breaking anything.

Adopted fields must match the entity and result type and cannot be shared between definitions. Changing the result type of an extension-managed field recreates its own custom field and schedules recalculation; adopted custom fields are never retyped this way.

## Security

Formula and rollup inputs do not become arbitrary SQL. The optional raw-SQL type is an explicit exception.

- Formulas parse to a syntax tree. Only whitelisted functions compile, and each maps to a fixed SQL template.
- Every literal becomes an escaped, quoted value. Identifiers come from APIv4 field metadata, never from formula text.
- Unknown fields and functions fail at save, with an error naming them. The saving admin's field permissions apply.
- Virtual fields render through APIv4 queries, so viewers get their own ACL joins and cannot see parent fields they couldn't otherwise.
- APIv4 rejects writes to stored values. On forms they are view-only.
- The **raw SQL** field type is an escape hatch for edge cases. It is off by default. It needs the `derivedfields_allow_raw_sql` setting, and the `administer derivedfields raw sql` permission, which only exists while that setting is on. Permission-checked preview actions require it too. Disabling the setting removes virtual raw-SQL fields from API4/SearchKit discovery and skips raw-SQL definitions during scheduled or queued recomputes. Their definitions and existing stored values remain. Existing searches explicitly selecting a disabled virtual field must be updated or the setting re-enabled.

| Permission | Grants |
| --- | --- |
| `administer derivedfields` | Create, edit, disable and delete fields; settings; recompute |
| `view derivedfields runs` | Read definitions, the run log and errors |
| `administer derivedfields raw sql` | Raw-SQL field type (only when enabled in settings) |

## Settings

**Administer » System Settings » Derived Fields Settings** (`civicrm/admin/setting/derivedfields`):

| Setting | Default | Meaning |
| --- | --- | --- |
| Recompute batch size | 5000 | Records per UPDATE batch |
| Inline recompute limit | 200 | Affected values recomputed at the end of a request; above this, queued |
| Defer on-change recomputes | off | Skip on-change work; rely on the scheduled job |
| During imports | Queue for the scheduled job | Imports only note changed records; cron recomputes them. Or *Recompute immediately* |
| Record stored values in the change log | off | With CiviCRM logging on, also write stored-value changes to `log_*` tables |
| Time-relative recompute interval | 1 hour | For time-relative fields whose dates cannot be tracked: NOW(), raw SQL, or reading another derived field. Others are recomputed when their dates change |
| Full recompute interval | 24 hours | Every stored field |
| FISCAL_YEAR() numbering | start | Year the fiscal year starts or ends |
| Full-scan warning threshold | 100,000 rows | EXPLAIN warning in the editor |
| Keep run log | 90 days | Older log rows are pruned |
| Allow raw SQL fields | off | See Security |

## Known limitations

- Formulas read the record and its parents. Aggregating children is the rollup type's job, and formulas can't write to other records (use CiviRules).
- Stored values are written with SQL, so they do not fire `hook_civicrm_custom` or CiviRules "custom data changed" triggers.
- Changes made outside CiviCRM's hooks (direct SQL, some core bulk operations) are caught by the next scheduled full recompute, not immediately. One exception is handled: core's bulk delete of a contribution's, membership's or participant's line items (`CRM_Price_BAO_LineItem::deleteLineItems()`), which calls the delete hook with the parent record's ID and no post hook; the line items it is about to delete are looked up from that ID.
- Stored text values are limited to 255 characters.
- A Synopsis JSON migration wizard is not included yet. Install the starter pack and adopt existing fields instead.

Starter-pack assumptions: giving totals are not currency-converted or separated by currency; add currency filters before using them on a multi-currency site. Membership-payment fields select the `Member Dues` financial type, which may not represent all membership payments on your site. The 24-field giving pack is similar to Synopsis, not an exact migration of its defaults: it omits average annual giving, prior-fiscal-year gift count and prior-fiscal-year deductible giving, and includes other statistics instead.

## Development

```
Civi/DerivedFields/Formula/   Lexer, Pratt parser, resolver, compiler, function dialect (no CiviCRM dependency)
Civi/DerivedFields/           Registry, SpecProvider, SqlRenderer, Rollup, StoredWriter, ChangeTracker, queue, import/export
Civi/Api4/                    DerivedField, DerivedFieldRun, DerivedFieldDependency + actions
CRM/Derivedfields/BAO/        Save-time validation, compile, custom field and dependency sync
ang/                          Afform pages and the crmDerivedfields Angular module (editor, rollup builder, tools, formula guide)
docs/FORMULAS.md              Formula guide for people writing formulas
managed/                      Scheduled job, navigation, SearchKit displays
starter/                      Starter packs (JSON)
tests/                        Golden-file, compiler, injection and end-to-end tests
```

Run the compiler tests (no CiviCRM or PHPUnit needed):

```bash
php tests/bin/run-formula-tests.php            # 269 golden cases + unit, injection, guide and time-key tests
php tests/bin/run-runtime-tests.php            # queue failures, retries, dependency failures, time limit and resume
node tests/bin/run-editor-tests.js             # numeric/text/blank comparisons in Test results
php tests/bin/run-formula-tests.php --update   # re-record golden.json after an intended change; review the diff
php tests/bin/build-formula-guide.php          # regenerate the function and example tables in docs/FORMULAS.md
```

`docs/FORMULAS.md` has generated sections (functions from `FunctionRegistry`, ready-made formulas from `Recipes`); the formula tests fail when it is out of date. `run-editor-tests.js` finds CiviCRM's `lodash-compat` by walking up from the extension; set `CIVICRM_ROOT` if it can't.

With PHPUnit on a buildkit site: `phpunit --testsuite formula`, and `phpunit --testsuite e2e` for the end-to-end suite (creates contacts and contributions, refunds, soft credits, merges, and checks stored values after `postCommit`, cron drift and virtual/stored equivalence).

Additional regression tests run against a fully bootstrapped **development** site. They create uniquely named fixtures and remove only those fixtures, leaving pre-existing definitions and contacts intact:

```bash
DERIVEDFIELDS_TEST_SITE=1 cv php:script tests/bin/run-integration-tests.php
```

These cover permission boundaries, constant edits, rollup dependency propagation, distinct counts, value explanations, stored-field type changes, raw-SQL setting changes, storage-mode changes and metadata upgrades with broken definitions. The existing headless E2E suite is separate; its setup deletes all derived definitions and must only run on a disposable test database. Full starter-pack reference-query equivalence and the large-database benchmark remain outstanding.

## License

AGPL-3.0. See [LICENSE.txt](LICENSE.txt).
