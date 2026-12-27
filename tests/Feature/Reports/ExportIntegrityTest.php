<?php

use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\People\StaffMember;
use App\Models\Platform\SchoolProfile;
use App\Support\Spreadsheet\SpreadsheetReader;
use Illuminate\Testing\TestResponse;

/*
| Phase 14.1: every export format checked as a file, not just as a response. CSV and XLSX are read back with the
| application's SpreadsheetReader (XLSX also opened as a ZIP package); PDF is parsed structurally below (cross-reference
| offsets, trailer, catalogue, page tree, stream lengths) and its text extracted. The exported rows are compared with
| the report the same user sees on screen with the same filters. No package was added for this.
*/

const P141_BRAND = '#1D4ED8';

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->royal = $this->f['royal'];
    $this->owner = $this->f['owner'];
    $this->terms = $this->f['brightTerms'];

    // Bright Future's brand colour (as set on its branding page), printed as a bar at the top of its PDFs.
    inSchool($this->bright, function () {
        $profile = SchoolProfile::query()->first() ?? SchoolProfile::factory()->make(['school_id' => $this->bright->id]);
        $profile->forceFill(['primary_color' => P141_BRAND])->save();
    });

    // Fees in both schools: Bright Future bills Tuition and Feeding for term 2 (Ama paid in full, Kofi in part);
    // Royal Academy bills its own pupil. Royal's figures must never reach Bright Future's exports.
    $feeding = feeCategory($this->bright, $this->owner, 'Feeding', 'FDG');
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    feeStructure($this->bright, $this->owner, $feeding, $this->f['brightYear'], ['name' => 'Feeding', 'amount' => '200.00']);
    billTerm($this->bright, $this->owner, $this->terms[2]);
    payFees($this->bright, $this->owner, $this->f['ama'], '700.00');
    payFees($this->bright, $this->owner, $this->f['kofi'], '300.00');
    $royalBoarding = feeCategory($this->royal, $this->f['royalOwner'], 'Royal boarding', 'RBD');
    feeStructure($this->royal, $this->f['royalOwner'], $royalBoarding, $this->f['royalYear'], ['name' => 'Royal boarding', 'amount' => '9999.00']);
    billTerm($this->royal, $this->f['royalOwner'], $this->f['royalTerms'][2]);
});

/**
 * Parses a PDF written by SimplePdf and checks its structure: header, end marker, the cross-reference table (every
 * offset must point at its object), the trailer (size, root, info), the catalogue and page tree (page count), and each
 * content stream's declared length. Returns the page count, the text drawn (Windows-1252 decoded to UTF-8) and the raw
 * content streams.
 *
 * @return array{pages: int, text: list<string>, streams: list<string>}
 */
function p141ParsePdf(string $pdf): array
{
    expect($pdf)->toStartWith('%PDF-1.')->and(rtrim($pdf))->toEndWith('%%EOF');
    expect(preg_match('/startxref\n(\d+)\n%%EOF\s*$/', $pdf, $m))->toBe(1);
    $xref = (int) $m[1];
    expect(substr($pdf, $xref, 4))->toBe('xref');
    expect(preg_match('/^xref\n0 (\d+)\n/', substr($pdf, $xref), $h))->toBe(1);
    $size = (int) $h[1];
    $entries = substr($pdf, $xref + strlen($h[0]), $size * 20);
    $objects = [];

    for ($i = 1; $i < $size; $i++) {
        $entry = substr($entries, $i * 20, 20);
        expect($entry)->toMatch('/^\d{10} \d{5} n \n$/');
        $offset = (int) substr($entry, 0, 10);
        expect(substr($pdf, $offset, strlen("{$i} 0 obj\n")))->toBe("{$i} 0 obj\n", "Object {$i} is where the cross-reference says");
        $end = strpos($pdf, "\nendobj\n", $offset);
        $objects[$i] = substr($pdf, $offset + strlen("{$i} 0 obj\n"), $end - $offset - strlen("{$i} 0 obj\n"));
    }

    expect(preg_match('/trailer\n<< \/Size (\d+) \/Root (\d+) 0 R \/Info (\d+) 0 R >>/', $pdf, $t))->toBe(1)
        ->and((int) $t[1])->toBe($size)
        ->and($objects[(int) $t[2]])->toContain('/Type /Catalog')
        ->and($objects[(int) $t[3]])->toContain('/Title (');
    expect(preg_match('/\/Pages (\d+) 0 R/', $objects[(int) $t[2]], $p))->toBe(1);
    expect(preg_match('/\/Count (\d+)/', $objects[(int) $p[1]], $c))->toBe(1);
    $pages = collect($objects)->filter(fn ($body) => preg_match('/^<< \/Type \/Page /', $body))->count();
    expect($pages)->toBe((int) $c[1])->toBeGreaterThan(0);

    $streams = [];

    foreach ($objects as $body) {
        if (preg_match('/^<< \/Length (\d+) >>\nstream\n/', $body, $s)) {
            $content = substr($body, strlen($s[0]));
            expect(strlen($content) - strlen('endstream'))->toBe((int) $s[1], 'Declared stream length');
            $streams[] = substr($content, 0, (int) $s[1]);
        }
    }

    $text = [];

    foreach ($streams as $stream) {
        preg_match_all('/\(((?:\\\\.|[^\\\\)])*)\) Tj/s', $stream, $strings);

        foreach ($strings[1] as $raw) {
            $text[] = mb_convert_encoding(strtr($raw, ['\\\\' => '\\', '\\(' => '(', '\\)' => ')']), 'UTF-8', 'Windows-1252');
        }
    }

    return ['pages' => $pages, 'text' => $text, 'streams' => $streams];
}

