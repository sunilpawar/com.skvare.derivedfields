# Writing formulas

A formula field calculates a value from a record's own fields and the records it links to, the way a spreadsheet formula does. You write it once; CiviCRM works out the value for every record.

The same guide is in CiviCRM, with examples built from your own fields: **Administer » Customize Data and Screens » Derived Fields » Formula Guide** (`civicrm/admin/derivedfields/guide`). In the editor, the **Help** and **Examples** buttons above the formula box show the short version.

## Your first formula

1. Go to **Derived Fields** and click **New Derived Field**.
2. Give it a label, choose what it belongs to (for example *Activity*) and keep **Type: Formula**.
3. Click **Examples** above the formula box and pick one, or type `{` and choose a field from the list.
4. Watch the check under the box. Anything underlined comes with a suggested fix; inside a function, a hint shows which argument comes next.
5. Enter a record ID under **Test against records** to see the value for a real record.
6. Choose **Virtual** (calculated when read; SearchKit and APIv4) or **Stored** (saved to a read-only custom field that every part of CiviCRM can use), then **Save**.

## Fields

Put a field's **API name** in braces. The API name is the one SearchKit and APIv4 use, shown in grey next to each field under **Insert field** and in the list that opens when you type `{`.

| What | Write | Not |
| --- | --- | --- |
| A field of this record | `{subject}`, `{total_amount}` | `{Subject}`, `{Total Amount}` (labels) |
| A field of a linked record (up to 5 links) | `{contact_id.display_name}`, `{contact_id.address_primary.city}` | `{contact.display_name}` |
| A custom field | `{Donor_Info.Tier}` (custom group name, dot, field name) | `{custom_12}` |
| Another derived field | `{giving_lifetime_total}` (its machine name) | |

Fields with a link icon in **Insert field** lead to another record: click the arrow next to them to see that record's fields.

### Fields with a list of choices

Statuses, types and other fields with a list of choices store an ID. Add a suffix to work with the name or the label instead:

| Write | Gives | Use it to |
| --- | --- | --- |
| `{status_id:name}` | `Completed` | compare: names don't change when someone edits the labels |
| `{status_id:label}` | `Completed` (or a translated or renamed label) | show the value |
| `{status_id}` | `1` | compare with the ID (works, but harder to read) |

So a comparison reads `{status_id:name} = "Completed"`. In the editor, type `=` after such a field and the possible values are listed; **Insert field › Values** shows every value with its name, label and ID and inserts a ready comparison.

If a value matches no option, the check shows an amber warning, because the comparison could never be true. The usual causes are comparing the plain field (an ID) with text, comparing `:name` with a label, and typos.

## Values

