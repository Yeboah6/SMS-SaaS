<?php

use App\Enums\SchoolRole;
use App\Enums\Sms\SmsBatchStatus;
use App\Enums\Sms\SmsMessageStatus;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Communication\Announcement;
use App\Models\Sms\SmsBatch;
use App\Models\Sms\SmsMessage;
use App\Models\User;
use App\Services\People\GuardianService;
use App\Services\Subscriptions\SmsWalletService;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 13: bulk SMS (sms.send). The browser chooses a category, audiences and classes and writes the text; recipients,
| numbers and cost are worked out on the server at preview and again at confirmation, which must match the preview's
| token. Only the fake adapter is used: no real SMS is sent.
*/

beforeEach(function () {
    $this->f = portalSchools();
    $this->bright = $this->f['bright'];
    $this->royal = $this->f['royal'];
    $this->owner = $this->f['owner'];
    $this->admin = schoolManager($this->bright, SchoolRole::SchoolAdministrator);
    $this->provider = smsProvider();
    schoolSmsOn($this->bright, $this->owner);
    smsCredits($this->bright, 20);
});

function bulkPreview($test, User $user, array $input): array
{
    $response = $test->actingAs($user)->post(BRIGHT_SCHOOL.'/sms/bulk/create', $input)->assertOk();

    return $response->viewData('page')['props']['preview'];
}

function bulkConfirm($test, User $user, array $input)
{
    $token = bulkPreview($test, $user, $input)['token'];

    return $test->actingAs($user)->post(BRIGHT_SCHOOL.'/sms/bulk', $input + ['token' => $token]);
}

it('previews recipients, cost and masked numbers on the server without sending or charging anything', function () {
    // A second guardian with Akosua's number gets no second text; Kwame switched SMS off for announcements.
    inSchool($this->bright, function () {
        $service = app(GuardianService::class);
        $abena = $service->create($this->owner, ['first_name' => 'Abena', 'last_name' => 'Mensah', 'phone' => '024 100 0001'], confirmDuplicate: true);
        $service->link($this->owner, $this->f['kofi'], $abena, ['relationship' => 'mother', 'receives_academic' => true, 'receives_financial' => false]);
    });
    $this->actingAs($this->f['parentB'])->put(BRIGHT_PORTAL.'/account/preferences', ['preferences' => ['announcements' => ['sms' => false]]])->assertSessionHasNoErrors();

    $preview = bulkPreview($this, $this->admin, bulkInput());

    expect($preview['recipients'])->toBe(1)
        ->and($preview['optedOut'])->toBe(1)
        ->and($preview['segments'])->toBe(1)
        ->and($preview['totalCredits'])->toBe(1)
        ->and($preview['balance'])->toBe(20)
        ->and($preview['enoughCredits'])->toBeTrue()
        ->and($preview['problems'])->toBe([])
        ->and($preview['sample'][0]['phone'])->toBe('+233••••••001')
        ->and(json_encode($preview))->not->toContain('241000001')
        ->and(inSchool($this->bright, fn () => SmsBatch::query()->count()))->toBe(0)
        ->and(inSchool($this->bright, fn () => SmsMessage::query()->count()))->toBe(0)
        ->and(smsOutbox()->sent)->toBe([])
        ->and(smsWallet($this->bright)['balance'])->toBe(20);
});

it('queues, charges and completes a confirmed bulk send, and audits it', function () {
    bulkConfirm($this, $this->admin, bulkInput())->assertSessionHasNoErrors()->assertRedirect();

    $batch = inSchool($this->bright, fn () => SmsBatch::query()->sole());
    $messages = smsMessages($this->bright);

    expect($batch->status)->toBe(SmsBatchStatus::Completed)
        ->and($batch->recipient_count)->toBe(2)
        ->and($batch->submitted_count)->toBe(2)
        ->and($batch->created_by)->toBe($this->admin->id)
        ->and($messages)->toHaveCount(2)
        ->and($messages->every(fn ($m) => $m->status === SmsMessageStatus::Submitted && $m->sms_batch_id === $batch->id))->toBeTrue()
        ->and(collect(smsOutbox()->sent)->pluck('to')->sort()->values()->all())->toBe(['+233241000001', '+233241000002'])
        ->and(smsWallet($this->bright)['balance'])->toBe(18);

    $log = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'sms.bulk_confirmed')->sole());
    expect($log->metadata['recipients'])->toBe(2)
        // The audit names the send, not the numbers or the text.
        ->and(json_encode($log->metadata))->not->toContain('241000001')->not->toContain('noon on Friday');

    $this->actingAs($this->admin)->get(BRIGHT_SCHOOL.'/sms/bulk/'.$batch->public_id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/sms/bulk/show')->where('batch.recipients', 2)->where('counts.status.submitted', 2));
});

