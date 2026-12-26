<?php

use App\Enums\Communication\AnnouncementStatus;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Communication\Announcement;
use App\Models\Communication\AnnouncementRecipient;
use App\Models\Communication\NotificationDelivery;
use App\Services\Academic\TeachingAssignmentService;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 12 announcements: written, previewed, published, scheduled and archived by members with the announcement
| permissions; the audience (groups, classes, streams) is resolved on the server from the school's own records, and only
| the chosen recipients can read an announcement, in their own school.
*/

beforeEach(function () {
    $this->f = portalSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->admin = schoolManager($this->bright, SchoolRole::SchoolAdministrator);
    $this->staff = makeTeacher($this->bright, $this->owner, 'Esther', 'Adjei');
    $this->teacher = teacherAccount($this->bright, $this->staff);
    $math = subjectFor($this->bright, $this->owner, [$this->f['basic1']], 'Mathematics', 'MATH');
    inSchool($this->bright, fn () => app(TeachingAssignmentService::class)->assign($this->owner, $this->staff, $this->f['basic1'], $this->f['streamA'], $math));
});

function announcementPayload(array $overrides = []): array
{
    return $overrides + [
        'title' => 'Sports day', 'body' => "Sports day is on Friday.\nWear house colours.", 'category' => 'event',
        'is_important' => false, 'send_email' => false, 'audiences' => ['parents'], 'targets' => [],
    ];
}

function draftAnnouncement($test, array $overrides = []): Announcement
{
    $test->actingAs($test->admin)->post(BRIGHT_SCHOOL.'/communication/announcements', announcementPayload($overrides))->assertSessionHasNoErrors()->assertRedirect();

    return inSchool($test->bright, fn () => Announcement::query()->latest('id')->firstOrFail());
}

it('writes, previews, publishes and archives an announcement for the chosen class stream only, with an audit trail', function () {
    $announcement = draftAnnouncement($this, ['audiences' => ['parents', 'teachers'], 'targets' => [['class_id' => $this->f['basic1']->id, 'stream_id' => $this->f['streamA']->id]]]);
    expect($announcement->status)->toBe(AnnouncementStatus::Draft);

    $this->actingAs($this->admin)->put(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}", announcementPayload([
        'title' => 'Sports day moved', 'audiences' => ['parents', 'teachers'], 'targets' => [['class_id' => $this->f['basic1']->id, 'stream_id' => $this->f['streamA']->id]],
    ]))->assertSessionHasNoErrors();

    // Before publishing, the preview counts who would receive it: Akosua (Ama is in Basic 1 A) and Esther (teaches there).
    $this->actingAs($this->admin)->get(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('preview.total', 2)->where('preview.parent', 1)->where('preview.teacher', 1)->where('can.publish', true));
    // Drafts are visible to nobody.
    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/announcements/'.$announcement->public_id)->assertNotFound();

    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}/publish")->assertSessionHasNoErrors();

    $recipients = inSchool($this->bright, fn () => AnnouncementRecipient::query()->where('announcement_id', $announcement->id)->pluck('audience', 'user_id')->all());
    expect($recipients)->toBe([$this->f['parentA']->id => 'parent', $this->teacher->id => 'teacher']);

    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/announcements')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('announcements.data', 1)->where('announcements.data.0.title', 'Sports day moved')->where('announcements.data.0.read', false));
    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/announcements/'.$announcement->public_id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('announcement.body', "Sports day is on Friday.\nWear house colours.")->where('announcement.read', true));
    // Kwame's child is in Basic 1 B: not a recipient, so not found.
    $this->actingAs($this->f['parentB'])->get(BRIGHT_PORTAL.'/announcements/'.$announcement->public_id)->assertNotFound();
    $this->actingAs($this->f['parentB'])->get(BRIGHT_PORTAL.'/announcements')->assertInertia(fn (Assert $page) => $page->has('announcements.data', 0));

    // In-app notices were sent to the two recipients; no email was asked for.
    expect($this->f['parentA']->notifications()->where('data->category', 'announcements')->count())->toBe(1)
        ->and($this->f['parentB']->notifications()->count())->toBe(0)
        ->and(inSchool($this->bright, fn () => NotificationDelivery::query()->where('channel', 'email')->count()))->toBe(0);

    // Published announcements can no longer be edited; archiving hides them from recipients.
    $this->actingAs($this->admin)->put(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}", announcementPayload())->assertSessionHasErrors('title');
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}/archive")->assertSessionHasNoErrors();
    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/announcements/'.$announcement->public_id)->assertNotFound();

    $actions = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('auditable_type', $announcement->getMorphClass())->where('auditable_id', $announcement->id)->orderBy('id')->pluck('action')->all());
    expect($actions)->toBe(['announcement.created', 'announcement.updated', 'announcement.published', 'announcement.archived']);
});

