<?php

use App\Enums\NotificationCategory;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\User;
use App\Notifications\Platform\PlatformAlert;
use App\Services\Platform\PlatformNotifier;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->host = 'http://admin.platform.test/platform';
    $this->super = makePlatformUser();
    $this->sales = makePlatformUser(PlatformRole::SalesAdministrator);
    $this->payload = ['name' => 'Golden Star School', 'code' => 'GSS-001', 'type' => 'private', 'email' => 'info@goldenstar.test', 'phone' => null, 'country' => 'GH', 'region' => null, 'district' => null, 'slug' => 'goldenstar'];
});

it('notifies platform administrators when a school is registered', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", $this->payload);

    foreach ([$this->super, $this->sales] as $admin) {
        $notification = $admin->fresh()->notifications()->first();

        expect($notification->data['category'])->toBe('school_registration')
            ->and($notification->data['title'])->toBe('New school registered')
            ->and($notification->read_at)->toBeNull();
    }
});

it('never notifies school users or platform users without the permission', function () {
    $schoolUser = User::factory()->create();
    joinSchool($schoolUser, $this->fixture['bright'], SchoolRole::Proprietor);
    $bystander = User::factory()->create();

    $this->actingAs($this->super)->post("{$this->host}/schools", $this->payload);

    expect($schoolUser->fresh()->notifications()->count())->toBe(0)
        ->and($bystander->fresh()->notifications()->count())->toBe(0);
});

it('notifies about suspension and reactivation', function () {
    $url = "{$this->host}/schools/{$this->fixture['bright']->public_id}";
    $this->actingAs($this->super)->post("{$url}/suspend", ['reason' => 'Policy breach confirmed']);
    $this->actingAs($this->super)->post("{$url}/reactivate");

    $titles = $this->super->fresh()->notifications->pluck('data.title')->all();

    expect($titles)->toContain('School suspended', 'School reactivated');
});

it('lists only the signed-in administrator\'s own notifications', function () {
    app(PlatformNotifier::class)->notify(NotificationCategory::System, 'Maintenance tonight', 'Short downtime', null);
    $this->super->fresh()->notifications()->first()->markAsRead();

    $this->actingAs($this->super)->get("{$this->host}/notifications")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('platform/notifications/index')->where('notifications.meta.total', 1)->where('unread', 0)->where('notifications.data.0.read', true));

    $this->actingAs($this->sales)->get("{$this->host}/notifications")->assertInertia(fn (Assert $page) => $page->where('unread', 1)->where('notifications.data.0.read', false));
});

it('marks a notification as read for its owner only', function () {
    app(PlatformNotifier::class)->notify(NotificationCategory::System, 'Hello', 'World', null);
    $mine = $this->super->fresh()->notifications()->first();
    $theirs = $this->sales->fresh()->notifications()->first();

    $this->actingAs($this->super)->post("{$this->host}/notifications/{$theirs->id}/read")->assertNotFound();
    expect($theirs->fresh()->read_at)->toBeNull();

    $this->actingAs($this->super)->post("{$this->host}/notifications/{$mine->id}/read")->assertRedirect();
    expect($mine->fresh()->read_at)->not->toBeNull()->and($theirs->fresh()->read_at)->toBeNull();
});

it('marks everything as read for the current administrator only', function () {
    app(PlatformNotifier::class)->notify(NotificationCategory::System, 'One', 'x', null);
    app(PlatformNotifier::class)->notify(NotificationCategory::System, 'Two', 'x', null);

    $this->actingAs($this->super)->post("{$this->host}/notifications/read-all")->assertRedirect();

    expect($this->super->fresh()->unreadNotifications()->count())->toBe(0)->and($this->sales->fresh()->unreadNotifications()->count())->toBe(2);
});

it('filters by category and read state and rejects unknown values', function () {
    app(PlatformNotifier::class)->notify(NotificationCategory::System, 'System', 'x', null);
    $this->actingAs($this->super)->post("{$this->host}/schools", $this->payload);

    $get = fn (string $q) => $this->actingAs($this->super)->get("{$this->host}/notifications?{$q}");

    $get('category=system')->assertInertia(fn (Assert $p) => $p->where('notifications.meta.total', 1)->where('notifications.data.0.title', 'System'));
    $get('category=school_registration')->assertInertia(fn (Assert $p) => $p->where('notifications.meta.total', 1));
    $get('state=read')->assertInertia(fn (Assert $p) => $p->where('notifications.meta.total', 0));
    $get('category=bogus')->assertSessionHasErrors('category');
});

it('shares the unread count and recent notifications with every platform page', function () {
    app(PlatformNotifier::class)->notify(NotificationCategory::System, 'Hello', 'World', '/platform/schools');

    $this->actingAs($this->super)->get($this->host)->assertInertia(fn (Assert $page) => $page
        ->where('platformNotifications.unread', 1)->where('platformNotifications.recent.0.title', 'Hello'));
});

it('does not send notifications that the platform settings have switched off', function () {
    $this->actingAs($this->super)->put("{$this->host}/settings", settingsPayload(['notifications_school_registration' => false]));

    $this->actingAs($this->super)->post("{$this->host}/schools", $this->payload);

    expect($this->super->fresh()->notifications()->count())->toBe(0);
});

it('keeps notifications out of school contexts', function () {
    app(PlatformNotifier::class)->notify(NotificationCategory::System, 'Hello', 'World', null);
    $user = makePlatformUser(PlatformRole::SalesAdministrator);
    joinSchool($user, $this->fixture['bright'], SchoolRole::Headteacher);

    $this->actingAs($user)->get('http://brightfuture.platform.test/school')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('platformNotifications', null));
    $this->actingAs($user)->get('http://brightfuture.platform.test/platform/notifications')->assertNotFound();
});

it('stores only known notification payload fields', function () {
    app(PlatformNotifier::class)->notify(NotificationCategory::Support, 'Ticket', 'Body', '/platform/support');

    $data = $this->super->fresh()->notifications()->first()->data;

    expect(array_keys($data))->toEqualCanonicalizing(['category', 'title', 'body', 'url'])
        ->and($this->super->fresh()->notifications()->first()->type)->toBe(PlatformAlert::class);
});
