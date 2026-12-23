<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\SupportTicketStatus;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Platform\SupportTicket;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->host = 'http://admin.platform.test/platform';
    $this->support = makePlatformUser(PlatformRole::SupportAdministrator, User::factory()->create(['name' => 'Sue Support']));
    $this->payload = ['subject' => 'Cannot log in', 'body' => 'Our bursar cannot sign in.', 'category' => 'account', 'priority' => 'high', 'school' => $this->fixture['bright']->public_id];
});

function newTicket($test, array $override = []): SupportTicket
{
    $test->actingAs($test->support)->post("{$test->host}/support", array_merge($test->payload, $override))->assertRedirect();

    return SupportTicket::query()->latest('id')->firstOrFail();
}

it('creates a ticket with a reference, first message, school link and audit entry', function () {
    $ticket = newTicket($this);

    expect($ticket->reference)->toBe(sprintf('TKT-%06d', $ticket->id))
        ->and($ticket->status)->toBe(SupportTicketStatus::Open)
        ->and($ticket->school_id)->toBe($this->fixture['bright']->id)
        ->and($ticket->created_by)->toBe($this->support->id)
        ->and($ticket->messages()->count())->toBe(1)
        ->and($ticket->messages()->first()->body)->toBe('Our bursar cannot sign in.')
        ->and(inPlatform(fn () => PlatformAuditLog::where('action', 'platform.support.ticket_created')->where('school_id', $ticket->school_id)->count()))->toBe(1);
});

it('notifies administrators about a new ticket', function () {
    $other = makePlatformUser(PlatformRole::SuperAdmin);
    newTicket($this);

    expect($other->fresh()->notifications()->first()->data['category'])->toBe('support');
});

