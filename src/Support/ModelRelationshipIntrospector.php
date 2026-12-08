<?php

namespace Spiggle\VisualDashboards\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use Spiggle\DynamicFields\Services\ModelDiscoverer;
use Throwable;

class ModelRelationshipIntrospector
{
    /**
     * Discover Eloquent relationships for a model class.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function relationsForModel(string $modelClass): array
    {
        if (! class_exists($modelClass) || ! is_subclass_of($modelClass, Model::class)) {
            return [];
        }

        try {
            /** @var Model $instance */
            $instance = app($modelClass);
        } catch (Throwable) {
            return [];
        }

        $relations = [];
        $reflection = new ReflectionClass($instance);

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic()
                || $method->getNumberOfRequiredParameters() > 0
                || $method->getDeclaringClass()->getName() === Model::class
            ) {
                continue;
            }

            $name = $method->getName();

            if (str_starts_with($name, 'get') || str_starts_with($name, 'set')) {
                continue;
            }

            try {
                $return = $method->invoke($instance);
            } catch (Throwable) {
                continue;
            }

            if (! $return instanceof Relation) {
                continue;
            }

            if ($return instanceof MorphTo || ! self::isChartableRelation($return)) {
                continue;
            }

            try {
                $descriptor = self::describeRelation($instance, $name, $return);

                if ($descriptor !== null) {
                    $relations[] = $descriptor;
                }
            } catch (Throwable) {
                continue;
            }
        }

        usort($relations, fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return $relations;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function relationsForSourceKey(string $sourceKey): array
    {
        $modelClass = self::modelClassForSourceKey($sourceKey);

        if ($modelClass === null) {
            return [];
        }

        return self::relationsForModel($modelClass);
    }

    /**
     * Join instructions for one relation, including many-to-many and morph pivots.
     *
     * @return array{relation: string, table: string, alias: string, type: string, steps: list<array<string, mixed>>}|null
     */
    public static function joinFor(Model $model, string $relation): ?array
    {
        if (! method_exists($model, $relation)) {
            return null;
        }

        try {
            $instance = $model->{$relation}();
        } catch (Throwable) {
            return null;
        }

        if (! $instance instanceof Relation || $instance instanceof MorphTo || ! self::isChartableRelation($instance)) {
            return null;
        }

        $descriptor = self::describeRelation($model, $relation, $instance);

        if ($descriptor === null) {
            return null;
        }

        return [
            'relation' => $relation,
            'table' => (string) $descriptor['related_table'],
            'alias' => (string) $descriptor['alias'],
            'type' => (string) $descriptor['type'],
            'steps' => $descriptor['steps'],
        ];
    }

    /**
     * Resolve the keys needed to join to one specific relation.
     *
     * @return array{relation: string, table: string, alias: string, type: string, local_key: string, foreign_key: string, owner_key: string}|null
     */
    public static function joinSpecForSourceKey(string $sourceKey, string $relation): ?array
    {
        $modelClass = self::modelClassForSourceKey($sourceKey);

        if ($modelClass === null) {
            return null;
        }

        try {
            $join = self::joinFor(app($modelClass), $relation);
        } catch (Throwable) {
            return null;
        }

        if ($join === null || ! isset($join['steps'][0])) {
            return null;
        }

        $step = $join['steps'][0];

        return [
            'relation' => $relation,
            'table' => $join['table'],
            'alias' => $join['alias'],
            'type' => $join['type'],
            'local_key' => (string) ($step['local_key'] ?? ''),
            'foreign_key' => (string) ($step['foreign_key'] ?? ''),
            'owner_key' => (string) ($step['owner_key'] ?? 'id'),
        ];
    }

    public static function modelClassForSourceKey(string $sourceKey): ?string
    {
        if (str_starts_with($sourceKey, 'model:')) {
            $class = substr($sourceKey, 6);

            return class_exists($class) && is_subclass_of($class, Model::class) ? $class : null;
        }

        if (str_starts_with($sourceKey, 'table:')) {
            return self::modelClassForTable(substr($sourceKey, 6));
        }

        if (str_starts_with($sourceKey, 'filament:')) {
            $resourceClass = substr($sourceKey, 9);

            if (! class_exists($resourceClass)) {
                return null;
            }

            if (! is_subclass_of($resourceClass, \Filament\Resources\Resource::class)) {
                return null;
            }

            $modelClass = $resourceClass::getModel();

            return is_string($modelClass) && class_exists($modelClass) && is_subclass_of($modelClass, Model::class)
                ? $modelClass
                : null;
        }

        return null;
    }

    public static function modelClassForTable(string $table): ?string
    {
        if (class_exists(ModelDiscoverer::class)) {
            foreach (app(ModelDiscoverer::class)->discover() as $class => $label) {
                try {
                    if (app($class)->getTable() === $table) {
                        return $class;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        $paths = config('visual-dashboards.discovery.model_paths', ['app/Models']);

        foreach ($paths as $relative) {
            $absolute = base_path($relative);

            if (! is_dir($absolute)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($absolute));

            foreach ($iterator as $file) {
                if (! $file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }

                $class = self::classFromPath($file->getPathname(), $absolute, $relative);

                if (! $class || ! is_subclass_of($class, Model::class)) {
                    continue;
                }

                try {
                    if (app($class)->getTable() === $table) {
                        return $class;
                    }
                } catch (Throwable) {
                    continue;
                }
            }
        }

        return null;
    }

    protected static function classFromPath(string $path, string $baseDir, string $relativeBase): ?string
    {
        $relative = Str::after($path, $baseDir.DIRECTORY_SEPARATOR);
        $relative = str_replace(['/', '\\'], '\\', $relative);
        $classPath = Str::beforeLast($relative, '.php');

        $namespaceRoot = str_replace('/', '\\', trim($relativeBase, '/\\'));
        $namespaceRoot = collect(explode('\\', $namespaceRoot))
            ->map(fn (string $part) => Str::studly($part))
            ->implode('\\');

        return $namespaceRoot.'\\'.$classPath;
    }

    protected static function isChartableRelation(Relation $relation): bool
    {
        return $relation instanceof BelongsTo
            || $relation instanceof HasMany
            || $relation instanceof HasOne
            || $relation instanceof BelongsToMany
            || $relation instanceof MorphMany
            || $relation instanceof MorphOne
            || $relation instanceof MorphToMany;
    }

    /**
     * @return array<string, mixed>|null
     */
    protected static function describeRelation(Model $parent, string $name, Relation $relation): ?array
    {
        $related = $relation->getRelated();
        $relatedTable = $related->getTable();
        $alias = $name === $parent->getTable() ? $name.'__related' : $name;
        $steps = self::stepsFor($parent, $relation, $alias);

        if ($steps === []) {
            return null;
        }

        $type = match (true) {
            $relation instanceof MorphToMany => 'morphToMany',
            $relation instanceof BelongsToMany => 'belongsToMany',
            $relation instanceof MorphMany => 'morphMany',
            $relation instanceof MorphOne => 'morphOne',
            $relation instanceof BelongsTo => 'belongsTo',
            $relation instanceof HasMany => 'hasMany',
            $relation instanceof HasOne => 'hasOne',
            default => 'relation',
        };

        $relatedClass = $related::class;

        return [
            'name' => $name,
            'key' => $name,
            'type' => $type,
            'relation_type' => $type,
            'related_model' => $relatedClass,
            'related_label' => class_basename($relatedClass),
            'label' => class_basename($relatedClass),
            'related_table' => $relatedTable,
            'foreign_key' => (string) ($steps[0]['foreign_key'] ?? ''),
            'local_key' => (string) ($steps[0]['local_key'] ?? $parent->getKeyName()),
            'owner_key' => (string) ($steps[0]['owner_key'] ?? 'id'),
            'alias' => $alias,
            'steps' => $steps,
            'fields' => self::columnsForTable($relatedTable),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected static function stepsFor(Model $parent, Relation $relation, string $alias): array
    {
        $parentTable = $parent->getTable();

        if ($relation instanceof BelongsTo) {
            $foreign = self::columnOnly($relation->getForeignKeyName());
            $owner = self::columnOnly($relation->getOwnerKeyName());

            return [[
                'table' => $relation->getRelated()->getTable(),
                'alias' => $alias,
                'local_key' => $foreign,
                'foreign_key' => $foreign,
                'owner_key' => $owner,
                'on' => [[
                    'left' => $parentTable.'.'.$foreign,
                    'right' => $alias.'.'.$owner,
                ]],
                'wheres' => [],
            ]];
        }

        if ($relation instanceof MorphOne || $relation instanceof MorphMany || $relation instanceof HasOne || $relation instanceof HasMany) {
            $foreign = self::columnOnly($relation->getForeignKeyName());
            $local = self::columnOnly($relation->getLocalKeyName());
            $wheres = [];

            if ($relation instanceof MorphOne || $relation instanceof MorphMany) {
                $wheres[] = [
                    'column' => $alias.'.'.$relation->getMorphType(),
                    'value' => $parent->getMorphClass(),
                ];
            }

            return [[
                'table' => $relation->getRelated()->getTable(),
                'alias' => $alias,
                'local_key' => $local,
                'foreign_key' => $foreign,
                'owner_key' => $local,
                'on' => [[
                    'left' => $parentTable.'.'.$local,
                    'right' => $alias.'.'.$foreign,
                ]],
                'wheres' => $wheres,
            ]];
        }

        if ($relation instanceof BelongsToMany) {
            $pivotAlias = $alias.'__pivot';
            $wheres = [];

            if ($relation instanceof MorphToMany) {
                $wheres[] = [
                    'column' => $pivotAlias.'.'.$relation->getMorphType(),
                    'value' => $parent->getMorphClass(),
                ];
            }

            $parentKey = self::columnOnly($relation->getParentKeyName());
            $foreignPivot = self::columnOnly($relation->getForeignPivotKeyName());
            $relatedPivot = self::columnOnly($relation->getRelatedPivotKeyName());
            $relatedKey = self::columnOnly($relation->getRelatedKeyName());

            return [
                [
                    'table' => $relation->getTable(),
                    'alias' => $pivotAlias,
                    'local_key' => $parentKey,
                    'foreign_key' => $foreignPivot,
                    'owner_key' => $parentKey,
                    'on' => [[
                        'left' => $parentTable.'.'.$parentKey,
                        'right' => $pivotAlias.'.'.$foreignPivot,
                    ]],
                    'wheres' => $wheres,
                ],
                [
                    'table' => $relation->getRelated()->getTable(),
                    'alias' => $alias,
                    'local_key' => $relatedPivot,
                    'foreign_key' => $relatedPivot,
                    'owner_key' => $relatedKey,
                    'on' => [[
                        'left' => $pivotAlias.'.'.$relatedPivot,
                        'right' => $alias.'.'.$relatedKey,
                    ]],
                    'wheres' => [],
                ],
            ];
        }

        return [];
    }

    protected static function columnOnly(string $column): string
    {
        $parts = explode('.', $column);

        return (string) end($parts);
    }

    /**
     * @return array<string, string>
     */
    protected static function columnsForTable(string $table): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        $columns = [];

        foreach (Schema::getColumnListing($table) as $column) {
            $columns[$column] = Str::headline(str_replace('_', ' ', $column));
        }

        return $columns;
    }
}
