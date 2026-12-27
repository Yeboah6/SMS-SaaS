<?php

namespace App\Services\Reports;

use App\Support\Pdf\SimplePdf;
use App\Support\Spreadsheet\SpreadsheetWriter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 14. Downloads one report exactly as the screen shows it (same filters, columns, rows, totals and notes) as
 * CSV, Excel (XLSX) or PDF, with the organisation, report title, period, scope, filters and who generated it when.
 * Uses the application's own SpreadsheetWriter and SimplePdf; no new dependency.
 *
 * Exports are built in the request and streamed straight back: spreadsheets are written to a temporary file that is
 * deleted as soon as it has been sent, and PDFs are never written to disk. Nothing is queued or kept. A report with
 * more rows than reports.export_max_rows is refused (narrow the filters), which also prevents bulk extraction; the
 * routes are throttled and every export is audited by the caller.
 */
class ReportExporter
{
    public const FORMATS = ['csv', 'xlsx', 'pdf'];

    /**
     * @param  array{organisation: string, color?: string|null, title: string, description?: string|null, period?: string|null, scope?: array<int, string>, filters?: array<int, string>, generatedBy: string, currency?: string|null}  $meta
     * @param  array<string, mixed>  $result  a report in the shared format
     */
    public function download(string $format, array $meta, array $result): Response
    {
        $this->guardSize($result);
        $meta['generatedAt'] = Carbon::now()->format('j M Y H:i');
        $filename = Str::slug($meta['title']).'-'.Carbon::now()->format('Y-m-d').'.'.$format;

        if ($format === 'pdf') {
            return response($this->pdf($meta, $result), 200, [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        $path = SpreadsheetWriter::write($format, [$meta['title']], $this->sheetRows($meta, $result));

        return response()->download($path, $filename, ['Cache-Control' => 'no-store, private'])->deleteFileAfterSend();
    }

    /** Number of data rows of a report (used for the audit entry). */
    public static function rowCount(array $result): int
    {
        return count($result['rows'] ?? []);
    }

    /** Refuses a report that is too large to export in one file. */
    public function guardSize(array $result): void
    {
        $limit = (int) config('reports.export_max_rows');

        if (count($result['rows'] ?? []) > $limit) {
            throw ValidationException::withMessages([
                'format' => "This report has more than {$limit} rows, which is more than one export may hold. Narrow the filters (for example a shorter period or one class) and export again.",
            ]);
        }
    }

    /**
     * @return \Generator<int, array<int, string|int|float|null>>
     */
    private function sheetRows(array $meta, array $result): \Generator
    {
        foreach ($this->metaLines($meta) as [$label, $value]) {
            yield [$label, $value];
        }

        foreach ($result['summary'] ?? [] as $chip) {
            yield [(string) $chip['label'], (string) $chip['value']];
        }

        yield [];
        $columns = $result['columns'];
        yield array_map(fn ($c) => $this->heading($c, $meta), $columns);

        foreach ($result['rows'] as $row) {
            yield array_map(fn ($c) => $this->sheetValue($c, $row[$c['key']] ?? null), $columns);
        }

        if (! empty($result['totals'])) {
            yield array_map(fn ($c) => $this->sheetValue($c, $result['totals'][$c['key']] ?? null), $columns);
        }

        foreach ($result['notes'] ?? [] as $note) {
            yield [];
            yield ['Note', (string) $note];
        }
    }

    private function pdf(array $meta, array $result): string
    {
        $columns = $result['columns'];
        $pdf = new SimplePdf($meta['title'], count($columns) > 6);

        if (! empty($meta['color'])) {
            $pdf->bar($meta['color'], 6);
        }

        $pdf->text($meta['organisation'], 13, true)->space(4)->text($meta['title'], 16, true);

        if (! empty($meta['description'])) {
            $pdf->paragraph((string) $meta['description'], 9);
        }

        $pdf->space(2)->rule();

        foreach ($this->metaLines($meta) as [$label, $value]) {
            $pdf->row($label, $value, 9);
        }

        foreach ($result['summary'] ?? [] as $chip) {
            $pdf->row((string) $chip['label'], (string) $chip['value'], 9, true);
        }

        $pdf->space(8);
        $size = count($columns) > 8 ? 7.5 : 8.5;
        $offsets = $this->offsets($columns, $result['rows'], $pdf->contentWidth());
        $heading = array_map(fn ($c) => $this->heading($c, $meta), $columns);
        $pdf->columns($heading, $offsets, $size, true, '#EEF1F5');

        if ($result['rows'] === []) {
            $pdf->text('No records match these filters.', 9);
        }

        foreach ($result['rows'] as $row) {
            if ($pdf->breakIfNeeded($size * 1.7)) {
                $pdf->columns($heading, $offsets, $size, true, '#EEF1F5');
            }

            $pdf->columns(array_map(fn ($c) => $this->display($c, $row[$c['key']] ?? null), $columns), $offsets, $size, (bool) ($row['strong'] ?? false));
        }

        if (! empty($result['totals'])) {
            $pdf->columns(array_map(fn ($c) => $this->display($c, $result['totals'][$c['key']] ?? null), $columns), $offsets, $size, true, '#F6F7F9');
        }

        foreach ($result['notes'] ?? [] as $note) {
            $pdf->space(4)->paragraph((string) $note, 8);
        }

        $pdf->space(10)->rule()->text("Generated {$meta['generatedAt']} by {$meta['generatedBy']} from the records held at that moment.", 7.5);

        return $pdf->output();
    }

    /**
     * @return array<int, array{0: string, 1: string}>
     */
    private function metaLines(array $meta): array
    {
        return array_values(array_filter([
            ['Organisation', $meta['organisation']],
            ['Period', $meta['period'] ?? 'Not limited to a period'],
            ! empty($meta['scope']) ? ['Scope', implode(' · ', $meta['scope'])] : null,
            ! empty($meta['filters']) ? ['Filters', implode(' · ', $meta['filters'])] : null,
            ! empty($meta['currency']) ? ['Currency', (string) $meta['currency']] : null,
            ['Generated', $meta['generatedAt'].' by '.$meta['generatedBy']],
        ]));
    }

    private function heading(array $column, array $meta): string
    {
        return match ($column['type'] ?? 'text') {
            'money' => $column['label'].(! empty($meta['currency']) ? " ({$meta['currency']})" : ''),
            'percent' => $column['label'].' (%)',
            default => $column['label'],
        };
    }

    /** Spreadsheet cell: numbers stay numbers, dates are written as dates, everything else as text. */
    private function sheetValue(array $column, mixed $value): string|int|float|null
    {
        if ($value === null || $value === '' || is_array($value)) {
            return null;
        }

        return match ($column['type'] ?? 'text') {
            'money', 'percent' => is_numeric($value) ? round((float) $value, 2) : (string) $value,
            'number' => is_numeric($value) ? (str_contains((string) $value, '.') ? (float) $value : (int) $value) : (string) $value,
            'date' => $this->date($value, 'Y-m-d'),
            'datetime' => $this->date($value, 'Y-m-d H:i'),
            'status' => $this->status((string) $value),
            default => (string) $value,
        };
    }

    /** PDF cell text, formatted as on screen. */
    private function display(array $column, mixed $value): string
    {
        if ($value === null || $value === '' || is_array($value)) {
            return ($column['type'] ?? 'text') === 'money' ? '' : '—';
        }

        return match ($column['type'] ?? 'text') {
            'money' => is_numeric($value) ? number_format((float) $value, 2) : (string) $value,
            'number' => is_numeric($value) ? (str_contains((string) $value, '.') ? number_format((float) $value, 2) : number_format((float) $value)) : (string) $value,
            'percent' => is_numeric($value) ? rtrim(rtrim(number_format((float) $value, 1), '0'), '.').' %' : (string) $value,
            'date' => $this->date($value, 'j M Y'),
            'datetime' => $this->date($value, 'j M Y H:i'),
            'status' => $this->status((string) $value),
            default => (string) $value,
        };
    }

    private function date(mixed $value, string $format): string
    {
        try {
            return Carbon::parse((string) $value)->timezone(config('app.timezone'))->format($format);
        } catch (\Throwable) {
            return (string) $value;
        }
    }

    /** "out_of_stock" → "Out of stock"; labels that are already readable are kept. */
    private function status(string $value): string
    {
        return preg_match('/^[a-z_]+$/', $value) ? Str::ucfirst(str_replace('_', ' ', $value)) : $value;
    }

    /**
     * Left offsets of each column: wider for text, narrower for figures, scaled to the page.
     *
     * @return array<int, float>
     */
    private function offsets(array $columns, array $rows, float $width): array
    {
        $sample = array_slice($rows, 0, 50);
        $weights = array_map(function ($c) use ($sample) {
            $type = $c['type'] ?? 'text';
            $longest = mb_strlen((string) $c['label']);

            foreach ($sample as $row) {
                $longest = max($longest, mb_strlen(is_scalar($row[$c['key']] ?? null) ? (string) $row[$c['key']] : ''));
            }

            return match ($type) {
                'text' => min(max($longest, 8), 34),
                'datetime' => 16,
                'date' => 11,
                default => min(max($longest, 6), 14),
            };
        }, $columns);

        $total = array_sum($weights) ?: 1;
        $offsets = [];
        $x = 0.0;

        foreach ($weights as $weight) {
            $offsets[] = $x;
            $x += $width * $weight / $total;
        }

        return $offsets;
    }
}
