<?php

namespace App\Services\Students;

use App\Enums\AcademicStatus;
use App\Enums\People\Gender;
use App\Enums\People\ImportRowStatus;
use App\Enums\People\ImportStatus;
use App\Enums\Permission;
use App\Enums\SchoolFileCategory;
use App\Enums\Storage\StorageCategory;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\People\DataImport;
use App\Models\People\DataImportRow;
use App\Models\People\Guardian;
use App\Models\People\Student;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\People\AuthorizesActions;
use App\Services\People\GuardianService;
use App\Services\People\PeopleSettings;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Subscriptions\CapacityService;
use App\Services\Tenancy\SchoolContext;
use App\Services\Tenancy\SchoolStorage;
use App\Support\Spreadsheet\SpreadsheetReader;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Student import in two steps. Upload: the file is stored privately, headers and every row are validated, duplicates
 * (within the file and against existing students) are flagged, and a preview is saved. Confirm: valid rows are created
 * under the school lock; when students are to be enrolled, the whole import is refused if it would exceed the
 * school's capacity. Rows that fail at confirmation are recorded with their errors and can be downloaded.
 */
class StudentImportService
{
    use AuthorizesActions;

    public const TYPE = 'students';

    /** Template columns; true = required. */
    public const COLUMNS = [
        'admission_number' => false,
        'first_name' => true,
        'middle_name' => false,
        'last_name' => true,
        'gender' => true,
        'date_of_birth' => false,
        'nationality' => false,
        'phone' => false,
        'email' => false,
        'address_line' => false,
        'city' => false,
        'region' => false,
        'previous_school' => false,
        'class_code' => false,
        'stream' => false,
        'guardian_first_name' => false,
        'guardian_last_name' => false,
        'guardian_phone' => false,
        'guardian_email' => false,
        'guardian_relationship' => false,
    ];

    private const STUDENT_FIELDS = ['first_name', 'middle_name', 'last_name', 'gender', 'date_of_birth', 'nationality', 'phone', 'email', 'address_line', 'city', 'region', 'previous_school'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolStorage $storage,
        private readonly StudentService $students,
        private readonly EnrolmentService $enrolments,
        private readonly GuardianService $guardians,
        private readonly PeopleSettings $settings,
        private readonly CapacityService $capacity,
        private readonly AuditLogger $audit,
        private readonly SchoolStorageUsage $usage,
    ) {}