| Kind | Write |
| --- | --- |
| Text | `"Major"` or `'Major'` (straight quotes; curly quotes from a word processor don't work) |
| Numbers | `100`, `2.5`, `-3` (no quotes; `"100"` is text) |
| Yes / No | `TRUE`, `FALSE` |
| Blank | `NULL` |
| A fixed date | `DATE(2026, 1, 31)` |
| Today, now | `TODAY()`, `NOW()` |

## Operators

| Operator | Meaning | Example |
| --- | --- | --- |
| `+ - * /` | arithmetic | `{total_amount} * 0.9` |
| `&` | join text | `{first_name} & " " & {last_name}` |
| `= != <> < > <= >=` | compare | `{total_amount} >= 100` |
| `x BETWEEN a AND b` | range, inclusive | `{total_amount} BETWEEN 100 AND 999` |
| `AND OR NOT` | combine conditions (also as functions) | `{is_test} = FALSE AND {total_amount} > 0` |
| `( )` | group | `({total_amount} - {fee_amount}) / 2` |

A comparison gives Yes or No, so it can be the whole formula (with Returns *Yes/No*) or the first argument of `IF()`.

## Conditions

```
IF({total_amount} >= 1000, "Major", "Regular")

IF({total_amount} >= 1000, "Major",
  IF({total_amount} >= 100, "Mid", "Small"))

AND({status_id:name} = "Scheduled", {activity_date_time} < NOW())

CASE({status_id:name},
  "Completed", "Done",
  "Scheduled", "To do",
  "Other")
```

`CASE(value, match1, result1, match2, result2, ..., otherwise)` picks the result for the first matching value; the last argument (optional) is used for everything else.

## Numbers, text and dates

- Dividing by zero gives a blank value, not an error.
- `&` and `CONCAT()` treat blank values as empty text.
- Subtracting two dates gives days: `TODAY() - {join_date}`. A date plus a number adds days: `{end_date} + 30`.
- `DAYS_BETWEEN(start, end)`, `ADD_DAYS()`, `ADD_MONTHS()`, `YEAR()`, `MONTH()`, `DAY()` and `AGE()` cover most date needs.
- `FISCAL_YEAR()`, `FISCAL_YEAR_START()` and `FISCAL_YEAR_END()` use the fiscal year start under **Administer » Localization » Date Formats**.
- Formulas using `TODAY()`, `NOW()` or `AGE()` without a second date are **time-relative**: stored values are refreshed by the scheduled job (hourly by default).

## Blank values

An empty field is blank (`NULL`). The **Blank values** setting decides what happens when a field the formula uses is blank:

- **Blank inputs give a blank result** (default): `{total_amount} - {fee_amount}` is blank when there is no fee.
- **Treat blank as zero (or empty text)**: blank numbers count as 0 and blank text as empty.

Or handle it in the formula, which is clearer for whoever reads it next:

```
{total_amount} - BLANKVALUE({fee_amount}, 0)
ISBLANK({end_date})
{end_date} = NULL
```

## Common mistakes

The check under the formula box explains each problem and suggests a fix. The most common ones:

| You wrote | Problem | Write instead |
| --- | --- | --- |
| `{Total Amount}` | a label instead of the API name | `{total_amount}` |
| `{status_id} = "Completed"` | the plain field holds the ID (amber warning) | `{status_id:name} = "Completed"` |
| `{status_id:name} = "Complete"` | no option has that name (amber warning) | `{status_id:name} = "Completed"` |
| `{status_id:name} = Completed` | text without quotes | `{status_id:name} = "Completed"` |
| `“Completed”` | curly quotes | `"Completed"` |
| `IF({total_amount} > 100; "Big"; "Small")` | semicolons between arguments | `IF({total_amount} > 100, "Big", "Small")` |
| `TODAY` | a function without parentheses | `TODAY()` |
| `{total_amount} + "10"` | a number in quotes is text | `{total_amount} + 10` |
| `{first_name} + " " + {last_name}` | `+` adds numbers | `{first_name} & " " & {last_name}` |

## Check your result

As you type, the formula is checked. When it is valid, the editor shows what it produces (number, text, date, Yes/No) and **Returns** follows automatically; change Returns only if you need a specific type. Under **Test against records**, enter one or more record IDs to see real values, and click **Explain this value** to see the inputs behind one.

## Functions

Every function, with an example. In the editor, click a function under **Functions** to insert it; the caret lands inside the parentheses and a hint shows which argument comes next.

<!-- BEGIN GENERATED: functions -->
### Logic

| Function | What it does | Example |
| --- | --- | --- |
| `IF(condition, value_if_true, [value_if_false])` | Returns one value if the condition is true and another if it is false or blank. | `IF({total_amount} >= 1000, "Major", "General")` |
| `CASE(expression, value1, result1, [value2, result2, ...], [else_result])` | Compares an expression to each value and returns the matching result, or the optional else result. | `CASE({contact_type}, "Individual", "Person", "Organization", "Org", "Other")` |
| `AND(condition1, condition2, ...)` | True when every condition is true. Also usable as an operator: a AND b. | `AND({contribution_status_id:name} = "Completed", {total_amount} >= 100)` |
| `OR(condition1, condition2, ...)` | True when any condition is true. Also usable as an operator: a OR b. | `OR({status_id:name} = "Scheduled", {status_id:name} = "Left Message")` |
| `NOT(condition)` | Reverses a condition. | `NOT(ISBLANK({end_date}))` |
| `ISBLANK(value)` | True when the value is blank (NULL, or empty text). | `ISBLANK({end_date})` |
| `BLANKVALUE(value, substitute)` | Returns the substitute when the value is blank, otherwise the value. | `BLANKVALUE({fee_amount}, 0)` |
| `COALESCE(value1, value2, ...)` | Returns the first value that is not NULL. | `COALESCE({nick_name}, {first_name}, "Friend")` |

### Number

| Function | What it does | Example |
| --- | --- | --- |
| `ROUND(number, [digits])` | Rounds a number to the given number of decimal places (default 0). | `ROUND({total_amount} * 0.05, 2)` |
| `FLOOR(number)` | Rounds a number down to the nearest integer. | `FLOOR({total_amount} / 100)` |
| `CEILING(number)` | Rounds a number up to the nearest integer. | `CEILING({duration} / 60)` |
| `ABS(number)` | Absolute value of a number. | `ABS(DAYS_BETWEEN(TODAY(), {end_date}))` |
| `MOD(number, divisor)` | Remainder after division. Blank when the divisor is 0. | `MOD(YEAR({receive_date}), 2) = 0` |
| `POWER(number, exponent)` | Raises a number to a power. | `ROUND({total_amount} * POWER(1.03, 5), 2)` |
| `MIN(value1, value2, ...)` | Smallest of the given values (not an aggregate; use a rollup field to aggregate records). | `MIN({total_amount}, 1000)` |
| `MAX(value1, value2, ...)` | Largest of the given values (not an aggregate; use a rollup field to aggregate records). | `MAX({total_amount} - BLANKVALUE({fee_amount}, 0), 0)` |

### Text

| Function | What it does | Example |
| --- | --- | --- |
| `CONCAT(text1, text2, ...)` | Joins values into one text. Blank values count as empty text. Same as the & operator. | `CONCAT({first_name}, " ", {last_name})` |
| `UPPER(text)` | Converts text to upper case. | `UPPER({last_name})` |
| `LOWER(text)` | Converts text to lower case. | `LOWER({email_primary.email})` |
| `LEFT(text, count)` | The first count characters of the text. | `LEFT({first_name}, 1) & ". " & {last_name}` |
| `RIGHT(text, count)` | The last count characters of the text. | `RIGHT({phone_primary.phone}, 4)` |
| `LEN(text)` | Number of characters in the text. | `LEN({display_name})` |
| `TRIM(text)` | Removes leading and trailing spaces. | `TRIM({first_name}) & " " & TRIM({last_name})` |
| `CONTAINS(text, search)` | True when the text contains the search text (case follows the database collation, normally case-insensitive). | `CONTAINS({email_primary.email}, "@example.org")` |
| `TEXT(value)` | Converts a number or date to text. Dates use YYYY-MM-DD. | `"FY" & TEXT(FISCAL_YEAR({receive_date}))` |

### Date

| Function | What it does | Example |
| --- | --- | --- |
| `TODAY()` | Today's date in the site's time zone. Fields using it are recomputed on schedule. *Time-relative.* | `DAYS_BETWEEN({receive_date}, TODAY())` |
| `NOW()` | The current date and time in the site's time zone. Fields using it are recomputed on schedule. *Time-relative.* | `{activity_date_time} < NOW()` |
| `DATE(year, month, day)` | Builds a date from numbers. | `DATE(2026, 4, 1)` |
| `YEAR(date)` | The year of a date. | `YEAR({receive_date})` |
| `MONTH(date)` | The month (1-12) of a date. | `MONTH({birth_date}) = MONTH(TODAY())` |
| `DAY(date)` | The day of the month (1-31) of a date. | `DAY({birth_date})` |
| `DAYS_BETWEEN(start_date, end_date)` | Number of days from the start date to the end date (negative if the end is earlier). | `DAYS_BETWEEN(TODAY(), {end_date})` |
| `ADD_DAYS(date, days)` | Adds a number of days (may be negative) to a date. | `ADD_DAYS({receive_date}, 30)` |
| `ADD_MONTHS(date, months)` | Adds a number of months (may be negative) to a date. | `ADD_MONTHS({join_date}, 12)` |
| `FISCAL_YEAR(date)` | The fiscal year a date falls in, using the site's fiscal year start setting. | `FISCAL_YEAR({receive_date})` |
| `AGE(birth_date, [as_of_date])` | Whole years between a date and today (or the given date). *Time-relative.* | `AGE({birth_date})` |

### CiviCRM

| Function | What it does | Example |
| --- | --- | --- |
| `OPTION_LABEL({field})` | The label of an option field's value, e.g. the financial type name. Same as {field:label}. | `OPTION_LABEL({financial_type_id})` |
| `FISCAL_YEAR_START([date])` | First day of the fiscal year containing the date (default today), from the site's fiscal year setting. *Time-relative.* | `{receive_date} >= FISCAL_YEAR_START()` |
| `FISCAL_YEAR_END([date])` | Last day of the fiscal year containing the date (default today), from the site's fiscal year setting. *Time-relative.* | `DAYS_BETWEEN(TODAY(), FISCAL_YEAR_END())` |

<!-- END GENERATED: functions -->

## Ready-made formulas

These use core fields only, so they work on any site. In the editor, **Examples** lists them for the record type you chose; **Use** puts one in the formula box.

<!-- BEGIN GENERATED: recipes -->
### Contact

| Field | Formula | Returns |
| --- | --- | --- |
| **Age**<br>Whole years since the birth date. Refreshed daily when stored. | `AGE({birth_date})` | Integer |
| **Sort name**<br>LAST, First for individuals; the display name otherwise. | `IF(ISBLANK({last_name}), {display_name}, UPPER({last_name}) & ", " & {first_name})` | String |
| **Has an email**<br>Yes when the contact has a primary email address. | `NOT(ISBLANK({email_primary.email}))` | Boolean |
| **City and country**<br>From the primary address, with "?" for missing parts. | `BLANKVALUE({address_primary.city}, "?") & ", " & BLANKVALUE({address_primary.country_id:label}, "?")` | String |
| **Birthday this month**<br>Yes when the birthday falls in the current month. | `MONTH({birth_date}) = MONTH(TODAY())` | Boolean |
| **Days since created**<br>Days since the contact record was created. | `DAYS_BETWEEN({created_date}, TODAY())` | Integer |
| **Employer name**<br>The current employer's name (individuals). | `{employer_id.display_name}` | String |

### Contribution

| Field | Formula | Returns |
| --- | --- | --- |
| **Net amount**<br>Total amount minus the processing fee (a missing fee counts as 0). | `{total_amount} - BLANKVALUE({fee_amount}, 0)` | Money |
| **Gift size band**<br>Groups gifts into Major, Mid and Small. | `IF({total_amount} >= 1000, "Major", IF({total_amount} >= 100, "Mid", "Small"))` | String |
| **Fiscal year label**<br>For example FY2026, using the site fiscal year. | `"FY" & TEXT(FISCAL_YEAR({receive_date}))` | String |
| **Days since received**<br>Days between the receive date and today. | `DAYS_BETWEEN({receive_date}, TODAY())` | Integer |
| **Completed this fiscal year**<br>Yes for completed contributions received in the current fiscal year. | `AND({contribution_status_id:name} = "Completed", {receive_date} >= FISCAL_YEAR_START())` | Boolean |
| **Donor and city**<br>The donor's name and city from their primary address. | `{contact_id.display_name} & " (" & BLANKVALUE({contact_id.address_primary.city}, "no city") & ")"` | String |
| **Type and status**<br>Financial type and status labels in one column. | `{financial_type_id:label} & " - " & {contribution_status_id:label}` | String |

### Activity

| Field | Formula | Returns |
| --- | --- | --- |
| **Overdue**<br>Yes when the activity is still Scheduled and its date has passed. | `AND({status_id:name} = "Scheduled", {activity_date_time} < NOW())` | Boolean |
| **Days until due**<br>Days from today to the activity date (negative when past). | `DAYS_BETWEEN(TODAY(), {activity_date_time})` | Integer |
| **Due within 7 days**<br>Yes when the activity date is in the next 7 days. | `DAYS_BETWEEN(TODAY(), {activity_date_time}) BETWEEN 0 AND 7` | Boolean |
| **Completed**<br>Yes when the status is Completed. | `{status_id:name} = "Completed"` | Boolean |
| **Type and subject**<br>Activity type label followed by the subject. | `{activity_type_id:label} & ": " & BLANKVALUE({subject}, "(no subject)")` | String |
| **Duration in hours**<br>The duration (stored in minutes) as hours, one decimal place. | `ROUND({duration} / 60, 1)` | Float |

### Membership

| Field | Formula | Returns |
| --- | --- | --- |
| **Expires within 30 days**<br>Yes when the end date is in the next 30 days. | `AND(NOT(ISBLANK({end_date})), DAYS_BETWEEN(TODAY(), {end_date}) BETWEEN 0 AND 30)` | Boolean |
| **Days until expiry**<br>Days from today to the end date (blank for lifetime memberships). | `DAYS_BETWEEN(TODAY(), {end_date})` | Integer |
| **Years as member**<br>Whole years from the join date to the end date, or to today. | `FLOOR(DAYS_BETWEEN({join_date}, BLANKVALUE({end_date}, TODAY())) / 365)` | Integer |
| **Current member**<br>Yes when the membership's status counts as current. | `{status_id.is_current_member}` | Boolean |
| **Lifetime membership**<br>Yes when the membership has no end date. | `ISBLANK({end_date})` | Boolean |
| **Member and type**<br>The member's name and membership type. | `{contact_id.display_name} & " - " & {membership_type_id:label}` | String |

### Participant

| Field | Formula | Returns |
| --- | --- | --- |
| **Event and year**<br>Event title with the year it starts. | `{event_id.title} & " (" & TEXT(YEAR({event_id.start_date})) & ")"` | String |
| **Attended**<br>Yes when the participant status is Attended. | `{status_id:name} = "Attended"` | Boolean |
| **Days until event**<br>Days from today to the event start (negative after it). | `DAYS_BETWEEN(TODAY(), {event_id.start_date})` | Integer |
| **Registered days ahead**<br>How many days before the event the participant registered. | `DAYS_BETWEEN({register_date}, {event_id.start_date})` | Integer |
| **Participant and event**<br>The participant's name and the event title. | `{contact_id.display_name} & " @ " & {event_id.title}` | String |

### Case

| Field | Formula | Returns |
| --- | --- | --- |
| **Days open**<br>Days from the start date to the end date, or to today while open. | `DAYS_BETWEEN({start_date}, BLANKVALUE({end_date}, TODAY()))` | Integer |
| **Type and status**<br>Case type and status labels in one column. | `{case_type_id:label} & " - " & {status_id:label}` | String |
| **Open more than 90 days**<br>Yes for cases still open after 90 days. | `AND(ISBLANK({end_date}), DAYS_BETWEEN({start_date}, TODAY()) > 90)` | Boolean |

<!-- END GENERATED: recipes -->