/** @return list<list<string>> */
function p141Sheet(TestResponse $response, string $format): array
{
    return SpreadsheetReader::read($response->baseResponse->getFile()->getPathname(), $format, 10000);
}

/** A cell as the exporter writes it: numbers as numbers, everything else as text. */
function p141Cell(array $column, mixed $value): string
{
    if ($value === null || $value === '' || is_array($value)) {
        return '';
    }

    return match ($column['type'] ?? 'text') {
        'money', 'percent' => (string) round((float) $value, 2),
        'number' => (string) (str_contains((string) $value, '.') ? (float) $value : (int) $value),
        default => (string) $value,
    };
}

/**
 * The data rows (and totals) of an exported sheet: the rows after the heading row, up to the first empty row.
 *
 * @return list<list<string>>
 */
function p141DataRows(array $sheet, array $headings): array
{
    $start = collect($sheet)->search(fn ($row) => array_slice($row, 0, count($headings)) === $headings);
    expect($start)->not->toBeFalse('The heading row is in the file');
    $rows = [];

    foreach (array_slice($sheet, $start + 1) as $row) {
        if (array_filter($row, fn ($cell) => $cell !== '') === []) {
            break;
        }

        $rows[] = array_pad(array_slice($row, 0, count($headings)), count($headings), '');
    }

    return $rows;
}

/** What the screen shows, as sheet cells: each row, then the totals. */
function p141Expected(array $result): array
{
    $line = fn (array $row) => array_map(fn ($c) => p141Cell($c, $row[$c['key']] ?? null), $result['columns']);

    return [...array_map($line, $result['rows']), ...(! empty($result['totals']) ? [$line($result['totals'])] : [])];
}

function p141Headings(array $result, ?string $currency = 'GHS'): array
{
    return array_map(fn ($c) => match ($c['type'] ?? 'text') {
        'money' => $c['label'].($currency ? " ({$currency})" : ''),
        'percent' => $c['label'].' (%)',
        default => $c['label'],
    }, $result['columns']);
}

