<?php

namespace App\Http\Controllers\Communication;

use App\Enums\Communication\AnnouncementCategory;
use App\Http\Controllers\Communication\Concerns\ResolvesArea;
use App\Http\Controllers\Controller;
use App\Services\Communication\AnnouncementInbox;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. The announcements a member received in this school: only published announcements with a recipient row for
 * them (targeting was resolved on the server when the announcement was published). Others are "not found".
 */
class InboxController extends Controller
{
    use ResolvesArea;

    public function __construct(private readonly AnnouncementInbox $inbox) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate(['category' => ['nullable', Rule::in(array_column(AnnouncementCategory::cases(), 'value'))]]);

        return Inertia::render($this->area($request).'/announcements/index', [
            'announcements' => $this->inbox->page($request->user(), $filters['category'] ?? null),
            'filters' => ['category' => $filters['category'] ?? ''],
            'categories' => array_map(fn (AnnouncementCategory $c) => ['value' => $c->value, 'label' => $c->label()], AnnouncementCategory::cases()),
        ]);
    }

    public function show(Request $request, string $announcement): Response
    {
        return Inertia::render($this->area($request).'/announcements/show', [
            'announcement' => $this->inbox->open($request->user(), $announcement),
        ]);
    }
}