it('validates new tickets and treats the school as a public id only', function () {
    $post = fn (array $override) => $this->actingAs($this->support)->post("{$this->host}/support", array_merge($this->payload, $override));

    $post(['subject' => ''])->assertSessionHasErrors('subject');
    $post(['body' => ''])->assertSessionHasErrors('body');
    $post(['priority' => 'whenever'])->assertSessionHasErrors('priority');
    $post(['category' => 'weather'])->assertSessionHasErrors('category');
    $post(['school' => (string) $this->fixture['bright']->id])->assertSessionHasErrors('school');
    $post(['school' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'])->assertNotFound();
    expect(SupportTicket::count())->toBe(0);
});

it('allows tickets that are not tied to a school', function () {
    $ticket = newTicket($this, ['school' => null]);

    expect($ticket->school_id)->toBeNull();
});

it('lists, searches and filters tickets', function () {
    newTicket($this);
    newTicket($this, ['subject' => 'Invoice question', 'category' => 'billing', 'priority' => 'low', 'school' => $this->fixture['royal']->public_id]);
    $get = fn (string $q) => $this->actingAs($this->support)->get("{$this->host}/support?{$q}");

    $get('')->assertOk()->assertInertia(fn (Assert $p) => $p->component('platform/support/index')->where('tickets.meta.total', 2));
    $get('q=invoice')->assertInertia(fn (Assert $p) => $p->where('tickets.meta.total', 1)->where('tickets.data.0.school.name', 'Royal Academy'));
    $get('priority=high')->assertInertia(fn (Assert $p) => $p->where('tickets.meta.total', 1));
    $get('category=billing')->assertInertia(fn (Assert $p) => $p->where('tickets.meta.total', 1));
    $get('assignee=unassigned')->assertInertia(fn (Assert $p) => $p->where('tickets.meta.total', 2));
    $get('status=closed')->assertInertia(fn (Assert $p) => $p->where('tickets.meta.total', 0));
    $get('status=bogus')->assertSessionHasErrors('status');
});

it('assigns a ticket only to active platform administrators who work on support', function () {
    $ticket = newTicket($this);
    $url = "{$this->host}/support/{$ticket->public_id}/assign";
    $sales = makePlatformUser(PlatformRole::SalesAdministrator);
    $schoolUser = User::factory()->create();
    joinSchool($schoolUser, $this->fixture['bright'], SchoolRole::Proprietor);

    $this->actingAs($this->support)->patch($url, ['assigned_to' => $sales->id])->assertSessionHasErrors('assigned_to');
    $this->actingAs($this->support)->patch($url, ['assigned_to' => $schoolUser->id])->assertSessionHasErrors('assigned_to');
    expect($ticket->fresh()->assigned_to)->toBeNull();

    $this->actingAs($this->support)->patch($url, ['assigned_to' => $this->support->id])->assertRedirect();
    expect($ticket->fresh()->assigned_to)->toBe($this->support->id);

    $this->actingAs($this->support)->patch($url, ['assigned_to' => null]);
    expect($ticket->fresh()->assigned_to)->toBeNull()
        ->and(inPlatform(fn () => PlatformAuditLog::where('action', 'platform.support.ticket_assigned')->count()))->toBe(2);
});

it('changes status and priority through allowed transitions only', function () {
    $ticket = newTicket($this);
    $url = "{$this->host}/support/{$ticket->public_id}";

    $this->actingAs($this->support)->patch($url, ['status' => 'in_progress'])->assertRedirect();
    $this->actingAs($this->support)->patch($url, ['status' => 'resolved']);
    expect($ticket->fresh()->status)->toBe(SupportTicketStatus::Resolved)->and($ticket->fresh()->resolved_at)->not->toBeNull();

    $this->actingAs($this->support)->patch($url, ['status' => 'closed']);
    expect($ticket->fresh()->closed_at)->not->toBeNull();

    $this->actingAs($this->support)->patch($url, ['status' => 'resolved'])->assertSessionHasErrors('status');
    $this->actingAs($this->support)->patch($url, ['status' => 'open'])->assertRedirect();
    expect($ticket->fresh()->status)->toBe(SupportTicketStatus::Open)->and($ticket->fresh()->closed_at)->toBeNull();

    $this->actingAs($this->support)->patch($url, ['priority' => 'urgent']);
    expect($ticket->fresh()->priority->value)->toBe('urgent');
    $this->actingAs($this->support)->patch($url, ['status' => 'banana'])->assertSessionHasErrors('status');
});

it('adds replies and internal notes to the thread', function () {
    $ticket = newTicket($this);

    $this->actingAs($this->support)->post("{$this->host}/support/{$ticket->public_id}/reply", ['body' => 'We are looking into it.'])->assertRedirect();
    $this->actingAs($this->support)->post("{$this->host}/support/{$ticket->public_id}/reply", ['body' => 'Check the SMS gateway', 'internal' => true]);
    $this->actingAs($this->support)->post("{$this->host}/support/{$ticket->public_id}/reply", ['body' => ''])->assertSessionHasErrors('body');

    $this->actingAs($this->support)->get("{$this->host}/support/{$ticket->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('platform/support/show')->has('ticket.messages', 3)->where('ticket.messages.2.internal', true)->where('can.manage', true));
});

it('limits ticket pages to the right administrators', function () {
    $ticket = newTicket($this);

    $this->actingAs(makePlatformUser(PlatformRole::BillingAdministrator))->get("{$this->host}/support/{$ticket->public_id}")->assertForbidden();
    $this->actingAs(makePlatformUser(PlatformRole::SalesAdministrator))->post("{$this->host}/support", $this->payload)->assertForbidden();

    $viewer = makePlatformUser(PlatformRole::SaasAdministrator);
    $this->actingAs($viewer)->get("{$this->host}/support")->assertForbidden();
});

it('keeps a school\'s tickets away from other schools', function () {
    newTicket($this);
    newTicket($this, ['subject' => 'Royal problem', 'school' => $this->fixture['royal']->public_id]);

    expect(SupportTicket::query()->forSchool($this->fixture['bright'])->pluck('subject')->all())->toBe(['Cannot log in'])
        ->and(SupportTicket::query()->forSchool($this->fixture['royal'])->pluck('subject')->all())->toBe(['Royal problem']);
});

it('gives school users no way into platform tickets', function () {
    $ticket = newTicket($this);
    $schoolUser = User::factory()->create();
    joinSchool($schoolUser, $this->fixture['bright'], SchoolRole::Proprietor);

    $this->actingAs($schoolUser)->get("{$this->host}/support")->assertForbidden();
    $this->actingAs($schoolUser)->get("{$this->host}/support/{$ticket->public_id}")->assertForbidden();
    $this->actingAs($schoolUser)->get("http://brightfuture.platform.test/platform/support/{$ticket->public_id}")->assertNotFound();
});
