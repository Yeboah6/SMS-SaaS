<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Audit\PlatformAuditLog;
use App\Services\Platform\PlatformActivityService;
use App\Support\PaginatedProps;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ActivityController extends Controller
{
    public function __invoke(Request $request, PlatformActivityService $activity): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'category' => ['nullable', 'in:'.implode(',', $activity->categories())],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        return Inertia::render('platform/activity/index', [
            'logs' => PaginatedProps::from($activity->paginate($filters), fn (PlatformAuditLog $log) => $activity->present($log)),
            'filters' => ['q' => $filters['q'] ?? '', 'category' => $filters['category'] ?? '', 'from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? ''],
            'categories' => $activity->categories(),
        ]);
    }
}
