<?php

namespace Spiggle\VisualDashboards\Support;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Runs chart and preview reads in the database with a hard row cap.
 *
 * Table and model sources used to hydrate hundreds or thousands of Eloquent
 * models and aggregate them in PHP. That froze the dashboard. This compiler
 * selects only the columns the chart needs, groups in SQL, and returns the
 * statement so the builder can show it.
 */
class SqlDatasetQuery
{
    /**
     * @var list<string>
     */
    protected array $hiddenColumns = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'two_factor_confirmed_at',
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function isDatabaseBacked(array $config): bool
    {
        $config = QueryConfig::normalize($config);
        $kind = (string) ($config['source_kind'] ?? '');
        $source = (string) ($config['data_source'] ?? '');

        if (in_array($kind, ['api', 'file', 'form', 'registered', 'metric'], true)) {
            return false;
        }

        if (
            str_starts_with($source, 'registered:')
            || in_array($source, ['sample_metrics', 'users', 'login_activity', 'ai_spend', 'form_submissions'], true)
        ) {
            return false;
        }

        if (
            str_starts_with($source, 'model:')
            || str_starts_with($source, 'table:')
            || str_starts_with($source, 'filament:')
        ) {
            return true;
        }

        return filled($config['table_name'] ?? '') && in_array($kind, ['model', 'table', 'filament_resource', ''], true);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{handled: bool, rows: list<array<string, mixed>>, columns: list<string>, sql: string, warnings: list<string>, total: int|null}
     */
    public function sample(array $config, ?int $limit = null): array
    {
        if (! $this->isDatabaseBacked($config)) {
            return $this->unhandled();
        }

        try {
            $config = QueryConfig::normalize($config);
            $table = $this->tableName($config);

            if ($table === null) {
                return $this->failure('This source is not a readable database table.');
            }

            $limit = $this->sampleLimit($limit);
            $picked = $this->sampleColumns($table, $config);
            $query = $this->baseQuery($config, $table);
            $grammar = $query->getGrammar();
            $warnings = [];

            if ($picked['omitted'] > 0) {
                $warnings[] = 'Showing '.$picked['shown'].' of '.($picked['shown'] + $picked['omitted']).' columns.';
            }

            $query->select([]);

            foreach ($picked['columns'] as $column) {
                $wrapped = $grammar->wrap($table.'.'.$column);
                $alias = $grammar->wrap($column);

                if ($this->isWideColumn($table, $column)) {
                    $length = $this->labelLength();
                    $query->selectRaw('SUBSTR(CAST('.$wrapped.' AS CHAR), 1, '.$length.') AS '.$alias);
                } else {
                    $query->selectRaw($wrapped.' AS '.$alias);
                }
            }

            if ($picked['columns'] === []) {
                $query->selectRaw('1 AS empty_marker');
            }

            if (Schema::hasColumn($table, 'id')) {
                $query->orderByDesc($table.'.id');
            } elseif (Schema::hasColumn($table, 'created_at')) {
                $query->orderByDesc($table.'.created_at');
            }

            $query->limit($limit);
            $total = $this->countOn($config, $table);
            $rows = $this->rowsFrom($query);

            if ($picked['wide'] && $this->sampleHitLengthCap($rows)) {
                $warnings[] = 'Some long values were shortened so the preview stays readable.';
            }

            if ($total > $limit) {
                $warnings[] = 'Showing '.number_format($limit).' of '.number_format($total).' rows.';
            }

            return [
                'handled' => true,
                'rows' => $rows,
                'columns' => $picked['columns'],
                'sql' => $this->displaySql($query),
                'warnings' => $warnings,
                'total' => $total,
            ];
        } catch (Throwable $exception) {
            return $this->failure('Could not preview this table. '.$this->safeMessage($exception));
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function countMatching(array $config): ?int
    {
        if (! $this->isDatabaseBacked($config)) {
            return null;
        }

        try {
            $config = QueryConfig::normalize($config);
            $table = $this->tableName($config);

            if ($table === null) {
                return 0;
            }

            return $this->countOn($config, $table);
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{handled: bool, rows: list<array<string, mixed>>, columns: list<string>, sql: string, warnings: list<string>, total: int|null}
     */
    public function aggregate(array $config, ?int $limit = null): array
    {
        if (! $this->isDatabaseBacked($config)) {
            return $this->unhandled();
        }

        try {
            $config = QueryConfig::normalize($config);
            $table = $this->tableName($config);

            if ($table === null) {
                return $this->failure('This source is not a readable database table.');
            }

            $aggregations = $this->aggregations($config);

            if ($aggregations === []) {
                return $this->unhandled();
            }

            $cap = $this->categoryLimit($limit);
            $compiled = $this->compileDimensions($config, $table);

            if ($compiled['error'] !== null) {
                return $this->failure($compiled['error']);
            }

            $query = $this->newQuery($config, $table);
            $this->applyJoins($query, $table, $compiled['joins']);
            $query = QueryFilterApplier::apply($query, $config, $table);
            $query->select([]);
            $warnings = [];
            $labelLength = $this->labelLength();
            $driver = $query->getConnection()->getDriverName();
            $lengthFn = $driver === 'sqlite' ? 'LENGTH' : 'CHAR_LENGTH';
            $dimensions = $compiled['dimensions'];
            $percent = self::percentOfTotal($config, $aggregations, $dimensions, $driver);

            // A share is always computed in PHP from the full aggregated result set:
            // window functions cannot nest an aggregate inside SUM(), so none is used.
            foreach ($dimensions as $index => $dimension) {
                $expression = $dimension['expression'];

                if ($dimension['truncate']) {
                    $query->selectRaw(
                        'MAX(CASE WHEN '.$lengthFn.'('.$expression.') > '.$labelLength.' THEN 1 ELSE 0 END) AS dim_'.$index.'_long'
                    );
                    $expression = $this->truncateExpression($expression, $labelLength);
                }

                $query->selectRaw($expression.' AS dim_'.$index);
                $query->groupByRaw($expression);
            }

            foreach ($aggregations as $aggregation) {
                $measure = $this->measureExpression($query, $table, $aggregation, $compiled['joins']);

                if ($measure === null) {
                    return $this->failure('“'.$aggregation['field'].'” cannot be summarized. Choose Row count or a numeric column.');
                }

                $alias = $this->identifier((string) $aggregation['alias']) ?? 'value';
                $query->selectRaw($measure.' AS '.$query->getGrammar()->wrap($alias));
            }

            if ($percent['warning'] !== '') {
                $warnings[] = $percent['warning'];
            }

            if ($compiled['temporal']) {
                $query->orderByRaw('dim_0 asc');
            } elseif ($dimensions !== []) {
                $firstAlias = $this->identifier((string) ($aggregations[0]['alias'] ?? 'value')) ?? 'value';
                $query->orderByRaw($query->getGrammar()->wrap($firstAlias).' desc');
            }

            if ($dimensions !== []) {
                $query->limit($cap + 1);
            }

            $sql = $this->displaySql($query);
            $fetched = $this->rowsFrom($query);
            $truncatedCategories = false;

            // Keep the overflow rows in memory: when the "Other" bucket is enabled they are
            // folded into one slice instead of being discarded.
            $overflowRows = [];
            $truncatedCategories = false;

            if ($dimensions !== [] && count($fetched) > $cap) {
                $overflowRows = array_slice($fetched, $cap);
                $fetched = array_slice($fetched, 0, $cap);
                $truncatedCategories = true;
            }

            $grandTotal = 0.0;

            foreach ($fetched as $row) {
                foreach ($aggregations as $aggregation) {
                    $alias = $this->identifier((string) $aggregation['alias']) ?? 'value';

                    if (is_numeric($row[$alias] ?? null)) {
                        $grandTotal += (float) $row[$alias];
                    }
                }
            }

            $shareBase = abs($grandTotal) > 0.000001 ? $grandTotal : null;

            $rows = [];
            $trimmed = false;

            foreach ($fetched as $row) {
                $mapped = [];

                foreach ($dimensions as $index => $dimension) {
                    if ((int) ($row['dim_'.$index.'_long'] ?? 0) === 1) {
                        $trimmed = true;
                    }

                    $value = $row['dim_'.$index] ?? null;
                    $mapped[$dimension['field']] = $this->presentDimension($dimension['field'], $value);
                }

                foreach ($aggregations as $aggregation) {
                    $alias = $this->identifier((string) $aggregation['alias']) ?? 'value';
                    $mapped[$alias] = is_numeric($row[$alias] ?? null) ? $row[$alias] + 0 : 0;
                }

                $rows[] = $mapped;
            }

            if ($trimmed) {
                $warnings[] = 'Category labels longer than '.$labelLength.' characters were shortened.';
            }

            // When the other bucket is enabled, fold the categories beyond the cap into a
            // Fold the overflow into "Other" while shares are still raw, then compute every
            // share against the folded grand total so they always add up to 100%.
            if ($truncatedCategories && (bool) data_get($config, 'visual.other_bucket', false)) {
                $merged = $this->mergeIntoOtherBucket(
                    $rows,
                    $overflowRows,
                    (string) ($config['visual']['other_bucket_label'] ?? 'Other'),
                    $aggregations
                );

                $rows = $merged['rows'];
                $warnings = array_merge($warnings, $merged['warnings']);
            } elseif ($truncatedCategories) {
                $warnings[] = 'Showing the first '.number_format($cap).' categories so the chart stays responsive. Add a filter to narrow the data.';
            }

            if ($percent['enabled']) {
                $total = 0.0;

                foreach ($rows as $row) {
                    $total += (float) ($row[(string) $aggregations[0]['alias']] ?? 0);
                }

                foreach ($rows as &$row) {
                    $row['share'] = $this->shareOf(
                        $row[(string) $aggregations[0]['alias']] ?? null,
                        $total > 0 ? $total : null
                    );
                }

                unset($row);
            }

            return [
                'handled' => true,
                'rows' => $rows,
                'columns' => array_keys($rows[0] ?? []),
                'sql' => $sql,
                'warnings' => $warnings,
                'total' => null,
            ];
        } catch (Throwable $exception) {
            return $this->failure('The chart query failed. '.$this->safeMessage($exception));
        }
    }

/**
     * Resolve the share-of-total aggregate for a chart.
     *
     * @param  array<string, mixed>  $config
     * @param  list<array{fn: string, field: string, alias: string}>  $aggregations
     * @param  list<array{field: string, expression: string, truncate: bool, index: int}>  $dimensions
     * @return array{enabled: bool, warning: string, total: string|null}
     */
    protected function percentOfTotal(array $config, array $aggregations, array $dimensions, string $driver): array
    {
        if (! (bool) data_get($config, 'visual.share_of_total', false)) {
            return ['enabled' => false, 'warning' => '', 'total' => null];
        }

        if ($aggregations === [] || $dimensions === []) {
            return [
                'enabled' => false,
                'warning' => 'Share of total needs at least one category and one measure.',
                'total' => null,
            ];
        }

        return [
            'enabled' => true,
            'warning' => '',
            'total' => null,
        ];
    }

    /**
     * Compute a share against a grand total, guarding against a zero base.
     *
     * @param  mixed  $value
     * @param  float|null  $base
     */
    protected function shareOf(mixed $value, ?float $base): float
    {
        if ($base === null || $base <= 0.000001 || ! is_numeric($value)) {
            return 0.0;
        }

        return round(((float) $value) / $base * 100, 2);
    }

    /**
     * Fold everything past the category cap into a single "Other" bucket.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $overflowRows
     * @param  list<array{fn: string, field: string, alias: string}>  $aggregations
     * @return array{rows: list<array<string, mixed>>, warnings: list<string>}
     */
    protected function mergeIntoOtherBucket(array $rows, array $overflowRows, string $label, array $aggregations): array
    {
        $warnings = [];
        // The slice label is the first column of every row.
        $measureFields = array_map(
            fn (array $aggregation): string => (string) $aggregation['alias'],
            array_values($aggregations)
        );

        if ($measureFields === []) {
            return ['rows' => $rows, 'warnings' => $warnings];
        }

        if ($overflowRows === []) {
            return ['rows' => $rows, 'warnings' => $warnings];
        }

        $merged = [];

        foreach ($overflowRows as $row) {
            foreach ($measureFields as $measureField) {
                $merged[$measureField] = ($merged[$measureField] ?? 0) + (float) ($row[$measureField] ?? 0);
            }
        }

        $labelKey = array_key_first($rows[0] ?? []);

        if ($labelKey === null) {
            return ['rows' => $rows, 'warnings' => $warnings];
        }

        $buckets = [];

        foreach ($rows as $row) {
            $buckets[] = $row;
        }

        // Rows carry their label in their first key; reuse that key for the overflow
        // bucket so the renderer treats "Other" as one slice rather than a category.
        $bucket = [$labelKey => $label];

        foreach ($measureFields as $measureField) {
            $bucket[$measureField] = $merged[$measureField];
        }

        $buckets[] = $bucket;

        return [
            'rows' => $buckets,
            'warnings' => ['Categories beyond the first 40 were grouped into "'.$label.'".'],
        ];
    }

    public function tableName(array $config): ?string
    {
        $config = QueryConfig::normalize($config);
        $explicit = $this->identifier((string) ($config['table_name'] ?? ''));

        if ($explicit !== null && $this->isAllowedTable($explicit)) {
            return $explicit;
        }

        $class = $this->modelClass($config);

        if ($class !== null) {
            $table = $this->identifier((new $class)->getTable());

            if ($table !== null && $this->isAllowedTable($table)) {
                return $table;
            }
        }

        $source = (string) ($config['data_source'] ?? '');

        if (str_starts_with($source, 'table:')) {
            $table = $this->identifier(substr($source, 6));

            if ($table !== null && $this->isAllowedTable($table)) {
                return $table;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return class-string<Model>|null
     */
    protected function modelClass(array $config): ?string
    {
        foreach ([
            (string) ($config['data_source'] ?? ''),
            (string) data_get($config, 'query.primary_source', ''),
        ] as $key) {
            $class = ModelRelationshipIntrospector::modelClassForSourceKey($key);

            if ($class !== null) {
                return $class;
            }
        }

        return ModelRelationshipIntrospector::modelClassForTable((string) ($config['table_name'] ?? ''));
    }

    /**
     * Aliases of the joins already present on the query.
     *
     * @param  Builder|\Illuminate\Database\Eloquent\Builder  $query
     * @return array<string, bool>
     */
    protected function attachedJoinAliases($query): array
    {
        $attached = [];

        if (method_exists($query, 'getQuery')) {
            $queryBuilder = $query->getQuery();

            foreach ($queryBuilder->joins ?? [] as $existing) {
                $table = (string) ($existing->table ?? '');

                if ($table !== '') {
                    $attached[$table] = true;

                    // "purchases as purchase" is registered under both the base and alias form.
                    $parts = preg_split('/\s+as\s+/i', $table) ?: [];

                    if (count($parts) === 2) {
                        $attached[$parts[1]] = true;
                    }
                }
            }
        }

        return $attached;
    }

    /**
     * Convert friendly comparison operators into SQL operators the grammar understands.
     */
    protected static function normalizeOperator(string $operator): string
    {
        return match (strtolower(trim($operator))) {
            'gte', '>=', 'ge' => '>=',
            'lte', '<=', 'le' => '<=',
            'gt', '>' => '>',
            'lt', '<' => '<',
            'not_equals', 'ne' => '!=',
            default => trim($operator),
        };
    }

    /**
     * Join definition required to reach a dotted column such as purchases.purchased_at.
     *
     * @param  array<string, mixed>  $config
     * @return list<array<string, mixed>>
     */
    protected function joinsForField(array $config, string $table, string $field): array
    {
        $resolver = $this->resolveField($config, $table, $field);

        if ($resolver === null || ! is_array($resolver['join'] ?? null)) {
            return [];
        }

        $join = $resolver['join'];

        if (is_array($join['steps'] ?? null) && $join['steps'] !== []) {
            return [$join];
        }

        $alias = $this->identifier((string) ($join['alias'] ?? $join['relation'] ?? ''));

        if ($alias === null) {
            return [];
        }

        $foreign = $this->identifier((string) ($join['foreign_key'] ?? ''));
        $owner = $this->identifier((string) ($join['local_key'] ?? 'id')) ?? 'id';

        return [[
            'relation' => (string) ($join['relation'] ?? ''),
            'related_table' => (string) ($join['table'] ?? ''),
            'alias' => $alias,
            'steps' => [[
                'table' => (string) ($join['table'] ?? ''),
                'alias' => $alias,
                'on' => [[
                    'left' => $table.'.'.$foreign,
                    'right' => $alias.'.'.$owner,
                ]],
                'wheres' => [],
            ]],
        ]];
    }

    /**
     * Joins declared on the chart itself, in the order they should be applied.
     *
     * @param  array<string, mixed>  $config
     * @return list<array<string, mixed>>
     */
    protected function configuredJoins(array $config): array
    {
        $query = is_array($config['query'] ?? null) ? $config['query'] : [];

        return array_values(array_merge(
            is_array($query['joins'] ?? null) ? $query['joins'] : [],
            is_array($config['joins'] ?? null) ? $config['joins'] : [],
            is_array($config['related_joins'] ?? null) ? $config['related_joins'] : []
        ));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function baseQuery(array $config, string $table): Builder|\Illuminate\Database\Eloquent\Builder
    {
        return QueryFilterApplier::apply($this->newQuery($config, $table), $config, $table);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function newQuery(array $config, string $table): Builder|\Illuminate\Database\Eloquent\Builder
    {
        $config = QueryConfig::normalize($config);
        $table = $this->tableName($config);

        if ($table === null) {
            return DB::table('__none__');
        }

        $class = $this->modelClass($config);
        $query = $class !== null ? (new $class)->newQuery() : DB::table($table);

        $joins = $this->configuredJoins($config);

        $windowColumn = QueryConfig::windowColumn($config);

        if (str_contains($windowColumn, '.')) {
            $resolved = $this->resolveField($config, $table, $windowColumn);

            if ($resolved !== null && $resolved['join'] !== null) {
                $joins[] = $resolved['join'];
                $windowColumn = $resolved['qualified'];
            }
        }

        $this->applyJoins($query, $table, $joins);

        $condition = QueryConfig::windowCondition($config);

        if ($condition !== null) {
            $column = (string) ($condition['left'] ?? '');

            if ($column === '') {
                $column = $table.'.created_at';
            } elseif (str_contains($column, '.') && $windowColumn !== $column) {
                $column = $windowColumn;
            }

            $query->where($column, self::normalizeOperator($condition['operator']), $condition['right']);
        }

        if ($class === null && Schema::hasColumn($table, 'deleted_at')) {
            $query->whereNull($table.'.deleted_at');
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function countOn(array $config, string $table): int
    {
        $query = $this->baseQuery($config, $table);

        return (int) $query->count();
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{columns: list<string>, shown: int, omitted: int, wide: bool}
     */
    protected function sampleColumns(string $table, array $config): array
    {
        $available = array_values(array_filter(
            Schema::getColumnListing($table),
            fn (string $column): bool => $this->identifier($column) !== null && ! in_array($column, $this->hiddenColumns, true)
        ));
        $requested = array_values(array_filter(
            is_array($config['columns'] ?? null) ? $config['columns'] : [],
            fn (mixed $column): bool => is_string($column) && in_array($column, $available, true)
        ));
        $ordered = $requested !== [] ? $requested : $this->prioritizeColumns($available);
        $cap = max(1, (int) config('visual-dashboards.query.sample_columns', 8));
        $shown = array_slice($ordered, 0, $cap);
        $wide = false;

        foreach ($shown as $column) {
            if ($this->isWideColumn($table, $column)) {
                $wide = true;
                break;
            }
        }

        return [
            'columns' => $shown,
            'shown' => count($shown),
            'omitted' => max(0, count($available) - count($shown)),
            'wide' => $wide,
        ];
    }

    /**
     * @param  list<string>  $columns
     * @return list<string>
     */
    protected function prioritizeColumns(array $columns): array
    {
        $preferred = ['name', 'title', 'label', 'status', 'type', 'email', 'amount', 'total', 'created_at'];

        usort($columns, function (string $left, string $right) use ($preferred): int {
            $leftRank = array_search($left, $preferred, true);
            $rightRank = array_search($right, $preferred, true);
            $leftRank = $leftRank === false ? 100 : $leftRank;
            $rightRank = $rightRank === false ? 100 : $rightRank;

            return $leftRank <=> $rightRank;
        });

        return $columns;
    }

    protected function isWideColumn(string $table, string $column): bool
    {
        if (in_array($column, ['description', 'notes', 'note', 'body', 'content', 'payload', 'metadata', 'settings', 'data'], true)) {
            return true;
        }

        try {
            foreach (Schema::getColumns($table) as $definition) {
                if (($definition['name'] ?? '') !== $column) {
                    continue;
                }

                $type = strtolower((string) ($definition['type_name'] ?? $definition['type'] ?? ''));

                return str_contains($type, 'text')
                    || str_contains($type, 'blob')
                    || str_contains($type, 'json')
                    || str_contains($type, 'clob');
            }
        } catch (Throwable) {
            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return list<array{fn: string, field: string, alias: string}>
     */
    protected function aggregations(array $config): array
    {
        $aggregations = [];

        foreach (is_array($config['aggregations'] ?? null) ? $config['aggregations'] : [] as $aggregation) {
            if (! is_array($aggregation)) {
                continue;
            }

            $fn = strtoupper((string) ($aggregation['fn'] ?? ''));

            if (! in_array($fn, ['COUNT', 'SUM', 'AVG', 'MIN', 'MAX'], true)) {
                continue;
            }

            $aggregations[] = [
                'fn' => $fn,
                'field' => (string) ($aggregation['field'] ?? '*'),
                'alias' => (string) ($aggregation['alias'] ?? strtolower($fn)),
            ];
        }

        return $aggregations;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{dimensions: list<array{field: string, expression: string, truncate: bool}>, joins: list<array{table: string, foreign_key: string, owner_key: string}>, temporal: bool, error: string|null}
     */
    protected function compileDimensions(array $config, string $table): array
    {
        $fields = array_values(array_filter(
            is_array($config['group_by'] ?? null) ? $config['group_by'] : [],
            fn (mixed $field): bool => is_string($field) && $field !== ''
        ));
        $dimensions = [];
        $joins = [];
        $temporal = false;
        $grammarTable = $table;

        foreach ($fields as $index => $field) {
            $resolved = $this->resolveField($config, $table, $field);

            if ($resolved === null) {
                return [
                    'dimensions' => [],
                    'joins' => [],
                    'temporal' => false,
                    'error' => '“'.$field.'” is not a column this chart can group. Pick a column from the table.',
                ];
            }

            if ($resolved['join'] !== null) {
                $joins[$resolved['join']['alias']] = $resolved['join'];
                $grammarTable = $resolved['join']['alias'];
            }

            $query = DB::table($grammarTable);
            $wrapped = $query->getGrammar()->wrap($resolved['qualified']);
            $isTemporal = GroupByDimension::isTemporal($resolved['column']);
            $grain = strtolower((string) ($config['filters']['grain'] ?? ''));

            if ($isTemporal && $index === 0) {
                $temporal = true;
                $grain = in_array($grain, ['day', 'week', 'month', 'year'], true) ? $grain : 'day';
                $expression = $this->dateExpression($query, $wrapped, $grain);
                $truncate = false;
            } else {
                $expression = 'CASE WHEN '.$wrapped.' IS NULL OR CAST('.$wrapped.' AS CHAR) = \'\' THEN \'Unknown\' ELSE CAST('.$wrapped.' AS CHAR) END';
                $truncate = true;
            }

            $dimensions[] = [
                'field' => $field,
                'expression' => $expression,
                'truncate' => $truncate,
            ];
        }

        foreach ($this->relatedFields($config) as $field) {
            if (in_array($field, $fields, true)) {
                continue;
            }

            $resolved = $this->resolveField($config, $table, $field);

            if ($resolved !== null && $resolved['join'] !== null) {
                $joins[$resolved['join']['alias']] = $resolved['join'];
            }
        }

        // The window column may live on a joined table (for example purchases.purchased_at).
        $windowColumn = QueryConfig::windowColumn($config);

        if (str_contains($windowColumn, '.')) {
            [$relation] = explode('.', $windowColumn, 2);

            $resolved = $this->resolveField($config, $table, $windowColumn);

            if ($resolved !== null && $resolved['join'] !== null) {
                $joins[$resolved['join']['alias']] = $resolved['join'];
            }
        }

        return [
            'dimensions' => $dimensions,
            'joins' => array_values($joins),
            'temporal' => $temporal,
            'error' => null,
        ];
    }

    /**
     * Dotted fields used as measures, columns, or filters.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    protected function relatedFields(array $config): array
    {
        $fields = [];

        foreach ($this->aggregations($config) as $aggregation) {
            $fields[] = $aggregation['field'];
        }

        foreach (is_array($config['columns'] ?? null) ? $config['columns'] : [] as $column) {
            if (is_string($column)) {
                $fields[] = $column;
            }
        }

        $groups = is_array($config['filter_groups'] ?? null) ? $config['filter_groups'] : [];

        foreach (['conditions', 'or_conditions'] as $key) {
            foreach (is_array($groups[$key] ?? null) ? $groups[$key] : [] as $condition) {
                if (is_array($condition)) {
                    $fields[] = (string) ($condition['field'] ?? '');
                }
            }
        }

        return array_values(array_unique(array_filter(
            $fields,
            fn (string $field): bool => str_contains($field, '.')
        )));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{qualified: string, column: string, join: array{table: string, foreign_key: string, owner_key: string}|null}|null
     */
    protected function resolveField(array $config, string $table, string $field): ?array
    {
        if (! str_contains($field, '.')) {
            $column = $this->identifier($field);

            if ($column === null || in_array($column, $this->hiddenColumns, true) || ! Schema::hasColumn($table, $column)) {
                return null;
            }

            return [
                'qualified' => $table.'.'.$column,
                'column' => $column,
                'join' => null,
            ];
        }

        [$relation, $column] = explode('.', $field, 2);
        $column = $this->identifier($column);
        $relation = $this->identifier($relation);

        if ($column === null || $relation === null || in_array($column, $this->hiddenColumns, true)) {
            return null;
        }

        $join = $this->resolveJoin($config, $relation);

        if ($join === null || ! Schema::hasColumn($join['table'], $column)) {
            return null;
        }

        return [
            'qualified' => $join['alias'].'.'.$column,
            'column' => $column,
            'join' => $join,
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{relation: string, table: string, alias: string, steps: list<array<string, mixed>>}|null
     */
    protected function resolveJoin(array $config, string $relation): ?array
    {
        $class = $this->modelClass($config);

        if ($class !== null) {
            try {
                $join = ModelRelationshipIntrospector::joinFor(new $class, $relation);

                if ($join !== null && $this->isAllowedTable($join['table'])) {
                    return $join;
                }
            } catch (Throwable) {
                // Fall through to the join saved on the chart.
            }
        }

        foreach (['joins', 'related_joins'] as $key) {
            foreach (is_array($config[$key] ?? null) ? $config[$key] : [] as $join) {
                if (! is_array($join) || (string) ($join['relation'] ?? '') !== $relation) {
                    continue;
                }

                if (is_array($join['steps'] ?? null) && $join['steps'] !== []) {
                    $table = $this->identifier((string) ($join['related_table'] ?? $join['table'] ?? ''));
                    $alias = $this->identifier((string) ($join['alias'] ?? $relation)) ?? $relation;

                    if ($table !== null && $this->isAllowedTable($table)) {
                        return [
                            'relation' => $relation,
                            'table' => $table,
                            'alias' => $alias,
                            'steps' => $join['steps'],
                        ];
                    }
                }

                $related = $this->identifier((string) ($join['related_table'] ?? ''));
                $foreign = $this->identifier((string) ($join['foreign_key'] ?? ''));
                $owner = $this->identifier((string) ($join['local_key'] ?? $join['owner_key'] ?? 'id')) ?? 'id';

                if ($related === null || $foreign === null || ! $this->isAllowedTable($related)) {
                    continue;
                }

                $base = $this->tableName($config) ?? $related;

                return [
                    'relation' => $relation,
                    'table' => $related,
                    'alias' => $related,
                    'steps' => [[
                        'table' => $related,
                        'alias' => $related,
                        'on' => [[
                            'left' => $base.'.'.$foreign,
                            'right' => $related.'.'.$owner,
                        ]],
                        'wheres' => [],
                    ]],
                ];
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $joins
     */
    protected function applyJoins(Builder|\Illuminate\Database\Eloquent\Builder $query, string $table, array $joins): void
    {
        $attached = $this->attachedJoinAliases($query);

        foreach ($joins as $join) {
            $steps = is_array($join['steps'] ?? null) ? $join['steps'] : [];

            foreach ($steps as $step) {
                if (! is_array($step)) {
                    continue;
                }

                $alias = $this->identifier((string) ($step['alias'] ?? ''));
                $stepTable = $this->identifier((string) ($step['table'] ?? ''));

                if ($alias === null || $stepTable === null || $alias === $table || isset($attached[$alias])) {
                    continue;
                }

                if (! $this->isAllowedTable($stepTable)) {
                    continue;
                }

                $attached[$alias] = true;
                $query->leftJoin($stepTable.' as '.$alias, function ($clause) use ($step): void {
                    foreach (is_array($step['on'] ?? null) ? $step['on'] : [] as $on) {
                        if (! is_array($on)) {
                            continue;
                        }

                        $clause->on((string) $on['left'], '=', (string) $on['right']);
                    }

                    foreach (is_array($step['wheres'] ?? null) ? $step['wheres'] : [] as $where) {
                        if (! is_array($where)) {
                            continue;
                        }

                        $clause->where((string) $where['column'], '=', $where['value'] ?? null);
                    }
                });
            }
        }
    }

    /**
     * @param  array{fn: string, field: string, alias: string}  $aggregation
     * @param  list<array{table: string, foreign_key: string, owner_key: string}>  $joins
     */
    protected function measureExpression(Builder|\Illuminate\Database\Eloquent\Builder $query, string $table, array $aggregation, array $joins): ?string
    {
        $fn = $aggregation['fn'];
        $field = $aggregation['field'];

        if ($fn === 'COUNT' && ($field === '*' || $field === '' || VirtualMeasures::isVirtual($field))) {
            return 'COUNT(*)';
        }

        $resolved = $this->resolveField(['joins' => [], 'related_joins' => []], $table, $field);

        if ($resolved === null) {
            $resolved = $this->resolveField(['joins' => $joins, 'related_joins' => $joins], $table, $field);
        }

        if ($resolved === null) {
            return null;
        }

        $wrapped = $query->getGrammar()->wrap($resolved['qualified']);

        return match ($fn) {
            'COUNT' => 'COUNT('.$wrapped.')',
            'SUM' => 'SUM('.$wrapped.')',
            'AVG' => 'AVG('.$wrapped.')',
            'MIN' => 'MIN('.$wrapped.')',
            'MAX' => 'MAX('.$wrapped.')',
            default => null,
        };
    }

    protected function dateExpression(Builder|\Illuminate\Database\Eloquent\Builder $query, string $wrapped, string $grain): string
    {
        $driver = $query->getConnection()->getDriverName();

        if ($grain === 'week') {
            return match ($driver) {
                'sqlite' => "COALESCE(strftime('%Y-W%W', {$wrapped}), 'Unknown')",
                'pgsql' => "COALESCE(to_char({$wrapped}, 'IYYY-\"W\"IW'), 'Unknown')",
                default => "COALESCE(DATE_FORMAT({$wrapped}, '%x-W%v'), 'Unknown')",
            };
        }

        $length = match ($grain) {
            'year' => 4,
            'month' => 7,
            default => 10,
        };

        return 'CASE WHEN '.$wrapped.' IS NULL THEN \'Unknown\' ELSE SUBSTR(CAST('.$wrapped.' AS CHAR), 1, '.$length.') END';
    }

    protected function truncateExpression(string $expression, int $length): string
    {
        $length = max(8, $length);

        return 'SUBSTR('.$expression.', 1, '.$length.')';
    }

    protected function presentDimension(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'Unknown';
        }

        $string = trim((string) $value);

        if ($string === '') {
            return 'Unknown';
        }

        if (str_starts_with($field, 'is_') || str_contains($field, '.is_')) {
            return match ($string) {
                '1' => 'Yes',
                '0' => 'No',
                default => $string,
            };
        }

        return $string;
    }

    protected function displaySql(Builder|\Illuminate\Database\Eloquent\Builder $query): string
    {
        $sql = $query->toSql();

        foreach ($query->getBindings() as $binding) {
            $position = strpos($sql, '?');

            if ($position === false) {
                break;
            }

            $sql = substr($sql, 0, $position).$this->quoteBinding($binding).substr($sql, $position + 1);
        }

        return $this->formatDisplaySql($sql);
    }

    /**
     * Break a display statement onto clause lines. The executed SQL is unchanged.
     */
    protected function formatDisplaySql(string $sql): string
    {
        $lines = [];

        foreach ($this->splitSqlClauses($sql) as $part) {
            foreach ($this->formatSqlClause(trim($part)) as $line) {
                if ($line !== '') {
                    $lines[] = $line;
                }
            }
        }

        return implode("\n", $lines);
    }

    /**
     * @return list<string>
     */
    protected function displayClauses(): array
    {
        return [
            'union all',
            'left outer join',
            'right outer join',
            'full outer join',
            'left join',
            'right join',
            'inner join',
            'cross join',
            'group by',
            'order by',
            'having',
            'where',
            'union',
            'from',
            'limit',
            'offset',
            'join',
        ];
    }

    /**
     * @return list<string>
     */
    protected function splitSqlClauses(string $sql): array
    {
        $length = strlen($sql);
        $parts = [];
        $start = 0;
        $inString = false;
        $depth = 0;

        for ($i = 0; $i < $length; $i++) {
            if ($this->trackSql($sql, $i, $inString, $depth) || $depth !== 0 || $sql[$i] !== ' ') {
                continue;
            }

            $rest = strtolower(substr($sql, $i + 1));

            foreach ($this->displayClauses() as $keyword) {
                if (! str_starts_with($rest, $keyword)) {
                    continue;
                }

                $after = $i + 1 + strlen($keyword);

                if ($after < $length && (ctype_alnum($sql[$after]) || $sql[$after] === '_')) {
                    continue;
                }

                if ($i > $start) {
                    $parts[] = substr($sql, $start, $i - $start);
                }

                $start = $i + 1;
                $i = $after - 1;
                break;
            }
        }

        $parts[] = substr($sql, $start);

        return $parts;
    }

    /**
     * @return list<string>
     */
    protected function formatSqlClause(string $clause): array
    {
        if ($clause === '') {
            return [];
        }

        $keyword = '';
        $body = $clause;

        foreach (array_merge(['select'], $this->displayClauses()) as $candidate) {
            $lower = strtolower($clause);

            if ($lower === $candidate || str_starts_with($lower, $candidate.' ')) {
                $keyword = substr($clause, 0, strlen($candidate));
                $body = trim(substr($clause, strlen($candidate)));
                break;
            }
        }

        if ($keyword === '') {
            return [$clause];
        }

        $lowerKeyword = strtolower($keyword);

        if (str_contains($lowerKeyword, 'join') && $body !== '') {
            $onParts = $this->splitTopLevel($body, ' on ');

            if (count($onParts) > 1 && strlen($clause) > 96) {
                $lines = [$keyword.' '.$onParts[0]];

                foreach (array_slice($onParts, 1) as $onPart) {
                    $lines[] = '    on '.$onPart;
                }

                return $lines;
            }
        }

        if (in_array($lowerKeyword, ['where', 'having'], true) && $body !== '') {
            $conditions = $this->splitConditions($body);

            if (count($conditions) > 1 || strlen($keyword.' '.$body) > 96) {
                $lines = [$keyword];

                foreach ($conditions as $condition) {
                    $lines[] = '    '.$condition;
                }

                return $lines;
            }
        }

        $items = $body === '' ? [] : $this->splitTopLevel($body, ',');

        if (count($items) > 1 || strlen($keyword.' '.$body) > 96) {
            $lines = [$keyword];
            $last = count($items) - 1;

            foreach ($items as $index => $item) {
                $lines[] = '    '.$item.($index === $last ? '' : ',');
            }

            return $lines;
        }

        return [$body === '' ? $keyword : $keyword.' '.$body];
    }

    /**
     * @return list<string>
     */
    protected function splitTopLevel(string $sql, string $separator): array
    {
        $length = strlen($sql);
        $separatorLength = strlen($separator);
        $parts = [];
        $start = 0;
        $inString = false;
        $depth = 0;

        for ($i = 0; $i < $length; $i++) {
            if ($this->trackSql($sql, $i, $inString, $depth) || $depth !== 0) {
                continue;
            }

            if (strtolower(substr($sql, $i, $separatorLength)) !== strtolower($separator)) {
                continue;
            }

            $parts[] = trim(substr($sql, $start, $i - $start));
            $i += $separatorLength - 1;
            $start = $i + 1;
        }

        $parts[] = trim(substr($sql, $start));

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    /**
     * @return list<string>
     */
    protected function splitConditions(string $sql): array
    {
        $length = strlen($sql);
        $parts = [];
        $start = 0;
        $pending = '';
        $inString = false;
        $depth = 0;

        for ($i = 0; $i < $length; $i++) {
            if ($this->trackSql($sql, $i, $inString, $depth) || $depth !== 0) {
                continue;
            }

            $operator = null;

            foreach ([' and ', ' or '] as $token) {
                if (strtolower(substr($sql, $i, strlen($token))) !== $token) {
                    continue;
                }

                $operator = substr($sql, $i + 1, strlen($token) - 2);
                $parts[] = $pending.trim(substr($sql, $start, $i - $start));
                $pending = $operator.' ';
                $i += strlen($token) - 1;
                $start = $i + 1;
                break;
            }
        }

        $parts[] = $pending.trim(substr($sql, $start));

        return array_values(array_filter($parts, static fn (string $part): bool => $part !== ''));
    }

    protected function trackSql(string $sql, int &$i, bool &$inString, int &$depth): bool
    {
        $char = $sql[$i];

        if ($char === "'") {
            if ($inString && ($i + 1) < strlen($sql) && $sql[$i + 1] === "'") {
                $i++;

                return true;
            }

            $inString = ! $inString;

            return true;
        }

        if ($inString) {
            return true;
        }

        if ($char === '(') {
            $depth++;

            return true;
        }

        if ($char === ')') {
            $depth = max(0, $depth - 1);

            return true;
        }

        return false;
    }

    protected function quoteBinding(mixed $binding): string
    {
        if ($binding === null) {
            return 'null';
        }

        if ($binding instanceof DateTimeInterface) {
            return "'".$binding->format('Y-m-d H:i:s')."'";
        }

        if (is_bool($binding)) {
            return $binding ? '1' : '0';
        }

        if (is_int($binding) || is_float($binding)) {
            return (string) $binding;
        }

        return "'".str_replace("'", "''", (string) $binding)."'";
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function rowsFrom(Builder|\Illuminate\Database\Eloquent\Builder $query): array
    {
        return $query->get()->map(function (mixed $row): array {
            if ($row instanceof Model) {
                return $row->getAttributes();
            }

            return (array) $row;
        })->all();
    }

    protected function isAllowedTable(string $table): bool
    {
        if ($this->identifier($table) === null || ! Schema::hasTable($table)) {
            return false;
        }

        $exclude = config('visual-dashboards.discovery.exclude_tables', []);

        return ! is_array($exclude) || ! in_array($table, $exclude, true);
    }

    protected function identifier(string $name): ?string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1 ? $name : null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    protected function sampleHitLengthCap(array $rows): bool
    {
        $length = $this->labelLength();

        foreach ($rows as $row) {
            foreach ($row as $value) {
                if (is_string($value) && mb_strlen($value) >= $length) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function sampleLimit(?int $limit): int
    {
        $configured = (int) config('visual-dashboards.query.sample_rows', 20);

        return max(1, min($limit ?? $configured, 50));
    }

    protected function categoryLimit(?int $limit): int
    {
        $configured = (int) config('visual-dashboards.query.max_categories', 40);
        $cap = $limit ?? $configured;

        return max(1, min($cap, 200));
    }

    protected function labelLength(): int
    {
        return max(12, (int) config('visual-dashboards.query.label_length', 80));
    }

    protected function safeMessage(Throwable $exception): string
    {
        $message = trim($exception->getMessage());
        $message = preg_replace('/\s+/', ' ', $message) ?? $message;

        if (strlen($message) > 180) {
            return substr($message, 0, 177).'...';
        }

        return $message !== '' ? $message : 'The database rejected the query.';
    }

    /**
     * @return array{handled: bool, rows: list<array<string, mixed>>, columns: list<string>, sql: string, warnings: list<string>, total: int|null}
     */
    protected function unhandled(): array
    {
        return [
            'handled' => false,
            'rows' => [],
            'columns' => [],
            'sql' => '',
            'warnings' => [],
            'total' => null,
        ];
    }

    /**
     * @return array{handled: bool, rows: list<array<string, mixed>>, columns: list<string>, sql: string, warnings: list<string>, total: int|null}
     */
    protected function failure(string $warning): array
    {
        return [
            'handled' => true,
            'rows' => [],
            'columns' => [],
            'sql' => '',
            'warnings' => [$warning],
            'total' => 0,
        ];
    }
}
