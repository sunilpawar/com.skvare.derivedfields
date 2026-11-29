# Derived Fields — Extension Plan

Nov 28, 2026 · @Sunil Pawar · renamed from "CiviFormula" to **Derived Fields** (`com.skvare.derivedfields`)

## Name

Chosen: **Derived Fields**, machine key `com.skvare.derivedfields`, short name `derivedfields`. It says what the fields are (values derived from other data), covers both formula and rollup types, and does not name the storage mechanism. A search of the extensions directory and Packagist found no existing extension using the name.

| Considered | Machine key | Why not chosen |
| --- | --- | --- |
| CiviFormula | `com.skvare.civiformula` | Undersells rollups, which are half the scope; the original working name of this plan |
| Computed Fields | `com.skvare.computedfields` | Clear but generic; reads like a core feature request |
| Formula Fields | `com.skvare.formulafields` | Undersells rollups |
| Derive | `com.skvare.derive` | Distinctive but opaque to non-developers |

PHP namespace `Civi\DerivedFields\…`, API4 entities `DerivedField`, `DerivedFieldDependency` and `DerivedFieldRun`, permission prefix `administer derivedfields`.

## Summary

Derived Fields lets admins define calculated fields on any CiviCRM entity using a spreadsheet-style formula language, with no SQL. It brings Salesforce's formula fields and roll-up summary fields to CiviCRM. Each field is either computed on read (virtual) or written to a real custom field (stored), from one shared compiler.

**Goals**

- Formula fields on Contact, Contribution, Membership, Participant, Activity and Case, referencing the same record and its parents.
- Rollup fields that aggregate child records onto a parent, covering every default statistic that Synopsis and SumFields ship.
- Safe by construction: formulas parse to an AST, functions are whitelisted, literals are escaped and quoted. No user-written SQL in the default permission set.
- Results usable everywhere: SearchKit, smart groups, legacy reports, tokens, CiviRules, exports.
- Portable configuration via JSON export and import, without site-specific IDs.

**Non-goals for v1**

- Formulas that write to other records (that is automation; CiviRules covers it).
- Parent-to-child aggregation inside formulas; aggregation is the rollup type's job.
- Live in-form evaluation in Afform (planned for phase 4).
- APIv3 support beyond a thin compatibility shim.

## Concepts

Every derived field has one **type** and one **storage mode**; any type works in either mode.

|  | Virtual | Stored |
| --- | --- | --- |
| **Formula** (same record + parents) | API4 calculated field, SQL rendered per query. Always fresh. | Real custom field, recomputed on save and by cron. |
| **Rollup** (children aggregated onto parent) | Correlated subquery per row. Allowed, but warned as slow on large tables. | Real custom field, recomputed when a child changes. Recommended default. |

**Formula** fields compute from fields on the same record and its parents, e.g. a Contribution's net amount, or the donor's city shown on a Contribution. **Rollup** fields aggregate a child entity with SUM, COUNT, MIN, MAX, AVG, FIRST or LAST, plus filters and a date window, e.g. completed contributions this fiscal year.

**Virtual** fields are registered through an API4 SpecProvider with a `sqlRenderer`. SearchKit, smart groups built on SearchKit, and API4 consumers see them; legacy reports, Advanced Search and some token contexts do not. **Stored** fields write to a native custom field, so every part of CiviCRM sees them, at the cost of recompute work and possible staleness.

A formula can reference a rollup and vice versa, e.g. `TODAY() - {last_gift_date}`, where `last_gift_date` is a stored rollup.

## Formula language

The syntax is spreadsheet-style, and field references use API4 names, so `{contact_id.display_name}` follows API4 implicit joins exactly. Admins who know SearchKit already know the field names.

**Syntax**

- Field reference: `{total_amount}`; a parent field: `{contact_id.address_primary.city}`; a custom field: `{Donor_Info.Tier}` (API4 group.field form).
- Literals: `42`, `3.5`, `"text"`, `TRUE`, `FALSE`, `NULL`, date literals as `DATE(2026, 4, 1)`.
- Operators: `+ - * /`, `&` (concatenate), `= != < > <= >=`, `AND OR NOT`.
- Up to 5 levels of parent traversal and 10 unique joins per entity, checked at save.
- A per-field **blank handling** setting: treat blank as zero, or propagate blank (the default).

**v1 function set**

