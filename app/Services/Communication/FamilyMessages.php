<?php

namespace App\Services\Communication;

use App\Enums\Academic\AttendanceStatus;
use App\Enums\Communication\CommunicationChannel;
use App\Enums\Communication\MessageCategory;
use App\Enums\Communication\TemplateKey;
use App\Enums\Finance\FeePaymentSource;
use App\Enums\Permission;
use App\Enums\Sms\SmsRecipientType;
use App\Models\Attendance\AttendanceSession;
use App\Models\Attendance\StudentAttendance;
use App\Models\Examinations\ResultPublication;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\People\Guardian;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\Sms\Data\SmsDraft;
use App\Services\Sms\SmsDispatcher;
use App\Services\Sms\SmsUnavailable;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Phase 12. The messages the school's own work sends to families: payment confirmations, absence alerts, admission
 * notices, published results and fee reminders. Each goes through SchoolNotifier, so the school's channel settings,
 * each person's preferences, the delivery log and duplicate protection apply. Recipients are only guardian accounts
 * linked to the student (with the matching receives_academic or receives_financial flag) and the student's own
 * account. The wording comes from the school's templates (CommunicationTemplates).
 *
 * Phase 13: guardians WITHOUT a portal account are reached by SMS, at the number on their guardian record, when the
 * school sends that kind of message to parents by SMS (Settings → Notifications) and the school can send SMS. The same
 * link flags apply, and the same dedupe key keeps each message to one text per number.
 */
