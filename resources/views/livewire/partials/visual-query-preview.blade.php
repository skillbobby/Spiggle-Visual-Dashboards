@php
    $querySql = trim((string) ($sql ?? ''));
    $queryWarnings = array_values(array_filter(
        is_array($warnings ?? null) ? $warnings : [],
        static fn (mixed $warning): bool => is_string($warning) && $warning !== '',
    ));
    $queryHeading = (string) ($heading ?? 'Query');
    $showQueryHeading = (bool) ($showHeading ?? true);
    $highlightedSql = '';

    if ($querySql !== '') {
        $highlightedSql = preg_replace(
            '/(^|\n)([ \t]*)(union all|left outer join|right outer join|full outer join|left join|right join|inner join|cross join|group by|order by|having|select|where|limit|offset|union|from|join|and|or|on)\b/i',
            '$1$2<span class="vd-sql-kw">$3</span>',
            e($querySql),
        ) ?? e($querySql);
    }
@endphp

@if ($queryWarnings !== [] || $querySql !== '')
    <div class="vd-query-block">
        @if ($queryWarnings !== [])
            <div class="vd-dataset-notes">
                @foreach ($queryWarnings as $warning)
                    <p class="vd-dataset-note">{{ $warning }}</p>
                @endforeach
            </div>
        @endif

        @if ($querySql !== '')
            <div class="vd-query-card">
                @if ($showQueryHeading)
                    <div class="vd-query-toolbar">
                        <span class="vd-query-label">{{ $queryHeading }}</span>
                    </div>
                @endif
                <pre class="vd-query-sql">{!! $highlightedSql !!}</pre>
            </div>
        @endif
    </div>
@endif
