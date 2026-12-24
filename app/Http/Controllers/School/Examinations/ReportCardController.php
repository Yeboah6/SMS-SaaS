<?php

namespace App\Http\Controllers\School\Examinations;

use App\Enums\Academic\ReportCardStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Academic\SchoolClass;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationResult;
use App\Models\Examinations\ReportCard;
use App\Models\User;
use App\Services\Academic\TeacherScope;
use App\Services\Examinations\ReportCardDocument;
use App\Services\Examinations\ReportCardService;
use App\Services\Examinations\ResultsQuery;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Report cards: drafts are created when results are published; teachers write remarks on drafts; someone who may
 * publish results publishes them (which freezes the content). Withdrawn versions stay as history and are never shown
 * as current. Unpublished cards are only visible to those allowed to remark on or publish them.
 */
class ReportCardController extends Controller
{
    public function __construct(private readonly ReportCardService $cards) {}

    public function index(Request $request, Examination $examination, ResultsQuery $results): Response
    {
        $data = $request->validate([
            'class' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:draft,published'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $user = $request->user();
        $publishes = $user->hasPermissionTo(Permission::ResultsPublish->value) || $user->hasPermissionTo(Permission::ExaminationsManage->value);
        $scope = TeacherScope::for($user);
        $examination->load(['term:id,name', 'academicYear:id,name']);

        $query = ReportCard::query()->where('report_cards.examination_id', $examination->getKey())
            ->whereIn('report_cards.status', [ReportCardStatus::Draft->value, ReportCardStatus::Published->value])
            ->when(! $publishes, fn ($q) => $scope->restrictStreams($q, 'report_cards.school_class_id', 'report_cards.class_stream_id'))
            // Without remark permission a user only sees published cards.
            ->when(! $publishes && ! $user->hasPermissionTo(Permission::ReportCardsRemark->value), fn ($q) => $q->where('report_cards.status', ReportCardStatus::Published->value));

        $counts = (clone $query)->toBase()->groupBy('school_class_id', 'status')
            ->get(['school_class_id', 'status', DB::raw('COUNT(*) as total')]);

        $cards = (clone $query)
            ->when($data['class'] ?? null, fn ($q, $id) => $q->where('report_cards.school_class_id', $id))
            ->when($data['status'] ?? null, fn ($q, $status) => $q->where('report_cards.status', $status))
            ->with(['student:id,public_id,first_name,middle_name,last_name,preferred_name,admission_number', 'schoolClass:id,name', 'stream:id,name'])
            ->join('students', 'students.id', '=', 'report_cards.student_id')
            ->orderBy('report_cards.school_class_id')->orderBy('students.last_name')->orderBy('students.first_name')
            ->select('report_cards.*')
            ->paginate(30)->withQueryString();

        $classes = SchoolClass::query()->whereIn('id', $counts->pluck('school_class_id')->unique()->all() ?: [0])->orderBy('level')->orderBy('name')->get(['id', 'name']);

        return Inertia::render('school/examinations/report-cards', [
            'examination' => [
                'id' => $examination->public_id,
                'name' => $examination->name,
                'term' => $examination->term?->name.' · '.$examination->academicYear?->name,
                'status' => $examination->status->value,
                'published' => $results->publication($examination) !== null,
            ],
            'cards' => PaginatedProps::from($cards, fn (ReportCard $c) => [
                'id' => $c->public_id,
                'student' => $c->student?->full_name,
                'admissionNumber' => $c->student?->admission_number,
                'class' => trim($c->schoolClass?->name.' '.($c->stream?->name ?? '')),
                'status' => $c->status->value,
                'version' => $c->version,
                'hasClassTeacherRemark' => $c->class_teacher_remark !== null,
                'hasHeadRemark' => $c->head_remark !== null,
            ]),
            'classes' => $classes->map(fn (SchoolClass $c) => [
                'value' => (string) $c->getKey(),
                'label' => $c->name,
                'draft' => (int) $counts->where('school_class_id', $c->getKey())->where('status', ReportCardStatus::Draft->value)->sum('total'),
                'published' => (int) $counts->where('school_class_id', $c->getKey())->where('status', ReportCardStatus::Published->value)->sum('total'),
            ])->values()->all(),
            'filters' => ['class' => (string) ($data['class'] ?? ''), 'status' => $data['status'] ?? ''],
            'can' => ['publish' => $user->hasPermissionTo(Permission::ResultsPublish->value)],
        ]);
    }

    public function publish(Request $request, Examination $examination): RedirectResponse
    {
        $data = $request->validate(['school_class_id' => ['nullable', 'integer']]);
        $class = empty($data['school_class_id']) ? null : SchoolClass::query()->findOrFail($data['school_class_id']);

        $count = $this->cards->publish($request->user(), $examination, $class);

        return back()->with('success', "{$count} report ".str('card')->plural($count).' published.');
    }

    public function show(Request $request, ReportCard $card): Response
    {
        $user = $request->user();
        $this->assertCanView($user, $card);
        $card->load(['examination:id,public_id,name']);
        $content = $this->cards->content($card);
        $subjectIds = $card->isDraft() ? $this->cards->remarkableSubjects($user, $card) : [];
        $subjects = $card->isDraft()
            ? ExaminationResult::query()->where('result_publication_id', $card->result_publication_id)->where('student_id', $card->student_id)
                ->with('subject:id,name')->get(['id', 'subject_id'])->map(fn ($r) => ['id' => (string) $r->subject_id, 'name' => $r->subject?->name])->sortBy('name')->values()->all()
            : [];

        return Inertia::render('school/report-cards/show', [
            'card' => [
                'id' => $card->public_id,
                'status' => $card->status->value,
                'version' => $card->version,
                'examinationId' => $card->examination?->public_id,
                'publishedAt' => $card->published_at?->toIso8601String(),
                'withdrawalReason' => $card->withdrawal_reason,
            ],
            'content' => $content,
            'remarks' => $card->isDraft() ? [
                'class_teacher_remark' => $card->class_teacher_remark ?? '',
                'head_remark' => $card->head_remark ?? '',
                'subject_remarks' => (object) ($card->subject_remarks ?? []),
            ] : null,
            'subjects' => $subjects,
            'can' => [
                'classTeacherRemark' => $card->isDraft() && $this->cards->canRemarkAsClassTeacher($user, $card),
                'headRemark' => $card->isDraft() && $this->cards->canRemarkAsHead($user),
                'subjectRemarks' => array_map('strval', $subjectIds),
            ],
            'maxRemark' => ReportCardService::REMARK_MAX,
            'maxSubjectRemark' => ReportCardService::SUBJECT_REMARK_MAX,
        ]);
    }

    public function remark(Request $request, ReportCard $card): RedirectResponse
    {
        $this->assertCanView($request->user(), $card);
        $this->cards->remark($request->user(), $card, $request->validate(ReportCardService::remarkRules()));

        return back()->with('success', 'Remarks saved.');
    }

    public function pdf(Request $request, ReportCard $card, ReportCardDocument $document): HttpResponse
    {
        $this->assertCanView($request->user(), $card);
        $card->loadMissing('student');
        $content = $this->cards->content($card);

        return response($document->render($content, $card->isDraft()), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="report-card-'.preg_replace('/[^A-Za-z0-9-]/', '-', (string) $card->student?->admission_number).'-v'.$card->version.'.pdf"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function assertCanView(User $user, ReportCard $card): void
    {
        if (! $this->cards->canView($user, $card)) {
            // Withdrawn cards and other classes' cards are reported as not found rather than forbidden.
            abort(404);
        }
    }
}
