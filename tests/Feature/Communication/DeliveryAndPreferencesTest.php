<?php

use App\Enums\Communication\DeliveryStatus;
use App\Enums\Communication\MessageCategory;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Communication\CommunicationTemplate;
use App\Models\Communication\NotificationDelivery;
use App\Services\Attendance\StudentAttendanceService;
use App\Services\Communication\OutgoingMessage;
use App\Services\Communication\SchoolNotifier;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

/*
| Phase 12 delivery: in-app notices are stored at once; email goes through the queue, is sent inside the school it was
| written in and counts as sent only after the mail transport accepted it. Member preferences apply, except for the
| mandatory channels. Templates are plain text with known placeholders only. These tests use Laravel's array mail
| transport and a failing test transport: they show the application's behaviour, not delivery by a real mail server.
*/

beforeEach(function () {
    $this->f = portalSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
});

/** Queues one account email (always on) for the parent and returns the queued job as a worker would receive it. */
function queuedEmail($test): SendQueuedNotifications
{
    Queue::fake();
    inSchool($test->bright, fn () => app(SchoolNotifier::class)->send(
        new OutgoingMessage(MessageCategory::Account, 'test.email', url: '/portal', dedupeKey: 'test-email'),
        [$test->f['parentA']],
        fn () => ['subject' => 'Your account', 'body' => "First line\nSecond line"],
    ));

    return unserialize(serialize(Queue::pushed(SendQueuedNotifications::class)->sole()));
}

/** Runs a queued notification job through its middleware, the way the queue worker does, from another school's context. */
function runOnWorker($test, SendQueuedNotifications $job): void
{
    inSchool($test->f['royal'], fn () => (new Pipeline(app()))->send($job)->through($job->middleware)
        ->then(fn (SendQueuedNotifications $job) => $job->handle(app(ChannelManager::class))));
}

it('sends queued email inside the school it was written in and records it as sent only after the mailer accepted it (security test 9)', function () {
    $job = queuedEmail($this);
    $delivery = inSchool($this->bright, fn () => NotificationDelivery::query()->where('channel', 'email')->sole());
    expect($delivery->status)->toBe(DeliveryStatus::Queued)->and($delivery->sent_at)->toBeNull();

    $schoolWhenSent = null;
    Event::listen(NotificationSent::class, function () use (&$schoolWhenSent) {
        $schoolWhenSent = app(SchoolContext::class)->id();
    });

    runOnWorker($this, $job);

    $delivery = inSchool($this->bright, fn () => $delivery->fresh());
    $messages = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    expect($schoolWhenSent)->toBe($this->bright->id)
        ->and($delivery->status)->toBe(DeliveryStatus::Sent)
        ->and($delivery->sent_at)->not->toBeNull()
        ->and($delivery->attempts)->toBe(1)
        ->and($messages)->toHaveCount(1)
        ->and($messages->first()->getOriginalMessage()->getSubject())->toBe('Your account')
        ->and($messages->first()->getEnvelope()->getRecipients()[0]->getAddress())->toBe('akosua@example.test')
        // The worker's own context is untouched afterwards.
        ->and(app(SchoolContext::class)->hasSchool())->toBeFalse();
});

it('never records a failed email as sent', function () {
    Mail::extend('failing', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('Connection refused by the mail server.');
        }

        public function __toString(): string
        {
            return 'failing://';
        }
    });
    config(['mail.mailers.failing' => ['transport' => 'failing'], 'mail.default' => 'failing']);
    $job = queuedEmail($this);

    expect(fn () => runOnWorker($this, $job))->toThrow(TransportException::class);
    $delivery = inSchool($this->bright, fn () => NotificationDelivery::query()->where('channel', 'email')->sole());
    // While the queue may still retry, the attempt is counted and the delivery stays queued, never sent.
    expect($delivery->status)->toBe(DeliveryStatus::Queued)
        ->and($delivery->attempts)->toBe(1)
        ->and($delivery->error)->toContain('Connection refused');

    // When the queue gives up, the delivery is failed.
    $job->failed(new TransportException('Connection refused by the mail server.'));
    $delivery = inSchool($this->bright, fn () => $delivery->fresh());
    expect($delivery->status)->toBe(DeliveryStatus::Failed)
        ->and($delivery->sent_at)->toBeNull()
        ->and($delivery->failed_at)->not->toBeNull();

    $this->actingAs(schoolManager($this->bright, SchoolRole::SchoolAdministrator))->get(BRIGHT_SCHOOL.'/communication/deliveries?status=failed')->assertOk()
        ->assertInertia(fn ($page) => $page->where('deliveries.data.0.status', 'failed')->where('deliveries.data.0.sentAt', null)->where('counts.failed', 1)->where('counts.sent', 1));
});

