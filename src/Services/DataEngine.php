<?php

namespace Spiggle\VisualDashboards\Services;

use Spiggle\VisualDashboards\Contracts\DataSource;
use Spiggle\VisualDashboards\DataSources\DatabaseTableDataSource;
use Spiggle\VisualDashboards\DataSources\FileCsvDataSource;
use Spiggle\VisualDashboards\DataSources\LiveApiDataSource;
use Spiggle\VisualDashboards\Support\CalculatedFields;
use Spiggle\VisualDashboards\Support\FeatureCatalog;
use Spiggle\VisualDashboards\Support\KpiCardPresenter;
use Spiggle\VisualDashboards\Support\ModelRelationshipIntrospector;
use Spiggle\VisualDashboards\Support\QueryAggregator;
use Spiggle\VisualDashboards\Support\QueryConfig;
use Spiggle\VisualDashboards\Support\RadialBarPresenter;
use Spiggle\VisualDashboards\Support\SqlDatasetQuery;
use Spiggle\VisualDashboards\Support\ValueFormatter;
use Spiggle\VisualDashboards\Support\VirtualMeasures;
use Spiggle\VisualDashboards\Support\VisualQueryBuilder;

class DataEngine
{
    public function __construct(
        protected DashletRegistry $registry,
    ) {}