it('refuses a confirmation whose recipients, text or token do not match the preview, and ignores browser recipient lists', function () {
    $token = bulkPreview($this, $this->admin, bulkInput())['token'];

    // Different text with the old token.
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/sms/bulk', bulkInput(['body' => 'Something else.']) + ['token' => $token])->assertSessionHasErrors('token');
    // A new guardian after the preview changes the recipients.
    guardianOf($this->bright, $this->owner, [$this->f['yaw']], ['first_name' => 'Kojo', 'last_name' => 'Boateng', 'phone' => '0241000009']);
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/sms/bulk', bulkInput() + ['token' => $token])->assertSessionHasErrors('token');
    // A forged token.
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/sms/bulk', bulkInput() + ['token' => str_repeat('a', 64)])->assertSessionHasErrors('token');

    // Numbers, recipients, costs or a school sent by the browser are not read.
    bulkConfirm($this, $this->admin, bulkInput() + [
        'recipients' => ['+233200000000'], 'phones' => ['+233200000000'], 'credits' => 0, 'school_id' => $this->royal->id,
    ])->assertSessionHasNoErrors();

    expect(collect(smsOutbox()->sent)->pluck('to')->all())->not->toContain('+233200000000')
        ->and(smsOutbox()->sent)->toHaveCount(3)
        ->and(inSchool($this->bright, fn () => SmsBatch::query()->count()))->toBe(1)
        ->and(inSchool($this->royal, fn () => SmsBatch::query()->count()))->toBe(0);
});

it('refuses a bulk send without enough credits, while SMS is switched off, or with classes of another school', function () {
    // Two recipients x 5 segments = 10 credits, with 5 in the wallet.
    inPlatform(fn () => app(SmsWalletService::class)->adjust(smsAdmin(), $this->bright, -15, false, 'Test: leave five'));
    $long = bulkInput(['body' => str_repeat('Exam timetable notice. ', 30)]); // 689 GSM characters once trimmed: 5 segments
    $preview = bulkPreview($this, $this->admin, $long);
    expect($preview['segments'])->toBe(5)->and($preview['enoughCredits'])->toBeFalse()
        ->and($preview['problems'])->toBe(['Not enough SMS credits: this send needs 10 and the school has 5.']);
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/sms/bulk', $long + ['token' => $preview['token']])->assertSessionHasErrors('body');

    // A class of Royal Academy is not a class of this school.
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/sms/bulk/create', bulkInput(['targets' => [['class_id' => $this->f['royalClass']->id, 'stream_id' => null]]]))
        ->assertSessionHasErrors('targets.0.class_id');
    // A stream of another class.
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/sms/bulk/create', bulkInput(['targets' => [['class_id' => $this->f['basic2']->id, 'stream_id' => $this->f['streamA']->id]]]))
        ->assertSessionHasErrors('targets.0.stream_id');

    // The school's own SMS switch.
    academicSettings($this->bright, $this->owner, 'notifications', ['sms_enabled' => false, 'parent_channels' => ['in_app', 'email'], 'announcement_channels' => ['in_app']]);
    $preview = bulkPreview($this, $this->admin, bulkInput());
    expect($preview['problems'])->toContain('SMS is switched off in the school\'s notification settings.');
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/sms/bulk', bulkInput() + ['token' => $preview['token']])->assertSessionHasErrors('body');

    expect(inSchool($this->bright, fn () => SmsBatch::query()->count()))->toBe(0)->and(smsOutbox()->sent)->toBe([]);
});

it('targets a class or a stream from the school\'s own records', function () {
    $streamB = bulkPreview($this, $this->admin, bulkInput(['targets' => [['class_id' => $this->f['basic1']->id, 'stream_id' => $this->f['streamB']->id]]]));
    $basic2 = bulkPreview($this, $this->admin, bulkInput(['targets' => [['class_id' => $this->f['basic2']->id, 'stream_id' => null]]]));

    // Basic 1 B is Kofi (Kwame); Basic 2 is Yaw (Akosua).
    expect($streamB['recipients'])->toBe(1)->and($streamB['sample'][0]['phone'])->toEndWith('002')
        ->and($basic2['recipients'])->toBe(1)->and($basic2['sample'][0]['phone'])->toEndWith('001');
});

