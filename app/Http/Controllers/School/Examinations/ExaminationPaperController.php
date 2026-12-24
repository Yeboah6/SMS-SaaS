<?php

namespace App\Http\Controllers\School\Examinations;

use App\Http\Controllers\Controller;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Services\Examinations\ExaminationScheduleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The examination schedule: one paper per class (or stream) and subject, with its date, time, venue and the teacher who
 * enters its marks. Conflicts (the same class sitting two papers at once) are refused by the service before saving.
 */
class ExaminationPaperController extends Controller
{
    public function __construct(private readonly ExaminationScheduleService $schedule) {}

    public function store(Request $request, Examination $examination): RedirectResponse
    {
        $paper = $this->schedule->add($request->user(), $examination, $request->validate(ExaminationScheduleService::rules()));

        return back()->with('success', $paper->loadMissing(['schoolClass:id,name', 'stream:id,name', 'subject:id,name'])->label().' scheduled.');
    }

    /** Adds a paper for every subject of a class that is not scheduled yet. */
    public function generate(Request $request, Examination $examination): RedirectResponse
    {
        $data = $request->validate(['school_class_id' => ['required', 'integer'], 'class_stream_id' => ['nullable', 'integer']]);
        $class = SchoolClass::query()->findOrFail($data['school_class_id']);
        $stream = empty($data['class_stream_id']) ? null : ClassStream::query()->where('school_class_id', $class->getKey())->findOrFail($data['class_stream_id']);

        $added = $this->schedule->generate($request->user(), $examination, $class, $stream);

        return back()->with('success', $added === 0 ? 'Every subject of the class is already scheduled.' : "{$added} ".str('paper')->plural($added).' added.');
    }

    public function update(Request $request, Examination $examination, ExaminationPaper $paper): RedirectResponse
    {
        $this->schedule->update($request->user(), $paper, $request->validate(ExaminationScheduleService::rules()));

        return back()->with('success', 'Paper saved.');
    }

    public function destroy(Request $request, Examination $examination, ExaminationPaper $paper): RedirectResponse
    {
        $this->schedule->remove($request->user(), $paper);

        return back()->with('success', 'Paper removed.');
    }
}
