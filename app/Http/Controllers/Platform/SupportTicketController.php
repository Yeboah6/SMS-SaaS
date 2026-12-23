<?php

namespace App\Http\Controllers\Platform;

use App\Enums\SupportTicketCategory;
use App\Enums\SupportTicketPriority;
use App\Enums\SupportTicketStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\StoreSupportTicketRequest;
use App\Models\Platform\School;
use App\Models\Platform\SupportTicket;
use App\Services\Platform\SupportTicketService;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SupportTicketController extends Controller
{
    public function __construct(private readonly SupportTicketService $tickets) {}

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::enum(SupportTicketStatus::class)],
            'priority' => ['nullable', Rule::enum(SupportTicketPriority::class)],
            'category' => ['nullable', Rule::enum(SupportTicketCategory::class)],
            'assignee' => ['nullable', 'string', 'max:20'],
        ]);

        return Inertia::render('platform/support/index', [
            'tickets' => PaginatedProps::from($this->tickets->query($filters)->paginate(15)->withQueryString(), fn (SupportTicket $t): array => $this->row($t)),
            'filters' => ['q' => $filters['q'] ?? '', 'status' => $filters['status'] ?? '', 'priority' => $filters['priority'] ?? '', 'category' => $filters['category'] ?? '', 'assignee' => $filters['assignee'] ?? ''],
            'options' => $this->options(),
            'assignees' => $this->tickets->assignableUsers()->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all(),
            'can' => ['create' => $request->user()->can('create', SupportTicket::class)],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', SupportTicket::class);

        return Inertia::render('platform/support/create', [
            'options' => $this->options(),
            'schools' => School::query()->orderBy('name')->limit(300)->get(['public_id', 'name'])->map(fn ($s) => ['publicId' => $s->public_id, 'name' => $s->name])->all(),
            'assignees' => $this->tickets->assignableUsers()->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all(),
        ]);
    }

    public function store(StoreSupportTicketRequest $request): RedirectResponse
    {
        $ticket = $this->tickets->create($request->user(), $request->validated());

        return redirect()->route('platform.support.show', $ticket)->with('success', 'Ticket created');
    }

    public function show(Request $request, SupportTicket $ticket): Response
    {
        Gate::authorize('view', $ticket);

        $ticket->load(['school', 'assignee', 'creator', 'messages.author']);

        return Inertia::render('platform/support/show', [
            'ticket' => $this->row($ticket) + [
                'messages' => $ticket->messages->map(fn ($m): array => [
                    'id' => $m->id, 'body' => $m->body, 'internal' => $m->is_internal,
                    'author' => $m->author?->name, 'createdAt' => $m->created_at->toIso8601String(),
                ])->all(),
            ],
            'options' => $this->options(),
            'assignees' => $this->tickets->assignableUsers()->map(fn ($u) => ['id' => $u->id, 'name' => $u->name])->all(),
            'can' => ['manage' => $request->user()->can('reply', $ticket)],
        ]);
    }

    public function reply(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:5000'], 'internal' => ['boolean']]);
        $this->tickets->reply($request->user(), $ticket, $data['body'], (bool) ($data['internal'] ?? false));

        return back()->with('success', 'Reply added');
    }

    public function assign(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $data = $request->validate(['assigned_to' => ['nullable', 'integer']]);
        $this->tickets->assign($request->user(), $ticket, $data['assigned_to'] ?? null);

        return back()->with('success', 'Ticket assigned');
    }

    public function update(Request $request, SupportTicket $ticket): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::enum(SupportTicketStatus::class)],
            'priority' => ['nullable', Rule::enum(SupportTicketPriority::class)],
        ]);

        if (! empty($data['status'])) {
            $this->tickets->changeStatus($request->user(), $ticket, SupportTicketStatus::from($data['status']));
        }

        if (! empty($data['priority'])) {
            $this->tickets->changePriority($request->user(), $ticket, SupportTicketPriority::from($data['priority']));
        }

        return back()->with('success', 'Ticket updated');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(SupportTicket $t): array
    {
        return [
            'publicId' => $t->public_id,
            'reference' => $t->reference,
            'subject' => $t->subject,
            'category' => $t->category->value,
            'priority' => $t->priority->value,
            'status' => $t->status->value,
            'school' => $t->school ? ['name' => $t->school->name, 'publicId' => $t->school->public_id] : null,
            'assignee' => $t->assignee ? ['id' => $t->assignee->id, 'name' => $t->assignee->name] : null,
            'createdBy' => $t->creator?->name,
            'createdAt' => $t->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function options(): array
    {
        return [
            'statuses' => array_map(fn (SupportTicketStatus $s) => $s->value, SupportTicketStatus::cases()),
            'priorities' => array_map(fn (SupportTicketPriority $s) => $s->value, SupportTicketPriority::cases()),
            'categories' => array_map(fn (SupportTicketCategory $s) => $s->value, SupportTicketCategory::cases()),
        ];
    }
}