it('allows one bulk send at a time per school', function () {
    $queue = app('queue');
    Queue::fake();
    bulkConfirm($this, $this->admin, bulkInput())->assertSessionHasNoErrors();
    Queue::swap($queue);

    bulkConfirm($this, $this->admin, bulkInput(['title' => 'Second']))->assertSessionHasErrors('body');
    expect(inSchool($this->bright, fn () => SmsBatch::query()->count()))->toBe(1);
});

it('keeps bulk SMS to members with sms.send, and message texts to them as well', function () {
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->owner, 'Esther', 'Adjei'));

    $this->actingAs($teacher)->get(BRIGHT_SCHOOL.'/sms/bulk/create')->assertForbidden();
    $this->actingAs($teacher)->post(BRIGHT_SCHOOL.'/sms/bulk/create', bulkInput())->assertForbidden();
    $this->actingAs($teacher)->post(BRIGHT_SCHOOL.'/sms/bulk', bulkInput() + ['token' => str_repeat('a', 64)])->assertForbidden();
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL.'/sms')->assertForbidden();
    $this->actingAs($this->f['parentA'])->get(BRIGHT_SCHOOL.'/sms/messages')->assertForbidden();

    bulkConfirm($this, $this->admin, bulkInput())->assertSessionHasNoErrors();

    // A custom role with sms.view only sees the log without the texts, and numbers masked.
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/roles', ['name' => 'SMS Viewer', 'permissions' => ['sms.view']])->assertSessionHasNoErrors();
    $viewer = User::factory()->create();
    joinSchool($viewer, $this->bright, 'SMS Viewer');

    $this->actingAs($viewer)->get(BRIGHT_SCHOOL.'/sms/messages')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/sms/messages')->has('messages.data', 2)->where('messages.data.0.body', null));
    $this->actingAs($viewer)->get(BRIGHT_SCHOOL.'/sms/bulk')->assertForbidden();
    expect($this->actingAs($viewer)->get(BRIGHT_SCHOOL.'/sms/messages')->getContent())->not->toContain('noon on Friday')->not->toContain('241000001');

    $this->actingAs($this->admin)->get(BRIGHT_SCHOOL.'/sms/messages')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('messages.data.0.body', 'School closes at noon on Friday.'));
});

it('keeps each school\'s batches and messages to itself', function () {
    bulkConfirm($this, $this->admin, bulkInput())->assertSessionHasNoErrors();
    $batch = inSchool($this->bright, fn () => SmsBatch::query()->sole());
    $royalAdmin = schoolManager($this->royal, SchoolRole::SchoolAdministrator);

    $this->actingAs($royalAdmin)->get(ROYAL_SCHOOL.'/sms/bulk/'.$batch->public_id)->assertNotFound();
    $this->actingAs($royalAdmin)->get(ROYAL_SCHOOL.'/sms/messages')->assertOk()->assertInertia(fn (Assert $page) => $page->has('messages.data', 0));
    $this->actingAs($royalAdmin)->get(ROYAL_SCHOOL.'/sms')->assertOk()->assertInertia(fn (Assert $page) => $page->where('wallet.balance', 0));
    // Bright's administrator on Royal's address is not a member there.
    $this->actingAs($this->admin)->get(ROYAL_SCHOOL.'/sms')->assertForbidden();
});

it('starts a bulk text from a published announcement for people who manage announcements', function () {
    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/communication/announcements', [
        'title' => 'Sports day', 'body' => 'Sports day is on Friday.', 'category' => 'event', 'is_important' => false,
        'send_email' => false, 'audiences' => ['parents'], 'targets' => [],
    ])->assertSessionHasNoErrors();
    $announcement = inSchool($this->bright, fn () => Announcement::query()->latest('id')->firstOrFail());

    // A draft cannot be used.
    $this->actingAs($this->admin)->get(BRIGHT_SCHOOL.'/sms/bulk/create?announcement='.$announcement->public_id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('input.title', ''));

    $this->actingAs($this->admin)->post(BRIGHT_SCHOOL.'/communication/announcements/'.$announcement->public_id.'/publish')->assertSessionHasNoErrors();
    // Publishing sends no SMS (Phase 13: texts are sent only as a bulk send, with a preview and a confirmation).
    expect(smsMessages($this->bright))->toHaveCount(0);

    $this->actingAs($this->admin)->get(BRIGHT_SCHOOL.'/sms/bulk/create?announcement='.$announcement->public_id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('input.title', 'Sports day')->where('input.body', 'Sports day: Sports day is on Friday.')->where('input.audiences', ['parents']));
    // Only a prefill: nothing is queued until a preview and a confirmation.
    expect(inSchool($this->bright, fn () => SmsBatch::query()->count()))->toBe(0);
});
