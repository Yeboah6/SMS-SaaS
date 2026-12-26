<?php

use App\Enums\Communication\MessageCategory;
use App\Enums\SchoolRole;
use App\Models\Platform\School;
use App\Models\User;
use App\Notifications\Subscriptions\SchoolSubscriptionAlert;
use App\Services\Communication\OutgoingMessage;
use App\Services\Communication\SchoolNotifier;
use Illuminate\Notifications\DatabaseNotification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 12 notification centre: each member's notices in the current school only, with read/unread, mark one and mark
| all, links kept inside the school's own site, and nothing from another school, even for the same account.
*/

beforeEach(function () {
    $this->f = portalSchools();
    $this->bright = $this->f['bright'];
    $this->royal = $this->f['royal'];
});

/** Sends an in-app notice (and the account email, which is always on) to the user in the given school. */
function notice(School $school, User $user, string $title, ?string $url = '/portal', MessageCategory $category = MessageCategory::Account): DatabaseNotification
{
    inSchool($school, fn () => app(SchoolNotifier::class)->send(new OutgoingMessage($category, 'test.notice', url: $url), [$user], fn () => ['subject' => $title, 'body' => "Body of {$title}"]));

    return $user->notifications()->latest()->firstOrFail();
}

it('lists, opens and marks a member\'s notices as read', function () {
    $parent = $this->f['parentA'];
    $first = notice($this->bright, $parent, 'First notice');
    notice($this->bright, $parent, 'Second notice', 'https://evil.example/phish');
    notice($this->bright, $parent, 'Third notice');

    $this->actingAs($parent)->get(BRIGHT_PORTAL.'/notifications')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('portal/notifications/index')
            ->where('unread', 3)->has('notifications.data', 3)
            ->where('schoolNotifications.unread', 3)
            ->where('schoolNotifications.base', '/portal')
            // A link outside the school's own site is never offered.
            ->where('notifications.data', fn ($rows) => collect($rows)->firstWhere('title', 'Second notice')['url'] === null));

    $this->actingAs($parent)->post(BRIGHT_PORTAL."/notifications/{$first->id}/read", ['open' => true])->assertRedirect(BRIGHT_PORTAL);
    expect($first->fresh()->read_at)->not->toBeNull();

    $this->actingAs($parent)->get(BRIGHT_PORTAL.'/notifications?filter=unread')
        ->assertInertia(fn (Assert $page) => $page->where('unread', 2)->has('notifications.data', 2));

    $this->actingAs($parent)->post(BRIGHT_PORTAL.'/notifications/read-all')->assertRedirect();
    expect($parent->unreadNotifications()->count())->toBe(0);
});

it('never shows or changes another member\'s notices', function () {
    $mine = notice($this->bright, $this->f['parentB'], 'For Kwame only');

    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/notifications')
        ->assertInertia(fn (Assert $page) => $page->where('unread', 0)->has('notifications.data', 0));
    $this->actingAs($this->f['parentA'])->post(BRIGHT_PORTAL."/notifications/{$mine->id}/read")->assertNotFound();
    expect($mine->fresh()->read_at)->toBeNull();
});

it('keeps one account\'s schools apart: notices, children, roles and the shared props (security tests 7 and 8)', function () {
    $parent = $this->f['parentA'];
    // Akosua is a parent at Bright Future and a teacher at Royal Academy.
    $staff = makeTeacher($this->royal, $this->f['royalOwner'], 'Akosua', 'Mensah');
    joinSchool($parent, $this->royal, SchoolRole::Teacher);
    inSchool($this->royal, fn () => $staff->forceFill(['user_id' => $parent->id])->save());

    $bright = notice($this->bright, $parent, 'Bright Future notice');
    notice($this->royal, $parent, 'Royal Academy notice');

    $this->actingAs($parent)->get(BRIGHT_PORTAL)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('portal.parent', true)->where('portal.teacher', false)
            ->where('schoolNotifications.unread', 1)
            ->where('schoolNotifications.recent.0.title', 'Bright Future notice')
            ->where('authorization.roles', [SchoolRole::Parent->value])
            ->has('children', 2));

    $this->actingAs($parent)->get(ROYAL_PORTAL)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('portal.parent', false)->where('portal.teacher', true)
            ->where('schoolNotifications.unread', 1)
            ->where('schoolNotifications.recent.0.title', 'Royal Academy notice')
            ->where('authorization.roles', [SchoolRole::Teacher->value])
            ->where('children', []));

    // The Bright Future notice and children do not exist at Royal Academy, and the teacher role does not travel.
    $this->actingAs($parent)->post(ROYAL_PORTAL."/notifications/{$bright->id}/read")->assertNotFound();
    $this->actingAs($parent)->get(ROYAL_PORTAL.'/children/'.$this->f['ama']->public_id)->assertNotFound();
    $this->actingAs($parent)->get(BRIGHT_PORTAL.'/teaching')->assertNotFound();
    $this->actingAs($parent)->get(BRIGHT_SCHOOL.'/students')->assertForbidden();
    $this->actingAs($parent)->get(ROYAL_PORTAL.'/teaching')->assertOk();
    expect($bright->fresh()->read_at)->toBeNull()
        ->and($bright->school_id)->toBe($this->bright->id);
});

it('shows subscription alerts to the school\'s own members only', function () {
    $owner = $this->f['owner'];
    inSchool($this->bright, fn () => $owner->notify(new SchoolSubscriptionAlert($this->bright->id, 'trial_ending', 'Trial ending', 'Your trial ends soon.', '/school/subscription')));

    $alert = $owner->notifications()->sole();
    expect($alert->school_id)->toBe($this->bright->id);

    $this->actingAs($owner)->get(BRIGHT_SCHOOL.'/notifications')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/notifications/index')->has('notifications.data', 1));
    joinSchool($owner, $this->royal, SchoolRole::Headteacher);
    $this->actingAs($owner)->get('http://royalacademy.platform.test/school/notifications')
        ->assertInertia(fn (Assert $page) => $page->has('notifications.data', 0));
});
