(function(angular, $, _) {
  'use strict';

  /**
   * Create or edit a derived field. Route: civicrm/admin/derivedfields/edit#?id=N
   */
  angular.module('crmDerivedfields').component('crmDerivedfieldsEditor', {
    templateUrl: '~/crmDerivedfields/editor.html',
    controller: function($scope, $location, $timeout, $window, crmApi4, crmStatus, dfMeta) {
      var ts = $scope.ts = CRM.ts('com.skvare.derivedfields');
      var ctrl = this;
      var validateTimer = null;
      var validateSeq = 0;
      var explanationSeq = 0;
      var nameEdited = false;

      ctrl.meta = dfMeta.meta;
      ctrl.loading = true;
      ctrl.saving = false;
      ctrl.validation = null;
      ctrl.testIds = '';
      ctrl.testResult = null;
      ctrl.explainResult = null;
      ctrl.recomputeResult = null;
      ctrl.adoptable = [];
      ctrl.showSql = false;

      ctrl.$onInit = function() {
        var id = parseInt($location.search().id, 10);
        if (id) {
          load(id);
        }
        else {
          // The formula guide links here with a ready-made formula.
          var search = $location.search();
          ctrl.field = {
            label: search.label || '',
            name: '',
            description: '',
            entity: search.entity || 'Contact',
            type: 'formula',
            storage: 'virtual',
            expression: search.formula || '',
            rollup_definition: {aggregate: 'SUM', filters: [], window: {period: 'all_time'}},
            return_type: '',
            blank_mode: 'propagate',
            is_active: true
          };
          ctrl.original = null;
          ctrl.loading = false;
          ctrl.onLabelChange();
          watch();
        }
      };

      function load(id) {
        crmApi4('DerivedField', 'get', {
          where: [['id', '=', id]],
          select: ['*', 'custom_field_id.label', 'custom_field_id.custom_group_id.title', 'custom_field_id.custom_group_id.name']
        }).then(function(result) {
          if (!result.length) {
            CRM.alert(ts('Derived field %1 not found.', {1: id}), ts('Not found'), 'error');
            return;
          }
          ctrl.field = result[0];
          if (!ctrl.field.rollup_definition) {
            ctrl.field.rollup_definition = {aggregate: 'SUM', filters: [], window: {period: 'all_time'}};
          }
          if (!ctrl.field.rollup_definition.window) {
            ctrl.field.rollup_definition.window = {period: 'all_time'};
          }
          ctrl.original = angular.copy(ctrl.field);
          nameEdited = true;
          ctrl.loading = false;
          watch();
          $timeout(function() {
            ctrl.dirty = false;
          });
        });
      }

      var watching = false;

      function watch() {
        if (watching) {
          return;
        }
        watching = true;
        $scope.$watch('$ctrl.field', function(newVal, oldVal) {
          if (newVal !== oldVal) {
            ctrl.dirty = true;
            explanationSeq++;
            ctrl.valueExplanation = null;
          }
          scheduleValidate();
        }, true);
        $scope.$watch('$ctrl.field.entity', loadAdoptable);
        $scope.$watch('$ctrl.field.return_type', loadAdoptable);
      }

      ctrl.isNew = function() {
        return !ctrl.field || !ctrl.field.id;
      };

      ctrl.onLabelChange = function() {
        if (ctrl.isNew() && !nameEdited) {
          var name = (ctrl.field.label || '').toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
          if (name && !/^[a-z]/.test(name)) {
            name = 'field_' + name;
          }
          ctrl.field.name = name.slice(0, 63);
        }
      };

      ctrl.onNameChange = function() {
        nameEdited = true;
      };

      ctrl.typeOptions = function() {
        return _.filter(ctrl.meta.types, function(t) {
          return t.id !== 'sql' || ctrl.meta.canRawSql || (ctrl.field && ctrl.field.type === 'sql');
        });
      };

      // ---------------------------------------------------------- Payload

      function payload() {
        var f = ctrl.field;
        var values = {
          label: f.label,
          name: f.name,
          description: f.description,
          entity: f.entity,
          type: f.type,
          storage: f.storage,
          return_type: f.return_type || null,
          blank_mode: f.blank_mode,
          is_active: f.is_active
        };
        if (f.id) {
          values.id = f.id;
        }
        if (f.type === 'rollup') {
          values.rollup_definition = cleanRollup(f.rollup_definition);
          values.expression = null;
        }
        else {
          values.expression = f.expression;
          values.rollup_definition = null;
        }
        if (f.storage === 'stored' && f.adopt_custom_field_id) {
          values.custom_field_id = f.adopt_custom_field_id;
        }
        return values;
      }

      function cleanRollup(def) {
        def = angular.copy(def || {});
        if (def.window && def.window.period === 'all_time') {
          def.window = null;
        }
        return def;
      }

      // ------------------------------------------------------- Validation

      function scheduleValidate() {
        if (validateTimer) {
          $timeout.cancel(validateTimer);
        }
        validateTimer = $timeout(validate, 500);
      }

      function validate() {
        var f = ctrl.field;
        if (!f || !f.entity) {
          return;
        }
        if ((f.type !== 'rollup' && !(f.expression || '').trim()) || (f.type === 'rollup' && !(f.rollup_definition || {}).child)) {
          ctrl.validation = null;
          return;
        }
        var seq = ++validateSeq;
        var values = payload();
        delete values.id;
        delete values.custom_field_id;
        var params = {values: values};
        if (f.id) {
          params.id = f.id;
        }
        crmApi4('DerivedField', 'validate', params).then(function(result) {
          if (seq === validateSeq) {
            ctrl.validation = result[0];
          }
        }, function(error) {
          if (seq === validateSeq) {
            ctrl.validation = {valid: false, errors: [{message: error.error_message}]};
          }
        });
      }

      // Stable reference: a new [] per digest would loop the one-way binding.
      // Stable empty arrays: these feed one-way bindings watched by reference.
      var NO_ERRORS = [];
      var NO_WARNINGS = [];
      ctrl.formulaErrors = function() {
        return (ctrl.validation && !ctrl.validation.valid) ? ctrl.validation.errors : NO_ERRORS;
      };
      ctrl.formulaWarnings = function() {
        return (ctrl.validation && ctrl.validation.valid && ctrl.validation.warnings) ? ctrl.validation.warnings : NO_WARNINGS;
      };

      ctrl.inferredLabel = function() {
        if (!ctrl.validation || !ctrl.validation.valid) {
          return '';
        }
        return dfMeta.optionLabel(ctrl.meta.returnTypes, ctrl.validation.inferred_type === 'Any' ? 'String' : ctrl.validation.inferred_type);
      };

      // ------------------------------------------------- Adopt custom field

      function loadAdoptable() {
        ctrl.adoptable = [];
        if (!ctrl.field || !ctrl.field.entity) {
          return;
        }
        var extendsList = ctrl.field.entity === 'Contact' ? ['Contact', 'Individual', 'Household', 'Organization'] : [ctrl.field.entity];
        crmApi4('CustomField', 'get', {
          select: ['id', 'label', 'name', 'data_type', 'custom_group_id.title', 'custom_group_id.name'],
          where: [
            ['custom_group_id.extends', 'IN', extendsList],
            ['custom_group_id.is_multiple', '=', false],
            ['custom_group_id.name', 'NOT LIKE', 'DerivedFields\\_%'],
            ['is_active', '=', true]
          ],
          orderBy: {'custom_group_id.title': 'ASC', label: 'ASC'}
        }).then(function(result) {
          ctrl.adoptable = result;
        });
      }

      // ------------------------------------------------------------ Save

      ctrl.save = function(andRecompute) {
        ctrl.saving = true;
        var wasStoredChange = ctrl.field.storage === 'stored';
        return crmStatus({start: ts('Saving...'), success: ts('Saved')},
          crmApi4('DerivedField', 'save', {records: [payload()]})
        ).then(function(result) {
          var saved = result[0];
          ctrl.saving = false;
          ctrl.dirty = false;
          dfMeta.clear();
          if (!ctrl.field.id) {
            $location.search('id', saved.id);
          }
          load(saved.id);
          if (andRecompute && wasStoredChange) {
            ctrl.recompute(saved.id);
          }
        }, function() {
          ctrl.saving = false;
        });
      };

      ctrl.recompute = function(id) {
        ctrl.recomputeResult = null;
        ctrl.recomputing = true;
        return crmStatus({start: ts('Recomputing...'), success: ts('Recomputed')},
          crmApi4('DerivedField', 'recompute', {where: [['id', '=', id || ctrl.field.id]]})
        ).then(function(result) {
          ctrl.recomputing = false;
          ctrl.recomputeResult = result;
          load(id || ctrl.field.id);
        }, function() {
          ctrl.recomputing = false;
        });
      };

      ctrl.dryRun = function() {
        ctrl.recomputeResult = null;
        crmApi4('DerivedField', 'recompute', {where: [['id', '=', ctrl.field.id]], dryRun: true}).then(function(result) {
          ctrl.recomputeResult = result;
        });
      };

      ctrl.remove = function() {
        var msg = ctrl.field.storage === 'stored' ?
          ts('Delete "%1"? Its custom field and stored values will be deleted too (an adopted custom field is kept and becomes editable).', {1: ctrl.field.label}) :
          ts('Delete "%1"? Searches using it will lose the column.', {1: ctrl.field.label});
        CRM.confirm({title: ts('Delete derived field'), message: msg}).on('crmConfirm:yes', function() {
          crmStatus({start: ts('Deleting...'), success: ts('Deleted')},
            crmApi4('DerivedField', 'delete', {where: [['id', '=', ctrl.field.id]]})
          ).then(function() {
            $window.location.href = ctrl.meta.listUrl;
          });
        });
      };

      ctrl.cancel = function() {
        $window.location.href = ctrl.meta.listUrl;
      };

      // ----------------------------------------------------- Test/explain

      ctrl.runTest = function() {
        var ids = _.filter(_.map(String(ctrl.testIds).split(/[\s,]+/), function(v) { return parseInt(v, 10); }));
        if (!ids.length) {
          return;
        }
        var values = payload();
        delete values.id;
        delete values.custom_field_id;
        var params = {values: values, entityIds: ids};
        if (ctrl.field.id) {
          params.id = ctrl.field.id;
        }
        ctrl.testResult = null;
        ctrl.testError = null;
        crmApi4('DerivedField', 'test', params).then(function(result) {
          ctrl.testResult = result;
        }, function(error) {
          ctrl.testError = error.error_message;
        });
      };

      ctrl.explainValue = function(id, offset) {
        var seq = ++explanationSeq;
        var values = payload();
        delete values.id;
        delete values.custom_field_id;
        var params = {values: values, entityId: id, offset: offset || 0, limit: 50};
        if (ctrl.field.id) {
          params.id = ctrl.field.id;
        }
        ctrl.valueExplanationError = null;
        ctrl.explainingValue = true;
        crmApi4('DerivedField', 'explainValue', params).then(function(result) {
          if (seq === explanationSeq) {
            ctrl.valueExplanation = result[0];
          }
        }, function(error) {
          ctrl.valueExplanation = null;
          ctrl.valueExplanationError = error.error_message;
        }).finally(function() {
          ctrl.explainingValue = false;
        });
      };

      ctrl.runExplain = function() {
        var values = payload();
        delete values.id;
        delete values.custom_field_id;
        var params = {values: values};
        if (ctrl.field.id) {
          params.id = ctrl.field.id;
        }
        ctrl.explainResult = null;
        ctrl.explainError = null;
        crmApi4('DerivedField', 'explain', params).then(function(result) {
          ctrl.explainResult = result[0];
        }, function(error) {
          ctrl.explainError = error.error_message;
        });
      };

      ctrl.runsUrl = function() {
        return ctrl.meta.runsUrl + '#?derived_field_id=' + ctrl.field.id;
      };

      ctrl.formatValue = function(value) {
        if (value === null || value === undefined) {
          return ts('(blank)');
        }
        return String(value);
      };

      ctrl.valuesMatch = function(row) {
        var stored = row.stored_value;
        var live = row.value;
        if (stored == null || live == null) {
          return stored == null && live == null;
        }
        // API4 formats numbers; SQL previews may retain decimal padding.
        // Use the result's type, since the editor may have changed since Test.
        if (['Integer', 'Float', 'Money', 'Boolean'].indexOf(row.return_type) !== -1 &&
            String(stored).trim() !== '' && String(live).trim() !== '' &&
            isFinite(Number(stored)) && isFinite(Number(live))) {
          return Number(stored) === Number(live);
        }
        return String(stored) === String(live);
      };
    }
  });

})(angular, CRM.$, CRM._);
