<?php

namespace App\Http\Controllers\School\Concerns;

use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Reports\ReportExporter;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 14. Sends a school report as CSV, XLSX or PDF with the school's name and brand colour, and records the export
 * in the school audit log (report, format, number of rows and filters; never the figures themselves).
 */
trait ExportsReports
{
    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $filters  validated filter values (ids, dates, choices)
     * @param  array<int, string>  $filterLabels  the same filters in words, printed on the export
     */
    protected function exportReport(User $user, string $key, string $format, string $title, ?string $description, array $result, array $filters, array $filterLabels, ?string $currency = null): Response
    {
        $exporter = app(ReportExporter::class);
        $exporter->guardSize($result);
        $school = app(SchoolContext::class)->schoolOrFail()->loadMissing('profile');

        $response = $exporter->download($format, [
            'organisation' => (string) $school->name,
            'color' => $school->profile?->primary_color,
            'title' => $title,
            'description' => $description,
            'period' => self::periodText($result['period'] ?? null),
            'scope' => $result['scope'] ?? ['Whole school'],
            'filters' => $filterLabels,
            'generatedBy' => (string) $user->name,
            'currency' => $currency,
        ], $result);

        app(AuditLogger::class)->record('reports.exported', null, [
            'report' => $key,
            'format' => $format,
            'rows' => ReportExporter::rowCount($result),
            'filters' => array_filter($filters, fn ($v) => $v !== null && $v !== ''),
        ], actor: $user);

        return $response;
    }

    /** "1 Sep 2026 – 15 Dec 2026", a label such as "Term 1 · 2026/27", or null. */
    protected static function periodText(?array $period): ?string
    {
        if ($period === null) {
            return null;
        }

        $label = $period['label'] ?? $period['year'] ?? null;
        $from = ! empty($period['from']) ? Carbon::parse($period['from'])->format('j M Y') : null;
        $to = ! empty($period['to']) ? Carbon::parse($period['to'])->format('j M Y') : null;
        $range = $from || $to ? ($from ?? 'Start').' – '.($to ?? 'today') : null;

        return $label && $range ? "{$label} ({$range})" : ($label ?? $range);
    }
}