it('sends each message once per person and channel, however often the event repeats', function () {
    $send = fn () => inSchool($this->bright, fn () => app(SchoolNotifier::class)->send(
        new OutgoingMessage(MessageCategory::Account, 'test.once', dedupeKey: 'once-only'),
        [$this->f['parentA'], $this->f['parentA']],
        fn () => ['subject' => 'Once', 'body' => 'Only once'],
    ));

    expect($send())->toMatchArray(['in_app' => 1, 'email' => 1, 'duplicates' => 0])
        ->and($send())->toMatchArray(['in_app' => 0, 'email' => 0, 'duplicates' => 2])
        ->and($this->f['parentA']->notifications()->count())->toBe(1)
        ->and(inSchool($this->bright, fn () => NotificationDelivery::query()->where('dedupe_key', 'once-only')->count()))->toBe(2);
});

it('applies member preferences but never lets a mandatory channel be switched off', function () {
    $parent = $this->f['parentA'];

    $this->actingAs($parent)->put(BRIGHT_PORTAL.'/account/preferences', ['preferences' => ['payments' => ['in_app' => false]]])->assertSessionHasErrors('preferences');
    $this->actingAs($parent)->put(BRIGHT_PORTAL.'/account/preferences', ['preferences' => ['account' => ['email' => false]]])->assertSessionHasErrors('preferences');
    $this->actingAs($this->f['parentB'])->put(BRIGHT_PORTAL.'/account/preferences', ['preferences' => ['payments' => ['email' => false]]])->assertSessionHasNoErrors();
    $this->actingAs($parent)->put(BRIGHT_PORTAL.'/account/preferences', ['preferences' => ['fees' => ['email' => false], 'payments' => ['email' => false]]])->assertSessionHasNoErrors();
    // A student does not receive fee messages, so cannot set preferences for them.
    $student = studentAccount($this->bright, $this->f['kofi']);
    $this->actingAs($student)->put(BRIGHT_PORTAL.'/account/preferences', ['preferences' => ['fees' => ['email' => false]]])->assertSessionHasErrors('preferences');

    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][2]);
    $payment = payFees($this->bright, $this->owner, $this->f['ama'], '100.00');

    // Payment confirmations always reach the app; the email was switched off.
    $channels = inSchool($this->bright, fn () => NotificationDelivery::query()->where('user_id', $parent->id)->where('dedupe_key', 'payment:'.$payment->id)->pluck('channel')->map->value->all());
    expect($channels)->toBe(['in_app']);

    $log = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'communication.preferences_updated')->where('user_id', $parent->id)->sole());
    expect($log->metadata['changes'])->not->toBeEmpty();
});

it('sends fee reminders to the guardians who receive financial messages, once a day, with an audit entry', function () {
    $accountant = schoolManager($this->bright, SchoolRole::Accountant);
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->owner));
    $ama = $this->f['ama']->public_id;

    // Nothing owed yet: no reminder.
    $this->actingAs($accountant)->post(BRIGHT_SCHOOL."/finance/accounts/{$ama}/remind")->assertSessionHasErrors();

    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][2]);

    $this->actingAs($teacher)->post(BRIGHT_SCHOOL."/finance/accounts/{$ama}/remind")->assertForbidden();
    $this->actingAs($accountant)->post(BRIGHT_SCHOOL."/finance/accounts/{$ama}/remind")->assertSessionHasNoErrors()
        ->assertSessionHas('success', 'Reminder sent: 1 in the app, 1 email(s) queued.');
    $this->actingAs($accountant)->post(BRIGHT_SCHOOL."/finance/accounts/{$ama}/remind")->assertSessionHasNoErrors();

    $notice = $this->f['parentA']->notifications()->where('data->category', 'fees')->sole();
    expect($notice->data['body'])->toContain('Ama Mensah')->toContain('500.00')
        ->and($this->f['parentB']->notifications()->count())->toBe(0);

    $logs = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'fees.reminder_sent')->orderBy('id')->get());
    expect($logs)->toHaveCount(2)
        ->and($logs[0]->metadata)->toMatchArray(['in_app' => 1, 'email' => 1])
        ->and($logs[1]->metadata)->toMatchArray(['in_app' => 0, 'duplicates' => 2]);
});