    /**
     * @param  array{academic_year_id?: int|null, enrol?: bool, enrolled_on?: string|null}  $options
     */
    public function preview(User $actor, UploadedFile $file, array $options): DataImport
    {
        $this->authorize($actor, Permission::StudentsImport);
        $enrol = (bool) ($options['enrol'] ?? false);

        if ($enrol) {
            $this->authorize($actor, Permission::StudentsAdmit, 'You do not have permission to admit students.');
            $year = AcademicYear::query()->find($options['academic_year_id'] ?? null);

            if ($year === null || $year->status === AcademicStatus::Closed) {
                throw ValidationException::withMessages(['academic_year_id' => 'Choose an academic year that is not closed.']);
            }

            // Checked here as well as on confirmation, so that a preview never shows rows that cannot be enrolled.
            if (CarbonImmutable::parse($options['enrolled_on'] ?? 'today')->startOfDay()->gt($year->end_date)) {
                throw ValidationException::withMessages(['enrolled_on' => 'The enrolment date cannot be after the end of the academic year.']);
            }
        }

        $format = strtolower($file->getClientOriginalExtension()) === 'xlsx' ? 'xlsx' : 'csv';
        // Phase 13: counted against the school's storage quota until the file is removed after the import.
        $path = $this->usage->store(StorageCategory::Imports, $this->storage->directory(SchoolFileCategory::Documents).'/imports', $file, Str::ulid()->toBase32().'.'.$format, $actor);

        $import = (new DataImport)->forceFill([
            'type' => self::TYPE,
            'format' => $format,
            'status' => ImportStatus::Previewed,
            'original_name' => Str::limit($file->getClientOriginalName(), 180, ''),
            'path' => $path ?: '',
            'options' => ['enrol' => $enrol, 'academic_year_id' => $enrol ? (int) $options['academic_year_id'] : null, 'enrolled_on' => $options['enrolled_on'] ?? null],
            'created_by' => $actor->getKey(),
        ]);

        try {
            $rows = SpreadsheetReader::read($file->getRealPath(), $format, (int) config('people.import.max_rows') + 1);
            $error = $this->headerError($rows[0] ?? []);
        } catch (Throwable) {
            $rows = [];
            $error = 'The file could not be read. Upload a CSV file or an Excel (.xlsx) workbook made from the template.';
        }

        // Keys are kept so that row numbers match the file (header = row 1) even when blank lines are skipped.
        $data = array_filter(array_slice($rows, 1, null, true), fn (array $row) => implode('', $row) !== '');

        if ($error === null && $data === []) {
            $error = 'The file has no student rows.';
        } elseif ($error === null && count($data) > (int) config('people.import.max_rows')) {
            $error = 'The file has more than '.config('people.import.max_rows').' rows. Split it into smaller files.';
        }

        return DB::transaction(function () use ($actor, $import, $rows, $data, $error, $enrol) {
            if ($error !== null) {
                $import->forceFill(['status' => ImportStatus::Failed, 'error' => $error, 'completed_at' => now()])->save();
                $this->deleteFile($import);
                $this->audit->record('students.import_failed', $import, ['file' => $import->original_name, 'error' => $error], actor: $actor);

                return $import;
            }

            $import->save();
            $headers = array_map(self::normaliseHeader(...), $rows[0]);
            $seen = [];
            $counts = ['valid' => 0, 'invalid' => 0, 'duplicate' => 0];

            foreach ($data as $index => $cells) {
                $values = [];

                foreach ($headers as $position => $header) {
                    $values[$header] = $cells[$position] ?? '';
                }

                [$status, $errors] = $this->check($actor, $values, $enrol, $seen, $index + 1);
                $counts[$status->value]++;

                (new DataImportRow)->forceFill([
                    'data_import_id' => $import->getKey(),
                    'row_number' => $index + 1,
                    'payload' => $values,
                    'status' => $status,
                    'errors' => $errors ?: null,
                ])->save();
            }

            $import->forceFill([
                'total_rows' => count($data),
                'valid_rows' => $counts['valid'],
                'invalid_rows' => $counts['invalid'],
                'duplicate_rows' => $counts['duplicate'],
            ])->save();

            $this->audit->record('students.import_previewed', $import, ['file' => $import->original_name, 'rows' => count($data)] + $counts, actor: $actor);

            return $import;
        });
    }

    /**
     * Imports the valid rows. With enrolment, the capacity for ALL of them is checked first under the school lock:
     * an import that would exceed the permitted capacity is refused as a whole, never partly applied.
     */
    public function confirm(User $actor, DataImport $import): DataImport
    {
        $this->authorize($actor, Permission::StudentsImport);
        $enrol = (bool) ($import->options['enrol'] ?? false);

        if ($enrol) {
            $this->authorize($actor, Permission::StudentsAdmit, 'You do not have permission to admit students.');
        }

        return $this->enrolments->underSchoolLock(function (School $school) use ($actor, $import, $enrol) {
            $import = DataImport::query()->whereKey($import->getKey())->lockForUpdate()->firstOrFail();

            if ($import->status !== ImportStatus::Previewed) {
                throw ValidationException::withMessages(['import' => 'This import has already been completed or cancelled.']);
            }

            $rows = $import->rows()->where('status', ImportRowStatus::Valid->value)->orderBy('row_number')->get();

            if ($enrol) {
                $this->enrolments->assertCapacity($school, $rows->count());
            }

            $imported = 0;
            $failed = 0;

            foreach ($rows as $row) {
                try {
                    $student = DB::transaction(fn () => $this->importRow($actor, $school, $row->payload, $import->options));
                    $row->forceFill(['status' => ImportRowStatus::Imported, 'record_id' => $student->getKey(), 'errors' => null])->save();
                    $imported++;
                } catch (ValidationException $e) {
                    $row->forceFill(['status' => ImportRowStatus::Invalid, 'errors' => array_merge(...array_values($e->errors()))])->save();
                    $failed++;
                }
            }

            $import->forceFill([
                'status' => ImportStatus::Completed,
                'imported_rows' => $imported,
                'valid_rows' => $imported,
                'invalid_rows' => $import->invalid_rows + $failed,
                'completed_at' => now(),
            ])->save();

            $this->audit->record('students.import_completed', $import, ['imported' => $imported, 'failed' => $failed, 'enrolled' => $enrol], actor: $actor);
            $this->deleteFile($import);

            return $import;
        });
    }

