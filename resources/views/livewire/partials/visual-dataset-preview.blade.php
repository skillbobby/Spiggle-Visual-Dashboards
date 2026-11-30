@php
    $preview = is_array($datasetPreview ?? null) ? $datasetPreview : null;
    $columns = is_array($preview['columns'] ?? null) ? $preview['columns'] : [];
    $rows = is_array($preview['rows'] ?? null) ? $preview['rows'] : [];
    $warnings = is_array($preview['warnings'] ?? null) ? $preview['warnings'] : [];
    $total = $preview['total'] ?? null;
    $rowCount = count($rows);
    $columnNote = null;
    $notes = [];

    foreach ($warnings as $warning) {
        if (! is_string($warning) || $warning === '') {
            continue;
        }

        if (preg_match('/^Showing [\d,]+ of [\d,]+ rows\.$/', $warning) === 1) {
            continue;
        }

        if (str_contains($warning, 'no database query')) {
            continue;
        }

        if (preg_match('/^Showing ([\d,]+) of ([\d,]+) columns\.$/', $warning, $matches) === 1) {
            $columnNote = $matches[1].' of '.$matches[2].' columns';

            continue;
        }

        $notes[] = $warning;
    }

    $summaryParts = [];

    if ($preview !== null) {
        if ($total !== null && (int) $total !== $rowCount && $rowCount > 0) {
            $summaryParts[] = number_format($rowCount).' of '.number_format((int) $total).' rows';
        } else {
            $shownRows = $total !== null ? (int) $total : $rowCount;
            $summaryParts[] = number_format($shownRows).' '.($shownRows === 1 ? 'row' : 'rows');
        }

        if ($columnNote !== null) {
            $summaryParts[] = $columnNote;
        } elseif ($columns !== []) {
            $summaryParts[] = count($columns).' '.(count($columns) === 1 ? 'column' : 'columns');
        }
    }

    $sampleSummary = $summaryParts !== [] ? implode(' · ', $summaryParts) : 'Sample of this source';
    $cell = static function (mixed $value): array {
        if ($value === null || $value === '') {
            return ['empty', ''];
        }

        if (is_bool($value)) {
            return ['text', $value ? 'true' : 'false'];
        }

        if (is_array($value) || is_object($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            return ['text', $encoded === false ? '' : $encoded];
        }

        $text = (string) $value;

        return [preg_match('/^-?\d+(\.\d+)?$/', $text) === 1 ? 'number' : 'text', $text];
    };
@endphp

<section
    class="vd-transform-section vd-collapsible-section vd-sample-section"
    x-data="{ open: @entangle('editSampleRowsOpen').live }"
>
    <button
        type="button"
        class="vd-collapsible-trigger"
        @click="open = ! open"
        :aria-expanded="open"
    >
        <span class="vd-collapsible-trigger-copy">
            <span class="vd-transform-heading">Sample rows</span>
            <span class="vd-collapsible-summary">
                <span wire:loading wire:target="editSourceKey, editSourceGroup, editTransforms, editRelatedJoins, editRemoveDuplicates">Loading rows…</span>
                <span wire:loading.remove wire:target="editSourceKey, editSourceGroup, editTransforms, editRelatedJoins, editRemoveDuplicates">{{ $sampleSummary }}</span>
            </span>
        </span>
        <svg class="vd-collapsible-chevron" :class="{ 'is-open': open }" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
            <path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 011.06.02L10 11.168l3.71-3.94a.75.75 0 111.08 1.04l-4.25 4.5a.75.75 0 01-1.08 0l-4.25-4.5a.75.75 0 01.02-1.06z" clip-rule="evenodd" />
        </svg>
    </button>

    <div class="vd-collapsible-body" x-show="open" x-collapse>
        @if ($preview === null)
            <p class="vd-muted">Select a source to load a sample of its rows.</p>
        @else
            @if ($notes !== [])
                <div class="vd-dataset-notes">
                    @foreach ($notes as $note)
                        <p class="vd-dataset-note">{{ $note }}</p>
                    @endforeach
                </div>
            @endif

            @if ($columns !== [] && $rows !== [])
                <div class="vd-dataset-card">
                    <div class="vd-dataset-table-wrap">
                        <table class="vd-dataset-table">
                            <thead>
                                <tr>
                                    <th class="vd-col-index" scope="col">#</th>
                                    @foreach ($columns as $column)
                                        <th scope="col" title="{{ $column }}">{{ $column }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $index => $row)
                                    <tr>
                                        <td class="vd-col-index">{{ $index + 1 }}</td>
                                        @foreach ($columns as $column)
                                            @php([$kind, $text] = $cell($row[$column] ?? null))
                                            <td @class(['is-number' => $kind === 'number', 'is-empty' => $kind === 'empty']) @if ($kind !== 'empty') title="{{ $text }}" @endif>
                                                @if ($kind === 'empty')
                                                    <span class="vd-dataset-null">—</span>
                                                @else
                                                    {{ $text }}
                                                @endif
                                            </td>
                                        @endforeach
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            @elseif ($notes === [])
                <p class="vd-muted">This source has no rows yet.</p>
            @endif
        @endif
    </div>
</section>
