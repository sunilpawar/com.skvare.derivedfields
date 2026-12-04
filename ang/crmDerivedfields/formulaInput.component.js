(function(angular, $, _) {
  'use strict';

  /**
   * Formula editor: syntax highlighting, error underline at line/column,
   * autocomplete for {field references}, :name/:label, option values and
   * FUNCTIONS(), an argument hint, a field picker with option values, a
   * function palette, ready-made examples and help.
   */
  angular.module('crmDerivedfields').component('crmDerivedfieldsFormula', {
    templateUrl: '~/crmDerivedfields/formulaInput.html',
    bindings: {
      formula: '=',
      entity: '<',
      errors: '<',
      warnings: '<',
      placeholder: '@'
    },
    controller: function($scope, $element, $timeout, $sce, dfMeta, dfFormula) {
      var ts = $scope.ts = CRM.ts('com.skvare.derivedfields');
      var ctrl = this;
      var textarea;
      var SUFFIX_LABELS = {name: ts('option name'), label: ts('option label')};

      ctrl.meta = dfMeta.meta;
      ctrl.suggestions = [];
      ctrl.active = 0;
      ctrl.panel = null;
      ctrl.fnHint = null;
      ctrl.picker = {entity: null, path: [], filter: '', fields: []};
      ctrl.functionsByCategory = dfMeta.functionsByCategory();
      ctrl.functionFilter = '';

      ctrl.$onInit = function() {
        $timeout(function() {
          textarea = $element.find('textarea')[0];
          if (textarea) {
            textarea.addEventListener('scroll', ctrl.syncScroll);
          }
        });
      };

      ctrl.$onChanges = function() {
        ctrl.render();
      };

      $scope.$watch('$ctrl.formula', function() {
        ctrl.render();
      });

      function escapeHtml(text) {
        return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
      }

      // Character offset of a 1-based line/column.
      function offsetOf(text, line, column) {
        var lines = text.split('\n');
        var offset = 0;
        for (var i = 0; i < line - 1 && i < lines.length; i++) {
          offset += lines[i].length + 1;
        }
        return offset + Math.max(0, column - 1);
      }

      /**
       * Render highlighted HTML behind the (transparent) textarea. The first
       * error is underlined in red; otherwise the first warning in amber.
       */
      ctrl.render = function() {
        var text = ctrl.formula || '';
        var markStart = -1, markEnd = -1;
        var markClass = 'df-error-mark';
        var problem = _.find(ctrl.errors || [], function(e) { return e.line; });
        if (!problem) {
          problem = _.find(ctrl.warnings || [], function(e) { return e.line; });
          markClass = 'df-warning-mark';
        }
        if (problem) {
          markStart = offsetOf(text, problem.line, problem.column);
          var rest = text.slice(markStart);
          var token = rest.match(/^(\{[^}]*\}?|"(?:[^"\\]|\\.)*"?|'(?:[^'\\]|\\.)*'?|[A-Za-z_][A-Za-z0-9_]*|\d+(\.\d+)?|<=|>=|!=|<>|\S)/);
          markEnd = markStart + (token ? token[0].length : 1);
        }
        var html = '';
        var re = /(\{[^}\n]*\}?)|("(?:[^"\\\n]|\\.)*"?|'(?:[^'\\\n]|\\.)*'?)|([A-Za-z_][A-Za-z0-9_]*)(?=\s*\()|(\b(?:AND|OR|NOT|TRUE|FALSE|NULL|BETWEEN)\b)|(\d+(?:\.\d+)?)/gi;
        var pos = 0, m;
        var pieces = [];
        while ((m = re.exec(text)) !== null) {
          if (m.index > pos) {
            pieces.push({text: text.slice(pos, m.index), cls: null, start: pos});
          }
          var cls = m[1] ? 'df-tok-field' : m[2] ? 'df-tok-string' : m[3] ? 'df-tok-func' : m[4] ? 'df-tok-keyword' : 'df-tok-number';
          pieces.push({text: m[0], cls: cls, start: m.index});
          pos = m.index + m[0].length;
        }
        if (pos < text.length) {
          pieces.push({text: text.slice(pos), cls: null, start: pos});
        }
        _.each(pieces, function(piece) {
          var start = piece.start, end = piece.start + piece.text.length;
          var open = piece.cls ? '<span class="' + piece.cls + '">' : '';
          var close = piece.cls ? '</span>' : '';
          if (markStart >= 0 && markStart < end && markEnd > start) {
            var a = Math.max(markStart, start) - start;
            var b = Math.min(markEnd, end) - start;
            html += open + escapeHtml(piece.text.slice(0, a)) + '<mark class="' + markClass + '">' +
              escapeHtml(piece.text.slice(a, b) || ' ') + '</mark>' + escapeHtml(piece.text.slice(b)) + close;
          }
          else {
            html += open + escapeHtml(piece.text) + close;
          }
        });
        if (markStart >= text.length) {
          html += '<mark class="' + markClass + '"> </mark>';
        }
        // Trailing newline keeps the backdrop height in step with the textarea.
        ctrl.highlighted = $sce.trustAsHtml(html + '\n');
      };

      ctrl.syncScroll = function() {
        var backdrop = $element.find('.df-formula-backdrop')[0];
        if (backdrop && textarea) {
          backdrop.scrollTop = textarea.scrollTop;
          backdrop.scrollLeft = textarea.scrollLeft;
        }
      };

      function caret() {
        return textarea ? textarea.selectionStart : (ctrl.formula || '').length;
      }

      function insideString(before) {
        var dq = (before.match(/(^|[^\\])"/g) || []).length;
        var sq = (before.match(/(^|[^\\])'/g) || []).length;
        return dq % 2 === 1 || sq % 2 === 1;
      }

      /**
       * Work out what is being typed at the caret: offer completions and
       * show the hint for the function the caret is in.
       */
      ctrl.onInput = function() {
        var text = ctrl.formula || '';
        var pos = caret();
        var before = text.slice(0, pos);
        updateHint(text, pos);

        var brace = before.lastIndexOf('{');
        var closeBrace = before.lastIndexOf('}');
        if (brace > closeBrace && !insideString(before.slice(0, brace))) {
          var partial = before.slice(brace + 1);
          if (/^[A-Za-z0-9_.]*$/.test(partial)) {
            suggestFields(partial, brace + 1, pos);
            return;
          }
          var suffix = /^([A-Za-z_][A-Za-z0-9_.]*):([a-z]*)$/.exec(partial);
          if (suffix) {
            suggestSuffixes(suffix[1], suffix[2], brace + 1, pos);
            return;
          }
        }
        var value = dfFormula.valueContext(before);
        if (value) {
          suggestValues(value, pos);
          return;
        }
        var word = before.match(/([A-Za-z_][A-Za-z0-9_]*)$/);
        if (word && !insideString(before) && !/[A-Za-z0-9_.]/.test(text.charAt(pos))) {
          suggestFunctions(word[1], pos - word[1].length, pos);
          return;
        }
        ctrl.suggestions = [];
      };

      function updateHint(text, pos) {
        var context = dfFormula.functionContext(text, pos);
        var fn = context && dfMeta.functionByName(context.name);
        if (!fn) {
          ctrl.fnHint = null;
          return;
        }
        var sig = dfFormula.signatureParts(fn, context.arg);
        ctrl.fnHint = {fn: fn, parts: sig.parts, tooMany: sig.tooMany};
      }

      /**
       * Resolve a typed path ("status_id", "contact_id.contact_type") to its
       * field metadata.
       */
      function resolvePath(path) {
        return dfMeta.walk(ctrl.entity, path).then(function(where) {
          if (!where) {
            return null;
          }
          return dfMeta.fields(where.entity).then(function(list) {
            return _.find(list, {name: where.partial}) || null;
          });
        });
      }

      function hasOptions(field) {
        return _.isArray(field.options) && field.options.length > 0;
      }

      function suggestFields(partial, start, end) {
        dfMeta.walk(ctrl.entity, partial).then(function(where) {
          if (!where) {
            ctrl.suggestions = [];
            return;
          }
          dfMeta.fields(where.entity).then(function(list) {
            var needle = (where.partial || '').toLowerCase();
            var matches = _.filter(list, function(field) {
              return !needle || field.name.toLowerCase().indexOf(needle) >= 0 || (field.label || '').toLowerCase().indexOf(needle) >= 0;
            });
            matches = _.sortBy(matches, function(field) {
              return field.name.toLowerCase().indexOf(needle) === 0 ? 0 : 1;
            }).slice(0, 30);
            var out = [];
            _.each(matches, function(field) {
              var path = (where.prefix ? where.prefix + '.' : '') + field.name;
              out.push({
                kind: 'field',
                label: field.label || field.name,
                detail: path + (field.fk_entity ? ' → ' + field.fk_entity : '') + ' · ' + (field.data_type || ''),
                insert: path,
                fk: field.fk_entity,
                start: start,
                end: end
              });
              // Option fields: offer the :name and :label forms as well.
              if (hasOptions(field)) {
                _.each(SUFFIX_LABELS, function(suffixLabel, suffix) {
                  out.push({kind: 'field', label: (field.label || field.name) + ' (' + suffixLabel + ')', detail: path + ':' + suffix, insert: path + ':' + suffix, start: start, end: end});
                });
              }
            });
            ctrl.suggestions = out.slice(0, 40);
            ctrl.active = 0;
          });
        });
      }

      function suggestSuffixes(path, partial, start, end) {
        resolvePath(path).then(function(field) {
          if (!field || !hasOptions(field)) {
            ctrl.suggestions = [];
            return;
          }
          ctrl.suggestions = _.filter(_.map(SUFFIX_LABELS, function(suffixLabel, suffix) {
            return {kind: 'field', label: (field.label || field.name) + ' (' + suffixLabel + ')', detail: path + ':' + suffix, insert: path + ':' + suffix, start: start, end: end};
          }), function(s) { return s.insert.split(':')[1].indexOf(partial) === 0; });
          ctrl.active = 0;
        });
      }

      function suggestValues(context, end) {
        resolvePath(context.path).then(function(field) {
          if (!field || !hasOptions(field)) {
            ctrl.suggestions = [];
            return;
          }
          var needle = context.partial.toLowerCase();
          var options = _.filter(field.options, function(o) {
            return !needle || _.some([o.name, o.label, o.id], function(v) { return v !== null && v !== undefined && String(v).toLowerCase().indexOf(needle) >= 0; });
          });
          ctrl.suggestions = _.map(options.slice(0, 40), function(o) {
            var literal = dfFormula.optionLiteral(o, context.suffix);
            return {kind: 'value', label: o.label, detail: literal, insert: literal, start: context.start, end: end};
          });
          ctrl.active = 0;
        });
      }

      function suggestFunctions(word, start, end) {
        var needle = word.toUpperCase();
        var matches = _.filter(dfMeta.meta.functions || [], function(fn) {
          return fn.name.indexOf(needle) === 0;
        });
        // Nothing useful to offer for an exact keyword.
        if (!matches.length || (matches.length === 1 && matches[0].name === needle && /^(AND|OR|NOT)$/.test(needle))) {
          ctrl.suggestions = [];
          return;
        }
        ctrl.suggestions = _.map(matches.slice(0, 20), function(fn) {
          return {kind: 'function', label: fn.signature, detail: fn.description, fn: fn, start: start, end: end};
        });
        ctrl.active = 0;
      }

      /**
       * Text and caret offset for inserting a function: NAME() with the caret
       * between the parentheses (after them when it takes no arguments).
       */
      function functionInsert(fn, after) {
        if (after.charAt(0) === '(') {
          return {text: fn.name, caret: fn.name.length + 1};
        }
        return {text: fn.name + '()', caret: fn.name.length + (fn.max_args === 0 ? 2 : 1)};
      }

      ctrl.accept = function(suggestion) {
        suggestion = suggestion || ctrl.suggestions[ctrl.active];
        if (!suggestion) {
          return;
        }
        var text = ctrl.formula || '';
        var insert = suggestion.insert;
        var caretAt = null;
        var keepOpen = false;
        var after = text.slice(suggestion.end);
        if (suggestion.kind === 'field') {
          var hasClose = /^[A-Za-z0-9_.:]*\}/.test(after);
          // Remove the rest of the identifier being replaced.
          var tail = after.match(/^[A-Za-z0-9_.:]*/)[0];
          suggestion.end += tail.length;
          if (suggestion.fk) {
            insert += '.';
            keepOpen = true;
          }
          else if (!hasClose) {
            insert += '}';
          }
          else {
            suggestion.end += 1;
            insert += '}';
          }
        }
        else if (suggestion.kind === 'value') {
          // Replace the rest of a quoted value, including its closing quote.
          var rest = after.match(/^(?:[^"'\s,)]*)(["']?)/);
          suggestion.end += rest ? rest[0].length : 0;
        }
        else if (suggestion.kind === 'function') {
          var fnInsert = functionInsert(suggestion.fn, after);
          insert = fnInsert.text;
          caretAt = suggestion.start + fnInsert.caret;
        }
        ctrl.formula = text.slice(0, suggestion.start) + insert + text.slice(suggestion.end);
        var newPos = caretAt !== null ? caretAt : suggestion.start + insert.length;
        ctrl.suggestions = [];
        $timeout(function() {
          if (textarea) {
            textarea.focus();
            textarea.setSelectionRange(newPos, newPos);
          }
          // Keep helping: fields of the linked record, or the argument hint.
          ctrl.onInput();
          if (!keepOpen && suggestion.kind !== 'function') {
            ctrl.suggestions = [];
          }
        });
      };

      ctrl.onKeydown = function(e) {
        if (!ctrl.suggestions.length) {
          return;
        }
        if (e.key === 'ArrowDown') {
          ctrl.active = (ctrl.active + 1) % ctrl.suggestions.length;
          e.preventDefault();
        }
        else if (e.key === 'ArrowUp') {
          ctrl.active = (ctrl.active - 1 + ctrl.suggestions.length) % ctrl.suggestions.length;
          e.preventDefault();
        }
        else if (e.key === 'Enter' || e.key === 'Tab') {
          ctrl.accept();
          e.preventDefault();
        }
        else if (e.key === 'Escape') {
          ctrl.suggestions = [];
          e.preventDefault();
        }
      };

      ctrl.onBlur = function() {
        // Let clicks on suggestions land first.
        $timeout(function() {
          ctrl.suggestions = [];
        }, 200);
      };

      /**
       * Insert text at the caret (replacing any selection). caretOffset puts
       * the caret inside the inserted text; by default it goes after it.
       */
      ctrl.insertText = function(text, caretOffset) {
        var value = ctrl.formula || '';
        var pos = textarea ? textarea.selectionStart : value.length;
        var end = textarea ? textarea.selectionEnd : value.length;
        // A leading space keeps inserted pieces readable when typed after text.
        var needsSpace = pos > 0 && /[A-Za-z0-9_})"']/.test(value.charAt(pos - 1)) && /^[A-Za-z{"(]/.test(text);
        var prefix = needsSpace ? ' ' : '';
        ctrl.formula = value.slice(0, pos) + prefix + text + value.slice(end);
        var newPos = pos + prefix.length + (caretOffset === undefined ? text.length : caretOffset);
        $timeout(function() {
          if (textarea) {
            textarea.focus();
            textarea.setSelectionRange(newPos, newPos);
          }
          updateHint(ctrl.formula || '', newPos);
        });
      };

      ctrl.goToError = function(error) {
        if (!textarea || !error.line) {
          return;
        }
        var pos = offsetOf(ctrl.formula || '', error.line, error.column);
        textarea.focus();
        textarea.setSelectionRange(pos, pos + 1);
      };

      // ------------------------------------------------------------ Panels

      ctrl.togglePanel = function(name) {
        ctrl.panel = (ctrl.panel === name) ? null : name;
        if (ctrl.panel === 'fields') {
          ctrl.picker = {entity: ctrl.entity, path: [], filter: '', fields: [], trail: [{entity: ctrl.entity, label: ctrl.entity}]};
          loadPicker();
        }
      };

      function loadPicker() {
        dfMeta.fields(ctrl.picker.entity).then(function(list) {
          ctrl.picker.fields = _.sortBy(list, function(field) {
            return (field.fk_entity ? '0' : '1') + (field.label || field.name).toLowerCase();
          });
        });
      }

      ctrl.pickerMatches = function(field) {
        var needle = (ctrl.picker.filter || '').toLowerCase();
        return !needle || field.name.toLowerCase().indexOf(needle) >= 0 || (field.label || '').toLowerCase().indexOf(needle) >= 0;
      };

      ctrl.drill = function(field) {
        if (ctrl.picker.path.length >= 5) {
          return;
        }
        ctrl.picker.path.push(field.name);
        ctrl.picker.trail.push({entity: field.fk_entity, label: field.label || field.name});
        ctrl.picker.entity = field.fk_entity;
        ctrl.picker.filter = '';
        ctrl.picker.valuesFor = null;
        loadPicker();
      };

      ctrl.crumb = function(index) {
        ctrl.picker.path = ctrl.picker.path.slice(0, index);
        ctrl.picker.trail = ctrl.picker.trail.slice(0, index + 1);
        ctrl.picker.entity = ctrl.picker.trail[index].entity;
        ctrl.picker.filter = '';
        ctrl.picker.valuesFor = null;
        loadPicker();
      };

      function pickerPath(field) {
        return ctrl.picker.path.concat([field.name]).join('.');
      }

      ctrl.pickField = function(field, suffix) {
        ctrl.insertText('{' + pickerPath(field) + (suffix ? ':' + suffix : '') + '}');
      };

      // Option values of a field, shown under it in the picker.
      ctrl.toggleValues = function(field) {
        ctrl.picker.valuesFor = (ctrl.picker.valuesFor === field.name) ? null : field.name;
        ctrl.picker.valueFilter = '';
      };

      ctrl.valueMatches = function(option) {
        var needle = (ctrl.picker.valueFilter || '').toLowerCase();
        return !needle || _.some([option.name, option.label, option.id], function(v) { return v !== null && v !== undefined && String(v).toLowerCase().indexOf(needle) >= 0; });
      };

      // Insert a ready comparison, e.g. {status_id:name} = "Completed".
      ctrl.pickValue = function(field, option) {
        var suffix = (option.name !== undefined && option.name !== null && option.name !== '') ? 'name' : 'label';
        ctrl.insertText('{' + pickerPath(field) + ':' + suffix + '} = ' + dfFormula.optionLiteral(option, suffix));
      };

      ctrl.pickFunction = function(fn) {
        var value = ctrl.formula || '';
        var pos = textarea ? textarea.selectionEnd : value.length;
        var ins = functionInsert(fn, value.slice(pos));
        ctrl.insertText(ins.text, ins.caret);
      };

      ctrl.functionMatches = function(fn) {
        var needle = (ctrl.functionFilter || '').toLowerCase();
        return !needle || fn.name.toLowerCase().indexOf(needle) >= 0 || fn.description.toLowerCase().indexOf(needle) >= 0;
      };

      ctrl.categoryMatches = function(fns) {
        return _.some(fns, ctrl.functionMatches);
      };

      // ---------------------------------------------------------- Examples

      ctrl.recipes = function() {
        return dfMeta.recipes(ctrl.entity);
      };

      ctrl.useRecipe = function(recipe) {
        var current = (ctrl.formula || '').trim();
        function apply() {
          ctrl.formula = recipe.expression;
          ctrl.panel = null;
          $timeout(function() {
            if (textarea) {
              textarea.focus();
              textarea.setSelectionRange(recipe.expression.length, recipe.expression.length);
            }
          });
        }
        if (!current || current === recipe.expression) {
          apply();
          return;
        }
        CRM.confirm({
          title: ts('Replace formula'),
          message: ts('Replace the current formula with "%1"?', {1: recipe.label})
        }).on('crmConfirm:yes', function() {
          $scope.$apply(apply);
        });
      };
    }
  });

})(angular, CRM.$, CRM._);
