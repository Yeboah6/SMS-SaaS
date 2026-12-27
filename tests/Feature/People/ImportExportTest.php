<?php

use App\Enums\People\ImportStatus;
use App\Enums\People\StudentStatus;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\People\DataImport;
use App\Models\People\Guardian;
use App\Models\People\GuardianStudent;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Students\StudentImportService;
use App\Services\Subscriptions\CapacityService;
use App\Support\Spreadsheet\SpreadsheetReader;
use App\Support\Spreadsheet\SpreadsheetWriter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->fixture = peopleSchools(capacity: 10);
    $this->bright = $this->fixture['bright'];
    $this->year = $this->fixture['brightYear'];
    $this->manager = schoolManager($this->bright);
    $this->class = makeClass($this->bright);
    $this->imports = BRIGHT_SCHOOL.'/students/imports';
    $this->disk = Storage::fake(config('tenancy.storage.disk'));
});

function csvUpload(string $csv, string $name = 'students.csv'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, $csv);
}

/** @return list<list<string>> */
function downloadedRows(TestResponse $response, string $format = 'csv'): array
{
    return SpreadsheetReader::read($response->baseResponse->getFile()->getPathname(), $format, 1000);
}

/**
 * An .xlsx file laid out the way Excel saves one: text in shared strings, numbers (dates too) as plain values, and
 * empty rows left out.
 *
 * @param  array<int, list<string|int>>  $sheet  cells by row number
 */