it('exports a filtered report to CSV and Excel with its metadata and exactly the rows on screen', function () {
    $query = "term={$this->terms[2]->id}";
    $screen = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories?{$query}")->assertOk()->viewData('page')['props']['result'];
    expect($screen['totals']['billed'])->toBe('2100.00');
    $headings = p141Headings($screen);

    foreach (['csv', 'xlsx'] as $format) {
        $response = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories/export?format={$format}&{$query}")->assertOk()->assertDownload();
        expect($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->headers->get('Content-Disposition'))->toContain("billing-by-fee-category-2027-01-15.{$format}");
        $sheet = p141Sheet($response, $format);
        $meta = collect($sheet)->filter(fn ($r) => count(array_filter($r, fn ($c) => $c !== '')) === 2)->mapWithKeys(fn ($r) => [$r[0] => $r[1]]);

        expect($sheet[0][0])->toBe('Billing by fee category')
            ->and($meta['Organisation'])->toBe('Bright Future Academy')
            ->and($meta['Period'])->toStartWith('Billed for Term 2')
            ->and($meta['Filters'])->toBe('Term: Term 2')
            ->and($meta['Scope'])->toContain('School finances (not the platform subscription)')
            ->and($meta['Currency'])->toBe('GHS')
            ->and($meta['Generated'])->toBe("15 Jan 2027 09:00 by {$this->owner->name}")
            ->and($meta['Collected on these invoices'])->toBe('GHS 1000.00')
            ->and(p141DataRows($sheet, $headings))->toBe(p141Expected($screen))
            ->and(json_encode($sheet))->not->toContain('Royal')->not->toContain('9999');
    }

    // The Excel file is a real workbook package with numbers stored as numbers.
    $xlsx = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories/export?format=xlsx&{$query}");
    $zip = new ZipArchive;
    expect($zip->open($xlsx->baseResponse->getFile()->getPathname(), ZipArchive::RDONLY))->toBeTrue();
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->all();
    $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
    $zip->close();
    expect($names)->toContain('[Content_Types].xml', 'xl/workbook.xml', 'xl/worksheets/sheet1.xml')
        ->and(simplexml_load_string($sheetXml))->not->toBeFalse()
        ->and($sheetXml)->toMatch('/<c r="C\d+"[^>]*><v>1500<\/v><\/c>/');

    // Narrower filters give a narrower file: Basic 2 alone is Yaw's unpaid invoice.
    $class = p141Sheet($this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories/export?format=csv&{$query}&class={$this->f['basic2']->id}"), 'csv');
    expect(collect($class)->first(fn ($r) => $r[0] === 'Filters')[1])->toBe('Term: Term 2 · Class: Basic 2')
        ->and(collect(p141DataRows($class, $headings))->last())->toBe(['All categories', '', '700', '0', '0', '700', '0', '700', '0']);
});

it('exports a valid PDF with the school\'s name, brand colour, period, filters, headings and the rows on screen', function () {
    $query = "term={$this->terms[2]->id}";
    $screen = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories?{$query}")->viewData('page')['props']['result'];
    $response = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories/export?format=pdf&{$query}")->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="billing-by-fee-category-2027-01-15.pdf"')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    $pdf = p141ParsePdf($response->getContent());
    $text = $pdf['text'];

    // Nine columns: printed on a landscape A4 page (841.89 × 595.28 points).
    expect($pdf['pages'])->toBe(1)
        ->and($response->getContent())->toContain('/MediaBox [0 0 841.89 595.28]')
        ->and($pdf['streams'][0])->toContain('0.114 0.306 0.847 rg')
        ->and(array_slice($text, 0, 2))->toBe(['Bright Future Academy', 'Billing by fee category'])
        ->and($text)->toContain('Period', 'Filters', 'Term: Term 2', 'Currency', 'GHS', 'Collected on these invoices', 'GHS 1000.00')
        ->and(collect($text)->first(fn ($s) => str_starts_with($s, 'Billed for Term 2')))->not->toBeNull()
        ->and(collect($text)->last())->toStartWith('Generated 15 Jan 2027 09:00 by '.$this->owner->name);

    // Every heading, in the order on screen (a heading wider than its column is shortened with an ellipsis).
    $start = array_search('Fee category', $text, true);
    expect($start)->not->toBeFalse();

    foreach (p141Headings($screen) as $i => $heading) {
        $printed = $text[$start + $i];
        expect(str_ends_with($printed, '…') ? str_starts_with($heading, mb_substr($printed, 0, -1)) && mb_strlen($printed) > 1 : $printed === $heading)
            ->toBeTrue("Heading {$heading} printed as {$printed}");
    }

    // Every row and the totals, formatted as on screen.
    foreach ([...$screen['rows'], $screen['totals']] as $row) {
        expect($text)->toContain($row['category'], number_format((float) $row['billed'], 2), number_format((float) $row['collected'], 2), number_format((float) $row['outstanding'], 2));
    }

    expect(implode("\n", $text))->not->toContain('Royal')->not->toContain('9,999');
});

it('exports workspace reports with their period, and keeps every export to the user\'s own school', function () {
    // A workspace report with a date range: admissions of January, with the period on every format.
    $query = 'from=2027-01-01&to=2027-01-31';
    $screen = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/students-admissions?{$query}")->assertOk()->viewData('page')['props']['result'];
    $csv = p141Sheet($this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/students-admissions/export?format=csv&{$query}")->assertOk(), 'csv');
    $pdf = p141ParsePdf($this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/students-admissions/export?format=pdf&{$query}")->getContent());

    expect(collect($csv)->first(fn ($r) => $r[0] === 'Period')[1])->toContain('1 Jan 2027 – 31 Jan 2027')
        ->and(collect($pdf['text'])->first(fn ($s) => str_contains($s, '1 Jan 2027 – 31 Jan 2027')))->not->toBeNull()
        ->and(p141DataRows($csv, p141Headings($screen, null)))->toBe(p141Expected($screen));

    // Royal Academy's proprietor exports Royal Academy's figures only, and cannot reach Bright Future's.
    $royal = p141Sheet($this->actingAs($this->f['royalOwner'])->get(ROYAL_SCHOOL.'/finance/reports/fee-categories/export?format=csv')->assertOk(), 'csv');
    expect(collect($royal)->first(fn ($r) => $r[0] === 'Organisation')[1])->toBe('Royal Academy')
        ->and(json_encode($royal))->toContain('Royal boarding')->not->toContain('Tuition')->not->toContain('Feeding');
    $this->actingAs($this->f['royalOwner'])->get(BRIGHT_SCHOOL.'/finance/reports/fee-categories/export?format=csv')->assertForbidden();
    $this->actingAs($this->f['royalOwner'])->get(BRIGHT_SCHOOL.'/reports/students-population/export?format=pdf')->assertForbidden();
    // Ids of the other school are refused before anything is exported.
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories/export?format=csv&term={$this->f['royalTerms'][2]->id}")->assertSessionHasErrors('term');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/students-by-class/export?format=xlsx&class={$this->f['royalClass']->id}")->assertSessionHasErrors('class');

    // Each export is recorded in the exporting school's own log, without its figures.
    $logs = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'reports.exported')->orderBy('id')->get());
    expect($logs->pluck('metadata.report')->all())->toBe(['students-admissions', 'students-admissions'])
        ->and(json_encode($logs->pluck('metadata')))->not->toContain('1000.00')
        ->and(inSchool($this->royal, fn () => SchoolAuditLog::query()->where('action', 'reports.exported')->get()->pluck('metadata.report')->all()))->toBe(['finance:fee-categories']);
});

