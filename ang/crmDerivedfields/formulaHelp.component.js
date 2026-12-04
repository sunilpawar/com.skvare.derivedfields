(function(angular, $, _) {
  'use strict';

  /**
   * How to write a formula, with examples built from the entity's real
   * fields. Used in the editor's Help panel and on the formula guide page.
   *
   * <crm-derivedfields-formula-help entity="'Activity'" on-insert="insert(text)">
   */
  angular.module('crmDerivedfields').component('crmDerivedfieldsFormulaHelp', {
    templateUrl: '~/crmDerivedfields/formulaHelp.html',
    bindings: {
      entity: '<',
      onInsert: '&?',
      // The guide page shows every section open and no guide link.
      full: '<?'
    },
    controller: function($scope, $q, dfMeta, dfFormula) {
      var ts = $scope.ts = CRM.ts('com.skvare.derivedfields');
      var ctrl = this;
      var loadSeq = 0;

      ctrl.meta = dfMeta.meta;
      ctrl.sections = [];
      ctrl.loading = false;

      ctrl.$onChanges = function() {
        load();
      };

      ctrl.canInsert = function() {
        return !!ctrl.onInsert;
      };

      ctrl.insert = function(code) {
        if (ctrl.onInsert) {
          ctrl.onInsert({text: code});
        }
      };

      ctrl.toggle = function(section) {
        section.open = !section.open;
      };

      function load() {
        var entity = ctrl.entity;
        var seq = ++loadSeq;
        if (!entity) {
          ctrl.sections = [];
          return;
        }
        ctrl.loading = true;
        $q.all([dfMeta.fields(entity), dfMeta.derivedFields()]).then(function(results) {
          if (seq !== loadSeq) {
            return;
          }
          var derived = _.find(results[1], function(d) {
            return d.is_active && dfMeta.normalizeEntity(d.entity) === dfMeta.normalizeEntity(entity);
          });
          // Keep sections the user opened when the entity changes.
          var open = {};
          _.each(ctrl.sections, function(s) {
            open[s.key] = s.open;
          });
          ctrl.sections = sections(entity, dfFormula.exampleFields(results[0]), derived);
          _.each(ctrl.sections, function(s, i) {
            s.open = ctrl.full ? true : (open[s.key] !== undefined ? open[s.key] : i === 0);
          });
          ctrl.loading = false;
        });
      }

      function item(code, text) {
        return code ? {code: code, text: text} : null;
      }

      function sections(entity, p, derived) {
        var q = dfFormula.quote;
        var f = function(field) { return field ? '{' + field.name + '}' : null; };
        var first = p.text || p.number || p.date;
        var option = p.option;
        var v1 = p.optionValues[0], v2 = p.optionValues[1] || v1;
        var optName = option ? '{' + option.name + ':name} = ' + q(v1.name) : null;
        var out = [];

        out.push({
          key: 'fields',
          title: ts('Fields'),
          intro: ts('Put a field\'s API name in braces. The API name is shown in grey next to each field under Insert field, and when you type {.'),
          items: [
            item(f(first), first && ts('The %1 of this %2 record.', {1: first.label || first.name, 2: entity})),
            item(p.link && '{' + p.link.path + '}', p.link && ts('A field of the linked %1: put a dot after the link field {%2}.', {1: p.link.field.fk_entity, 2: p.link.field.name})),
            item(f(p.custom), p.custom && ts('A custom field: {Group_name.Field_name}.')),
            item(derived && '{' + derived.name + '}', derived && ts('Another derived field, by its machine name (%1).', {1: derived.label}))
          ],
          tip: ts('Tip: type { to search fields by name or label. Labels with spaces don\'t work in braces; use the API name.')
        });

        out.push({
          key: 'values',
          title: ts('Values'),
          intro: ts('Text goes in straight quotes: "Major". Numbers are plain: 100 or 2.5. Yes/No values are TRUE and FALSE, and a blank value is NULL. Write a fixed date as DATE(2026, 1, 31).'),
          items: option ? [
            item(optName, ts('Compare with the option name. %1 is a field with a list of choices; its names don\'t change when someone edits the labels, so use :name in comparisons.', {1: option.label || option.name})),
            item('{' + option.name + ':label}', ts('The label people see, e.g. "%1". Use :label to display the value.', {1: v1.label})),
            item('{' + option.name + '} = ' + dfFormula.optionLiteral(v1, null), ts('The plain field holds the option ID (%1 means "%2").', {1: v1.id, 2: v1.label}))
          ] : [],
          tip: option ? ts('After typing = the editor lists the possible values. Insert field › Values shows all of them with name, label and ID.') : null
        });

        out.push({
          key: 'conditions',
          title: ts('Conditions'),
          intro: ts('Compare with = != < > <= >=, or test a range with value BETWEEN low AND high. A condition gives Yes or No.'),
          items: [
            item(p.number && 'IF({' + p.number.name + '} >= 100, "High", "Low")', ts('IF(condition, value if true, value if false).')),
            item(!p.number && optName && 'IF(' + optName + ', "Yes", "No")', ts('IF(condition, value if true, value if false).')),
            item(optName && (p.date ? 'AND(' + optName + ', {' + p.date.name + '} < NOW())' : (p.number ? 'AND(' + optName + ', {' + p.number.name + '} > 0)' : null)), ts('AND() is true when every part is true; OR() when any part is; NOT() reverses a condition.')),
            item(option && 'CASE({' + option.name + ':name}, ' + q(v1.name) + ', "First", ' + q(v2.name) + ', "Second", "Other")', ts('CASE() picks a result for each value, with an optional last value for everything else.'))
          ]
        });

        out.push({
          key: 'math',
          title: ts('Numbers and text'),
          intro: ts('Use + - * / for arithmetic and & to join text. Dividing by zero gives a blank, not an error.'),
          items: [
            item(p.number && 'ROUND({' + p.number.name + '} * 1.1, 2)', ts('Multiply and round to 2 decimal places.')),
            item(p.text && '{' + p.text.name + '} & " - " & ' + (option ? '{' + option.name + ':label}' : '"text"'), ts('Join text; blank values count as empty text.')),
            item(p.text && 'UPPER(LEFT({' + p.text.name + '}, 1))', ts('Text functions: LEFT, RIGHT, UPPER, LOWER, TRIM, LEN, CONTAINS.'))
          ]
        });

        out.push({
          key: 'dates',
          title: ts('Dates'),
          intro: ts('Subtracting two dates gives days; a date plus a number adds days. TODAY() and NOW() make the field time-relative: stored values are refreshed on schedule.'),
          items: p.date ? [
            item('DAYS_BETWEEN({' + p.date.name + '}, TODAY())', ts('Days from the %1 to today.', {1: p.date.label || p.date.name})),
            item('{' + p.date.name + '} + 30', ts('30 days after the date.')),
            item('ADD_MONTHS({' + p.date.name + '}, 12)', ts('One year later.')),
            item('YEAR({' + p.date.name + '})', ts('The year; MONTH() and DAY() work the same way. FISCAL_YEAR() uses your fiscal year setting.')),
            item('{' + p.date.name + '} >= DATE(2026, 1, 1)', ts('Compare with a fixed date.'))
          ] : []
        });

        out.push({
          key: 'blanks',
          title: ts('Blank values'),
          intro: ts('An empty field is blank (NULL). With "Blank inputs give a blank result", any calculation that uses a blank field is blank too. Set Blank values to "Treat blank as zero" to count blank numbers as 0, or handle it in the formula:'),
          items: [
            item(p.number && 'BLANKVALUE({' + p.number.name + '}, 0)', ts('Use 0 when the field is blank.')),
            item(p.date && 'ISBLANK({' + p.date.name + '})', ts('Yes when the field is blank.')),
            item(first && '{' + first.name + '} = NULL', ts('Another way to test for blank.'))
          ]
        });

        out.push({
          key: 'check',
          title: ts('Check your result'),
          intro: ts('As you type, the formula is checked: problems are underlined with a suggested fix, and amber warnings flag values that match no option. When it is valid you see what it produces (number, text, date, Yes/No).'),
          items: [],
          steps: [
            ts('Enter one or more record IDs under Test against records to see the value for real records.'),
            ts('Click Explain this value to see the inputs that produced it.'),
            ts('Returns is set automatically; change it only if you need a specific type.')
          ]
        });

        _.each(out, function(s) {
          s.items = _.compact(s.items);
        });
        return out;
      }
    }
  });

})(angular, CRM.$, CRM._);