| Category | Functions |
| --- | --- |
| Logic | `IF`, `CASE`, `AND`, `OR`, `NOT`, `ISBLANK`, `BLANKVALUE`, `COALESCE` |
| Number | `ROUND`, `FLOOR`, `CEILING`, `ABS`, `MOD`, `POWER`, `MIN`, `MAX` |
| Text | `CONCAT`, `UPPER`, `LOWER`, `LEFT`, `RIGHT`, `LEN`, `TRIM`, `CONTAINS`, `TEXT` |
| Date | `TODAY`, `NOW`, `DATE`, `YEAR`, `MONTH`, `DAY`, `DAYS_BETWEEN`, `ADD_DAYS`, `ADD_MONTHS`, `FISCAL_YEAR`, `AGE` |
| CiviCRM | `OPTION_LABEL` (option value to label), `FISCAL_YEAR_START`, `FISCAL_YEAR_END` (from the site's fiscal year setting) |

**Examples and compiled SQL**

```
Formula  (Contribution, Money):  {total_amount} - BLANKVALUE({fee_amount}, 0)
SQL:                             (a.total_amount - COALESCE(a.fee_amount, 0))

Formula  (Contact, Text):        IF({Giving.Lifetime_Total} >= 10000, "Major",
                                   IF({Giving.Lifetime_Total} >= 1000, "Mid-level", "General"))
SQL:                             CASE WHEN g.lifetime_total >= :p1 THEN :p2
                                      WHEN g.lifetime_total >= :p3 THEN :p4 ELSE :p5 END

Formula  (Membership, Boolean):  AND(NOT(ISBLANK({end_date})), DAYS_BETWEEN(TODAY(), {end_date}) BETWEEN 0 AND 30)

Formula  (Contribution, Text):   "FY" & TEXT(FISCAL_YEAR({receive_date}))

Formula  (Contact, Integer):     AGE({birth_date})
```

**Rollup definition** (form-built, stored as JSON, no expression needed):

```
{ "entity": "Contact", "child": "Contribution", "link": "contact_id",
  "aggregate": "SUM", "field": "total_amount",
  "filters": [["contribution_status_id:name", "=", "Completed"],
              ["financial_type_id", "IN", [1, 3]]],
  "window": { "field": "receive_date", "period": "current_fiscal_year" } }
```

The filters use API4 where-clause syntax, so the rollup builder can reuse SearchKit's filter UI component.

## Architecture

One compiler pipeline feeds two outputs: an API4 field spec for virtual fields, and an UPDATE statement for stored fields.

```mermaid
flowchart LR
  Definition[Formula or rollup definition] --> Compiler[Parse, resolve and compile]
  Compiler --> Metadata[Dependencies and SQL template]
  Metadata --> Virtual[APIv4 virtual field]
  Metadata --> Stored[Batch recompute into custom field]
```

Both modes share compiled calculation logic. Stored values additionally undergo column-type conversion (including Money rounding, date conversion and text truncation).

**Components**

1. **Parser.** A hand-written lexer and Pratt parser turns formula text into an AST. Errors carry the line and column, for inline display in the editor.
2. **Resolver.** Resolves each `{reference}` against API4 `getFields`, builds the join path, infers types, and enforces the depth, join and function limits.
3. **Compiler.** Walks the AST and emits a SQL fragment, escaped literal values and a join list. A per-function dialect table maps `DAYS_BETWEEN` to `DATEDIFF`, and so on.
4. **Dependency graph.** Records which source fields each formula reads, in both directions. It is used for cycle detection at save, topological ordering, and the post-hook reverse lookup.
5. **Virtual registrar.** A SpecProvider service, tagged `spec_provider`, adds each active virtual field with a `sqlRenderer` that returns the compiled fragment.
6. **Stored writer.** Owns one read-only custom group per entity (`is_view = 1` on every field). It recomputes through set-based `UPDATE … JOIN`, never per-row PHP.
7. **Recompute queue.** A CRM\_Queue SQL queue holding dirty record IDs per field. It is drained by a scheduled job and by an end-of-request runner for small batches.

**Schema** (civix `generate:entity`, API4 entities)

| Table | Key columns |
| --- | --- |
| `civicrm_derived_field` | `id`, `name`, `label`, `entity`, `type` (formula / rollup), `storage` (virtual / stored), `expression`, `rollup_definition` (JSON), `return_type`, `blank_mode`, `custom_field_id`, `compiled_sql`, `compiled_hash`, `is_active`, `weight` |
| `civicrm_derived_field_dependency` | `derived_field_id`, `source_entity`, `source_field`, `via_path` |
| `civicrm_derived_field_run` | `derived_field_id`, `run_trigger` (save / change / queue / cron / manual), `started`, `finished`, `rows_affected`, `status`, `error` |

**Hooks and events**

- `hook_civicrm_post` / `postCommit`: look up dependent stored fields and enqueue affected IDs, including parent IDs for rollups.
- `hook_civicrm_merge`: recompute the surviving contact, and hide derived fields from the merge form.
- `hook_civicrm_custom`: changes to custom values also mark dependents dirty.
- `civi.api4.validate`: rejects direct writes to extension-owned custom fields.
- Managed entities (`mgd.php`): the scheduled job, navigation menu and permissions.

## Recalculation and performance

Stored fields stay correct through three triggers: on change, on schedule, and on demand. Each one runs set-based SQL, never a per-record PHP loop.

| Trigger | When | Scope |
| --- | --- | --- |
| On change | `postCommit` of any source entity in the dependency graph | The changed record's dependents; for rollups, the parent ID |
| Scheduled | Nightly job, plus hourly for fields marked time-relative | Fields using `TODAY()`/`NOW()` or a date window, full table in batches |
| On demand | API4 `DerivedField.recompute`, the admin UI button, `cv` | One field or all fields; optional `contactIds` array; `dryRun` returns the SQL and row count |

The compiler flags a field as **time-relative** automatically when its AST contains `TODAY`, `NOW`, `AGE` or a rollup date window. Admins never set this by hand.

**Performance rules**

- Recompute in batches of 5,000 IDs, keyed on the primary key, to keep lock times short on InnoDB.
- Use `postCommit`, not `post`, so recomputes never run inside the original transaction and never see half-written financial records.
- Deduplicate queued IDs per request; one import touching a contact 40 times queues it once.
- Evaluate stored fields in topological order, so a formula reading a rollup sees the fresh value.
- Imports and bulk API calls can set a `derivedfields.defer` flag that skips on-change work and relies on the next scheduled run.
- Before a field goes live, the admin UI shows `EXPLAIN` output for its virtual SQL and warns on full scans of more than 100,000 rows.

## Security and permissions

The formula and rollup types do not accept arbitrary SQL. The optional raw-SQL type is a separately permissioned exception. That is the main difference from Synopsis, whose README warns that its unfiltered SQL can break a site.

- **Compile, don't concatenate.** The compiler emits only SQL from its own dialect table. Every literal is escaped and quoted by the renderer, and identifiers come from the resolver, never from user text.
- **Whitelist.** Unknown functions and unknown fields fail at save, with an error message naming them.
- **Field access.** The resolver checks the saving admin's API4 field permissions. Virtual fields also run the viewer's ACL joins, so a formula cannot surface a parent field the viewer couldn't otherwise see.
- **Financial ACLs.** When financial ACLs are on, rollups over Contribution respect financial type permissions for virtual fields. Stored rollups document that they aggregate across all types; hiding the field via custom-group ACL is the control.
- **Raw SQL escape hatch.** This is optional and off by default. A separate `administer derivedfields raw sql` permission, granted only through settings, allows a Synopsis-style query for edge cases.

| Permission | Grants |
| --- | --- |
| `administer derivedfields` | Create, edit, disable fields; run recompute |
| `administer derivedfields raw sql` | Raw-SQL field type (off by default) |
| `view derivedfields runs` | Read the run log and errors |

## Admin UI

The admin UI is built with SearchKit and Afform, so it matches modern CiviCRM screens and needs no QuickForm work.

- **Field list** (SearchKit display): entity, type, storage, return type, last run, status, row count. It includes a bulk action to recompute or disable fields.
- **Formula editor** (Afform with a custom Angular directive):
  - A field picker that inserts `{reference}` tokens, with autocomplete on `{` (the Mobenzi `$` pattern).
  - A function palette with signatures and inline help; typing `=` style autocomplete for functions.
  - Live validation as you type: parse errors underlined at line and column.
  - A **Test against record** box: enter an ID and see the value and the compiled SQL.
- **Rollup builder:** a child entity picker, an aggregate dropdown, SearchKit's filter widget, and a date-window dropdown (all time, last 12 months, current, last and prior fiscal years, custom).
- **Import / Export:** JSON with `name` as the stable key. `id` and `custom_field_id` are stripped on export, as in Synopsis.
- **Adopt existing field:** point a new stored field at an existing custom field, keeping smart groups that already use it intact.
- **Run log:** the `DerivedFieldRun` entity as a SearchKit display, filterable by status.

## Coexistence and migration

Derived Fields runs alongside Synopsis and SumFields without conflict, and offers a one-way migration for sites that want to switch.

- **Coexist:** their output fields are ordinary custom fields, so derived field formulas can reference them like any other field.
- **Ship the same defaults:** a starter JSON pack provides 24 contact statistics similar to Synopsis as declarative rollups. These include lifetime and 12-month totals; fiscal-year totals, deductible totals and counts; first, last and largest gift amount, date and campaign; averages; and last membership payment.
- **Migrate:** an import wizard reads a Synopsis JSON export. Each query that matches a known default becomes a declarative rollup, and the wizard adopts the existing custom field so smart groups survive. Unrecognized queries are listed for manual conversion, or for the raw-SQL type if enabled.
- **Upstream option:** contributing the rollup builder to Synopsis (maintained by iXiam) stays open. Make that decision after phase 2, once the rollup code is proven.

## Roadmap

Planned phases: (1) compiler and validation; (2) stored values and dependency tracking; (3) administration, migration and release validation; (4) live Afform evaluation. Gates require compiler tests, integration tests, and production-scale validation respectively.

Each gate must pass before the next phase starts. Phases 1–3 make up v1.0; phase 4 begins only once v1.0 is running in production. Durations are left open until the team and the pilot client are confirmed.

## Testing

The compiler is the riskiest component, so it gets the densest tests. Everything above it is tested through API4.

- **Parser and compiler unit tests** (PHPUnit, headless): a golden-file suite of formula → AST → SQL, with at least 200 cases, covering precedence, nesting, null handling and every function.
- **Injection tests:** hostile literals and identifiers (quotes, comments, `; DROP`, Unicode look-alikes) must either compile to escaped literal values or fail at the resolver.
- **Equivalence tests:** for each starter-pack rollup, compare against a hand-written reference query on a seeded dataset. Compare virtual and stored results after accounting for documented storage conversions.
- **E2E (API4):** create a contribution, a refund, a soft credit and a merge, then assert the stored fields update after `postCommit`. Also assert the cron job catches time-relative drift.
- **Performance benchmark:** a 500,000-contact, 3-million-contribution fixture on Upsun staging. Target full recompute of the starter pack under 10 minutes, and on-change latency under 200 ms per record.
- **CI matrix:** the current CiviCRM ESR and current stable, MySQL 8.0 and MariaDB 10.6, PHP 8.1 and 8.3, on Drupal and WordPress builds via buildkit.

## Risks and open questions

| Risk | Impact | Mitigation |
| --- | --- | --- |
| API4 `sqlRenderer` contract changes between core releases | Virtual fields break on upgrade | Wrap behind one adapter class; CI against core master weekly |
| Recompute storms during large imports | Slow imports, lock contention | The `derivedfields.defer` flag, batch size limits, queue deduplication |
| Stored rollups bypass financial-type ACLs | Staff see totals they shouldn't | Document it clearly; custom-group ACL on the output group; virtual mode for ACL-sensitive fields |
| Timezone mismatch in `TODAY()` between PHP and MySQL | Off-by-one-day values near midnight | Render the site date as an escaped literal, never `CURDATE()` |
| Scope creep toward a general rules engine | Delay | Non-goals are fixed for v1; validation rules become a sibling extension sharing the parser |

**Open questions**

- [ ] Should the parser be its own Composer package, so a future validation-rules extension can share it?
- [ ] Should virtual rollups be offered at all, or should rollups always be stored?
- [ ] Is the minimum supported CiviCRM version the current ESR, or something older for existing Skvare clients?
- [ ] Should we contact iXiam about upstreaming before or after phase 2?
- [ ] Should the extension be published on civicrm.org for in-app install from v1.0, or kept client-only until it has been run in production?

## Implementation status (1.0.0-alpha1)

What this first build of `com.skvare.derivedfields` covers, against the plan above.

| Plan item | Status | Notes |
| --- | --- | --- |
| Parser (lexer + Pratt parser, line/column errors) | Done | `Civi/DerivedFields/Formula/Lexer.php`, `Parser.php` |
| Resolver (API4 paths, custom fields, 5 levels, 10 joins, field permissions) | Done | `Resolver.php`, `Api4Schema.php` |
| Compiler + dialect table, escaped literals, runtime `TODAY()`/`NOW()` | Done | `Compiler.php`, `FunctionRegistry.php`, `SqlTemplate.php`; all 39 v1 functions |
| Blank handling per field | Done | `blank_mode`: propagate / zero |
| Dependency graph: cycles, topological order, reverse lookup | Done | `DependencyGraph.php`, `civicrm_derived_field_dependency` |
| Virtual registrar (SpecProvider + `sqlRenderer`) | Done | `SpecProvider.php`, `SqlRenderer.php`; renders through `Api4SelectQuery`, so joins and viewer ACLs come from API4 |
| Stored writer (owned read-only custom group per entity, set-based SQL) | Done | `StoredWriter.php`, `CustomFieldManager.php`; temp table + UPDATE/INSERT per 5,000-ID batch, unchanged rows untouched |
| Rollups: SUM COUNT MIN MAX AVG FIRST LAST, API4 filters, date windows | Done | `Rollup.php`, `Window.php`; filters compiled by API4 itself |
| Recompute queue + scheduled job + end-of-request runner | Done | `ChangeTracker.php`, `RecomputeQueue.php`, `Recomputer.php`, job `DerivedField.cron` |
| Hooks: `postCommit`, `pre` (rollup parents before edit/delete), `custom`, `merge` | Done | `derivedfields.php` |
| `civi.api4.validate` rejects writes to stored values | Done | `Events.php` |
| `derivedfields.defer` flag | Done | `\Civi::$statics['derivedfields.defer'] = TRUE`, or the `derivedfields_defer` setting |
| API4 actions: recompute (dryRun, entityIds/contactIds), validate, test, explain, export, import, getFunctions, cron | Done | `Civi/Api4/Action/DerivedField/` |
| Permissions | Done | `administer derivedfields`, `view derivedfields runs`, `administer derivedfields raw sql` (only exists while raw SQL is enabled) |
| Raw SQL escape hatch, off by default | Done | `type = sql`, `[id]` placeholder |
| Admin UI: SearchKit field list + run log, Afform pages | Done | `civicrm/admin/derivedfields`, `/runs`, `/edit`, `/tools` |
| Formula editor: field picker, `{` autocomplete, function palette, live validation with underline, test against record, EXPLAIN | Done | `ang/crmDerivedfields/` |
| Rollup builder | Done | Simple condition editor plus JSON mode for AND/OR groups (SearchKit's clause widget is internal to the SearchKit admin app) |
| Import / export by `name`, IDs stripped | Done | Tools page and API |
| Adopt existing custom field | Done | Editor and `custom_field_id` on create |
| Starter pack: 24 contact giving statistics similar to Synopsis | Done | `starter/synopsis-defaults.json` (membership payments matched by the "Member Dues" financial type, since APIv4 has no MembershipPayment entity) |
| Synopsis JSON migration wizard | Not yet | Needs Synopsis's export format; adopt-existing-field is in place for it |
| Tests: golden suite ≥ 200 cases, injection, equivalence, E2E | Partial | 269 golden cases; `tests/bin/run-formula-tests.php` runs without PHPUnit. E2E suite written for buildkit, not yet run in CI |
| Performance benchmark (500k contacts / 3M contributions) | Not yet | Local check: 24 starter fields over 22,773 contacts recompute in 8 s |
| Afform live evaluation (phase 4) | Not started | Out of scope for v1 |

Deviations from the plan text: the run table's `trigger` column is `run_trigger` (`TRIGGER` is a reserved word in MySQL), and `civicrm_derived_field` carries extra bookkeeping columns (`description`, `is_time_relative`, `needs_recompute`, `last_run_*`, `last_full_run_date`, created/modified dates) that the field list and scheduler use.

## Alpha2 implementation update

- Raw-SQL previews require the dedicated permission; disabling raw SQL removes virtual SQL fields from discovery and skips SQL definitions during scheduled and queued recomputes.
- Stored preview values use permission-checked APIv4. Value explanations apply parent and child permissions.
- Formula hashes include constants, option mappings and runtime placeholders. Rollup metadata preserves derived dependencies and resolves stored references.
- Queue failures receive bounded retries; exhausted jobs remain available for manual retry. Dependents are blocked after an upstream failure in the same run.
- Custom-field targets are checked for entity and exclusive ownership. Adopted targets must have a compatible type; a definition's own extension-managed custom field can be recreated for a new result type.
- COUNT DISTINCT and formula-valued rollups support calculations such as distinct giving years.
- Explain this value shows formula inputs or paginated rollup source records, preserving filter literals containing DAO placeholder-like text. Test comparisons account for numeric formatting without equating blanks or text with numbers.
- Upgrade 1001 rebuilds active formula/rollup metadata without replacing custom fields. Broken definitions are logged and skipped without rolling back independent definitions.
- Switching storage modes rebuilds downstream formula and rollup references and queues stored dependents.
- A field that other definitions read (enabled or disabled) cannot be deleted on its own; deleting it together with its readers in one request works, dependents first.
- New fields (stored or virtual) cannot reuse a real field's name, which formulas would otherwise resolve to the derived field.
- Standalone failure-injection tests and development-site regression tests supplement the compiler suite. Complete starter-pack reference-query equivalence, the headless E2E suite in CI, and the large-data benchmark remain release work.