    public function resolve(string $key): DataSource
    {
        return $this->registry->dataSource($key);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function resolveFromConfig(array $config): DataSource
    {
        $normalized = QueryConfig::normalize($config);

        return match ($normalized['source_kind']) {
            'model' => $this->resolveModelSource($normalized),
            'table' => $this->resolveTableSource($normalized),
            'api' => app(LiveApiDataSource::class)->configure($normalized['api']),
            'file' => app(FileCsvDataSource::class)->configure($normalized['file']),
            default => $this->resolve((string) ($normalized['data_source'] ?: 'sample_metrics')),
        };
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function resolveModelSource(array $config): DataSource
    {
        $class = $this->modelClassFromConfig($config);

        if ($class !== null) {
            return app(DatabaseTableDataSource::class)->forModel($class);
        }

        $table = (string) ($config['table_name'] ?? '');

        if ($table !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) === 1) {
            return app(DatabaseTableDataSource::class)->forTable($table);
        }

        return $this->resolve((string) ($config['data_source'] ?: 'sample_metrics'));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function resolveTableSource(array $config): DataSource
    {
        $class = ModelRelationshipIntrospector::modelClassForTable((string) ($config['table_name'] ?? ''));

        if ($class !== null) {
            return app(DatabaseTableDataSource::class)->forModel($class);
        }

        return app(DatabaseTableDataSource::class)->forTable((string) ($config['table_name'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function modelClassFromConfig(array $config): ?string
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
     * @param  array<string, mixed>  $config
     * @return array<int, array<string, mixed>>
     */
    public function preview(string $sourceKey, array $config = [], int $limit = 25): array
    {
        $config['data_source'] = $config['data_source'] ?? $sourceKey;

        return $this->previewFromConfig($config, $limit);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<int, array<string, mixed>>
     */
    public function previewFromConfig(array $config, int $limit = 25): array
    {
        $normalized = QueryConfig::normalize($config);

        if (QueryAggregator::shouldAggregate($normalized)) {
            $compiled = app(SqlDatasetQuery::class)->aggregate($normalized, $limit);

            if ($compiled['handled']) {
                return CalculatedFields::apply($compiled['rows'], $normalized['calculated_fields'] ?? []);
            }
        }

        $rows = $this->filteredRowsFromConfig($normalized, min($limit, 200));

        return QueryAggregator::apply($rows, $normalized);
    }

    /**
     * Return raw rows after source fetch and transform filters, without aggregation.
     *
     * @param  array<string, mixed>  $config
     * @return array<int, array<string, mixed>>
     */
    public function filteredRowsFromConfig(array $config, int $limit = 25): array
    {
        $normalized = QueryConfig::normalize($config);
        $rows = $this->resolveFromConfig($normalized)->previewRows($normalized, $limit);
        $query = VisualQueryBuilder::normalize($normalized);

        if ($query['applied']) {
            $rows = VisualQueryBuilder::applyTransforms($rows, $query);
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function filteredRowCountFromConfig(array $config, int $limit = 500): int
    {
        $count = app(SqlDatasetQuery::class)->countMatching($config);

        if ($count !== null) {
            return $count;
        }

        return count($this->filteredRowsFromConfig($config, min($limit, 200)));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function chart(string $sourceKey, string $type, array $config = []): array
    {
        $config['data_source'] = $config['data_source'] ?? $sourceKey;

        return $this->chartFromConfig($type, $config);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public function chartFromConfig(string $type, array $config): array
    {
        FeatureCatalog::assertAllowed($type);

        $normalized = QueryConfig::normalize($config);

        if (in_array($type, ['hero', 'insight_list'], true)) {
            return $this->resolveFromConfig($normalized)->chartPayload($type, $normalized);
        }

        $limit = (int) config('visual-dashboards.query.max_rows', 500);

        if (QueryAggregator::shouldAggregate($normalized)) {
            $source = $this->resolveFromConfig($normalized);

            if ($source->handlesAggregationInChartPayload($normalized)) {
                return $source->chartPayload($type, $normalized);
            }

            $compiled = app(SqlDatasetQuery::class)->aggregate($normalized);

            if ($compiled['handled']) {
                $presented = $this->presentChartRows(
                    CalculatedFields::apply($compiled['rows'], $normalized['calculated_fields'] ?? []),
                    $normalized
                );

                $chart = $this->chartFromRows($type, $presented['rows'], $normalized);
                $chart['sql'] = $compiled['sql'];
                $chart['warnings'] = array_values(array_unique(array_merge(
                    $compiled['warnings'],
                    $presented['warnings']
                )));

                return $chart;
            }

            $rows = $this->previewFromConfig($normalized, min($limit, 200));
            $presented = $this->presentChartRows($rows, $normalized);
            $chart = $this->chartFromRows($type, $presented['rows'], $normalized);
            $chart['warnings'] = array_values(array_unique(array_merge(
                ['This chart uses a short sample because the source cannot be aggregated in the database.'],
                $presented['warnings']
            )));

            return $chart;
        }

        return $this->resolveFromConfig($normalized)->chartPayload($type, $normalized);
    }

    /**
     * @param  array<string, mixed>  $formData
     * @return array<string, mixed>
     */
    public function previewPayload(string $sourceKey, string $type, array $formData): array
    {
        $formData['data_source'] = $formData['data_source'] ?? $sourceKey;
        $formData['type'] = $type;

        return $this->previewPayloadFromForm($formData);
    }

    /**
     * @param  array<string, mixed>  $formData
     * @return array<string, mixed>
     */
    public function previewPayloadFromForm(array $formData): array
    {
        $type = (string) ($formData['type'] ?: 'stat_card');
        $config = QueryConfig::fromFormData($formData);
        $visual = is_array($formData['visual'] ?? null) ? $formData['visual'] : [];

        if ($type === 'stat_card') {
            $statConfig = KpiCardPresenter::configForQuery($formData);
            $chart = $this->chartFromConfig('stat_card', QueryConfig::normalize($statConfig));

            return KpiCardPresenter::enrich([
                'type' => 'stat_card',
                'value' => $chart['value'] ?? 0,
                'label' => $chart['label'] ?? 'Total',
                'stat_label' => $chart['label'] ?? 'Total',
                'formatted' => $chart['formatted'] ?? ValueFormatter::format(
                    $chart['value'] ?? 0,
                    (string) ($visual['number_format'] ?? 'number'),
                    (string) ($visual['currency'] ?? 'USD')
                ),
                'hint' => $chart['hint'] ?? null,
                'delta' => $chart['delta'] ?? null,
                'up' => (bool) ($chart['up'] ?? false),
                'badge' => $chart['badge'] ?? null,
                'sql' => $chart['sql'] ?? null,
                'warnings' => $chart['warnings'] ?? [],
            ], $statConfig);
        }

        if ($type === 'hero') {
            $chart = $this->chartFromConfig('hero', $config);

            return [
                'type' => 'hero',
                'greeting' => $chart['greeting'] ?? 'Hello',
                'month_label' => $chart['month_label'] ?? now()->format('F Y'),
            ];
        }

        if ($type === 'insight_list') {
            $chart = $this->chartFromConfig('insight_list', $config);

            return [
                'type' => 'insight_list',
                'items' => $chart['items'] ?? [],
            ];
        }

        if ($type === 'table') {
            return array_merge(
                ['type' => 'table'],
                $this->tablePayloadFromConfig($config, (int) config('visual-dashboards.preview.limit', 50)),
            );
        }

        $chart = $this->chartFromConfig($type, $config);

        return [
            'type' => $type,
            'chart' => $chart,
            'sql' => $chart['sql'] ?? null,
            'warnings' => $chart['warnings'] ?? [],
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public function statValueFromConfig(array $config): float
    {
        $chart = $this->chartFromConfig('stat_card', QueryConfig::normalize($config));

        return (float) ($chart['value'] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{rows: array<int, array<string, mixed>>, columns: array<int, string>}
     */
    public function tablePayloadFromConfig(array $config, int $limit = 50): array
    {
        $tableConfig = QueryConfig::normalize($config);
        $tableConfig['aggregations'] = [];
        $tableConfig['group_by'] = [];

        $sample = app(SqlDatasetQuery::class)->sample($tableConfig, $limit);

        if ($sample['handled']) {
            return [
                'rows' => $sample['rows'],
                'columns' => $sample['columns'],
                'sql' => $sample['sql'],
                'warnings' => $sample['warnings'],
                'total' => $sample['total'],
            ];
        }

        $rows = $this->filteredRowsFromConfig($tableConfig, min($limit, 50));
        $columns = is_array($tableConfig['columns'] ?? null)
            ? array_values(array_filter($tableConfig['columns']))
            : [];

        if ($columns === [] && $rows !== []) {
            $columns = array_keys($rows[0]);
        }

        return [
            'rows' => $this->shortenCells($rows),
            'columns' => array_slice($columns, 0, 8),
            'sql' => null,
            'warnings' => ['This source is prepared in PHP, so there is no database query to show.'],
            'total' => null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    /**
     * Keep chart payloads small enough for the browser.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $config
     * @return array{rows: array<int, array<string, mixed>>, warnings: list<string>}
     */
    protected function presentChartRows(array $rows, array $config): array
    {
        $length = max(12, (int) config('visual-dashboards.query.label_length', 80));
        $cap = max(5, (int) config('visual-dashboards.query.max_categories', 40));
        $groupBy = is_array($config['group_by'] ?? null) ? $config['group_by'] : [];
        $keys = array_values(array_filter(array_unique(array_merge(
            $groupBy,
            [
                (string) data_get($config, 'mapping.x', ''),
                (string) data_get($config, 'mapping.series', ''),
            ]
        ))));
        $warnings = [];
        $trimmed = false;

        foreach ($rows as $index => $row) {
            foreach ($keys as $key) {
                $value = $row[$key] ?? null;

                if (! is_string($value)) {
                    continue;
                }

                if (mb_strlen($value) > $length) {
                    $rows[$index][$key] = mb_substr($value, 0, $length - 1).'…';
                    $trimmed = true;
                }
            }
        }

        if ($trimmed) {
            $warnings[] = 'Labels longer than '.$length.' characters were shortened.';
        }

        if ($groupBy !== [] && count($rows) > $cap) {
            $rows = array_slice($rows, 0, $cap);
            $warnings[] = 'Showing '.$cap.' points so the chart stays responsive. Filter the data to narrow it.';
        }

        return [
            'rows' => $rows,
            'warnings' => $warnings,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    protected function shortenCells(array $rows): array
    {
        $length = max(12, (int) config('visual-dashboards.query.label_length', 80));

        return array_map(function (array $row) use ($length): array {
            foreach ($row as $key => $value) {
                if (is_string($value) && mb_strlen($value) > $length) {
                    $row[$key] = mb_substr($value, 0, $length - 1).'…';
                }
            }

            return $row;
        }, $rows);
    }

    protected function chartFromRows(string $type, array $rows, array $config): array
    {
        $mapping = is_array($config['mapping'] ?? null) ? $config['mapping'] : [];
        $groupBy = $config['group_by'] ?? [];
        $aggregations = $config['aggregations'] ?? [];
        $x = (string) ($mapping['x'] ?? ($groupBy[0] ?? array_key_first($rows[0] ?? []) ?? 'label'));
        $y = (string) ($mapping['y'] ?? ($aggregations[0]['alias'] ?? $this->firstNumericKey($rows[0] ?? []) ?? 'value'));
        $series = (string) ($mapping['series'] ?? '');

        if ($type === 'stat_card') {
            $total = array_sum(array_map(static fn (array $row): float => (float) ($row[$y] ?? 0), $rows));

            return [
                'value' => $total,
                'label' => $y !== '' ? $y : 'Total',
            ];
        }

        if ($type === 'radialbar') {
            $total = array_sum(array_map(static fn (array $row): float => (float) ($row[$y] ?? 0), $rows));

            return RadialBarPresenter::chartFromValue($total, $config, $this->measureLabel($config, $y));
        }

        if ($type === 'scatter') {
            $points = [];

            foreach ($rows as $row) {
                $points[] = [
                    'x' => (float) ($row[$x] ?? 0),
                    'y' => (float) ($row[$y] ?? 0),
                    'label' => (string) ($row[$series] ?? $row[$x] ?? ''),
                ];
            }

            return [
                'scatter' => true,
                'labels' => [],
                'datasets' => [[
                    'label' => $series !== '' ? $series : ($y !== '' ? $y : 'Value'),
                    'data' => $points,
                    'pointRadius' => 7,
                    'pointHoverRadius' => 10,
                ]],
                'x_title' => $x !== '' ? $x : 'X',
                'y_title' => $y !== '' ? $y : 'Y',
            ];
        }

        if ($series !== '') {
            return $this->chartFromSeries($rows, $x, $y, $series);
        }

        if (\Spiggle\VisualDashboards\Support\GroupByDimension::isTemporal($x)) {
            usort($rows, static fn (array $left, array $right): int => strcmp((string) ($left[$x] ?? ''), (string) ($right[$x] ?? '')));
        }

        return [
            'labels' => array_map(static fn (array $row): string => (string) ($row[$x] ?? ''), $rows),
            'datasets' => [[
                'label' => $this->measureLabel($config, $y),
                'data' => array_map(static fn (array $row): float => (float) ($row[$y] ?? 0), $rows),
            ]],
        ];
    }

    /**
     * Pivot rows into one dataset per series value, aligned on the category axis.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    protected function chartFromSeries(array $rows, string $x, string $y, string $series): array
    {
        $labels = [];
        $datasets = [];

        foreach ($rows as $row) {
            $label = (string) ($row[$x] ?? '');
            $seriesKey = trim((string) ($row[$series] ?? ''));
            $seriesKey = $seriesKey !== '' ? $seriesKey : 'Series';
            $labels[$label] = $label;
            $datasets[$seriesKey][$label] = (float) ($row[$y] ?? 0);
        }

        $labelList = array_values($labels);
        sort($labelList);
        ksort($datasets);

        return [
            'labels' => $labelList,
            'datasets' => array_map(function (array $points, string $label) use ($labelList): array {
                return [
                    'label' => $label,
                    'data' => array_map(static fn (string $axis): float => (float) ($points[$axis] ?? 0), $labelList),
                ];
            }, $datasets, array_keys($datasets)),
        ];
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected function measureLabel(array $config, string $fallback): string
    {
        $aggregations = is_array($config['aggregations'] ?? null) ? $config['aggregations'] : [];
        $fn = strtoupper((string) ($aggregations[0]['fn'] ?? ''));
        $field = (string) ($aggregations[0]['field'] ?? '');

        if ($fn === 'COUNT' || $field === '*' || VirtualMeasures::isVirtual($field)) {
            return 'Count';
        }

        return $fallback !== '' && $fallback !== 'value' ? $fallback : 'Value';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    protected function firstNumericKey(array $row): ?string
    {
        foreach ($row as $key => $value) {
            if (is_numeric($value)) {
                return (string) $key;
            }
        }

        return null;
    }
}