class FamilyMessages
{
    use AuthorizesActions;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolNotifier $notifier,
        private readonly CommunicationTemplates $templates,
        private readonly PortalRecipients $recipients,
        private readonly AuditLogger $audit,
        private readonly NotificationPreferences $preferences,
        private readonly SmsDispatcher $sms,
    ) {}

    /**
     * Runs $send after the surrounding transaction commits, in the current school. A messaging failure is reported and
     * never fails or undoes the work that triggered it (the payment, register or admission stands).
     */
    public function afterCommit(Closure $send): void
    {
        $school = $this->context->schoolOrFail();

        DB::afterCommit(function () use ($school, $send) {
            try {
                $this->context->runAs($school, $send);
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /** A confirmed fee payment (counter or online; not book sales, which have their own receipt). */
    public function paymentReceived(FeePayment $payment): void
    {
        if ($payment->source === FeePaymentSource::Sale) {
            return;
        }

        $student = Student::query()->find($payment->student_id);

        if ($student === null) {
            return;
        }

        $values = [
            'student_name' => $student->full_name,
            'amount' => $payment->currency.' '.number_format((float) $payment->amount, 2),
            'receipt_number' => $payment->receipt_number,
            'payment_date' => $payment->payment_date->format('j F Y'),
        ];

        $this->toGuardians($student, 'receives_financial', TemplateKey::PaymentConfirmation, MessageCategory::Payments, 'fees.payment_received', $values,
            "/portal/children/{$student->public_id}?tab=fees", 'payment:'.$payment->getKey(), $payment, 'See the receipt');
    }

    /** Absence alerts for one register, when the school has attendance alerts switched on (NotificationPreferences). */
    public function absences(AttendanceSession $session): void
    {
        $absent = StudentAttendance::query()->where('attendance_session_id', $session->getKey())
            ->where('status', AttendanceStatus::Absent->value)->pluck('student_id');

        if ($absent->isEmpty()) {
            return;
        }

        $session->loadMissing(['schoolClass:id,name', 'stream:id,name']);
        $class = trim($session->schoolClass?->name.' '.($session->stream?->name ?? ''));
        $date = CarbonImmutable::parse($session->session_date)->format('j F Y');
        $students = Student::query()->whereIn('id', $absent)->get();
        $guardians = $this->recipients->guardiansByStudent($students->modelKeys(), 'receives_academic');
        $offline = $this->guardiansWithoutAccounts($students->modelKeys(), 'receives_academic', MessageCategory::Attendance);

        foreach ($students as $student) {
            $values = ['student_name' => $student->full_name, 'date' => $date, 'status' => AttendanceStatus::Absent->label(), 'class_name' => $class];
            $key = "absence:{$session->getKey()}:{$student->getKey()}";

            if (isset($guardians[$student->getKey()])) {
                $this->deliver($guardians[$student->getKey()], TemplateKey::AttendanceAlert, MessageCategory::Attendance, 'attendance.absent',
                    $values, "/portal/children/{$student->public_id}?tab=attendance", $key, $session, 'parent');
            }

            $this->text($offline[$student->getKey()] ?? [], TemplateKey::AttendanceAlert, MessageCategory::Attendance, 'attendance.absent', $values, $key, $session);
        }
    }

    /** A new admission, to guardians who already have portal accounts (for example for a sibling). */
    public function admitted(Student $student, StudentEnrolment $enrolment): void
    {
        $enrolment->loadMissing(['schoolClass:id,name', 'stream:id,name']);

        $this->toGuardians($student, 'receives_academic', TemplateKey::StudentAdmission, MessageCategory::Academic, 'students.admitted',
            ['student_name' => $student->full_name, 'class_name' => trim($enrolment->schoolClass?->name.' '.($enrolment->stream?->name ?? ''))],
            "/portal/children/{$student->public_id}", 'admission:'.$enrolment->getKey(), $enrolment);
    }

    /** Published results of one publication, to each student's guardians and the student. Run from a queued job. */
    public function resultsPublished(ResultPublication $publication): void
    {
        $publication->loadMissing('examination:id,name');
        $students = Student::query()->whereIn('id', $publication->results()->distinct()->pluck('student_id'))->get();
        $guardians = $this->recipients->guardiansByStudent($students->modelKeys(), 'receives_academic');
        $accounts = $this->recipients->studentAccounts($students);
        $offline = $this->guardiansWithoutAccounts($students->modelKeys(), 'receives_academic', MessageCategory::Academic);

        foreach ($students as $student) {
            $values = ['student_name' => $student->full_name, 'examination' => (string) $publication->examination?->name];
            $key = "results:{$publication->getKey()}:{$student->getKey()}";

            if (isset($guardians[$student->getKey()])) {
                $this->deliver($guardians[$student->getKey()], TemplateKey::ResultPublication, MessageCategory::Academic, 'results.published', $values,
                    "/portal/children/{$student->public_id}?tab=results", $key, $publication, 'parent', 'See the results');
            }

            $this->text($offline[$student->getKey()] ?? [], TemplateKey::ResultPublication, MessageCategory::Academic, 'results.published', $values, $key, $publication);

            $own = $student->user_id ? $accounts->get((int) $student->user_id) : null;

            if ($own !== null) {
                $this->send($own, TemplateKey::ResultPublication, MessageCategory::Academic, 'results.published', $values, '/portal/my?tab=results', $key, $publication, 'student', 'See the results');
            }
        }
    }

    /**
     * A fee reminder sent by finance staff (finance.invoices.manage) to the guardians who receive financial messages.
     * At most one reminder per student per day.
     *
     * @return array{in_app: int, email: int, sms: int, skipped: int, duplicates: int, sms_unavailable: int}
     */
    public function feeReminder(User $actor, Student $student): array
    {
        $this->authorize($actor, Permission::FinanceInvoicesManage, 'You do not have permission to send fee reminders.');

        $open = FeeInvoice::query()->where('student_id', $student->getKey())->open()->orderBy('due_date')->get(['id', 'total', 'amount_paid', 'currency', 'due_date', 'status']);

        if ($open->isEmpty()) {
            throw ValidationException::withMessages(['reminder' => "{$student->full_name} has no unpaid invoices."]);
        }

        $guardians = $this->recipients->guardians($student, 'receives_financial');
        $offline = $this->guardiansWithoutAccounts([$student->getKey()], 'receives_financial', MessageCategory::Fees)[$student->getKey()] ?? [];

        if ($guardians->isEmpty() && $offline === []) {
            throw ValidationException::withMessages(['reminder' => 'No guardian of this student can receive financial messages: none has a portal account, and none can be reached by SMS.']);
        }

        $currency = $open->first()->currency;
        $balance = $open->reduce(fn (float $t, FeeInvoice $i) => $t + (float) $i->balance()->amount(), 0.0);
        $values = [
            'student_name' => $student->full_name,
            'balance' => $currency.' '.number_format($balance, 2),
            'invoice_count' => (string) $open->count(),
            'due_date' => $open->first()->due_date->format('j F Y'),
        ];

        $key = 'fee-reminder:'.$student->getKey().':'.now()->toDateString();
        $counts = $guardians->isEmpty()
            ? ['in_app' => 0, 'email' => 0, 'sms' => 0, 'skipped' => 0, 'duplicates' => 0, 'sms_unavailable' => 0]
            : $this->deliver($guardians, TemplateKey::FeeReminder, MessageCategory::Fees, 'fees.reminder', $values,
                "/portal/children/{$student->public_id}?tab=fees", $key, $student, 'parent', 'See the fees');
        $counts['sms'] += $this->text($offline, TemplateKey::FeeReminder, MessageCategory::Fees, 'fees.reminder', $values, $key, $student, $actor);

        $this->audit->record('fees.reminder_sent', $student, ['in_app' => $counts['in_app'], 'email' => $counts['email'], 'sms' => $counts['sms'], 'duplicates' => $counts['duplicates']], actor: $actor);

        return $counts;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function toGuardians(Student $student, string $flag, TemplateKey $template, MessageCategory $category, string $event, array $values, string $url, string $dedupe, ?Model $source, ?string $action = null): void
    {
        $guardians = $this->recipients->guardians($student, $flag);

        if ($guardians->isNotEmpty()) {
            $this->deliver($guardians, $template, $category, $event, $values, $url, $dedupe, $source, 'parent', $action);
        }

        $this->text($this->guardiansWithoutAccounts([$student->getKey()], $flag, $category)[$student->getKey()] ?? [], $template, $category, $event, $values, $dedupe, $source);
    }

    /**
     * Phase 13. Guardians without a portal account who receive this kind of message, per student, when the school sends
     * $category to parents by SMS and can send SMS now. Empty otherwise (one query when SMS is used, none when not).
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, array<int, Guardian>> student id => guardians
     */
    private function guardiansWithoutAccounts(array $studentIds, string $flag, MessageCategory $category): array
    {
        if ($studentIds === [] || ! in_array(CommunicationChannel::Sms, $this->preferences->schoolChannels($category, 'parent'), true)
            || $this->sms->unavailableReason() !== null) {
            return [];
        }

        $map = [];
        Guardian::query()->whereNull('guardians.user_id')
            ->join('guardian_student', 'guardian_student.guardian_id', '=', 'guardians.id')
            ->whereIn('guardian_student.student_id', $studentIds)
            ->where('guardian_student.'.$flag, true)
            ->get(['guardians.id', 'guardians.first_name', 'guardians.middle_name', 'guardians.last_name', 'guardians.phone', 'guardians.alternative_phone', 'guardian_student.student_id'])
            ->each(function (Guardian $g) use (&$map): void {
                $map[(int) $g->getAttribute('student_id')][$g->getKey()] = $g;
            });

        return $map;
    }

    /**
     * Phase 13. Texts each guardian the template, shortened to one automatic SMS. Returns how many were queued.
     *
     * @param  array<int, Guardian>  $guardians
     * @param  array<string, string>  $values
     */
    private function text(array $guardians, TemplateKey $template, MessageCategory $category, string $event, array $values, string $dedupe, ?Model $source, ?User $actor = null): int
    {
        $school = $this->context->schoolOrFail();
        $queued = 0;

        foreach ($guardians as $guardian) {
            $text = $this->templates->render($template, $values + ['school_name' => $school->name, 'recipient_name' => $guardian->full_name]);

            try {
                $queued += $this->sms->queue(new SmsDraft(
                    phone: $guardian->phone ?: $guardian->alternative_phone,
                    recipientType: SmsRecipientType::Guardian,
                    recipientId: $guardian->getKey(),
                    recipientName: $guardian->full_name,
                    category: $category,
                    event: $event,
                    body: $this->sms->automaticText($text['subject'], $text['body']),
                    dedupeKey: $dedupe,
                    source: $source,
                    createdBy: $actor,
                )) ? 1 : 0;
            } catch (SmsUnavailable) {
                // No usable number on the record: nothing to send.
            }
        }

        return $queued;
    }

    /**
     * @param  array<string, string>  $values
     */
    private function send(User $user, TemplateKey $template, MessageCategory $category, string $event, array $values, string $url, string $dedupe, ?Model $source, string $audience, ?string $action = null): void
    {
        $this->deliver([$user], $template, $category, $event, $values, $url, $dedupe, $source, $audience, $action);
    }

    /**
     * @param  iterable<User>  $users
     * @param  array<string, string>  $values
     * @return array{in_app: int, email: int, sms: int, skipped: int, duplicates: int, sms_unavailable: int}
     */
    private function deliver(iterable $users, TemplateKey $template, MessageCategory $category, string $event, array $values, string $url, string $dedupe, ?Model $source, string $audience, ?string $action = null): array
    {
        $school = $this->context->schoolOrFail();
        $message = new OutgoingMessage($category, $event, $url, $action, $dedupe, $source, $audience);

        return $this->notifier->send($message, $users, fn (User $user) => $this->templates->render($template, $values + ['school_name' => $school->name, 'recipient_name' => $user->name]));
    }
}
