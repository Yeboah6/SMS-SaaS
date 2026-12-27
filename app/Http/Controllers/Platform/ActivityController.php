<?php

namespace App\Http\Controllers\Platform;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Audit\PlatformAuditLog;
use App\Services\Audit\AuditLogger;
use App\Services\Platform\PlatformActivityService;
use App\Services\Platform\PlatformSettings;
use App\Support\PaginatedProps;
use App\Support\Spreadsheet\SpreadsheetWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The platform activity log (platform.activity.view): read-only. Phase 14 adds actor and school filters, the client
 * column and an export (platform.activity.export), which is limited in size and itself recorded.
 */
class ActivityController extends Controller
{
    public function __invoke(Request $request, PlatformActivityService $activity): Response
    {
        $filters = $this->filters($request, $activity);

        return Inertia::render('platform/activity/index', [
            'logs' => PaginatedProps::from($activity->paginate($filters), fn (PlatformAuditLog $log) => $activity->present($log)),
            'filters' => array_merge(['q' => '', 'category' => '', 'actor' => '', 'school' => '', 'from' => '', 'to' => ''], array_map('strval', $filters)),
            'categories' => $activity->categories(),
            'actors' => $activity->actors(),
            'schools' => $activity->schools(),
            'canExport' => $request->user()->hasPermissionTo(Permission::PlatformActivityExport->value),
        ]);
    }

    public function export(Request $request, PlatformActivityService $activity, AuditLogger $audit, PlatformSettings $settings): BinaryFileResponse
    {
        $format = $request->validate(['format' => ['required', Rule::in(['csv', 'xlsx'])]])['format'];
        $filters = $this->filters($request, $activity);
        $count = $activity->query($filters)->count();
        $limit = (int) config('reports.export_max_rows');

        if ($count > $limit) {
            throw ValidationException::withMessages(['format' => "{$count} entries match these filters, more than one export may hold ({$limit}). Choose a shorter period or a category."]);
        }

        $export = $activity->export($filters);
        $user = $request->user();
        $rows = (function () use ($export, $settings, $user, $filters) {
            yield ['Organisation', (string) $settings->get('general.platform_name')];
            yield ['Filters', collect($filters)->map(fn ($v, $k) => "{$k}: {$v}")->implode(' · ') ?: 'None'];
            yield ['Generated', Carbon::now()->format('j M Y H:i').' by '.$user->name];
            yield [];
            yield $export['headings'];
            yield from $export['rows'];
        })();
        $path = SpreadsheetWriter::write($format, ['Platform activity log'], $rows);

        $audit->record('platform.activity.exported', null, ['format' => $format, 'rows' => $count, 'filters' => $filters], actor: $user);

        return response()->download($path, 'platform-activity-'.Carbon::now()->format('Y-m-d').'.'.$format, ['Cache-Control' => 'no-store, private'])->deleteFileAfterSend();
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request, PlatformActivityService $activity): array
    {
        return array_filter($request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'in:'.implode(',', $activity->categories())],
            'actor' => ['nullable', 'integer'],
            'school' => ['nullable', 'string', 'size:26'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]), fn ($v) => $v !== null && $v !== '');
    }
}
