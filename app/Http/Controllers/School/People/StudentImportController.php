<?php

namespace App\Http\Controllers\School\People;

use App\Enums\People\ImportRowStatus;
use App\Enums\People\ImportStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsPeople;
use App\Models\People\DataImport;
use App\Models\People\DataImportRow;
use App\Services\People\PeopleSettings;
use App\Services\Students\StudentImportService;
use App\Support\PaginatedProps;
use App\Support\Spreadsheet\SpreadsheetWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\File;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class StudentImportController extends Controller
{
    use PresentsPeople;

    public function __construct(private readonly StudentImportService $imports) {}

    public function index(PeopleSettings $settings): Response
    {
        $history = DataImport::query()->where('type', StudentImportService::TYPE)->with('creator:id,name')->latest()->paginate(15);

        return Inertia::render('school/students/imports/index', [
            'imports' => PaginatedProps::from($history, fn (DataImport $i) => $this->importRow($i)),
            'columns' => collect(StudentImportService::COLUMNS)->map(fn (bool $required, string $name) => ['name' => $name, 'required' => $required])->values()->all(),
            'options' => $this->placementOptions(),
            'manualNumbers' => (bool) $settings->get('allow_manual_admission_numbers'),
            'limits' => ['rows' => (int) config('people.import.max_rows'), 'kb' => (int) config('people.import.max_kb')],
        ]);
    }

    public function template(Request $request): BinaryFileResponse
    {
        $format = $request->validate(['format' => ['nullable', 'in:csv,xlsx']])['format'] ?? 'csv';
        $path = SpreadsheetWriter::write($format, array_keys(StudentImportService::COLUMNS), []);

        return response()->download($path, "student-import-template.{$format}")->deleteFileAfterSend();
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'file' => ['required', File::types(['csv', 'txt', 'xlsx'])->max((int) config('people.import.max_kb'))],
            'enrol' => ['boolean'],
            'academic_year_id' => ['exclude_unless:enrol,true', 'required', 'integer'],
            'enrolled_on' => ['exclude_unless:enrol,true', 'nullable', 'date', 'before_or_equal:today'],
        ]);

        $import = $this->imports->preview($request->user(), $data['file'], $data);

        return redirect("/school/students/imports/{$import->public_id}");
    }

    public function show(DataImport $import): Response
    {
        abort_unless($import->type === StudentImportService::TYPE, 404);

        $rows = $import->rows()->orderByRaw("FIELD(status, 'invalid', 'duplicate', 'valid', 'imported', 'skipped')")->orderBy('row_number')->paginate(50);

        return Inertia::render('school/students/imports/show', [
            'import' => $this->importRow($import),
            'rows' => PaginatedProps::from($rows, fn (DataImportRow $r) => [
                'row' => $r->row_number,
                'status' => $r->status,
                'name' => trim(($r->payload['first_name'] ?? '').' '.($r->payload['last_name'] ?? '')),
                'gender' => $r->payload['gender'] ?? '',
                'class' => trim(($r->payload['class_code'] ?? '').' '.($r->payload['stream'] ?? '')),
                'guardian' => trim(($r->payload['guardian_first_name'] ?? '').' '.($r->payload['guardian_last_name'] ?? '')),
                'errors' => (array) $r->errors,
            ]),
            'capacity' => $import->status === ImportStatus::Previewed ? $this->imports->capacityCheck($import) : null,
        ]);
    }

    public function confirm(Request $request, DataImport $import): RedirectResponse
    {
        abort_unless($import->type === StudentImportService::TYPE, 404);
        $result = $this->imports->confirm($request->user(), $import);

        return back()->with('success', "{$result->imported_rows} students imported.".($result->invalid_rows > 0 ? ' Download the rows that were not imported to correct them.' : ''));
    }

    public function cancel(Request $request, DataImport $import): RedirectResponse
    {
        abort_unless($import->type === StudentImportService::TYPE, 404);
        $this->imports->cancel($request->user(), $import);

        return redirect('/school/students/imports')->with('success', 'Import cancelled. Nothing was imported.');
    }

    public function failed(DataImport $import): BinaryFileResponse
    {
        abort_unless($import->type === StudentImportService::TYPE, 404);
        [$headings, $rows] = $this->imports->failedRows($import);

        return response()->download(SpreadsheetWriter::write('csv', $headings, $rows), "import-{$import->public_id}-rows-to-correct.csv")->deleteFileAfterSend();
    }

    /**
     * @return array<string, mixed>
     */
    private function importRow(DataImport $import): array
    {
        return [
            'id' => $import->public_id,
            'file' => $import->original_name,
            'format' => $import->format,
            'status' => $import->status->value,
            'enrol' => (bool) ($import->options['enrol'] ?? false),
            'total' => $import->total_rows,
            'valid' => $import->valid_rows,
            'invalid' => $import->invalid_rows,
            'duplicate' => $import->duplicate_rows,
            'imported' => $import->imported_rows,
            'error' => $import->error,
            'createdBy' => $import->creator?->name,
            'createdAt' => $import->created_at?->toIso8601String(),
            'completedAt' => $import->completed_at?->toIso8601String(),
            'hasFailedRows' => ($import->invalid_rows + $import->duplicate_rows) > 0,
            'statusLabels' => ImportRowStatus::options(),
        ];
    }
}