it('alerts guardians of absences only when the school turns attendance alerts on', function () {
    $class = $this->f['basic1'];
    $stream = $this->f['streamA'];
    $record = fn (string $date) => inSchool($this->bright, fn () => app(StudentAttendanceService::class)->record($this->owner, $class, $stream, $date, [$this->f['ama']->id => ['status' => 'absent']]));

    $record('2027-01-13');
    expect($this->f['parentA']->notifications()->count())->toBe(0);

    academicSettings($this->bright, $this->owner, 'attendance', ['opening_time' => '07:30', 'closing_time' => '15:00', 'notifications_enabled' => true]);
    academicSettings($this->bright, $this->owner, 'notifications', ['attendance_alerts_enabled' => true, 'attendance_alert_channels' => ['in_app']]);
    $record('2027-01-14');

    $notice = $this->f['parentA']->notifications()->sole();
    expect($notice->data['category'])->toBe('attendance')
        ->and($notice->data['body'])->toContain('Ama Mensah')
        ->and($this->f['parentB']->notifications()->count())->toBe(0)
        ->and(inSchool($this->bright, fn () => NotificationDelivery::query()->where('channel', 'email')->where('category', 'attendance')->count()))->toBe(0);
});

it('keeps message templates to plain text with known placeholders, per school, with an audit entry', function () {
    $admin = schoolManager($this->bright, SchoolRole::SchoolAdministrator);
    $url = BRIGHT_SCHOOL.'/communication/templates/fee_reminder';
    $subject = 'Fees for {{ student_name }}';

    foreach (['<script>alert(1)</script>', '{!! $secret !!}', '@php echo 1; @endphp', 'Hello {{ password }}', 'Hello {{ App::make() }}'] as $body) {
        $this->actingAs($admin)->put($url, ['subject' => $subject, 'body' => $body])->assertSessionHasErrors();
    }

    $this->actingAs($admin)->put($url, ['subject' => $subject, 'body' => '{{ student_name }} owes {{ balance }} at {{ school_name }}. Please pay soon.'])->assertSessionHasNoErrors();
    $this->actingAs(teacherAccount($this->bright, makeTeacher($this->bright, $this->owner)))->get($url.'/edit')->assertForbidden();

    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][2]);
    $this->actingAs(schoolManager($this->bright, SchoolRole::Accountant))->post(BRIGHT_SCHOOL.'/finance/accounts/'.$this->f['ama']->public_id.'/remind')->assertSessionHasNoErrors();

    $notice = $this->f['parentA']->notifications()->sole();
    expect($notice->data['title'])->toBe('Fees for Ama Mensah')
        ->and($notice->data['body'])->toBe('Ama Mensah owes GHS 500.00 at Bright Future Academy. Please pay soon.');

    // Royal Academy still uses the standard wording; Bright Future can go back to it.
    expect(inSchool($this->f['royal'], fn () => CommunicationTemplate::query()->count()))->toBe(0);
    $this->actingAs($admin)->delete($url)->assertSessionHasNoErrors();
    expect(inSchool($this->bright, fn () => CommunicationTemplate::query()->count()))->toBe(0)
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->whereIn('action', ['communication.template_updated', 'communication.template_reset'])->orderBy('id')->pluck('action')->all()))
        ->toBe(['communication.template_updated', 'communication.template_reset']);
});