it('refuses exports to users without the export permission, in every format', function () {
    $bursar = schoolManager($this->bright, SchoolRole::Bursar);                 // sees finance reports, no reports.export
    $admissions = schoolManager($this->bright, SchoolRole::AdmissionsOfficer);  // sees student reports, no reports.export
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->owner));

    foreach (['csv', 'xlsx', 'pdf'] as $format) {
        $this->actingAs($bursar)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories/export?format={$format}")->assertForbidden();
        $this->actingAs($admissions)->get(BRIGHT_SCHOOL."/reports/students-population/export?format={$format}")->assertForbidden();
        $this->actingAs($teacher)->get(BRIGHT_SCHOOL."/reports/students-population/export?format={$format}")->assertForbidden();
        $this->actingAs($admissions)->get(BRIGHT_SCHOOL."/audit/export?format={$format}")->assertForbidden();
    }

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/finance/reports/fee-categories/export?format=docx')->assertSessionHasErrors('format');
    expect(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'reports.exported')->count()))->toBe(0);
});

it('keeps the 5,000-row export limit for every format, allowing a report of exactly the limit', function () {
    expect(config('reports.export_max_rows'))->toBe(5000)
        ->and((require base_path('config/reports.php'))['export_max_rows'])->toBe(5000);

    // Three staff members in Bright Future (the limit itself is lowered so the test stays small; the rule is the same).
    foreach (['One', 'Two', 'Three'] as $name) {
        makeTeacher($this->bright, $this->owner, 'Staff', $name);
    }

    $rows = count(inSchool($this->bright, fn () => StaffMember::query()->get()));
    config(['reports.export_max_rows' => $rows]);

    foreach (['csv', 'xlsx', 'pdf'] as $format) {
        $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/staff-accounts/export?format={$format}")->assertOk();
    }

    $limit = $rows - 1;
    config(['reports.export_max_rows' => $limit]);

    foreach (['csv', 'xlsx', 'pdf'] as $format) {
        $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/staff-accounts/export?format={$format}")
            ->assertSessionHasErrors(['format' => "This report has more than {$limit} rows, which is more than one export may hold. Narrow the filters (for example a shorter period or one class) and export again."]);
    }

    // The same limit holds for finance, inventory and the activity log.
    config(['reports.export_max_rows' => 1]);
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/finance/reports/fee-categories/export?format=csv&term={$this->terms[2]->id}")->assertSessionHasErrors('format');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/audit/export?format=pdf')->assertSessionHasErrors('format');

    expect(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'reports.exported')->count()))->toBe(3);
});
