<?php

namespace App\Http\Controllers\School;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Audit\SchoolAuditLog;
use App\Services\Audit\AuditLogger;
use App\Services\Audit\SchoolAuditTrail;
use App\Services\Tenancy\SchoolContext;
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
 * Phase 14. The school's activity log (audit.view): the existing school_audit_logs table, read-only, of the current
 * school only. Finance, inventory and subscription entries are only listed for holders of the matching permission.
 * Exporting needs audit.export, is limited to reports.export_max_rows entries and is itself audited.
 */
class AuditController extends Controller
{
    public function __construct(
        private readonly SchoolAuditTrail $trail,
        private readonly SchoolContext $context,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $filters = $this->filters($request);

        return Inertia::render('school/audit/index', [
            'logs' => PaginatedProps::from($this->trail->paginate($user, $filters, 30)->withQueryString(), fn (SchoolAuditLog $log) => $this->trail->present($log)),
            'filters' => array_merge(['q' => '', 'category' => '', 'actor' => '', 'from' => '', 'to' => ''], array_map('strval', $filters)),
            'categories' => $this->trail->categories($user),
            'actors' => $this->trail->actors(),
            'canExport' => $user->hasPermissionTo(Permission::AuditExport->value),
        ]);
    }

    public function export(Request $request, AuditLogger $audit): BinaryFileResponse
    {
        $user = $request->user();
        $format = $request->validate(['format' => ['required', Rule::in(['csv', 'xlsx'])]])['format'];
        $filters = $this->filters($request);
        $count = $this->trail->count($user, $filters);
        $limit = (int) config('reports.export_max_rows');

        if ($count > $limit) {
            throw ValidationException::withMessages(['format' => "{$count} entries match these filters, more than one export may hold ({$limit}). Choose a shorter period or a category."]);
        }

        $export = $this->trail->export($user, $filters);
        $school = $this->context->schoolOrFail();
        $rows = (function () use ($export, $school, $user, $filters) {
            yield ['Organisation', (string) $school->name];
            yield ['Filters', collect($filters)->map(fn ($v, $k) => "{$k}: {$v}")->implode(' · ') ?: 'None'];
            yield ['Generated', Carbon::now()->format('j M Y H:i').' by '.$user->name];
            yield [];
            yield $export['headings'];
            yield from $export['rows'];
        })();
        $path = SpreadsheetWriter::write($format, ['Activity log'], $rows);

        $audit->record('audit.exported', null, ['format' => $format, 'rows' => $count, 'filters' => $filters], actor: $user);

        return response()->download($path, 'activity-log-'.Carbon::now()->format('Y-m-d').'.'.$format, ['Cache-Control' => 'no-store, private'])->deleteFileAfterSend();
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        $categories = array_column($this->trail->categories($request->user()), 'value');

        return array_filter($request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', Rule::in($categories)],
            'actor' => ['nullable', 'integer', Rule::exists('school_audit_logs', 'user_id')->where('school_id', $this->context->idOrFail())],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]), fn ($v, $k) => $v !== null && $v !== '' && $k !== 'page', ARRAY_FILTER_USE_BOTH);
    }
}
