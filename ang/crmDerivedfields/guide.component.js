(function(angular, $, _) {
  'use strict';

  /**
   * Formula guide: a first formula step by step, how-to sections with
   * examples for a chosen entity, ready-made formulas and every function.
   * Route: civicrm/admin/derivedfields/guide#?entity=Activity
   */
  angular.module('crmDerivedfields').component('crmDerivedfieldsGuide', {
    templateUrl: '~/crmDerivedfields/guide.html',
    controller: function($scope, $location, dfMeta) {
      var ts = $scope.ts = CRM.ts('com.skvare.derivedfields');
      var ctrl = this;

      ctrl.meta = dfMeta.meta;
      ctrl.functionsByCategory = dfMeta.functionsByCategory();
      ctrl.functionFilter = '';

      ctrl.$onInit = function() {
        var requested = $location.search().entity;
        var ids = _.map(ctrl.meta.entities || [], 'id');
        ctrl.entity = _.includes(ids, requested) ? requested : (ids[0] || 'Contact');
      };

      ctrl.setEntity = function() {
        $location.search('entity', ctrl.entity);
      };

      ctrl.entityLabel = function() {
        return dfMeta.optionLabel(ctrl.meta.entities, ctrl.entity);
      };

      ctrl.recipes = function() {
        return dfMeta.recipes(ctrl.entity);
      };

      // Open the editor with the formula filled in.
      ctrl.createUrl = function(recipe) {
        return ctrl.meta.editUrl + '#?entity=' + encodeURIComponent(ctrl.entity) +
          '&label=' + encodeURIComponent(recipe.label) +
          '&formula=' + encodeURIComponent(recipe.expression);
      };

      ctrl.functionMatches = function(fn) {
        var needle = (ctrl.functionFilter || '').toLowerCase();
        return !needle || fn.name.toLowerCase().indexOf(needle) >= 0 || fn.description.toLowerCase().indexOf(needle) >= 0;
      };

      ctrl.categoryMatches = function(fns) {
        return _.some(fns, ctrl.functionMatches);
      };
    }
  });

})(angular, CRM.$, CRM._);
