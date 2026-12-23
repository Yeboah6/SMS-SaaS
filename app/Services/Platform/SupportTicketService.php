<?php

namespace App\Services\Platform;

use App\Enums\NotificationCategory;
use App\Enums\Permission;
use App\Enums\SupportTicketCategory;
use App\Enums\SupportTicketPriority;
use App\Enums\SupportTicketStatus;
use App\Models\Platform\School;
use App\Models\Platform\SupportTicket;
use App\Models\Platform\SupportTicketMessage;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/** Platform-side support tickets. School users have no access to this service in Phase 5. */
class SupportTicketService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly PlatformNotifier $notifier,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{subject: string, body: string, category: string, priority: string, school?: string|null, assigned_to?: int|null}  $data  `school` is a school public id
     */
    public function create(User $actor, array $data): SupportTicket
    {
        Gate::forUser($actor)->authorize('create', SupportTicket::class);

        $school = ! empty($data['school']) ? School::query()->where('public_id', $data['school'])->firstOrFail() : null;
        $assignee = ! empty($data['assigned_to']) ? $this->assignableUser((int) $data['assigned_to']) : null;

        $ticket = $this->context->runAsPlatform(fn (): SupportTicket => DB::transaction(function () use ($actor, $data, $school, $assignee): SupportTicket {
            $ticket = (new SupportTicket)->forceFill([
                'school_id' => $school?->getKey(),
                'created_by' => $actor->getKey(),
                'assigned_to' => $assignee?->getKey(),
                'subject' => $data['subject'],
                'category' => SupportTicketCategory::from($data['category']),
                'priority' => SupportTicketPriority::from($data['priority']),
                'status' => SupportTicketStatus::Open,
            ]);
            $ticket->save();
            $ticket->forceFill(['reference' => sprintf('TKT-%06d', $ticket->getKey())])->save();

            $this->addMessage($ticket, $actor, $data['body'], false);
            $this->audit->record('platform.support.ticket_created', $ticket, ['reference' => $ticket->reference, 'priority' => $ticket->priority->value], $school, $actor);

            return $ticket;
        }));

        $this->context->runAsPlatform(fn () => $this->notifier->notify(
            NotificationCategory::Support,
            "New support ticket {$ticket->reference}",
            $ticket->subject,
            '/platform/support/'.$ticket->public_id,
        ));

        return $ticket;
    }

    public function reply(User $actor, SupportTicket $ticket, string $body, bool $internal): SupportTicketMessage
    {
        Gate::forUser($actor)->authorize('reply', $ticket);

        return $this->context->runAsPlatform(function () use ($actor, $ticket, $body, $internal): SupportTicketMessage {
            $message = $this->addMessage($ticket, $actor, $body, $internal);
            $this->audit->record('platform.support.ticket_replied', $ticket, ['internal' => $internal], $ticket->school, $actor);

            return $message;
        });
    }

    public function assign(User $actor, SupportTicket $ticket, ?int $assigneeId): SupportTicket
    {
        Gate::forUser($actor)->authorize('assign', $ticket);

        $assignee = $assigneeId !== null ? $this->assignableUser($assigneeId) : null;

        $this->context->runAsPlatform(function () use ($actor, $ticket, $assignee): void {
            $ticket->forceFill(['assigned_to' => $assignee?->getKey()])->save();
            $this->audit->record('platform.support.ticket_assigned', $ticket, ['assigned_to' => $assignee?->getKey()], $ticket->school, $actor);
        });

        return $ticket;
    }

    public function changeStatus(User $actor, SupportTicket $ticket, SupportTicketStatus $status): SupportTicket
    {
        Gate::forUser($actor)->authorize('updateStatus', $ticket);

        $from = $ticket->status;

        if (! $from->canTransitionTo($status)) {
            throw ValidationException::withMessages(['status' => "A {$from->label()} ticket cannot become {$status->label()}."]);
        }

        $this->context->runAsPlatform(function () use ($actor, $ticket, $from, $status): void {
            $ticket->forceFill([
                'status' => $status,
                'resolved_at' => $status === SupportTicketStatus::Resolved ? now() : ($status->isActive() ? null : $ticket->resolved_at),
                'closed_at' => $status === SupportTicketStatus::Closed ? now() : null,
            ])->save();
            $this->audit->record('platform.support.ticket_status_changed', $ticket, ['from' => $from->value, 'to' => $status->value], $ticket->school, $actor);
        });

        return $ticket;
    }

    public function changePriority(User $actor, SupportTicket $ticket, SupportTicketPriority $priority): SupportTicket
    {
        Gate::forUser($actor)->authorize('updateStatus', $ticket);

        $this->context->runAsPlatform(function () use ($actor, $ticket, $priority): void {
            $from = $ticket->priority;
            $ticket->forceFill(['priority' => $priority])->save();
            $this->audit->record('platform.support.ticket_priority_changed', $ticket, ['from' => $from->value, 'to' => $priority->value], $ticket->school, $actor);
        });

        return $ticket;
    }

    /**
     * @param  array{q?: string|null, status?: string|null, priority?: string|null, category?: string|null, assignee?: string|null}  $filters
     */
    public function query(array $filters): Builder
    {
        $term = trim((string) ($filters['q'] ?? ''));

        return SupportTicket::query()
            ->with(['school', 'assignee', 'creator'])
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('reference', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%')
                ->orWhere('subject', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%')))
            ->when($filters['status'] ?? null, fn (Builder $q, string $v) => $q->where('status', $v))
            ->when($filters['priority'] ?? null, fn (Builder $q, string $v) => $q->where('priority', $v))
            ->when($filters['category'] ?? null, fn (Builder $q, string $v) => $q->where('category', $v))
            ->when(($filters['assignee'] ?? null) === 'unassigned', fn (Builder $q) => $q->whereNull('assigned_to'))
            ->when(is_numeric($filters['assignee'] ?? null), fn (Builder $q) => $q->where('assigned_to', (int) $filters['assignee']))
            ->latest('id');
    }

    /** Active platform administrators who may work on tickets. */
    public function assignableUsers()
    {
        return $this->context->runAsPlatform(fn () => User::query()
            ->permission(Permission::PlatformSupportManage->value)
            ->where('status', 'active')
            ->orderBy('name')
            ->get(['users.id', 'users.name', 'users.email']));
    }

    private function assignableUser(int $id): User
    {
        $user = $this->assignableUsers()->firstWhere('id', $id);

        if ($user === null) {
            throw ValidationException::withMessages(['assigned_to' => 'That person cannot be assigned to support tickets.']);
        }

        return $user;
    }

    private function addMessage(SupportTicket $ticket, User $author, string $body, bool $internal): SupportTicketMessage
    {
        $message = (new SupportTicketMessage)->forceFill([
            'support_ticket_id' => $ticket->getKey(),
            'user_id' => $author->getKey(),
            'body' => $body,
            'is_internal' => $internal,
        ]);
        $message->save();

        return $message;
    }
}
