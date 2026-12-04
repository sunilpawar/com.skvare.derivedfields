(function(angular, $, _) {
  'use strict';

  /**
   * Pure helpers for the formula editor and help: what surrounds the caret
   * (which function call, which comparison) and example fields for an entity.
   * No Angular dependencies, so tests/bin/run-editor-tests.js can load them.
   */
  angular.module('crmDerivedfields').factory('dfFormula', function() {

    /**
     * Innermost named function call containing the caret.
     *
     * @return {{name: string, arg: number}|null}
     *   arg is the 0-based argument the caret is in.
     */
    function functionContext(text, pos) {
      var stack = [];
      var ident = null;
      var i = 0;
      while (i < pos) {
        var ch = text.charAt(i);
        if (ch === '"' || ch === '\'') {
          var end = i + 1;
          while (end < text.length && text.charAt(end) !== ch) {
            end += (text.charAt(end) === '\\') ? 2 : 1;
          }
          if (end >= pos) {
            // The caret is inside text, which is still an argument.
            break;
          }
          i = end + 1;
          ident = null;
          continue;
        }
        if (ch === '{') {
          var close = text.indexOf('}', i + 1);
          if (close < 0 || close >= pos) {
            // Typing a field reference: autocomplete takes over.
            return null;
          }
          i = close + 1;
          ident = null;
          continue;
        }
        var word = /^[A-Za-z_][A-Za-z0-9_]*/.exec(text.slice(i, pos));
        if (word) {
          ident = word[0].toUpperCase();
          i += word[0].length;
          continue;
        }
        if (ch === '(') {
          stack.push({name: ident, arg: 0});
        }
        else if (ch === ')') {
          stack.pop();
        }
        else if (ch === ',' && stack.length) {
          stack[stack.length - 1].arg++;
        }
        if (!/\s/.test(ch)) {
          ident = null;
        }
        i++;
      }
      for (var k = stack.length - 1; k >= 0; k--) {
        if (stack[k].name) {
          return {name: stack[k].name, arg: stack[k].arg};
        }
      }
      return null;
    }

    /**
     * Argument names from a signature: "IF(condition, value_if_true,
     * [value_if_false])" gives ["condition", "value_if_true", "[value_if_false]"].
     */
    function signatureArgs(signature) {
      var open = signature.indexOf('(');
      var close = signature.lastIndexOf(')');
      var inner = (open >= 0 && close > open) ? signature.slice(open + 1, close).trim() : '';
      if (!inner) {
        return [];
      }
      var out = [];
      var depth = 0;
      var current = '';
      for (var i = 0; i < inner.length; i++) {
        var c = inner.charAt(i);
        if (c === '[' || c === '{' || c === '(') {
          depth++;
        }
        else if (c === ']' || c === '}' || c === ')') {
          depth--;
        }
        if (c === ',' && depth === 0) {
          out.push(current.trim());
          current = '';
          continue;
        }
        current += c;
      }
      out.push(current.trim());
      return out;
    }

    /**
     * Signature split into parts with the current argument marked.
     *
     * @return {{parts: Array, tooMany: boolean}}
     */
    function signatureParts(fn, argIndex) {
      var args = signatureArgs(fn.signature);
      var current = argIndex;
      var tooMany = false;
      if (argIndex >= args.length) {
        current = _.findIndex(args, function(a) { return a.indexOf('...') >= 0; });
        tooMany = (current < 0);
      }
      var parts = [{text: fn.name + '('}];
      _.each(args, function(arg, i) {
        if (i) {
          parts.push({text: ', '});
        }
        parts.push({text: arg, current: i === current});
      });
      parts.push({text: ')'});
      return {parts: parts, tooMany: tooMany && args.length > 0};
    }

    /**
     * A comparison with a field just before the caret, e.g.
     * '{status_id:name} = "Sch'. Used to suggest option values.
     *
     * @return {{path: string, suffix: (string|null), partial: string, start: number}|null}
     */
    function valueContext(before) {
      var m = /\{([A-Za-z_][A-Za-z0-9_.]*)(?::(name|label))?\}\s*(?:=|==|!=|<>)\s*(?:(["'])((?:[^"'\\]|\\.)*))?$/.exec(before);
      if (!m) {
        return null;
      }
      var typed = m[3] ? m[3] + m[4] : '';
      return {path: m[1], suffix: m[2] || null, partial: m[4] || '', start: before.length - typed.length};
    }

    /**
     * A text value as a formula literal.
     */
    function quote(text) {
      return '"' + String(text).replace(/\\/g, '\\\\').replace(/"/g, '\\"') + '"';
    }

    /**
     * Literal for an option of a field compared with or without a suffix.
     */
    function optionLiteral(option, suffix) {
      if (suffix) {
        return quote(option[suffix]);
      }
      return (typeof option.id === 'number' || /^-?\d+$/.test(String(option.id))) ? String(option.id) : quote(option.id);
    }

    /**
     * Representative fields of an entity for help examples. Prefers familiar
     * names, falls back to the first field of the right kind.
     */
    function exampleFields(fields) {
      var plain = _.filter(fields, function(f) {
        return !f.derived && !f.calculated && f.name.indexOf('.') < 0 && f.name !== 'id';
      });
      function pick(preferred, test) {
        for (var i = 0; i < preferred.length; i++) {
          var hit = _.find(plain, function(f) { return f.name === preferred[i] && test(f); });
          if (hit) {
            return hit;
          }
        }
        return _.find(plain, test) || null;
      }
      function hasOptions(f) {
        return _.isArray(f.options) && f.options.length > 1 && !f.serialize;
      }
      var isNumber = function(f) {
        return _.includes(['Integer', 'Float', 'Money'], f.data_type) && !f.fk_entity && !hasOptions(f) && !/_id$/.test(f.name) && f.input_type !== 'EntityRef';
      };
      var option = pick(['status_id', 'contribution_status_id', 'activity_type_id', 'financial_type_id', 'membership_type_id', 'case_type_id', 'contact_type'], function(f) {
        return hasOptions(f) && _.every(f.options, function(o) { return o.name !== undefined && o.name !== null; });
      });
      // A link is only a useful example when we know a readable field on the
      // other side ({contact_id.display_name}, not {phone_id.id}).
      var LINK_TARGETS = {Contact: 'display_name', Address: 'city', Event: 'title', Email: 'email', Campaign: 'title', Phone: 'phone', Membership: 'join_date', Contribution: 'total_amount'};
      var link = pick(['contact_id', 'source_contact_id', 'employer_id', 'address_primary', 'event_id', 'campaign_id'], function(f) {
        return !!LINK_TARGETS[f.fk_entity];
      });
      return {
        text: pick(['display_name', 'subject', 'source', 'title', 'first_name', 'details'], function(f) {
          return f.data_type === 'String' && !hasOptions(f) && !f.fk_entity;
        }),
        number: pick(['total_amount', 'fee_amount', 'net_amount', 'duration', 'fee_amount'], isNumber),
        date: pick(['receive_date', 'activity_date_time', 'join_date', 'end_date', 'register_date', 'start_date', 'birth_date', 'created_date'], function(f) {
          return f.data_type === 'Date' || f.data_type === 'Timestamp';
        }),
        bool: pick(['is_test', 'is_deceased', 'is_override', 'is_pay_later'], function(f) { return f.data_type === 'Boolean'; }),
        option: option,
        optionValues: option ? _.take(option.options, 2) : [],
        link: link ? {field: link, path: link.name + '.' + LINK_TARGETS[link.fk_entity]} : null,
        // A custom field that holds a value (not a file or a link).
        custom: _.find(fields, function(f) {
          return f.type === 'Custom' && f.name.indexOf('.') > 0 && !f.derived && !f.fk_entity && f.input_type !== 'File' &&
            _.includes(['String', 'Integer', 'Float', 'Money', 'Date', 'Timestamp', 'Boolean'], f.data_type);
        }) || null,
        derived: _.find(fields, 'derived') || null
      };
    }

    return {
      functionContext: functionContext,
      signatureArgs: signatureArgs,
      signatureParts: signatureParts,
      valueContext: valueContext,
      quote: quote,
      optionLiteral: optionLiteral,
      exampleFields: exampleFields
    };
  });

})(angular, CRM.$, CRM._);
