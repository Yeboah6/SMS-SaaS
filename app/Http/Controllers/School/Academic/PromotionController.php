<?php

namespace App\Http\Controllers\School\Academic;

use App\Enums\Academic\PromotionDecision;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsAcademics;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\ClassStream;
use App\Models\Academic\PromotionBatch;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\StudentPromotion;
use App\Services\Academic\PromotionService;
use App\Support\PaginatedProps;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * End-of-year promotion: choose the years (and optionally a class), review the preview (eligible, ineligible and
 * flagged students with a suggested decision each), adjust decisions, confirm. Every decision is applied in one
 * transaction through the enrolment service; nothing is saved if any decision fails.
 */
class PromotionController extends Controller
{
    use PresentsAcademics;

    public function __construct(private readonly PromotionService $promotions) {}

    public function index(Request $request): Response
    {
        $batches = PromotionBatch::query()
            ->with(['fromYear:id,name', 'toYear:id,name', 'fromClass:id,name', 'performer:id,name'])
            ->latest('performed_at')->paginate(20)->withQueryString();

        return Inertia::render('school/promotions/index', [
            'batches' => PaginatedProps::from($batches, fn (PromotionBatch $b) => $this->batch($b)),
            'years' => $this->yearOptions(),
            'classes' => $this->classOptions(),
        ]);
    }

    public function preview(Request $request): Response
    {
        $data = $request->validate([
            'from' => ['required', 'integer'],
            'to' => ['required', 'integer', 'different:from'],
            'class' => ['nullable', 'integer'],
            'stream' => ['nullable', 'integer'],
        ]);
        $from = AcademicYear::query()->findOrFail($data['from']);
        $to = AcademicYear::query()->findOrFail($data['to']);
        $class = empty($data['class']) ? null : SchoolClass::query()->findOrFail($data['class']);
        $stream = $class === null || empty($data['stream']) ? null : ClassStream::query()->where('school_class_id', $class->getKey())->findOrFail($data['stream']);

        $preview = $this->promotions->preview($request->user(), $from, $to, $class, $stream);

        return Inertia::render('school/promotions/preview', [
            'from' => ['id' => (string) $from->getKey(), 'name' => $from->name],
            'to' => ['id' => (string) $to->getKey(), 'name' => $to->name],
            'class' => $class ? ['id' => (string) $class->getKey(), 'name' => trim($class->name.' '.($stream?->name ?? ''))] : null,
            'students' => $preview['students'],
            'classes' => $preview['classes'],
            'policy' => $preview['policy'],
            'decisions' => array_map(fn (PromotionDecision $d) => ['value' => $d->value, 'label' => $d->label()], PromotionDecision::cases()),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $batch = $this->promotions->promote($request->user(), $request->validate(PromotionService::rules()));

        return redirect("/school/promotions/{$batch->public_id}")->with('success', "Done: {$batch->promoted_count} promoted, {$batch->repeated_count} repeating, {$batch->graduated_count} graduated, {$batch->excluded_count} left out.");
    }

    public function show(PromotionBatch $batch): Response
    {
        $batch->load(['fromYear:id,name', 'toYear:id,name', 'fromClass:id,name', 'performer:id,name']);
        $rows = StudentPromotion::query()->where('promotion_batch_id', $batch->getKey())
            ->with([
                'student:id,public_id,first_name,middle_name,last_name,preferred_name,admission_number,deleted_at',
                'fromClass:id,name', 'fromStream:id,name', 'toClass:id,name', 'toStream:id,name',
            ])
            ->orderBy('from_school_class_id')->orderBy('id')->get();

        return Inertia::render('school/promotions/show', [
            'batch' => $this->batch($batch) + ['notes' => $batch->notes, 'exclusions' => $batch->exclusions ?? []],
            'students' => $rows->map(fn (StudentPromotion $p) => [
                'studentId' => $p->student?->public_id,
                'name' => $p->student?->full_name,
                'admissionNumber' => $p->student?->admission_number,
                'decision' => $p->decision->value,
                'from' => trim($p->fromClass?->name.' '.($p->fromStream?->name ?? '')),
                'to' => $p->toClass ? trim($p->toClass->name.' '.($p->toStream?->name ?? '')) : null,
                'reason' => $p->reason,
            ])->all(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function batch(PromotionBatch $batch): array
    {
        return [
            'id' => $batch->public_id,
            'from' => $batch->fromYear?->name,
            'to' => $batch->toYear?->name,
            'class' => $batch->fromClass?->name,
            'promoted' => $batch->promoted_count,
            'repeated' => $batch->repeated_count,
            'graduated' => $batch->graduated_count,
            'excluded' => $batch->excluded_count,
            'performedBy' => $batch->performer?->name,
            'performedAt' => $batch->performed_at?->toIso8601String(),
        ];
    }
}