    public function cancel(User $actor, DataImport $import): void
    {
        $this->authorize($actor, Permission::StudentsImport);

        if ($import->status !== ImportStatus::Previewed) {
            throw ValidationException::withMessages(['import' => 'Only an import waiting for confirmation can be cancelled.']);
        }

        $import->forceFill(['status' => ImportStatus::Cancelled, 'completed_at' => now()])->save();
        $this->deleteFile($import);
        $this->audit->record('students.import_cancelled', $import, ['file' => $import->original_name], actor: $actor);
    }

    /**
     * Rows that were not imported, with their errors, for correction and re-upload.
     *
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    public function failedRows(DataImport $import): array
    {
        $headings = [...array_keys(self::COLUMNS), 'row', 'errors'];
        $rows = $import->rows()->whereIn('status', [ImportRowStatus::Invalid->value, ImportRowStatus::Duplicate->value])->orderBy('row_number')->get()
            ->map(fn (DataImportRow $row) => [...array_map(fn (string $column) => (string) ($row->payload[$column] ?? ''), array_keys(self::COLUMNS)), (string) $row->row_number, implode(' ', (array) $row->errors)])
            ->all();

        return [$headings, $rows];
    }

    /**
     * Capacity summary for the preview page: how many valid rows would be enrolled and how many places remain.
     *
     * @return array{rows: int, remaining: int|null, fits: bool, message: string|null}
     */
    public function capacityCheck(DataImport $import): array
    {
        $school = $this->context->schoolOrFail();
        $count = (int) $import->valid_rows;
        $summary = $this->capacity->summary($school);
        $fits = ! ($import->options['enrol'] ?? false) || $this->capacity->canEnrol($school, $count);

        return [
            'rows' => $count,
            'remaining' => $summary['remaining'],
            'fits' => $fits,
            'message' => $fits ? null : EnrolmentService::capacityMessage($summary['permitted'], $summary['active'], $count),
        ];
    }

