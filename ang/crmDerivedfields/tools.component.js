(function(angular, $, _) {
  'use strict';

  /**
   * Import/export, starter packs, bulk recompute and queue status.
   * Route: civicrm/admin/derivedfields/tools
   */
  angular.module('crmDerivedfields').component('crmDerivedfieldsTools', {
    templateUrl: '~/crmDerivedfields/tools.html',
    controller: function($scope, crmApi4, crmStatus, dfMeta) {
      var ts = $scope.ts = CRM.ts('com.skvare.derivedfields');
      var ctrl = this;

      ctrl.meta = dfMeta.meta;
      ctrl.fields = [];
      ctrl.selected = {};
      ctrl.exportJson = '';
      ctrl.importJson = '';
      ctrl.importUpdate = true;
      ctrl.importResult = null;
      ctrl.packResult = null;
      ctrl.queueCount = null;

      ctrl.$onInit = function() {
        loadFields();
        loadQueue();
      };

      function loadFields() {
        crmApi4('DerivedField', 'get', {
          select: ['id', 'label', 'name', 'entity:label', 'type:label', 'storage', 'storage:label', 'is_active'],
          orderBy: {entity: 'ASC', label: 'ASC'}
        }).then(function(result) {
          ctrl.fields = result;
          _.each(result, function(f) {
            if (ctrl.selected[f.id] === undefined) {
              ctrl.selected[f.id] = true;
            }
          });
        });
      }

      function loadQueue() {
        crmApi4('DerivedField', 'queueStatus', {}).then(function(result) {
          ctrl.queueCount = result[0].pending;
          ctrl.failedCount = result[0].failed;
        }, function() {
          ctrl.queueCount = null;
        });
      }

      ctrl.retryFailed = function() {
        ctrl.retrying = true;
        crmStatus({start: ts('Queuing retries...'), success: ts('Retries queued')},
          crmApi4('DerivedField', 'retryFailed', {})
        ).then(function() {
          loadQueue();
        }).finally(function() {
          ctrl.retrying = false;
        });
      };

      ctrl.selectAll = function(value) {
        _.each(ctrl.fields, function(f) {
          ctrl.selected[f.id] = value;
        });
      };

      ctrl.selectedIds = function() {
        return _.map(_.filter(ctrl.fields, function(f) { return ctrl.selected[f.id]; }), 'id');
      };

      // ------------------------------------------------------------- Export

      ctrl.doExport = function() {
        crmApi4('DerivedField', 'export', {ids: ctrl.selectedIds()}).then(function(result) {
          ctrl.exportJson = angular.toJson(result[0], true);
        });
      };

      ctrl.download = function() {
        var blob = new Blob([ctrl.exportJson], {type: 'application/json'});
        var link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = 'derived-fields-' + new Date().toISOString().slice(0, 10) + '.json';
        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);
        URL.revokeObjectURL(link.href);
      };

      // ------------------------------------------------------------- Import

      ctrl.readFile = function(input) {
        var file = input.files && input.files[0];
        if (!file) {
          return;
        }
        var reader = new FileReader();
        reader.onload = function() {
          $scope.$applyAsync(function() {
            ctrl.importJson = reader.result;
            ctrl.importResult = null;
          });
        };
        reader.readAsText(file);
      };

      ctrl.doImport = function(dryRun) {
        ctrl.importResult = null;
        var promise = crmApi4('DerivedField', 'import', {json: ctrl.importJson, update: ctrl.importUpdate, dryRun: dryRun});
        if (!dryRun) {
          promise = crmStatus({start: ts('Importing...'), success: ts('Import finished')}, promise);
        }
        promise.then(function(result) {
          ctrl.importResult = {dryRun: dryRun, rows: result};
          if (!dryRun) {
            dfMeta.clear();
            loadFields();
            loadQueue();
          }
        }, function(error) {
          ctrl.importResult = {error: error.error_message};
        });
      };

      ctrl.importPack = function(pack, dryRun) {
        ctrl.packResult = null;
        var promise = crmApi4('DerivedField', 'import', {pack: pack.name, update: false, dryRun: dryRun});
        if (!dryRun) {
          promise = crmStatus({start: ts('Importing...'), success: ts('Starter pack imported')}, promise);
        }
        promise.then(function(result) {
          ctrl.packResult = {pack: pack, dryRun: dryRun, rows: result};
          if (!dryRun) {
            dfMeta.clear();
            loadFields();
            loadQueue();
          }
        }, function(error) {
          ctrl.packResult = {pack: pack, error: error.error_message};
        });
      };

      ctrl.actionClass = function(action) {
        return {error: 'text-danger', skipped: 'text-muted', created: 'text-success', updated: 'text-success', valid: 'text-success'}[action] || '';
      };

      // ------------------------------------------------------ Recompute/cron

      ctrl.recomputeAll = function() {
        CRM.confirm({
          title: ts('Recompute all stored fields'),
          message: ts('Recompute every enabled stored field for all records now? On large databases this can take several minutes; the scheduled job does the same work in the background.')
        }).on('crmConfirm:yes', function() {
          ctrl.recomputeResult = null;
          crmStatus({start: ts('Recomputing...'), success: ts('Recomputed')},
            crmApi4('DerivedField', 'recompute', {where: [['storage', '=', 'stored'], ['is_active', '=', true]]})
          ).then(function(result) {
            ctrl.recomputeResult = result;
            loadQueue();
          });
        });
      };

      ctrl.runCron = function() {
        ctrl.cronResult = null;
        crmStatus({start: ts('Running...'), success: ts('Done')},
          crmApi4('DerivedField', 'cron', {timeLimit: 60})
        ).then(function(result) {
          ctrl.cronResult = result[0];
          loadQueue();
        });
      };
    }
  });

})(angular, CRM.$, CRM._);
