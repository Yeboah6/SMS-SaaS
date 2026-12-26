<?php

namespace App\Services\Communication;

use App\Enums\Academic\AttendanceStatus;
use App\Enums\Communication\MessageCategory;
use App\Enums\Communication\TemplateKey;
use App\Enums\Finance\FeePaymentSource;
use App\Enums\Permission;
use App\Models\Attendance\AttendanceSession;
use App\Models\Attendance\StudentAttendance;
use App\Models\Examinations\ResultPublication;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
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

        foreach ($students as $student) {
            if (isset($guardians[$student->getKey()])) {
                $this->deliver($guardians[$student->getKey()], TemplateKey::AttendanceAlert, MessageCategory::Attendance, 'attendance.absent',
                    ['student_name' => $student->full_name, 'date' => $date, 'status' => AttendanceStatus::Absent->label(), 'class_name' => $class],
                    "/portal/children/{$student->public_id}?tab=attendance", "absence:{$session->getKey()}:{$student->getKey()}", $session, 'parent');
            }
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

        foreach ($students as $student) {
            $values = ['student_name' => $student->full_name, 'examination' => (string) $publication->examination?->name];
            $key = "results:{$publication->getKey()}:{$student->getKey()}";

            if (isset($guardians[$student->getKey()])) {
                $this->deliver($guardians[$student->getKey()], TemplateKey::ResultPublication, MessageCategory::Academic, 'results.published', $values,
                    "/portal/children/{$student->public_id}?tab=results", $key, $publication, 'parent', 'See the results');
            }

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
     * @return array{in_app: int, email: int, skipped: int, duplicates: int, sms_unavailable: int}
     */
    public function feeReminder(User $actor, Student $student): array
    {
        $this->authorize($actor, Permission::FinanceInvoicesManage, 'You do not have permission to send fee reminders.');

        $open = FeeInvoice::query()->where('student_id', $student->getKey())->open()->orderBy('due_date')->get(['id', 'total', 'amount_paid', 'currency', 'due_date', 'status']);

        if ($open->isEmpty()) {
            throw ValidationException::withMessages(['reminder' => "{$student->full_name} has no unpaid invoices."]);
        }

        $guardians = $this->recipients->guardians($student, 'receives_financial');

        if ($guardians->isEmpty()) {
            throw ValidationException::withMessages(['reminder' => 'No guardian of this student has a portal account that receives financial messages.']);
        }

        $currency = $open->first()->currency;
        $balance = $open->reduce(fn (float $t, FeeInvoice $i) => $t + (float) $i->balance()->amount(), 0.0);
        $values = [
            'student_name' => $student->full_name,
            'balance' => $currency.' '.number_format($balance, 2),
            'invoice_count' => (string) $open->count(),
            'due_date' => $open->first()->due_date->format('j F Y'),
        ];

        $counts = $this->deliver($guardians, TemplateKey::FeeReminder, MessageCategory::Fees, 'fees.reminder', $values,
            "/portal/children/{$student->public_id}?tab=fees", 'fee-reminder:'.$student->getKey().':'.now()->toDateString(), $student, 'parent', 'See the fees');

        $this->audit->record('fees.reminder_sent', $student, ['in_app' => $counts['in_app'], 'email' => $counts['email'], 'duplicates' => $counts['duplicates']], actor: $actor);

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
     * @return array{in_app: int, email: int, skipped: int, duplicates: int, sms_unavailable: int}
     */
    private function deliver(iterable $users, TemplateKey $template, MessageCategory $category, string $event, array $values, string $url, string $dedupe, ?Model $source, string $audience, ?string $action = null): array
    {
        $school = $this->context->schoolOrFail();
        $message = new OutgoingMessage($category, $event, $url, $action, $dedupe, $source, $audience);

        return $this->notifier->send($message, $users, fn (User $user) => $this->templates->render($template, $values + ['school_name' => $school->name, 'recipient_name' => $user->name]));
    }
}