    public static function normaliseHeader(string $header): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(trim($header, " *\t"))) ?? '', '_');
    }

    /**
     * @param  list<string>  $headers
     */
    private function headerError(array $headers): ?string
    {
        $normalised = array_map(self::normaliseHeader(...), $headers);
        $missing = array_diff(array_keys(array_filter(self::COLUMNS)), $normalised);
        $unknown = array_diff(array_filter($normalised), array_keys(self::COLUMNS));
        $repeated = array_diff_assoc(array_filter($normalised), array_unique(array_filter($normalised)));

        return match (true) {
            $headers === [] => 'The file is empty.',
            $missing !== [] => 'Required columns are missing: '.implode(', ', $missing).'. Use the template.',
            $unknown !== [] => 'Unknown columns: '.implode(', ', array_slice($unknown, 0, 5)).'. Use the template.',
            $repeated !== [] => 'Columns appear more than once: '.implode(', ', array_unique($repeated)).'.',
            default => null,
        };
    }

    /**
     * @param  array<string, string>  $values
     * @param  array<string, int>  $seen
     * @return array{0: ImportRowStatus, 1: list<string>}
     */
    private function check(User $actor, array &$values, bool $enrol, array &$seen, int $row): array
    {
        $values = $this->normaliseRow($values);
        $manual = (bool) $this->settings->get('allow_manual_admission_numbers');
        $hasGuardian = ($values['guardian_first_name'] ?? '') !== '' || ($values['guardian_last_name'] ?? '') !== '' || ($values['guardian_phone'] ?? '') !== '';

        $validator = Validator::make($values, [
            'first_name' => ['required', 'string', 'max:60'],
            'middle_name' => ['nullable', 'string', 'max:60'],
            'last_name' => ['required', 'string', 'max:60'],
            'gender' => ['required', Rule::in(Gender::values())],
            'date_of_birth' => ['nullable', 'date_format:Y-m-d', 'before:today', 'after:1900-01-01'],
            'nationality' => ['nullable', 'string', 'max:60'],
            'phone' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'email' => ['nullable', 'email', 'max:255'],
            'address_line' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'region' => ['nullable', 'string', 'max:100'],
            'previous_school' => ['nullable', 'string', 'max:150'],
            'admission_number' => $manual ? ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9][A-Za-z0-9\/-]{0,39}$/'] : ['prohibited'],
            'class_code' => $enrol ? ['required', 'string'] : ['nullable'],
            'guardian_first_name' => $hasGuardian ? ['required', 'string', 'max:60'] : ['nullable'],
            'guardian_last_name' => $hasGuardian ? ['required', 'string', 'max:60'] : ['nullable'],
            'guardian_phone' => $hasGuardian ? ['required', 'string', 'regex:/^\+?[0-9 ()-]{7,20}$/'] : ['nullable'],
            'guardian_email' => ['nullable', 'email', 'max:255'],
            'guardian_relationship' => ['nullable', Rule::in($this->settings->relationshipTypes())],
        ], [
            'admission_number.prohibited' => 'Leave admission_number empty: the school generates admission numbers.',
            'date_of_birth.date_format' => 'Write date_of_birth as YYYY-MM-DD.',
            'gender.in' => 'gender must be female or male.',
        ]);

        $errors = $validator->errors()->all();

        if ($enrol && ($values['class_code'] ?? '') !== '') {
            $class = SchoolClass::query()->active()->where('code', $values['class_code'])->first();

            if ($class === null) {
                $errors[] = "No active class has the code {$values['class_code']}.";
            } elseif (($values['stream'] ?? '') === '' && $class->streams()->active()->exists()) {
                $errors[] = "Class {$class->code} has streams: fill in the stream column.";
            } elseif (($values['stream'] ?? '') !== '' && ! $class->streams()->active()->where('name', $values['stream'])->exists()) {
                $errors[] = "Class {$class->code} has no active stream named {$values['stream']}.";
            }
        }

        if ($hasGuardian && (! $this->allows($actor, Permission::ParentsCreate) || ! $this->allows($actor, Permission::ParentsManageRelationships))) {
            $errors[] = 'You do not have permission to add parents: leave the guardian columns empty.';
        }

        if ($errors !== []) {
            return [ImportRowStatus::Invalid, $errors];
        }

        $duplicates = [];
        $number = $values['admission_number'] ?? '';
        $identity = strtolower($values['first_name'].'|'.$values['last_name'].'|'.($values['date_of_birth'] ?? ''));

        if ($number !== '' && isset($seen['number:'.$number])) {
            $duplicates[] = "Same admission number as row {$seen['number:'.$number]}.";
        }

        if (($values['date_of_birth'] ?? '') !== '' && isset($seen['person:'.$identity])) {
            $duplicates[] = "Same name and date of birth as row {$seen['person:'.$identity]}.";
        }

        if ($number !== '' && Student::withTrashed()->where('admission_number', $number)->exists()) {
            $duplicates[] = 'A student with this admission number already exists.';
        }

        if (($values['date_of_birth'] ?? '') !== '' && Student::query()->where('first_name', $values['first_name'])->where('last_name', $values['last_name'])->whereDate('date_of_birth', $values['date_of_birth'])->exists()) {
            $duplicates[] = 'A student with the same name and date of birth already exists.';
        }

        $seen += array_filter(['number:'.$number => $number !== '' ? $row : null, 'person:'.$identity => ($values['date_of_birth'] ?? '') !== '' ? $row : null]);

        return $duplicates !== [] ? [ImportRowStatus::Duplicate, $duplicates] : [ImportRowStatus::Valid, []];
    }

    /**
     * @param  array<string, string>  $values
     * @param  array<string, mixed>  $options
     */
    private function importRow(User $actor, School $school, array $values, array $options): Student
    {
        $placement = null;

        if ($options['enrol'] ?? false) {
            $class = SchoolClass::query()->active()->where('code', $values['class_code'])->first()
                ?? throw ValidationException::withMessages(['class_code' => "No active class has the code {$values['class_code']}."]);
            $stream = ($values['stream'] ?? '') !== '' ? ClassStream::query()->where('school_class_id', $class->getKey())->where('name', $values['stream'])->first() : null;
            $placement = [
                'academic_year_id' => (int) $options['academic_year_id'],
                'school_class_id' => $class->getKey(),
                'class_stream_id' => $stream?->getKey(),
                'enrolled_on' => $options['enrolled_on'] ?? null,
            ];
        }

        $data = array_filter(array_intersect_key($values, array_flip(self::STUDENT_FIELDS)), fn ($v) => $v !== '');
        $data['admission_number'] = ($values['admission_number'] ?? '') !== '' ? $values['admission_number'] : null;
        $data['admission_source'] = 'import';
        $data['admission_academic_year_id'] = $options['academic_year_id'] ?? null;

        $student = $this->students->createRecord($actor, $data, $placement, $school);

        if (($values['guardian_phone'] ?? '') !== '') {
            $phone = preg_replace('/[^\d+]/', '', $values['guardian_phone']);
            $guardian = Guardian::query()->where('phone', $phone)->first() ?? $this->guardians->create($actor, [
                'first_name' => $values['guardian_first_name'],
                'last_name' => $values['guardian_last_name'],
                'phone' => $phone,
                'email' => ($values['guardian_email'] ?? '') ?: null,
            ], confirmDuplicate: true);

            $this->guardians->link($actor, $student, $guardian, ['relationship' => $values['guardian_relationship'] ?: 'guardian', 'is_primary' => true, 'is_emergency_contact' => true]);
        }

        return $student;
    }

    /**
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private function normaliseRow(array $values): array
    {
        $values = array_map(fn ($v) => trim((string) $v), $values);
        $gender = strtolower($values['gender'] ?? '');
        $values['gender'] = ['f' => 'female', 'm' => 'male', 'girl' => 'female', 'boy' => 'male'][$gender] ?? $gender;
        $values['guardian_relationship'] = strtolower($values['guardian_relationship'] ?? '');

        if (($values['date_of_birth'] ?? '') !== '') {
            $values['date_of_birth'] = $this->date($values['date_of_birth']);
        }

        return $values;
    }

    /** Accepts YYYY-MM-DD, DD/MM/YYYY and Excel date serial numbers; anything else is left for validation to reject. */
    private function date(string $value): string
    {
        try {
            return match (true) {
                preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 => $value,
                preg_match('#^\d{1,2}/\d{1,2}/\d{4}$#', $value) === 1 => CarbonImmutable::createFromFormat('!d/m/Y', $value)->toDateString(),
                preg_match('/^\d{4,5}(\.0+)?$/', $value) === 1 => CarbonImmutable::create(1899, 12, 30)->addDays((int) $value)->toDateString(),
                default => $value,
            };
        } catch (Throwable) {
            return $value;
        }
    }

    private function deleteFile(DataImport $import): void
    {
        if ($import->path !== '') {
            // The rows keep the (encrypted) data; the uploaded file itself is not kept once it is no longer needed.
            $this->usage->delete($import->path);
        }
    }
}