function excelUpload(array $sheet): UploadedFile
{
    $path = SpreadsheetWriter::write('xlsx', ['first_name'], []);
    $strings = [];
    $xml = '';

    foreach ($sheet as $number => $cells) {
        $xml .= "<row r=\"{$number}\">";

        foreach ($cells as $i => $cell) {
            $ref = chr(65 + $i).$number;
            $xml .= is_int($cell) ? "<c r=\"{$ref}\"><v>{$cell}</v></c>" : "<c r=\"{$ref}\" t=\"s\"><v>".(array_push($strings, $cell) - 1).'</v></c>';
        }

        $xml .= '</row>';
    }

    $main = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"';
    $zip = new ZipArchive;
    $zip->open($path);
    $zip->addFromString('xl/worksheets/sheet1.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><worksheet {$main}><sheetData>{$xml}</sheetData></worksheet>");
    $zip->addFromString('xl/sharedStrings.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?><sst {$main}>".implode('', array_map(fn (string $text) => '<si><t>'.e($text).'</t></si>', $strings)).'</sst>');
    $zip->close();

    return new UploadedFile($path, 'students.xlsx', null, null, true);
}

function latestImport($school): DataImport
{
    return inSchool($school, fn () => DataImport::query()->latest('id')->firstOrFail());
}

it('offers the template as CSV and Excel with the import columns', function () {
    $this->actingAs($this->manager);

    foreach (['csv', 'xlsx'] as $format) {
        $response = $this->get("{$this->imports}/template?format={$format}")->assertOk()->assertDownload("student-import-template.{$format}");
        expect(array_map(StudentImportService::normaliseHeader(...), downloadedRows($response, $format)[0]))->toBe(array_keys(StudentImportService::COLUMNS));
    }
});

it('refuses a file whose header does not match the template, and keeps nothing of it', function () {
    $this->actingAs($this->manager)->post($this->imports, ['file' => csvUpload("first_name,surname\nAma,Owusu")])->assertRedirect();
    $failed = latestImport($this->bright);
    expect($failed->status)->toBe(ImportStatus::Failed)
        ->and($failed->error)->toBe('Required columns are missing: last_name, gender. Use the template.');

    $this->post($this->imports, ['file' => csvUpload("first_name,last_name,gender,favourite_colour\nAma,Owusu,female,blue")]);
    expect(latestImport($this->bright)->error)->toBe('Unknown columns: favourite_colour. Use the template.');

    $this->post($this->imports, ['file' => csvUpload("first_name,last_name,gender,gender\nAma,Owusu,female,female")]);
    expect(latestImport($this->bright)->error)->toBe('Columns appear more than once: gender.');

    $this->post($this->imports, ['file' => csvUpload("first_name,last_name,gender\n")]);
    expect(latestImport($this->bright)->error)->toBe('The file has no student rows.');

    $this->post($this->imports, ['file' => UploadedFile::fake()->create('students.pdf', 5, 'application/pdf')])->assertSessionHasErrors('file');

    expect($this->disk->allFiles("schools/{$this->bright->id}/documents/imports"))->toBe([])
        ->and(inSchool($this->bright, fn () => Student::query()->count()))->toBe(0);
});

it('validates every row, flags duplicates, previews without creating anything, and imports the valid rows on confirmation', function () {
    admitStudent($this->bright, $this->manager, $this->class, $this->year, ['first_name' => 'Kofi', 'last_name' => 'Asante', 'date_of_birth' => '2015-03-02']);
    $csv = implode("\n", [
        'First Name*,Last Name*,Gender*,Date of Birth,Class Code,Guardian First Name,Guardian Last Name,Guardian Phone,Guardian Relationship',
        'Ama,Owusu,F,12/05/2016,BASIC1,Akosua,Owusu,024 123 4567,Mother',
        ',,,,,,,,',
        'Yaw,Boateng,boy,2016-01-01,BASIC1,,,,',
        'Esi,Mensah,unknown,2016-01-01,BASIC1,,,,',
        'Kojo,Badu,male,2016-01-01,NOPE,,,,',
        'Ama,Owusu,female,2016-05-12,BASIC1,,,,',
        'Kofi,Asante,male,2015-03-02,BASIC1,,,,',
        'Abena,Ofori,female,2016-02-30,BASIC1,,,,',
        'Kwame,Owusu,male,,BASIC1,Akosua,,0241234567,mother',
    ]);

    $this->actingAs($this->manager)->post($this->imports, ['file' => csvUpload($csv), 'enrol' => true, 'academic_year_id' => $this->year->id])->assertRedirect();
    $import = latestImport($this->bright);

    expect($import->status)->toBe(ImportStatus::Previewed)
        ->and([$import->total_rows, $import->valid_rows, $import->invalid_rows, $import->duplicate_rows])->toBe([8, 2, 4, 2]);

    $rows = inSchool($this->bright, fn () => $import->rows()->orderBy('row_number')->get()->keyBy('row_number'));
    expect($rows->keys()->all())->toBe([2, 4, 5, 6, 7, 8, 9, 10])
        ->and($rows[2]->payload['date_of_birth'])->toBe('2016-05-12')
        ->and($rows[5]->errors)->toBe(['gender must be female or male.'])
        ->and($rows[6]->errors)->toBe(['No active class has the code NOPE.'])
        ->and($rows[7]->errors)->toBe(['Same name and date of birth as row 2.'])
        ->and($rows[8]->errors)->toBe(['A student with the same name and date of birth already exists.'])
        ->and($rows[9]->errors)->toContain('Write date_of_birth as YYYY-MM-DD.')
        ->and($rows[10]->errors)->toContain('The guardian last name field is required.');

    // The preview created nothing.
    expect(inSchool($this->bright, fn () => [Student::query()->count(), Guardian::query()->count()]))->toBe([1, 0]);
    $this->get("{$this->imports}/{$import->public_id}")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('school/students/imports/show')->where('import.valid', 2)->where('capacity.fits', true)->where('capacity.rows', 2));

    $this->post("{$this->imports}/{$import->public_id}/confirm")->assertSessionHasNoErrors();

    $students = inSchool($this->bright, fn () => Student::query()->whereIn('first_name', ['Ama', 'Yaw'])->orderBy('id')->get());
    $ama = $students->first();
    expect($students->pluck('first_name')->all())->toBe(['Ama', 'Yaw'])
        ->and($students->every(fn (Student $s) => $s->status === StudentStatus::Active))->toBeTrue()
        ->and($ama->admission_number)->toBe('ADM/2026/0002')
        ->and(inSchool($this->bright, fn () => GuardianStudent::query()->where('student_id', $ama->id)->sole()->only(['relationship', 'is_primary'])))
        ->toBe(['relationship' => 'mother', 'is_primary' => true])
        ->and(inSchool($this->bright, fn () => Guardian::query()->sole()->phone))->toBe('0241234567');

    $import = latestImport($this->bright);
    expect($import->status)->toBe(ImportStatus::Completed)->and($import->imported_rows)->toBe(2)
        ->and($this->disk->allFiles("schools/{$this->bright->id}/documents/imports"))->toBe([]);

    $this->post("{$this->imports}/{$import->public_id}/confirm")->assertSessionHasErrors(['import' => 'This import has already been completed or cancelled.']);

    // The rows that were not imported can be downloaded with their errors, to correct and upload again.
    $failed = downloadedRows($this->get("{$this->imports}/{$import->public_id}/failed")->assertOk());
    expect($failed)->toHaveCount(7)
        ->and(array_slice($failed[0], -2))->toBe(['row', 'errors'])
        ->and(array_slice($failed[1], -2))->toBe(['5', 'gender must be female or male.']);
});

it('reads Excel workbooks as Excel saves them, with row numbers that match the sheet', function () {
    $file = excelUpload([
        1 => ['first_name', 'last_name', 'gender', 'date_of_birth'],
        2 => ['Ama', 'Owusu', 'female', 42502],
        4 => ['Yaw', 'Boateng', 'male', 'last May'],
    ]);

    $this->actingAs($this->manager)->post($this->imports, ['file' => $file])->assertSessionHasNoErrors();
    $import = latestImport($this->bright);
    $rows = inSchool($this->bright, fn () => $import->rows()->orderBy('row_number')->get()->keyBy('row_number'));

    expect($import->status)->toBe(ImportStatus::Previewed)
        ->and($rows->keys()->all())->toBe([2, 4])
        ->and($rows[2]->payload)->toMatchArray(['first_name' => 'Ama', 'last_name' => 'Owusu', 'date_of_birth' => '2016-05-12'])
        ->and($rows[4]->errors)->toContain('Write date_of_birth as YYYY-MM-DD.');
});

it('refuses an enrolling import before the preview when the enrolment date is after the academic year', function () {
    inSchool($this->bright, fn () => $this->year->forceFill(['end_date' => '2027-01-10'])->save());

    $this->actingAs($this->manager)
        ->post($this->imports, ['file' => csvUpload("first_name,last_name,gender\nAma,Owusu,female"), 'enrol' => true, 'academic_year_id' => $this->year->id])
        ->assertSessionHasErrors(['enrolled_on' => 'The enrolment date cannot be after the end of the academic year.']);

    expect(inSchool($this->bright, fn () => DataImport::query()->count()))->toBe(0);
});

it('imports applicants without a class when enrolment is not requested, and can be cancelled', function () {
    $this->actingAs($this->manager)->post($this->imports, ['file' => csvUpload("first_name,last_name,gender\nAma,Owusu,female\nYaw,Boateng,male")]);
    $import = latestImport($this->bright);
    $this->post("{$this->imports}/{$import->public_id}/cancel")->assertRedirect('/school/students/imports');
    expect(latestImport($this->bright)->status)->toBe(ImportStatus::Cancelled);
    $this->post("{$this->imports}/{$import->public_id}/confirm")->assertSessionHasErrors('import');

    $this->post($this->imports, ['file' => csvUpload("first_name,last_name,gender,admission_number\nAma,Owusu,female,X1")]);
    expect(inSchool($this->bright, fn () => latestImport($this->bright)->rows()->sole()->errors))->toBe(['Leave admission_number empty: the school generates admission numbers.']);

    $this->post($this->imports, ['file' => csvUpload("first_name,last_name,gender\nAma,Owusu,female\nYaw,Boateng,male")]);
    $this->post("{$this->imports}/".latestImport($this->bright)->public_id.'/confirm')->assertSessionHasNoErrors();

    expect(inSchool($this->bright, fn () => Student::query()->pluck('status')->unique()->all()))->toBe([StudentStatus::Applicant])
        ->and(inPlatform(fn () => app(CapacityService::class)->activeCount($this->bright)))->toBe(0);
});

it('limits imports to permitted users and to the school\'s own records', function () {
    $this->actingAs(schoolManager($this->bright, SchoolRole::Teacher));
    $this->get($this->imports)->assertForbidden();
    $this->post($this->imports, ['file' => csvUpload("first_name,last_name,gender\nAma,Owusu,female")])->assertForbidden();

    // Importing with enrolment also needs students.admit, and guardian columns need the parent permissions.
    $officer = schoolManager($this->bright, SchoolRole::AdmissionsOfficer);
    $this->actingAs($officer)->post($this->imports, ['file' => csvUpload("first_name,last_name,gender,class_code\nAma,Owusu,female,BASIC1"), 'enrol' => true, 'academic_year_id' => $this->year->id])
        ->assertSessionHasNoErrors();

    $royal = $this->fixture['royal'];
    $royalManager = schoolManager($royal);
    // Phase 13.1: storing Royal's import file needs a storage allowance (a subscription with storage set).
    activeSubscription($royal);
    setStorage($royal, 100);
    $royalImport = inSchool($royal, fn () => app(StudentImportService::class)->preview($royalManager, csvUpload("first_name,last_name,gender\nAma,Owusu,female"), []));
    $this->actingAs($this->manager)->get("{$this->imports}/{$royalImport->public_id}")->assertNotFound();
    $this->post("{$this->imports}/{$royalImport->public_id}/confirm")->assertNotFound();
});

it('exports the filtered students without medical details, guarding against spreadsheet formulas', function () {
    admitStudent($this->bright, $this->manager, $this->class, $this->year, [
        'first_name' => '=HYPERLINK("http://example.test")', 'last_name' => 'Owusu', 'date_of_birth' => '2016-05-12', 'phone' => '0241234567',
        'medical_information' => 'Severe nut allergy',
    ]);
    admitStudent($this->bright, $this->manager, makeClass($this->bright, 'Basic 2'), $this->year, ['first_name' => 'Yaw']);
    $this->actingAs($this->manager);

    $rows = downloadedRows($this->get(BRIGHT_SCHOOL."/students/export?format=csv&class={$this->class->id}")->assertOk()->assertDownload());
    $flat = json_encode($rows);
    expect($rows)->toHaveCount(2)
        ->and($rows[1][1])->toBe("'=HYPERLINK(\"http://example.test\")")
        ->and($rows[0])->toContain('Date of birth')
        ->and($flat)->toContain('2016-05-12')->not->toContain('nut allergy')->not->toContain('Medical');

    $xlsx = downloadedRows($this->get(BRIGHT_SCHOOL.'/students/export?format=xlsx')->assertOk(), 'xlsx');
    expect($xlsx)->toHaveCount(3);

    // Without students.view_sensitive, personal details are left out.
    $this->post(BRIGHT_SCHOOL.'/roles', ['name' => 'Records Clerk', 'permissions' => ['students.view', 'students.export']])->assertSessionHasNoErrors();
    $clerk = User::factory()->create();
    joinSchool($clerk, $this->bright, 'Records Clerk');
    $limited = downloadedRows($this->actingAs($clerk)->get(BRIGHT_SCHOOL.'/students/export?format=csv')->assertOk());
    expect($limited[0])->not->toContain('Date of birth')->not->toContain('Phone')
        ->and(json_encode($limited))->not->toContain('2016-05-12')->not->toContain('0241234567');

    $log = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'students.exported')->orderBy('id')->get());
    expect($log)->toHaveCount(3)
        ->and($log[0]->metadata)->toMatchArray(['format' => 'csv', 'rows' => 1, 'personal_details' => true])
        ->and($log[2]->metadata)->toMatchArray(['rows' => 2, 'personal_details' => false]);
});
