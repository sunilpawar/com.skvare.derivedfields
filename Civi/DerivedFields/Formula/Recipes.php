<?php

namespace Civi\DerivedFields\Formula;

/**
 * Ready-made formulas offered under "Examples" in the formula editor and in
 * the formula guide. They use core fields only, so they work on any site.
 *
 * Each recipe: label, description, expression, return_type.
 */
class Recipes {

  public static function all(): array {
    return [
      'Contact' => [
        self::r('Age', 'Whole years since the birth date. Refreshed daily when stored.', 'AGE({birth_date})', 'Integer'),
        self::r('Sort name', 'LAST, First for individuals; the display name otherwise.', 'IF(ISBLANK({last_name}), {display_name}, UPPER({last_name}) & ", " & {first_name})', 'String'),
        self::r('Has an email', 'Yes when the contact has a primary email address.', 'NOT(ISBLANK({email_primary.email}))', 'Boolean'),
        self::r('City and country', 'From the primary address, with "?" for missing parts.', 'BLANKVALUE({address_primary.city}, "?") & ", " & BLANKVALUE({address_primary.country_id:label}, "?")', 'String'),
        self::r('Birthday this month', 'Yes when the birthday falls in the current month.', 'MONTH({birth_date}) = MONTH(TODAY())', 'Boolean'),
        self::r('Days since created', 'Days since the contact record was created.', 'DAYS_BETWEEN({created_date}, TODAY())', 'Integer'),
        self::r('Employer name', "The current employer's name (individuals).", '{employer_id.display_name}', 'String'),
      ],
      'Contribution' => [
        self::r('Net amount', 'Total amount minus the processing fee (a missing fee counts as 0).', '{total_amount} - BLANKVALUE({fee_amount}, 0)', 'Money'),
        self::r('Gift size band', 'Groups gifts into Major, Mid and Small.', 'IF({total_amount} >= 1000, "Major", IF({total_amount} >= 100, "Mid", "Small"))', 'String'),
        self::r('Fiscal year label', 'For example FY2026, using the site fiscal year.', '"FY" & TEXT(FISCAL_YEAR({receive_date}))', 'String'),
        self::r('Days since received', 'Days between the receive date and today.', 'DAYS_BETWEEN({receive_date}, TODAY())', 'Integer'),
        self::r('Completed this fiscal year', 'Yes for completed contributions received in the current fiscal year.', 'AND({contribution_status_id:name} = "Completed", {receive_date} >= FISCAL_YEAR_START())', 'Boolean'),
        self::r('Donor and city', "The donor's name and city from their primary address.", '{contact_id.display_name} & " (" & BLANKVALUE({contact_id.address_primary.city}, "no city") & ")"', 'String'),
        self::r('Type and status', 'Financial type and status labels in one column.', '{financial_type_id:label} & " - " & {contribution_status_id:label}', 'String'),
      ],
      'Activity' => [
        self::r('Overdue', 'Yes when the activity is still Scheduled and its date has passed.', 'AND({status_id:name} = "Scheduled", {activity_date_time} < NOW())', 'Boolean'),
        self::r('Days until due', 'Days from today to the activity date (negative when past).', 'DAYS_BETWEEN(TODAY(), {activity_date_time})', 'Integer'),
        self::r('Due within 7 days', 'Yes when the activity date is in the next 7 days.', 'DAYS_BETWEEN(TODAY(), {activity_date_time}) BETWEEN 0 AND 7', 'Boolean'),
        self::r('Completed', 'Yes when the status is Completed.', '{status_id:name} = "Completed"', 'Boolean'),
        self::r('Type and subject', 'Activity type label followed by the subject.', '{activity_type_id:label} & ": " & BLANKVALUE({subject}, "(no subject)")', 'String'),
        self::r('Duration in hours', 'The duration (stored in minutes) as hours, one decimal place.', 'ROUND({duration} / 60, 1)', 'Float'),
      ],
      'Membership' => [
        self::r('Expires within 30 days', 'Yes when the end date is in the next 30 days.', 'AND(NOT(ISBLANK({end_date})), DAYS_BETWEEN(TODAY(), {end_date}) BETWEEN 0 AND 30)', 'Boolean'),
        self::r('Days until expiry', 'Days from today to the end date (blank for lifetime memberships).', 'DAYS_BETWEEN(TODAY(), {end_date})', 'Integer'),
        self::r('Years as member', 'Whole years from the join date to the end date, or to today.', 'FLOOR(DAYS_BETWEEN({join_date}, BLANKVALUE({end_date}, TODAY())) / 365)', 'Integer'),
        self::r('Current member', "Yes when the membership's status counts as current.", '{status_id.is_current_member}', 'Boolean'),
        self::r('Lifetime membership', 'Yes when the membership has no end date.', 'ISBLANK({end_date})', 'Boolean'),
        self::r('Member and type', "The member's name and membership type.", '{contact_id.display_name} & " - " & {membership_type_id:label}', 'String'),
      ],
      'Participant' => [
        self::r('Event and year', 'Event title with the year it starts.', '{event_id.title} & " (" & TEXT(YEAR({event_id.start_date})) & ")"', 'String'),
        self::r('Attended', 'Yes when the participant status is Attended.', '{status_id:name} = "Attended"', 'Boolean'),
        self::r('Days until event', 'Days from today to the event start (negative after it).', 'DAYS_BETWEEN(TODAY(), {event_id.start_date})', 'Integer'),
        self::r('Registered days ahead', 'How many days before the event the participant registered.', 'DAYS_BETWEEN({register_date}, {event_id.start_date})', 'Integer'),
        self::r('Participant and event', "The participant's name and the event title.", '{contact_id.display_name} & " @ " & {event_id.title}', 'String'),
      ],
      'Case' => [
        self::r('Days open', 'Days from the start date to the end date, or to today while open.', 'DAYS_BETWEEN({start_date}, BLANKVALUE({end_date}, TODAY()))', 'Integer'),
        self::r('Type and status', 'Case type and status labels in one column.', '{case_type_id:label} & " - " & {status_id:label}', 'String'),
        self::r('Open more than 90 days', 'Yes for cases still open after 90 days.', 'AND(ISBLANK({end_date}), DAYS_BETWEEN({start_date}, TODAY()) > 90)', 'Boolean'),
      ],
    ];
  }

  /**
   * Recipes for one entity (contact types share the Contact list).
   */
  public static function forEntity(string $entity): array {
    if (in_array($entity, ['Individual', 'Household', 'Organization'], TRUE)) {
      $entity = 'Contact';
    }
    return self::all()[$entity] ?? [];
  }

  private static function r(string $label, string $description, string $expression, string $returnType): array {
    return ['label' => $label, 'description' => $description, 'expression' => $expression, 'return_type' => $returnType];
  }

}
