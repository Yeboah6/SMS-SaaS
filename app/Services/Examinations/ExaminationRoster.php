<?php

namespace App\Services\Examinations;

use App\Enums\People\EnrolmentStatus;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Models\People\StudentEnrolment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who sits each paper: the students enrolled in the paper's class (or stream) in the examination's academic year whose
 * enrolment is active or lasted into the examination, plus anyone who already has a mark on the paper (a student who
 * changed class after sitting it keeps their marks). Loaded for all papers of an examination in two queries.
 */
class ExaminationRoster
{
    /**
     * @param  Collection<int, ExaminationPaper>  $papers  papers of the one examination
     * @return array<int, Collection<int, StudentEnrolment>> keyed by paper id; enrolments with student loaded, by name
     */
    public function forPapers(Examination $examination, Collection $papers): array
    {
        if ($papers->isEmpty()) {
            return [];
        }

        $enrolments = StudentEnrolment::query()
            ->where('academic_year_id', $examination->academic_year_id)
            ->whereIn('school_class_id', $papers->pluck('school_class_id')->unique()->all())
            ->where(fn ($q) => $q->where('status', EnrolmentStatus::Active->value)->orWhere('ended_on', '>=', $examination->starts_on->toDateString()))
            ->with('student:id,public_id,first_name,middle_name,last_name,preferred_name,admission_number,status,deleted_at')
            ->get(['id', 'student_id', 'school_class_id', 'class_stream_id', 'status']);

        $marked = DB::table('assessment_marks')
            ->where('examination_id', $examination->getKey())
            ->whereIn('examination_paper_id', $papers->map(fn ($paper) => $paper->getKey())->all())
            ->distinct()->get(['examination_paper_id', 'student_enrolment_id'])
            ->groupBy('examination_paper_id');

        $extra = StudentEnrolment::query()
            ->whereIn('id', $marked->flatten(1)->pluck('student_enrolment_id')->unique()->diff($enrolments->modelKeys())->all() ?: [0])
            ->with('student:id,public_id,first_name,middle_name,last_name,preferred_name,admission_number,status,deleted_at')
            ->get(['id', 'student_id', 'school_class_id', 'class_stream_id', 'status'])
            ->keyBy('id');
        $all = $enrolments->keyBy('id')->union($extra);

        $rosters = [];

        foreach ($papers as $paper) {
            $ids = $enrolments
                ->filter(fn (StudentEnrolment $e) => (int) $e->school_class_id === (int) $paper->school_class_id
                    && ($paper->class_stream_id === null || (int) $e->class_stream_id === (int) $paper->class_stream_id))
                ->modelKeys();
            $ids = array_unique(array_merge($ids, ($marked[$paper->getKey()] ?? collect())->pluck('student_enrolment_id')->map(fn ($id) => (int) $id)->all()));

            $rosters[$paper->getKey()] = collect($ids)->map(fn ($id) => $all[$id] ?? null)->filter()
                // One row per student even if they had two enrolments in the year.
                ->unique('student_id')
                ->sortBy(fn (StudentEnrolment $e) => mb_strtolower($e->student->last_name.' '.$e->student->first_name))
                ->values();
        }

        return $rosters;
    }

    /**
     * @return Collection<int, StudentEnrolment>
     */
    public function forPaper(ExaminationPaper $paper): Collection
    {
        $examination = $paper->relationLoaded('examination') ? $paper->examination : $paper->examination()->firstOrFail();

        return $this->forPapers($examination, collect([$paper]))[$paper->getKey()] ?? collect();
    }
}
