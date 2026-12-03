(function(angular, $, _) {
  'use strict';

  /**
   * Builds a rollup definition: child entity, link, aggregate, field,
   * filters (API4 where clauses) and a date window.
   */
  angular.module('crmDerivedfields').component('crmDerivedfieldsRollup', {
    templateUrl: '~/crmDerivedfields/rollupBuilder.html',
    bindings: {
      definition: '=',
      entity: '<'
    },
    controller: function($scope, dfMeta) {
      var ts = $scope.ts = CRM.ts('com.skvare.derivedfields');
      var ctrl = this;
      var NO_VALUE = ['IS NULL', 'IS NOT NULL', 'IS EMPTY', 'IS NOT EMPTY'];
      var MULTI = ['IN', 'NOT IN'];
      // Same rule as Rollup::filterFields() on the server.
      var FIELD_PATH = /^[A-Za-z_][A-Za-z0-9_.]*(:(label|name|abbr|description|id))?$/;
      // Option suffixes offered in the field picker (others can be typed).
      var SUFFIXES = {name: ts('option name'), label: ts('option label')};

      ctrl.meta = dfMeta.meta;
      ctrl.childFields = [];
      ctrl.fieldsLoaded = false;
      ctrl.filtersJson = '';
      ctrl.advanced = false;
      ctrl.rows = [];

      // Searchable field picker for filter rows, like API Explorer's. select2
      // keeps a reference to this array, so it is refilled in place.
      ctrl.filterFieldData = [];
      ctrl.filterFieldSelect = {
        data: ctrl.filterFieldData,
        placeholder: ts('Select field'),
        allowClear: true,
        width: 'off',
        containerCssClass: 'df-filter-field',
        dropdownCssClass: 'df-filter-field-drop',
        dropdownAutoWidth: true,
        // Match on the label or the API name.
        matcher: function(term, text, option) {
          var t = term.toLowerCase();
          return String(text || '').toLowerCase().indexOf(t) >= 0 ||
            (option.id !== undefined && String(option.id).toLowerCase().indexOf(t) >= 0);
        },
        // Join paths (contact_id.contact_type) and other suffixes can be typed.
        createSearchChoice: function(term) {
          term = $.trim(term);
          return FIELD_PATH.test(term) && /[.:]/.test(term) ? {id: term, text: term, description: ts('Use this field path')} : null;
        },
        createSearchChoicePosition: 'bottom',
        // Show a saved value even if it is not in the list.
        initSelection: function(element, callback) {
          var id = element.val();
          callback(id ? (findFieldOption(id) || {id: id, text: id}) : null);
        },
        formatSelection: function(option) {
          return _.escape(option.text);
        }
      };

      ctrl.$onInit = function() {
        ctrl.definition = ctrl.definition || {};
        _.defaults(ctrl.definition, {aggregate: 'SUM', filters: [], window: {period: 'all_time'}});
        if (!ctrl.definition.window) {
          ctrl.definition.window = {period: 'all_time'};
        }
        ctrl.rows = toRows(ctrl.definition.filters);
        ctrl.advanced = !ctrl.rows;
        if (!ctrl.rows) {
          ctrl.rows = [];
        }
        ctrl.filtersJson = angular.toJson(ctrl.definition.filters || [], true);
        loadChild();
      };

      ctrl.$onChanges = function(changes) {
        if (changes.entity && !changes.entity.isFirstChange()) {
          ctrl.definition.child = null;
          ctrl.definition.link = null;
          loadChild();
        }
      };

      ctrl.links = function() {
        return (ctrl.meta.rollupLinks || {})[dfMeta.normalizeEntity(ctrl.entity)] || [];
      };

      // One entry per child entity. CRM._ is lodash 3 (no uniqBy), and
      // uniq(list, 'child') stops working in lodash 4, so dedupe by hand.
      ctrl.children = function() {
        var seen = {};
        return _.filter(ctrl.links(), function(link) {
          if (seen[link.child]) {
            return false;
          }
          seen[link.child] = true;
          return true;
        });
      };

      ctrl.childLinks = function() {
        return _.filter(ctrl.links(), {child: ctrl.definition.child});
      };

      ctrl.onChildChange = function() {
        var links = ctrl.childLinks();
        ctrl.definition.link = links.length ? (_.find(links, {link: 'contact_id'}) || links[0]).link : null;
        ctrl.definition.field = null;
        ctrl.definition.expression = null;
        ctrl.definition.order_by = null;
        ctrl.definition.filters = [];
        ctrl.rows = [];
        ctrl.definition.window = {period: 'all_time'};
        loadChild();
      };

      function loadChild() {
        var child = ctrl.definition.child;
        ctrl.childFields = [];
        ctrl.fieldsLoaded = false;
        buildFieldData([]);
        if (!child) {
          return;
        }
        dfMeta.fields(child).then(function(list) {
          if (child !== ctrl.definition.child) {
            return;
          }
          ctrl.childFields = _.sortBy(list, function(f) { return (f.label || f.name).toLowerCase(); });
          buildFieldData(ctrl.childFields);
          ctrl.fieldsLoaded = true;
          var win = ctrl.definition.window;
          if (win && !win.field) {
            var dateField = _.find(ctrl.childFields, function(f) { return dfMeta.isDate(f.data_type) && /receive_date|activity_date_time|start_date|register_date|join_date|created_date/.test(f.name); }) ||
              _.find(ctrl.childFields, function(f) { return dfMeta.isDate(f.data_type); });
            win.field = dateField ? dateField.name : null;
          }
        });
      }

      // Fill the filter field picker: one group per kind of field, with
      // :name and :label variants after each field that has options.
      function buildFieldData(fields) {
        var groups = {core: [], custom: [], derived: []};
        _.each(fields, function(f) {
          var label = f.label || f.name;
          var group = f.derived ? groups.derived : (f.type === 'Custom' ? groups.custom : groups.core);
          group.push({id: f.name, text: label, description: f.name});
          if (f.options) {
            _.each(SUFFIXES, function(suffixLabel, suffix) {
              if (!f.suffixes || _.includes(f.suffixes, suffix)) {
                group.push({id: f.name + ':' + suffix, text: label + ' (' + suffixLabel + ')', description: f.name + ':' + suffix});
              }
            });
          }
        });
        ctrl.filterFieldData.length = 0;
        _.each([[groups.core, ts('Fields')], [groups.custom, ts('Custom fields')], [groups.derived, ts('Derived fields')]], function(pair) {
          if (pair[0].length) {
            ctrl.filterFieldData.push({text: pair[1], children: pair[0]});
          }
        });
      }

      function findFieldOption(id) {
        var found = null;
        _.each(ctrl.filterFieldData, function(group) {
          found = found || _.find(group.children, {id: id});
        });
        return found;
      }

      ctrl.needsField = function() {
        return ctrl.definition.aggregate !== 'COUNT';
      };

      ctrl.needsOrder = function() {
        return _.includes(['FIRST', 'LAST'], ctrl.definition.aggregate);
      };

      ctrl.aggregatableFields = function() {
        if (_.includes(['SUM', 'AVG'], ctrl.definition.aggregate)) {
          return _.filter(ctrl.childFields, function(f) { return dfMeta.isNumeric(f.data_type); });
        }
        return ctrl.childFields;
      };

      ctrl.dateFields = function() {
        return _.filter(ctrl.childFields, function(f) { return dfMeta.isDate(f.data_type); });
      };

      ctrl.fieldInfo = function(name) {
        return _.find(ctrl.childFields, {name: (name || '').split(':')[0]});
      };

      // -------------------------------------------------------------- Filters

      // Simple [field, op, value] lists become editable rows; anything with
      // nested groups is edited as JSON.
      function toRows(filters) {
        var rows = [];
        var simple = _.every(filters || [], function(clause) {
          return _.isArray(clause) && typeof clause[0] === 'string' && !_.includes(['AND', 'OR', 'NOT'], clause[0]);
        });
        if (!simple) {
          return null;
        }
        _.each(filters, function(clause) {
          var row = {field: clause[0], op: clause[1] || '=', value: clause[2]};
          if (_.isArray(row.value) && !_.includes(MULTI, row.op)) {
            row.value = row.value.join(',');
          }
          rows.push(row);
        });
        return rows;
      }

      function fromRows() {
        return _.map(_.filter(ctrl.rows, 'field'), function(row) {
          if (_.includes(NO_VALUE, row.op)) {
            return [row.field, row.op];
          }
          var value = row.value;
          var info = ctrl.fieldInfo(row.field);
          var hasSuffix = row.field.indexOf(':') > 0;
          if (_.includes(MULTI, row.op)) {
            if (!_.isArray(value)) {
              value = String(value || '').split(',').map(function(v) { return v.trim(); }).filter(function(v) { return v !== ''; });
            }
            if (info && !hasSuffix && dfMeta.isNumeric(info.data_type)) {
              value = _.map(value, function(v) { return isNaN(v) ? v : Number(v); });
            }
          }
          else if (info && info.data_type === 'Boolean') {
            value = (value === true || value === 'true' || value === '1' || value === 1);
          }
          else if (info && !hasSuffix && dfMeta.isNumeric(info.data_type) && value !== '' && !isNaN(value)) {
            value = Number(value);
          }
          return [row.field, row.op, value];
        });
      }

      ctrl.addRow = function() {
        ctrl.rows.push({field: '', op: '=', value: ''});
      };

      ctrl.removeRow = function(index) {
        ctrl.rows.splice(index, 1);
        ctrl.syncRows();
      };

      ctrl.syncRows = function() {
        ctrl.definition.filters = fromRows();
        ctrl.filtersJson = angular.toJson(ctrl.definition.filters, true);
      };

      ctrl.syncJson = function() {
        try {
          var parsed = JSON.parse(ctrl.filtersJson || '[]');
          if (!_.isArray(parsed)) {
            throw new Error('not a list');
          }
          ctrl.definition.filters = parsed;
          ctrl.jsonError = null;
        }
        catch (e) {
          ctrl.jsonError = ts('Filters must be a JSON list of API4 where clauses, e.g. [["contribution_status_id:name", "=", "Completed"]].');
        }
      };

      ctrl.toggleAdvanced = function() {
        if (ctrl.advanced) {
          var rows = toRows(ctrl.definition.filters);
          if (!rows) {
            CRM.alert(ts('These filters use AND/OR groups, which can only be edited as JSON.'), ts('Advanced filters'), 'info');
            return;
          }
          ctrl.rows = rows;
          ctrl.advanced = false;
        }
        else {
          ctrl.filtersJson = angular.toJson(ctrl.definition.filters || [], true);
          ctrl.advanced = true;
        }
      };

      ctrl.needsValue = function(row) {
        return !_.includes(NO_VALUE, row.op);
      };

      ctrl.isMulti = function(row) {
        return _.includes(MULTI, row.op);
      };

      // Options for a filter row: a field with an option list, filtered by id.
      ctrl.rowOptions = function(row) {
        if (!row.field || row.field.indexOf(':') > 0) {
          return null;
        }
        var info = ctrl.fieldInfo(row.field);
        return info && _.isArray(info.options) ? info.options : null;
      };
    }
  });

})(angular, CRM.$, CRM._);
