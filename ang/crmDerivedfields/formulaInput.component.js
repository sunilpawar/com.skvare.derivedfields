(function(angular, $, _) {
  'use strict';

  /**
   * Formula editor: syntax highlighting, error underline at line/column,
   * autocomplete for {field references} and FUNCTIONS(), a field picker and
   * a function palette.
   */
  angular.module('crmDerivedfields').component('crmDerivedfieldsFormula', {
    templateUrl: '~/crmDerivedfields/formulaInput.html',
    bindings: {
      formula: '=',
      entity: '<',
      errors: '<',
      placeholder: '@'
    },
    controller: function($scope, $element, $timeout, $sce, dfMeta) {
      var ts = $scope.ts = CRM.ts('com.skvare.derivedfields');
      var ctrl = this;
      var textarea;

      ctrl.suggestions = [];
      ctrl.active = 0;
      ctrl.panel = null;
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
       * Render highlighted HTML behind the (transparent) textarea.
       */
      ctrl.render = function() {
        var text = ctrl.formula || '';
        var errorStart = -1, errorEnd = -1;
        var error = _.find(ctrl.errors || [], function(e) { return e.line; });
        if (error) {
          errorStart = offsetOf(text, error.line, error.column);
          var rest = text.slice(errorStart);
          var token = rest.match(/^(\{[^}]*\}?|"(?:[^"\\]|\\.)*"?|'(?:[^'\\]|\\.)*'?|[A-Za-z_][A-Za-z0-9_]*|\d+(\.\d+)?|<=|>=|!=|<>|\S)/);
          errorEnd = errorStart + (token ? token[0].length : 1);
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
          if (errorStart >= 0 && errorStart < end && errorEnd > start) {
            var a = Math.max(errorStart, start) - start;
            var b = Math.min(errorEnd, end) - start;
            html += open + escapeHtml(piece.text.slice(0, a)) + '<mark class="df-error-mark">' +
              escapeHtml(piece.text.slice(a, b) || ' ') + '</mark>' + escapeHtml(piece.text.slice(b)) + close;
          }
          else {
            html += open + escapeHtml(piece.text) + close;
          }
        });
        if (errorStart >= text.length) {
          html += '<mark class="df-error-mark"> </mark>';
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
       * Work out what is being typed at the caret and offer completions.
       */
      ctrl.onInput = function() {
        var text = ctrl.formula || '';
        var pos = caret();
        var before = text.slice(0, pos);
        var brace = before.lastIndexOf('{');
        var closeBrace = before.lastIndexOf('}');
        if (brace > closeBrace && !insideString(before.slice(0, brace))) {
          var partial = before.slice(brace + 1);
          if (/^[A-Za-z0-9_.]*$/.test(partial)) {
            suggestFields(partial, brace + 1, pos);
            return;
          }
        }
        var word = before.match(/([A-Za-z_][A-Za-z0-9_]*)$/);
        if (word && !insideString(before) && !/[A-Za-z0-9_.]/.test(text.charAt(pos))) {
          suggestFunctions(word[1], pos - word[1].length, pos);
          return;
        }
        ctrl.suggestions = [];
      };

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
            }).slice(0, 40);
            ctrl.suggestions = _.map(matches, function(field) {
              var path = (where.prefix ? where.prefix + '.' : '') + field.name;
              return {
                kind: 'field',
                label: field.label || field.name,
                detail: path + (field.fk_entity ? ' → ' + field.fk_entity : '') + ' · ' + (field.data_type || ''),
                insert: path,
                fk: field.fk_entity,
                start: start,
                end: end
              };
            });
            ctrl.active = 0;
          });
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
          return {kind: 'function', label: fn.signature, detail: fn.description, insert: fn.name + '(', start: start, end: end};
        });
        ctrl.active = 0;
      }

      ctrl.accept = function(suggestion) {
        suggestion = suggestion || ctrl.suggestions[ctrl.active];
        if (!suggestion) {
          return;
        }
        var text = ctrl.formula || '';
        var insert = suggestion.insert;
        var keepOpen = false;
        if (suggestion.kind === 'field') {
          var after = text.slice(suggestion.end);
          var hasClose = /^[A-Za-z0-9_.]*\}/.test(after);
          // Remove the rest of the identifier being replaced.
          var tail = after.match(/^[A-Za-z0-9_.]*/)[0];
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
        ctrl.formula = text.slice(0, suggestion.start) + insert + text.slice(suggestion.end);
        var newPos = suggestion.start + insert.length;
        ctrl.suggestions = [];
        $timeout(function() {
          if (textarea) {
            textarea.focus();
            textarea.setSelectionRange(newPos, newPos);
          }
          if (keepOpen) {
            ctrl.onInput();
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
       * Insert text at the caret.
       */
      ctrl.insertText = function(text) {
        var value = ctrl.formula || '';
        var pos = textarea ? textarea.selectionStart : value.length;
        var end = textarea ? textarea.selectionEnd : value.length;
        ctrl.formula = value.slice(0, pos) + text + value.slice(end);
        var newPos = pos + text.length;
        $timeout(function() {
          if (textarea) {
            textarea.focus();
            textarea.setSelectionRange(newPos, newPos);
          }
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

      // ------------------------------------------------------ Field picker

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
        loadPicker();
      };

      ctrl.crumb = function(index) {
        ctrl.picker.path = ctrl.picker.path.slice(0, index);
        ctrl.picker.trail = ctrl.picker.trail.slice(0, index + 1);
        ctrl.picker.entity = ctrl.picker.trail[index].entity;
        ctrl.picker.filter = '';
        loadPicker();
      };

      ctrl.pickField = function(field, suffix) {
        var path = ctrl.picker.path.concat([field.name]).join('.');
        ctrl.insertText('{' + path + (suffix ? ':' + suffix : '') + '}');
      };

      ctrl.pickFunction = function(fn) {
        ctrl.insertText(fn.name + '(');
      };

      ctrl.functionMatches = function(fn) {
        var needle = (ctrl.functionFilter || '').toLowerCase();
        return !needle || fn.name.toLowerCase().indexOf(needle) >= 0 || fn.description.toLowerCase().indexOf(needle) >= 0;
      };
    }
  });

})(angular, CRM.$, CRM._);
