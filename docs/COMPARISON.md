# Derived Fields compared with Summary Fields and Synopsis

All three extensions put calculated values, such as "total lifetime giving" or "date of last gift", onto CiviCRM records so that people can search, report and send emails with them. They take different approaches.

- **[Summary Fields](https://github.com/progressivetech/net.ourpowerbase.sumfields)** (`net.ourpowerbase.sumfields`) offers a menu of 33 ready-made contact statistics (54 field definitions, since many come in a standard and a "simplified" variant). You tick the ones you want, and MySQL triggers keep them up to date. [Joinery's More Summary Fields](https://github.com/twomice/com.joineryhq.jsumfields) (`com.joineryhq.jsumfields`) adds 27 more.
- **[Synopsis](https://civicrm.org/extensions/synopsis)** lets an administrator write a MySQL query per field. It ships 24 default contact statistics, and an hourly scheduled job recalculates them.
- **Derived Fields** (this extension) lets an administrator define fields with a spreadsheet-style formula language or a rollup builder, on contacts and on other records. Each field can be computed when read (virtual) or stored in a custom field.

Facts about the other two come from their published documentation and their source code (Summary Fields 5.0.3, Synopsis 1.5.2), checked in November 2026. See [Sources](#sources).

## At a glance

| | **Derived Fields** | **Summary Fields** (+ Joinery's add-on) | **Synopsis** |
|---|---|---|---|
| **How fields are defined** | Formula (`{total_amount} - {fee_amount}`) or rollup builder (child records, aggregate, filters, date window) in an admin editor | Tick from a fixed list. New fields need a developer to write SQL in PHP (`hook_civicrm_sumfields_definitions`) | An administrator types a MySQL query per field in an admin form |
| **Ready-made fields** | 24-field giving-statistics starter pack similar to Synopsis, plus a 22-field examples pack | 33 statistics / 54 definitions (contributions, soft credits, memberships, events); +27 with Joinery's add-on (calendar-year totals, related contacts, CiviMail rates, grants) | 24 defaults, plus Minimal / Standard / Advanced JSON configurations |
| **Records fields can belong to** | Contact, Contribution, Membership, Participant, Activity, Case | Contact | Contact |
| **Calculations on a single record** (e.g. net amount of each contribution) | Yes (formula type) | No | No (fields are per contact) |
| **Aggregation** | SUM, COUNT, COUNT DISTINCT, MIN, MAX, AVG, FIRST, LAST over any child record that links to the parent; APIv4 filters; 10 date windows | Fixed set per field; global settings for financial types, event types, participant statuses | Anything you can express in SQL |
| **Storage** | Virtual (computed when read) or stored (read-only custom field), chosen per field | Stored custom fields | Stored custom fields |
| **When values update** | After each change is committed (small batches immediately, large ones queued), time-relative fields hourly, everything daily, plus on demand | Immediately via MySQL triggers (default) or on the cron run; hourly job applies configuration changes and fiscal-year rollover | Hourly scheduled job; manual refresh per contact (button or API) |
| **Who can create a field that runs SQL** | Nobody by default: formulas compile to SQL from a fixed dialect; raw SQL is an opt-in setting plus a separate permission | Developers only (code) | Any administrator of the settings page |
| **Checking a definition** | Live validation with line/column errors, test against records, EXPLAIN, dry run, run log | None in the UI | EXPLAIN on save (an invalid query is still saved, with a warning); `debug_only=1` API option prints the queries |
| **Export / import** | JSON keyed by machine name, IDs stripped; starter packs | Not provided (configuration is the list of ticked fields) | JSON export/import, site-specific IDs stripped; Spanish and Catalan configurations |
| **Reuse an existing custom field** | Yes ("adopt", keeps smart groups working) | No | Yes ("Existing field") |
| **Contact merge** | Recomputes the survivor; hidden from the merge screen and from batch-merge conflicts | Removed from batch-merge conflicts | Experimental option to hide from the merge screen |
| **Requires** | CiviCRM 6.0+, SearchKit, Form Builder | CiviCRM 5.65+ | CiviCRM 5.65+ |
| **Maturity** | 1.0.0-alpha2 (new; not yet proven on very large databases) | Stable, long-established | Stable; consult the project page for current release and install counts |
| **License** | AGPL-3.0 | GPL-3.0 | AGPL-3.0 |

## The main differences

### 1. What you can build

- **Summary Fields** is a menu. It's quick to set up and hard to get wrong. Anything not on the menu needs a developer and a custom extension.
- **Synopsis** is open-ended. If it can be written as a MySQL query for one contact, it can be a field. The price is that every field is hand-written SQL.
- **Derived Fields** sits in between. Admins describe what they want (a formula, or an aggregate of child records with filters), and the extension writes the SQL. Common statistics need no SQL at all, and the editor checks every definition before saving.

### 2. Which records can have fields

Summary Fields and Synopsis only put values on contacts. Derived Fields can also put them on contributions, memberships, event registrations, activities and cases. It can also calculate per record rather than per contact:

| Record | Example derived field |
|---|---|
| Contribution | Net amount `{total_amount} - BLANKVALUE({fee_amount}, 0)`; "FY2026" label; the donor's city |
| Membership | "Expires within 30 days" (Yes/No); years as a member |
| Activity | "Overdue" (scheduled and in the past) |
| Participant | Event title and year |

### 3. Virtual fields

Summary Fields and Synopsis always store their values, so each value is only as fresh as the last trigger or job run. A Derived Fields field can instead be **virtual**: calculated at the moment someone runs a SearchKit search, a dashboard or an API call, so it is never stale and has nothing to recompute. The trade-off is visibility. Virtual fields appear only in SearchKit, Form Builder and APIv4, not in legacy reports, Advanced Search or tokens. Any field can be switched to stored when it is needed there.

### 4. Keeping stored values current

| | Mechanism | Consequence |
|---|---|---|
| Summary Fields | MySQL triggers on contributions, line items, soft credits, memberships and participants run the summary query inside every write | Values are current right after the write. The cost is extra work on every contribution save, and triggers to maintain. Rolling-window fields such as "last 12 months" are recalculated when that contact's records change or the data is regenerated, so between changes they can drift. |
| Synopsis | Hourly scheduled job; manual refresh for one contact | Simple. Values can be up to an hour old, and every run recalculates every contact. |
| Derived Fields | After the transaction commits, changed records are traced through a dependency graph to the affected fields and records. Up to 200 values are recomputed at the end of the request, more are queued. The scheduled job refreshes time-relative fields hourly and every field daily. | Values update within the same request for normal edits, never inside the original transaction, and imports don't stall. Fields that read other derived fields update in the right order. |

Derived Fields recomputes in batches of 5,000 records with set-based SQL, and only rewrites rows whose value changed.

### 5. Safety

- **Synopsis's own documentation** recommends that it be configured by an administrator, warning that "it is quite easy to break your system if you don't know what you're doing". Every field is SQL typed into a form.
- **Summary Fields** keeps SQL in code, so administrators can't break anything. They also can't add anything.
- **Derived Fields** compiles formulas and declarative rollups without accepting arbitrary SQL in those types. Formulas are parsed into a syntax tree, only whitelisted functions compile, every literal is escaped, and field names come from APIv4 metadata. Unknown fields fail at save. Virtual fields respect the viewer's permissions and ACLs. A raw-SQL field type exists for edge cases, but it is off by default and needs both a setting and a dedicated permission.

### 6. Tooling and portability

Derived Fields includes:
- an editor with field autocomplete, a function palette and errors underlined at the exact position
- a "test against records" box showing the value and the SQL, plus an "Explain this value" view of inputs or matching records
- an EXPLAIN check that warns about full table scans
- dry-run recomputes, bounded queue retries, failed-job recovery and a run log in SearchKit
- JSON export/import keyed by machine name, and installable starter packs

Synopsis also exports and imports JSON, and its debug mode prints the SQL. Summary Fields has neither.

## Synopsis and Derived Fields under the hood

Both extensions write per-contact statistics into custom fields with set-based SQL, and both calculate a contact's statistic with one subquery per contact. The main difference is what each one knows about a field:
- A Synopsis field is SQL text, so Synopsis can't tell which tables it reads. It has to recalculate every contact on a schedule.
- A Derived Fields field is a structured definition, so Derived Fields knows what each field depends on. It can recalculate only the records a change affects.

### Field definitions

Synopsis stores each field as a MySQL subquery. Placeholders such as `{contact_id}` and `{financial_types}` are replaced by text substitution before it runs:

```sql
SELECT COALESCE(SUM(t1.total_amount),0) FROM civicrm_contribution t1
WHERE t1.contact_id = {contact_id} AND t1.contribution_status_id = 1
  AND t1.is_test = 0 AND t1.financial_type_id IN ({financial_types})
```

In Derived Fields the same field is a rollup definition:
- child records: `Contribution`, linked by `contact_id`
- aggregate: `SUM` of `total_amount`
- filters: `contribution_status_id:name = Completed` and `is_test = false`

Formulas are parsed into a syntax tree and type-checked. The SQL is generated through APIv4, so field names, custom fields, option names and joins come from CiviCRM's metadata, and status IDs aren't hard-coded.

### When values are recalculated

| | Synopsis | Derived Fields |
|---|---|---|
| A contribution, membership or other record changes | Nothing happens. Synopsis has no hooks on record changes | Hooks (`pre`, `postCommit`, `custom`, `merge`) record the change. A dependency graph maps it to the affected fields and records, which are recalculated after the transaction commits: up to 200 values at the end of the request, the rest queued |
| Scheduled job | Every contact and every field, every hour | Drains the queue, refreshes time-relative fields hourly and every field daily |
| On demand | One contact (button on the contact's Synopsis tab, or API), or all contacts | One or more fields, for all records or listed IDs, with an optional dry run |

### How the SQL runs

| | Synopsis | Derived Fields |
|---|---|---|
| Calculation | One statement for all fields and all contacts, `SELECT c.id, (field 1), …, (field N) FROM civicrm_contact c`, into a temporary table | One field at a time, in batches of 5,000 IDs (`derivedfields_batch_size`), each into its own temporary table |
| Write | One `INSERT … ON DUPLICATE KEY UPDATE` covering every contact | `UPDATE` of the rows whose value changed, then `INSERT` of missing rows |
| Records per run | All contacts | The records that changed, except in scheduled full passes |
| If a run fails or is killed | The whole run is lost; the previous values stay | At most the current batch is lost; earlier batches are already written |
| Record of runs | Time of the last run | A run log per field (records, rows changed, errors) and a status on each field |

### Fields that use other fields

Synopsis calculates every field in one SELECT, so a query that reads another Synopsis field gets that field's value from the previous run. Derived Fields orders fields by their dependencies. A formula such as `{lifetime_total} / {gift_count}` is calculated after the rollups it reads, and when a value changes, the fields that use it are recalculated too.

### Checking definitions

Synopsis runs `EXPLAIN` on each query when the configuration is saved. That catches SQL errors, but an invalid query is still saved, with a warning. Queries run with the full rights of CiviCRM's database user, and anyone with the "administer Synopsis" permission can change them. For what Derived Fields checks, see [Safety](#5-safety).

### On large databases

Synopsis costs the same every hour, whether or not anything changed: one pass over every contact for every field. With a million contacts, it rereads every contact's records each hour, and new values appear up to an hour later.

Derived Fields only touches the contacts whose records changed, so its ongoing cost grows with the number of changes rather than the number of contacts. In this release, though, its scheduled full passes are less efficient than Synopsis's:

- **Date-window fields get a full pass every hour.** These are fields such as "last 12 months" or "this fiscal year"; 10 of the 24 fields in the giving pack have one. Windows go by date, so their values can only change once a day, or once a year for fiscal- and calendar-year windows. On large sites, set **Time-relative recompute interval** to 24 hours. Rolling windows then move forward up to a day late, and fields that use `TODAY()`, `NOW()` or `AGE()` follow the same interval.
- **Full passes run one field at a time.** A full recompute of 24 contact fields reads the contact table 24 times, where Synopsis reads it once. At a million contacts that is 24 × 200 batches.
- **The cron time limit is checked between fields, not between batches.** A field's full pass always runs to the end, so one cron run can take longer than its limit, and a killed pass restarts that field from the beginning.
- **Each change runs about eight small queries per affected stored field**: temporary table, update, insert and run log. They run after the commit, so the original transaction doesn't get longer. Still, a contribution that affects 24 fields runs about 190 queries.

## Where the others are the better choice

Being honest about the trade-offs:

- **Choose Summary Fields** if you are on CiviCRM 5.x, the fields you need are on its list, and you want something long proven in production. Its event statistics (attended and no-show counts and percentages) and Joinery's add-on fields (related contacts' giving, CiviMail open and click rates, grants) are ready-made.
- **Choose Synopsis** if you need statistics that need custom SQL, such as giving by related contacts or calculations that span several unrelated tables, and you have someone comfortable writing and maintaining MySQL. Its "Selector" data type also shows option labels (e.g. the campaign name) where Derived Fields stores the ID.
- **Current gaps in Derived Fields:**
  - It is alpha and hasn't yet been benchmarked on very large databases.
  - On large databases its scheduled full recomputes do more work than they need to. See [On large databases](#on-large-databases).
  - It can't aggregate across relationships (e.g. "giving by household members") without the raw-SQL type.
  - Stored rollups of option fields store the ID, not the label.

## Mapping common statistics

How typical Summary Fields and Synopsis statistics look in Derived Fields. Each line was checked to compile on CiviCRM 6.19.

| Statistic | Derived Fields definition |
|---|---|
| Total lifetime contributions | Rollup: Contribution → `contact_id`, SUM `total_amount`, filter `contribution_status_id:name = Completed`, `is_test = false` |
| Total contributions this / last fiscal year | Same, with window `current_fiscal_year` / `last_fiscal_year` |
| Deductible contributions this fiscal year | Same, plus filter `financial_type_id.is_deductible = true` |
| Contributions in the last 12 months | Same, with window `last_12_months` (refreshed hourly; no drift) |
| Date / amount of last contribution | MAX `receive_date` / LAST `total_amount` ordered by `receive_date` |
| Date of largest contribution | LAST `receive_date` ordered by `total_amount` |
| Total soft credits | Rollup: ContributionSoft → `contact_id`, SUM `amount` |
| Latest membership end date | Rollup: Membership → `contact_id`, MAX `end_date` |
| Number of events attended | Rollup: Participant → `contact_id`, COUNT, filter `status_id:name = Attended` |
| Name of the last attended event | Rollup: Participant → `contact_id`, LAST `event_id.title` ordered by `event_id.start_date`, filter `status_id:name = Attended` |
| Events attended as a percentage | Two COUNT rollups plus a formula: `IF({events_registered} > 0, ROUND({events_attended} * 100 / {events_registered}, 1), NULL)` |
| CiviMail opens | Rollup: MailingEventOpened → `event_queue_id.contact_id`, COUNT (compiles; not yet tested against mailing data) |
| Average giving per active calendar year | COUNT DISTINCT with expression `YEAR({receive_date})`, then a formula dividing lifetime giving by the year count; use the same filters on both rollups |
| Related contacts' contributions | Not possible without the raw-SQL type |

Two starter packs on the Import / Export page install these in one step:

- **Common statistics (Summary Fields / Synopsis equivalents)** (`starter/common-statistics.json`): 15 stored contact fields covering the common giving, membership, event and mailing statistics above. The new distinct-year calculation is configured separately.
- **Contact giving statistics** (`starter/synopsis-defaults.json`): 24 giving statistics similar to Synopsis; not an exact default-field migration.

The giving fields in both packs share machine names and definitions, so installing both adds each field only once.

## Moving from Summary Fields or Synopsis

Derived Fields runs alongside both. Their fields are ordinary custom fields, so derived formulas can read them like any other field. To switch over:

1. **Install the equivalents** next to the old fields, e.g. the starter pack, then **Recompute**.
2. **Compare values.** Use "Test against records" in the editor, or put the old and new columns side by side in SearchKit.
3. **Move the things that point at the old fields**: smart groups, reports, message templates (tokens), CiviRules conditions.
4. **Then remove the old extension.**

On **adopting** the old custom fields instead: Derived Fields can take over an existing field so smart groups keep working without changes. Check first what removing the old extension does to that field:
- **Summary Fields deletes its custom fields and data when uninstalled.** Don't adopt its fields if you plan to uninstall it; use steps 1–4 instead.
- In **Synopsis**, the "Remove" checkbox deletes a field's data. Check the behavior of the version you have before removing a field you adopted.

## Sources

- Summary Fields: source code and README of `net.ourpowerbase.sumfields` 5.0.3 (field definitions in `custom.php`, triggers in `sumfields.php`, settings in `settings/sumfields.setting.php`); project page https://github.com/progressivetech/net.ourpowerbase.sumfields
- Joinery's More Summary Fields: README of `com.joineryhq.jsumfields` 1.3.0; https://github.com/twomice/com.joineryhq.jsumfields
- Synopsis: extension page and README at https://civicrm.org/extensions/synopsis (consult the project page for current release information); source code of version 1.5.2 at https://lab.civicrm.org/extensions/synopsis (calculation and storage in `CRM/Synopsis/BAO/Synopsis.php`, hooks in `synopsis.php`, hourly job in `CRM/Synopsis/Upgrader.php`, default queries in `resources/configuration/`)
- Derived Fields: this repository; see [README.md](../README.md) and [PLAN.md](PLAN.md)
