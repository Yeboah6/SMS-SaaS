<?php

namespace App\Services\Portal;

use App\Enums\Academic\ExaminationStatus;
use App\Enums\Academic\ReportCardStatus;
use App\Enums\AcademicStatus;
use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeePaymentSource;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\TimetableEntry;
use App\Models\Attendance\StudentAttendance;
use App\Models\Examinations\ExaminationPaper;
use App\Models\Examinations\ReportCard;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Services\Academic\AcademicPolicy;
use App\Services\Academic\TimetableService;
use App\Services\Attendance\AttendanceSummary;
use App\Services\Examinations\ResultsQuery;
use App\Services\Finance\StudentAccountService;
use Carbon\CarbonImmutable;

/**
 * Phase 12. What the parent and student portals show about one student, read from the school's records through the
 * existing services. Callers must first establish that the viewer may see this student (PortalAccess). Only what a
 * family should see is returned: no notes, documents, medical or support information, other guardians' details,
 * attendance remarks, draft or withdrawn results and report cards, or unpublished marks.
 */
class LearnerOverview
{
    public function __construct(
        private readonly AttendanceSummary $attendance,
        private readonly ResultsQuery $results,
        private readonly TimetableService $timetable,
        private readonly StudentAccountService $accounts,
        private readonly AcademicPolicy $policy,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function profile(Student $student): array
    {
        $enrolment = $this->enrolment($student);

        return [
            'id' => $student->public_id,
            'name' => $student->full_name,
            'preferredName' => $student->preferred_name,
            'admissionNumber' => $student->admission_number,
            'gender' => $student->gender?->value,
            'dateOfBirth' => $student->date_of_birth?->toDateString(),
            'status' => $student->status?->value,
            'admissionDate' => $student->admission_date?->toDateString(),
            'class' => $enrolment ? trim($enrolment->schoolClass?->name.' '.($enrolment->stream?->name ?? '')) : null,
            'year' => $enrolment?->academicYear?->name,
            'enrolledOn' => $enrolment?->enrolled_on?->toDateString(),
        ];
    }

    /**
     * Attendance this term (or overall when no term is active) and the latest marks, without staff remarks.
     *
     * @return array<string, mixed>
     */
    public function attendance(Student $student, int $limit = 40): array
    {
        $term = $this->term();
        $marks = $limit < 1 ? collect() : StudentAttendance::query()->where('student_id', $student->getKey())
            ->join('attendance_sessions', 'attendance_sessions.id', '=', 'student_attendance.attendance_session_id')
            ->orderByDesc('attendance_sessions.session_date')->limit($limit)
            ->get(['student_attendance.id', 'student_attendance.status', 'attendance_sessions.session_date']);

        return [
            'term' => $term?->name,
            'summary' => $this->attendance->student($student->getKey(), null, null, $term?->getKey()),
            'recent' => $marks->map(fn ($m) => ['id' => $m->id, 'date' => CarbonImmutable::parse($m->session_date)->toDateString(), 'status' => $m->status?->value ?? (string) $m->status])->all(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function results(Student $student): array
    {
        return $this->results->forLearner($student, $this->policy->showPositions());
    }

    /**
     * Published report cards only (never drafts or withdrawn cards).
     *
     * @return array<int, array<string, mixed>>
     */
    public function reportCards(Student $student): array
    {
        return ReportCard::query()->where('student_id', $student->getKey())->where('status', ReportCardStatus::Published->value)
            ->with(['examination:id,name', 'term:id,name', 'schoolClass:id,name', 'stream:id,name'])
            ->latest('published_at')->get()
            ->map(fn (ReportCard $c) => [
                'id' => $c->public_id,
                'examination' => $c->examination?->name,
                'term' => $c->term?->name,
                'class' => trim($c->schoolClass?->name.' '.($c->stream?->name ?? '')),
                'version' => $c->version,
                'publishedAt' => $c->published_at?->toIso8601String(),
            ])->all();
    }

    /**
     * The class (and stream) timetable of the active term.
     *
     * @return array<string, mixed>|null
     */
    public function timetable(Student $student): ?array
    {
        $enrolment = $this->enrolment($student);
        $term = $this->term();

        if ($enrolment === null || $term === null) {
            return null;
        }

        $grid = $this->timetable->grid($term, ['class' => $enrolment->school_class_id, 'stream' => $enrolment->class_stream_id]);

        return [
            'term' => $term->name,
            'days' => $grid['days'],
            'periods' => $grid['periods']->map(fn ($p) => [
                'id' => $p->id, 'name' => $p->name, 'startsAt' => substr((string) $p->starts_at, 0, 5), 'endsAt' => substr((string) $p->ends_at, 0, 5), 'isBreak' => (bool) $p->is_break,
            ])->values()->all(),
            'lessons' => $grid['lessons']->map(fn (TimetableEntry $l) => [
                'id' => $l->id, 'day' => (int) $l->weekday, 'period' => (int) $l->timetable_period_id,
                'subject' => $l->subject?->name, 'teacher' => $l->teacher?->full_name, 'room' => $l->room?->name,
            ])->values()->all(),
        ];
    }

    /**
     * Examination papers of the student's class from today on, for examinations that are no longer drafts.
     *
     * @return array<int, array<string, mixed>>
     */
    public function upcomingExaminations(Student $student, int $limit = 10): array
    {
        $enrolment = $this->enrolment($student);

        if ($enrolment === null) {
            return [];
        }

        return ExaminationPaper::query()->where('school_class_id', $enrolment->school_class_id)
            ->where(fn ($q) => $q->whereNull('class_stream_id')->when($enrolment->class_stream_id, fn ($q) => $q->orWhere('class_stream_id', $enrolment->class_stream_id)))
            ->whereNotNull('paper_date')->where('paper_date', '>=', CarbonImmutable::today()->toDateString())
            ->whereHas('examination', fn ($q) => $q->where('status', '!=', ExaminationStatus::Draft->value))
            ->with(['examination:id,name', 'subject:id,name'])
            ->orderBy('paper_date')->orderBy('starts_at')->limit($limit)->get()
            ->map(fn (ExaminationPaper $p) => [
                'id' => $p->public_id, 'examination' => $p->examination?->name, 'subject' => $p->subject?->name,
                'date' => $p->paper_date?->toDateString(), 'startsAt' => $p->starts_at ? substr((string) $p->starts_at, 0, 5) : null,
                'endsAt' => $p->ends_at ? substr((string) $p->ends_at, 0, 5) : null, 'venue' => $p->venue,
            ])->all();
    }

    /**
     * Fee invoices (issued, part paid and paid; never cancelled), payments with receipts, and the balance.
     *
     * @return array<string, mixed>
     */
    public function fees(Student $student): array
    {
        $invoices = FeeInvoice::query()->where('student_id', $student->getKey())->where('status', '!=', FeeInvoiceStatus::Cancelled->value)
            ->with(['term:id,name', 'academicYear:id,name'])->orderByDesc('issue_date')->orderByDesc('id')->limit(50)->get();
        $payments = FeePayment::query()->where('student_id', $student->getKey())->where('source', '!=', FeePaymentSource::Sale->value)
            ->with('method:id,name')->orderByDesc('payment_date')->orderByDesc('id')->limit(50)->get();

        return [
            'summary' => $this->accounts->summary($student),
            'invoices' => $invoices->map(fn (FeeInvoice $i) => [
                'id' => $i->public_id, 'number' => $i->number, 'term' => $i->term?->name, 'year' => $i->academicYear?->name,
                'issueDate' => $i->issue_date?->toDateString(), 'dueDate' => $i->due_date?->toDateString(),
                'total' => (string) $i->total, 'paid' => (string) $i->amount_paid, 'balance' => $i->balance()->amount(),
                'status' => $i->status->value, 'overdue' => $i->isOverdue(),
            ])->all(),
            'payments' => $payments->map(fn (FeePayment $p) => [
                'id' => $p->public_id, 'receipt' => $p->receipt_number, 'date' => $p->payment_date->toDateString(),
                'amount' => (string) $p->amount, 'refunded' => (string) $p->refunded_amount, 'method' => $p->method?->name,
                'status' => $p->status->value, 'online' => $p->source === FeePaymentSource::Online,
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function feeSummary(Student $student): array
    {
        return $this->accounts->summary($student);
    }

    /** The current enrolment with its class, stream and year, loaded once per student object and kept on it. */
    public function enrolment(Student $student): ?StudentEnrolment
    {
        $loaded = $student->relationLoaded('currentEnrolment')
            && ($student->currentEnrolment === null || $student->currentEnrolment->relationLoaded('academicYear'));

        if (! $loaded) {
            $student->setRelation('currentEnrolment', $student->currentEnrolment()->with(['schoolClass:id,name', 'stream:id,name', 'academicYear:id,name'])->first());
        }

        return $student->currentEnrolment;
    }

    private function term(): ?AcademicTerm
    {
        return AcademicTerm::query()->where('status', AcademicStatus::Active->value)->first();
    }
}
