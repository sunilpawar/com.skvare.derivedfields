(function(angular, $, _) {
  'use strict';

  angular.module('crmDerivedfields', CRM.angRequires('crmDerivedfields'));

  /**
   * Shared metadata and field lookups.
   */
  angular.module('crmDerivedfields').factory('dfMeta', function(crmApi4, $q) {
    var meta = CRM.crmDerivedfields || {};
    var fieldCache = {};
    var derivedCache = {};
    var CONTACT_TYPES = ['Individual', 'Household', 'Organization'];

    function normalizeEntity(entity) {
      return _.includes(CONTACT_TYPES, entity) ? 'Contact' : entity;
    }

    /**
     * Fields of an entity, as returned by API4 getFields (action get), with
     * stored derived values shown under their derived field name.
     */
    function fields(entity) {
      if (!entity) {
        return $q.resolve([]);
      }
      if (!fieldCache[entity]) {
        fieldCache[entity] = crmApi4(entity, 'getFields', {
          action: 'get',
          loadOptions: ['id', 'name', 'label'],
          select: ['name', 'label', 'data_type', 'fk_entity', 'options', 'suffixes', 'input_type', 'type', 'serialize']
        }).then(function(result) {
          return _.map(result, function(field) {
            var copy = _.clone(field);
            if (field.name.indexOf('DerivedFields_') === 0) {
              copy.name = field.name.split('.')[1];
              copy.derived = true;
            }
            if (field.type === 'Extra' && field.name.indexOf('.') < 0) {
              copy.calculated = true;
            }
            return copy;
          });
        }, function() {
          return [];
        });
      }
      return fieldCache[entity];
    }

    /**
     * Walk a dotted path from an entity. Resolves to
     * {entity, matched: [segments used], rest: last partial segment} or null.
     */
    function walk(entity, path) {
      var segments = path.split('.');
      var partial = segments.pop();
      var used = [];

      function step(currentEntity, i) {
        if (i >= segments.length) {
          return $q.resolve({entity: currentEntity, prefix: used.join('.'), partial: partial});
        }
        return fields(currentEntity).then(function(list) {
          // Custom fields contain one dot: try two segments first.
          var two = i + 1 < segments.length ? segments[i] + '.' + segments[i + 1] : null;
          var field = (two && _.find(list, {name: two})) || _.find(list, {name: segments[i]});
          if (!field || !field.fk_entity) {
            // Maybe a custom group name typed so far: "Group.fie".
            if (i === segments.length - 1) {
              return {entity: currentEntity, prefix: used.join('.'), partial: segments[i] + '.' + partial};
            }
            return null;
          }
          var width = (two && field.name === two) ? 2 : 1;
          used.push(field.name);
          return step(field.fk_entity, i + width);
        });
      }
      return step(entity, 0);
    }

    function derivedFields() {
      if (!derivedCache.all) {
        derivedCache.all = crmApi4('DerivedField', 'get', {
          select: ['id', 'name', 'label', 'entity', 'storage', 'return_type', 'is_active']
        });
      }
      return derivedCache.all;
    }

    function optionLabel(list, id) {
      var item = _.find(list || [], {id: id});
      return item ? item.label : id;
    }

    return {
      meta: meta,
      fields: fields,
      walk: walk,
      derivedFields: derivedFields,
      normalizeEntity: normalizeEntity,
      optionLabel: optionLabel,
      functionsByCategory: function() {
        return _.groupBy(meta.functions || [], 'category');
      },
      functionByName: function(name) {
        return _.find(meta.functions || [], {name: String(name || '').toUpperCase()}) || null;
      },
      recipes: function(entity) {
        return (meta.recipes || {})[normalizeEntity(entity)] || [];
      },
      isNumeric: function(type) {
        return _.includes(['Integer', 'Float', 'Money'], type);
      },
      isDate: function(type) {
        return _.includes(['Date', 'Timestamp'], type);
      },
      clear: function() {
        fieldCache = {};
        derivedCache = {};
      }
    };
  });

  /**
   * <input type="file" df-on-file="$ctrl.readFile(input)">
   */
  angular.module('crmDerivedfields').directive('dfOnFile', function() {
    return {
      restrict: 'A',
      link: function(scope, element, attrs) {
        element.on('change', function() {
          scope.$apply(function() {
            scope.$eval(attrs.dfOnFile, {input: element[0]});
          });
        });
      }
    };
  });

})(angular, CRM.$, CRM._);
