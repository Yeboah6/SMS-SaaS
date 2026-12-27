<?php

namespace App\Http\Controllers\Platform;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Services\Audit\AuditLogger;
use App\Services\Platform\PlatformAnalytics;
use App\Services\Platform\PlatformSettings;
use App\Services\Reports\ReportExporter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Phase 14 platform analytics (platform.analytics.view). Revenue reports also need platform.billing.view and the SMS
 * report platform.sms.view. Aggregates only; the drill-down into a school is the existing platform school page,
 * which has its own permission and records that it was viewed. Exports need platform.analytics.export (Phase 14.1,
 * checked by the route and again here) and are throttled, limited in size and audited.
 */
class AnalyticsController extends Controller
{
    public function __construct(private readonly PlatformAnalytics $analytics) {}

    public function index(Request $request): Response
    {
        return Inertia::render('platform/analytics/index', [
            'headline' => $this->analytics->headline($request->user()),
            'categories' => $this->analytics->directory($request->user()),
        ]);
    }

    public function show(Request $request, string $report): Response
    {
        $definition = $this->open($request, $report);
        [$filters, $values] = $this->filters($request, $definition);
        $page = ['page' => (int) ($filters['page'] ?? 1), 'perPage' => (int) config('reports.per_page')];
        unset($filters['page']);

        return Inertia::render('platform/analytics/show', [
            'report' => ['key' => $definition['key'], 'title' => $definition['title'], 'description' => $definition['description'],
                'category' => $definition['category'], 'categoryTitle' => PlatformAnalytics::CATEGORIES[$definition['category']][0]],
            'result' => $this->analytics->run($definition, $filters, $page),
            'filters' => $values,
            'controls' => $definition['controls'],
            'options' => ['choices' => $definition['choices']],
            // Phase 14.1: export buttons only for holders of platform.analytics.export (the route refuses anyone else).
            'exportFormats' => $request->user()->hasPermissionTo(Permission::PlatformAnalyticsExport->value) ? ReportExporter::FORMATS : [],
        ]);
    }

    public function export(Request $request, string $report, ReportExporter $exporter, AuditLogger $audit, PlatformSettings $settings): HttpResponse
    {
        $definition = $this->open($request, $report);
        abort_unless($request->user()->hasPermissionTo(Permission::PlatformAnalyticsExport->value), 403);
        $format = $request->validate(['format' => ['required', Rule::in(ReportExporter::FORMATS)]])['format'];
        [$filters] = $this->filters($request, $definition);
        unset($filters['page']);
        $result = $this->analytics->run($definition, $filters, null);
        $exporter->guardSize($result);

        $response = $exporter->download($format, [
            'organisation' => (string) $settings->get('general.platform_name'),
            'title' => $definition['title'],
            'description' => $definition['description'],
            'period' => $this->periodText($result['period'] ?? null),
            'scope' => $result['scope'] ?? [],
            'filters' => collect($filters)->map(fn ($v, $k) => ucfirst($k).': '.$v)->values()->all(),
            'generatedBy' => (string) $request->user()->name,
        ], $result);

        $audit->record('platform.analytics.exported', null, [
            'report' => $definition['key'], 'format' => $format, 'rows' => ReportExporter::rowCount($result), 'filters' => $filters,
        ], actor: $request->user());

        return $response;
    }

    private function open(Request $request, string $key): array
    {
        $definition = $this->analytics->reports()[$key] ?? null;
        abort_if($definition === null, 404);
        abort_unless($this->analytics->allows($request->user(), $definition), 403);

        return $definition;
    }

    /**
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function filters(Request $request, array $definition): array
    {
        $rules = ['page' => ['nullable', 'integer', 'min:1', 'max:100000']];

        if (in_array('from', $definition['controls'], true)) {
            $rules['from'] = ['nullable', 'date_format:Y-m-d'];
            $rules['to'] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'];
        }

        foreach ($definition['choices'] as $name => $choices) {
            $rules[$name] = ['nullable', 'string', Rule::in(array_column($choices, 'value'))];
        }

        $filters = array_filter($request->validate($rules), fn ($v) => $v !== null && $v !== '');
        $values = array_map(fn ($v) => (string) $v, array_merge(array_fill_keys(array_keys($rules), ''), $filters));
        unset($values['page']);

        return [$filters, $values];
    }

    private function periodText(?array $period): ?string
    {
        if ($period === null) {
            return null;
        }

        $from = ! empty($period['from']) ? Carbon::parse($period['from'])->format('j M Y') : null;
        $to = ! empty($period['to']) ? Carbon::parse($period['to'])->format('j M Y') : null;
        $range = $from || $to ? ($from ?? 'Start').' – '.($to ?? 'today') : null;
        $label = $period['label'] ?? null;

        return $label && $range ? "{$label} ({$range})" : ($label ?? $range);
    }
}