it('validates the audience on the server, whatever the browser sends (security test 12)', function () {
    $basic1 = $this->f['basic1']->id;

    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/communication/announcements', announcementPayload(['targets' => [['class_id' => $this->f['royalClass']->id]]]))
        ->assertSessionHasErrors('targets.0.class_id');
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/communication/announcements', announcementPayload(['targets' => [['class_id' => $this->f['basic2']->id, 'stream_id' => $this->f['streamA']->id]]]))
        ->assertSessionHasErrors('targets.0.stream_id');
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/communication/announcements', announcementPayload(['audiences' => ['everybody_in_town']]))
        ->assertSessionHasErrors('audiences.0');
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/communication/announcements', announcementPayload(['audiences' => ['staff'], 'targets' => [['class_id' => $basic1]]]))
        ->assertSessionHasErrors('targets');
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/communication/announcements', announcementPayload(['audiences' => []]))
        ->assertSessionHasErrors('audiences');

    // A school id in the request is ignored: the announcement belongs to the school of the request.
    $announcement = draftAnnouncement($this, ['audiences' => ['staff'], 'school_id' => $this->f['royal']->id]);
    expect($announcement->school_id)->toBe($this->bright->id);

    // A staff-only announcement never reaches parents or students, by list or by URL.
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}/publish")->assertSessionHasNoErrors();
    $student = studentAccount($this->bright, $this->f['kofi']);
    $this->actingAs($this->teacher)->get(BRIGHT_PORTAL.'/announcements/'.$announcement->public_id)->assertOk();
    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/announcements/'.$announcement->public_id)->assertNotFound();
    $this->actingAs($student)->get(BRIGHT_PORTAL.'/announcements/'.$announcement->public_id)->assertNotFound();

    // Members without the announcement permissions cannot write, publish or archive.
    $this->actingAs($this->teacher)->post(BRIGHT_SCHOOL.'/communication/announcements', announcementPayload())->assertForbidden();
    $this->actingAs($this->f['parentA'])->post(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}/archive")->assertForbidden();
    $this->actingAs(schoolManager($this->bright, SchoolRole::Accountant))->get(BRIGHT_SCHOOL.'/communication/announcements')->assertForbidden();
});

it('keeps announcements inside their own school (security test 7)', function () {
    $announcement = draftAnnouncement($this, ['audiences' => ['everyone']]);
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}/publish")->assertSessionHasNoErrors();
    $royalAdmin = schoolManager($this->f['royal'], SchoolRole::SchoolAdministrator);
    $royal = 'http://royalacademy.platform.test/school';

    $this->actingAs($royalAdmin)->get("{$royal}/communication/announcements/{$announcement->public_id}")->assertNotFound();
    $this->actingAs($royalAdmin)->post("{$royal}/communication/announcements/{$announcement->public_id}/archive")->assertNotFound();
    $this->actingAs($royalAdmin)->get("{$royal}/announcements/{$announcement->public_id}")->assertNotFound();
    $this->actingAs($royalAdmin)->get("{$royal}/communication/announcements")->assertInertia(fn (Assert $page) => $page->has('announcements.data', 0));
    expect($royalAdmin->notifications()->count())->toBe(0)
        ->and(inSchool($this->bright, fn () => AnnouncementRecipient::query()->where('user_id', $royalAdmin->id)->exists()))->toBeFalse();
});

it('publishes a scheduled announcement once, when its time comes', function () {
    $announcement = draftAnnouncement($this);

    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}/schedule", ['publish_at' => '2027-01-15 08:00'])
        ->assertSessionHasErrors('publish_at');
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}/schedule", ['publish_at' => '2027-01-15 12:00'])
        ->assertSessionHasNoErrors();
    expect(inSchool($this->bright, fn () => $announcement->fresh()->status))->toBe(AnnouncementStatus::Scheduled);

    Artisan::call('announcements:publish-due');
    expect(inSchool($this->bright, fn () => $announcement->fresh()->status))->toBe(AnnouncementStatus::Scheduled)
        ->and($this->f['parentA']->notifications()->count())->toBe(0);

    $this->travelTo(now()->setTime(12, 1));
    Artisan::call('announcements:publish-due');
    Artisan::call('announcements:publish-due');

    $fresh = inSchool($this->bright, fn () => $announcement->fresh());
    expect($fresh->status)->toBe(AnnouncementStatus::Published)
        ->and($fresh->published_by)->toBe($this->admin->id)
        ->and(inSchool($this->bright, fn () => AnnouncementRecipient::query()->where('announcement_id', $announcement->id)->count()))->toBe(2)
        ->and($this->f['parentA']->notifications()->count())->toBe(1)
        ->and($this->f['parentB']->notifications()->count())->toBe(1);
});
