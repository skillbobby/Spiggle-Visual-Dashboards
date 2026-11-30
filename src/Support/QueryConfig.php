<?php

namespace Spiggle\VisualDashboards\Support;

class QueryConfig
{
    /**
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function normalize(array $config): array
    {
        $legacyFilters = is_array($config['filters'] ?? null) ? $config['filters'] : [];
        $window = (string) ($config['window'] ?? $legacyFilters['window'] ?? '');

        if ($window !== '') {
            $legacyFilters['window'] = $window;
            $days = self::daysForWindow($window, $legacyFilters['days'] ?? null);

            if ($days !== null) {
                $legacyFilters['days'] = (string) $days;
            }
        }

        $file = is_array($config['file'] ?? null) ? $config['file'] : [];

        if (filled($config['file_path'] ?? null) && blank($file['path'] ?? null)) {
            $file['path'] = $config['file_path'];
        }

        return [
            'source_kind' => (string) ($config['source_kind'] ?? 'model'),
            'data_source' => (string) ($config['data_source'] ?? ''),
            'table_name' => (string) ($config['table_name'] ?? ''),
            'api' => is_array($config['api'] ?? null) ? $config['api'] : [],
            'file' => $file,
            'filters' => $legacyFilters,
            'window' => $window,
            'window_column' => (string) ($config['window_column'] ?? $config['query']['window_column'] ?? ''),
            'filter_groups' => is_array($config['filter_groups'] ?? null) ? $config['filter_groups'] : [],
            'join' => is_array($config['join'] ?? null) ? $config['join'] : [],
            'columns' => is_array($config['columns'] ?? null) ? array_values($config['columns']) : [],
            'visual' => is_array($config['visual'] ?? null) ? $config['visual'] : [],
            'group_by' => is_array($config['group_by'] ?? null) ? array_values($config['group_by']) : [],
            'aggregations' => is_array($config['aggregations'] ?? null) ? array_values($config['aggregations']) : [],
            'calculated_fields' => is_array($config['calculated_fields'] ?? null) ? array_values($config['calculated_fields']) : [],
            'mapping' => is_array($config['mapping'] ?? null) ? $config['mapping'] : [],
            'query' => is_array($config['query'] ?? null) ? $config['query'] : [],
            'related_joins' => is_array($config['related_joins'] ?? null) ? array_values($config['related_joins']) : [],
            'joins' => is_array($config['joins'] ?? null) ? array_values($config['joins']) : [],
        ];
    }

    /**
     * @param  array<string, mixed>  $formData
     * @return array<string, mixed>
     */
    public static function fromFormData(array $formData): array
    {
        return self::normalize([
            'source_kind' => $formData['source_kind'] ?? 'model',
            'data_source' => $formData['data_source'] ?? '',
            'table_name' => $formData['table_name'] ?? '',
            'api' => $formData['api'] ?? [],
            'file' => [
                'path' => $formData['file_path'] ?? data_get($formData, 'file.path'),
            ],
            'filters' => $formData['filters'] ?? [],
            'window' => $formData['window'] ?? data_get($formData, 'filters.window'),
            'filter_groups' => $formData['filter_groups'] ?? [],
            'join' => $formData['join'] ?? [],
            'columns' => $formData['columns'] ?? [],
            'group_by' => $formData['group_by'] ?? [],
            'aggregations' => $formData['aggregations'] ?? [],
            'calculated_fields' => $formData['calculated_fields'] ?? [],
            'mapping' => $formData['mapping'] ?? [],
            'query' => $formData['query'] ?? [],
            'related_joins' => $formData['related_joins'] ?? [],
            'joins' => $formData['joins'] ?? [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function windowDays(array $config): ?int
    {
        $query = is_array($config['query'] ?? null) ? $config['query'] : [];
        $filters = is_array($config['filters'] ?? null) ? $config['filters'] : [];

        return self::daysForWindow(
            (string) ($config['window'] ?? $filters['window'] ?? $query['window'] ?? ''),
            $query['days'] ?? $filters['days'] ?? null,
        );
    }

    /**
     * Resolve a window preset (or raw day count) into a number of days.
     *
     * @param  mixed  $customDays
     */
    public static function daysForWindow(string $window, mixed $customDays = null): ?int
    {
        return match ($window) {
            'last_7_days' => 7,
            'last_30_days' => 30,
            'last_90_days' => 90,
            'custom' => max(1, (int) ($customDays ?: 14)),
            default => filled($customDays) ? max(1, (int) $customDays) : null,
        };
    }

    /**
     * Presets offered by the dashboard designers for a rolling window.
     *
     * 'last_year' is offset by one calendar year, which is what makes a
     * "last year vs this year" comparison possible on the same chart.
     */
    public const WINDOW_PRESETS = [
        'last_7_days' => ['label' => 'Last 7 days', 'days' => 7],
        'last_30_days' => ['label' => 'Last 30 days', 'days' => 30],
        'last_90_days' => ['label' => 'Last 90 days', 'days' => 90],
        'this_year' => ['label' => 'This year (Jan 1 → today)', 'start' => 'startOfYear'],
        'this_month' => ['label' => 'This month (1st → today)', 'start' => 'startOfMonth'],
        'today' => ['label' => 'Today', 'start' => 'startOfDay'],
        'last_year' => ['label' => 'Last year (Jan 1 → today)', 'start' => 'startOfYear', 'offset_years' => 1],
    ];

    /**
     * Presets that start on a calendar boundary.
     *
     * @return list<string>
     */
    public const CALENDAR_WINDOWS = ['this_year', 'this_month', 'today', 'last_year'];

    /**
     * Build the "from/to" labels for a window so a dashlet can explain itself.
     *
     * @param  array<string, mixed>  $config
     * @param  mixed  $now
     * @return array{label: string, label_short: string, from: string, to: string, days: int|null}
     */
    public static function windowSummary(array $config, $now = null): array
    {
        $now ??= now();
        $filters = is_array($config['filters'] ?? null) ? $config['filters'] : [];
        $preset = (string) ($config['window'] ?? $filters['window'] ?? '');
        $days = self::windowDays($config);
        $column = self::windowColumn($config);
        $start = self::windowStart($preset, $days, $now);
        $end = self::windowEnd($preset, $days, $now);
        $offset = (int) ($filters['period_offset_days'] ?? 0);

        if ($preset === 'last_year') {
            $start = $start->copy()->addYears(1);
            $end = $end->copy()->addYears(1);
        }

        if ($preset === 'today') {
            $end = $now->copy()->startOfDay()->addDay();
        }

        if ($offset > 0) {
            $start = $start->copy()->subDays($offset);
            $end = $end->copy()->subDays($offset);
        }

        $label = $column !== '' ? self::windowLabel($preset, $days, $column) : self::windowLabel($preset, $days, '');

        return [
            'label' => $label,
            'label_short' => self::windowShortLabel($preset, $days),
            'from' => $start->format('Y-m-d'),
            'to' => $end->copy()->subDay()->format('Y-m-d'),
            'days' => $days,
        ];
    }

    /**
     * @param  string  $preset
     * @param  int|null  $days
     * @param  mixed  $now
     */
    public static function windowStart(string $preset, ?int $days, $now)
    {
        if ($preset === 'today') {
            return $now->copy()->startOfDay();
        }

        if ($preset === 'last_year') {
            return $now->copy()->startOfYear()->subYear();
        }

        if ($preset === 'this_year') {
            return $now->copy()->startOfYear();
        }

        if ($preset === 'this_month') {
            return $now->copy()->startOfMonth();
        }

        if ($days !== null) {
            return $now->copy()->startOfDay()->subDays($days);
        }

        return $now->copy();
    }

    /**
     * @param  string  $preset
     * @param  int|null  $days
     * @param  mixed  $now
     */
    public static function windowEnd(string $preset, ?int $days, $now)
    {
        if ($preset === 'today') {
            return $now->copy()->startOfDay()->addDay();
        }

        if ($preset === 'last_year') {
            return $now->copy()->startOfYear()->subYear()->addYear();
        }

        if ($days !== null) {
            return $now->copy()->startOfDay()->addDay();
        }

        return $now->copy();
    }

    /**
     * @param  string  $preset
     * @param  int|null  $days
     * @param  string  $column
     */
    protected static function windowLabel(string $preset, ?int $days, string $column): string
    {
        $label = match (true) {
            $preset === 'last_year' => 'Calendar year',
            $preset === 'this_year' => 'Calendar year to date',
            $preset === 'this_month' => 'Calendar month to date',
            $preset === 'today' => 'Calendar day',
            default => 'Rolling '.($preset === '' ? 'window' : str_replace('_', ' ', $preset)),
        };

        return $column !== '' ? $label.' on `'.$column.'`' : $label;
    }

    /**
     * @param  string  $preset
     * @param  int|null  $days
     */
    protected static function windowShortLabel(string $preset, ?int $days): string
    {
        return match ($preset) {
            'last_year' => 'Last calendar year',
            'this_year' => 'Year to date',
            'this_month' => 'Month to date',
            'today' => 'Today',
            'last_7_days' => 'Last 7 days',
            'last_30_days' => 'Last 30 days',
            'last_90_days' => 'Last 90 days',
            '' => 'No time window',
            default => str_replace('_', ' ', $preset),
        };
    }

    /**
     * @param  array<string, mixed>  $config
     */
    /**
     * The SQL WHERE that implements the configured window.
     *
     * @param  array<string, mixed>  $config
     * @return array{left: string, right: Carbon, operator: string}|null
     */
    /**
     * The table-qualified date column a rolling window filters on.
     *
     * @param  array<string, mixed>  $config
     */
    public static function windowColumn(array $config): string
    {
        $query = is_array($config['query'] ?? null) ? $config['query'] : [];

        return (string) ($config['window_column'] ?? $query['window_column'] ?? '');
    }

    /**
     * @param  array<string, mixed>  $config
     */
    protected static function windowColumnConfig(array $config): string
    {
        return self::windowColumn($config);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    public static function windowCondition(array $config, $now = null): ?array
    {
        $now ??= now();
        $filters = is_array($config['filters'] ?? null) ? $config['filters'] : [];
        $preset = (string) ($config['window'] ?? $filters['window'] ?? '');
        $days = self::windowDays($config);

        if ($preset === '') {
            return null;
        }

        $start = self::windowStart($preset, $days, $now);
        $end = self::windowEnd($preset, $days, $now);

        if ($start->greaterThanOrEqualTo($end)) {
            return null;
        }

        return [
            'left' => self::windowColumn($config),
            'right' => $start,
            'operator' => 'gte',
        ];
    }


}
