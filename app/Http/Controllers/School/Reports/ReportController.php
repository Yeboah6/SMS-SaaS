<?php

namespace App\Http\Controllers\School\Reports;

use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\ExportsReports;
use App\Http\Controllers\School\Concerns\PresentsAcademics;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Examinations\Examination;
use App\Services\Finance\FinanceSettings;
use App\Services\Reports\AcademicPerformanceReports;
use App\Services\Reports\ReportCatalogue;
use App\Services\Reports\ReportExporter;
use App\Services\Reports\ReportScope;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Phase 14 school reporting workspace (reports.view). Each report also needs its own permissions (ReportCatalogue);
 * exporting needs reports.export as well. Filter ids are checked against the current school's records (and, for a
 * teacher, their own classes) before any report runs, so changing an id in the URL cannot reach another school's or
 * another class's figures.
 */
class ReportController extends Controller
{
    use ExportsReports, PresentsAcademics;

    public function __construct(
        private readonly ReportCatalogue $catalogue,
        private readonly SchoolContext $context,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('school/reports/directory', [
            'categories' => $this->catalogue->directory($request->user()),
        ]);
    }

    public function show(Request $request, string $report): Response
    {
        [$definition, $scope] = $this->open($request, $report);
        [$filters, $values] = $this->filters($request, $definition, $scope);
        $page = ['page' => (int) ($filters['page'] ?? 1), 'perPage' => (int) config('reports.per_page')];
        unset($filters['page']);

        return Inertia::render('school/reports/workspace', [
            'report' => $this->describe($definition),
            'result' => $this->catalogue->run($definition, $scope, $filters, $page),
            'filters' => $values,
            'controls' => $definition['controls'],
            'options' => $this->options($definition, $scope),
            'exportFormats' => $request->user()->hasPermissionTo(Permission::ReportsExport->value) ? ReportExporter::FORMATS : [],
            'currency' => $this->currency(),
        ]);
    }

    public function export(Request $request, string $report): HttpResponse
    {
        [$definition, $scope] = $this->open($request, $report);
        abort_unless($request->user()->hasPermissionTo(Permission::ReportsExport->value), 403);
        $format = $request->validate(['format' => ['required', Rule::in(ReportExporter::FORMATS)]])['format'];
        [$filters] = $this->filters($request, $definition, $scope);
        unset($filters['page']);
        $result = $this->catalogue->run($definition, $scope, $filters, null);

        return $this->exportReport($request->user(), $definition['key'], $format, $definition['title'], $definition['description'], $result,
            $filters, $this->filterLabels($filters, $definition), $this->currency());
    }

    /**
     * @return array{0: array<string, mixed>, 1: ReportScope}
     */
    private function open(Request $request, string $key): array
    {
        $definition = $this->catalogue->find($key);
        abort_if($definition === null, 404);
        abort_unless($this->catalogue->allows($request->user(), $definition), 403);

        return [$definition, ReportScope::for($request->user())];
    }

    /**
     * Validates the filters the report understands. Every id must belong to the current school.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function filters(Request $request, array $definition, ReportScope $scope): array
    {
        $school = $this->context->idOrFail();
        $has = fn (string $c) => in_array($c, $definition['controls'], true);
        $allowedClasses = $scope->classIds($definition['category'] === 'students');
        $rules = ['page' => ['nullable', 'integer', 'min:1', 'max:100000']];

        if ($has('year') || $has('yearOnly')) {
            $rules['year'] = ['nullable', 'integer', Rule::exists('academic_years', 'id')->where('school_id', $school)];
        }

        if ($has('term')) {
            $rules['term'] = ['nullable', 'integer', Rule::exists('academic_terms', 'id')->where('school_id', $school)];
        }

        if ($has('from')) {
            $rules['from'] = ['nullable', 'date_format:Y-m-d'];
            $rules['to'] = ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'];
        }

        if ($has('class')) {
            $rules['class'] = ['nullable', 'integer', Rule::exists('school_classes', 'id')->where('school_id', $school),
                function ($attribute, $value, $fail) use ($allowedClasses) {
                    if ($allowedClasses !== null && ! in_array((int) $value, $allowedClasses, true)) {
                        $fail('Choose one of the classes you teach.');
                    }
                }];
        }

        if ($has('stream')) {
            $rules['stream'] = ['nullable', 'integer', Rule::exists('class_streams', 'id')->where('school_id', $school)];
        }

        if ($has('subject')) {
            $rules['subject'] = ['nullable', 'integer', Rule::exists('subjects', 'id')->where('school_id', $school)];
        }

        if ($has('examination')) {
            $rules['examination'] = ['nullable', 'string', 'size:26', Rule::exists('examinations', 'public_id')->where('school_id', $school)];
        }

        foreach ($definition['choices'] as $name => $choices) {
            if ($has($name)) {
                $rules[$name] = ['nullable', 'string', Rule::in(array_column($choices, 'value'))];
            }
        }

        $data = $request->validate($rules);
        $filters = array_filter($data, fn ($v) => $v !== null && $v !== '');
        $values = array_map(fn ($v) => (string) $v, array_merge(array_fill_keys(array_keys($rules), ''), $filters));
        unset($values['page']);

        return [$filters, $values];
    }

    /**
     * @return array<string, mixed>
     */
    private function options(array $definition, ReportScope $scope): array
    {
        $has = fn (string ...$c) => array_intersect($c, $definition['controls']) !== [];
        $studentsWide = $definition['category'] === 'students' && $scope->studentsSchoolWide();

        return [
            'years' => $has('year', 'term', 'yearOnly') ? $this->yearOptions() : [],
            'classes' => $has('class') ? $this->classOptions($studentsWide ? null : $scope->teacher()) : [],
            'subjects' => $has('subject') ? $this->subjectOptions() : [],
            'examinations' => $has('examination') ? app(AcademicPerformanceReports::class)->examinationOptions() : [],
            'choices' => $definition['choices'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(array $definition): array
    {
        return [
            'key' => $definition['key'], 'title' => $definition['title'], 'description' => $definition['description'],
            'category' => $definition['category'], 'categoryTitle' => ReportCatalogue::CATEGORIES[$definition['category']][0],
        ];
    }

    /**
     * The applied filters in words, for the export heading.
     *
     * @return array<int, string>
     */
    private function filterLabels(array $filters, array $definition): array
    {
        $labels = [];
        $name = fn ($query, $id, $column = 'name') => $query->whereKey($id)->value($column);

        foreach ($filters as $key => $value) {
            $labels[] = match ($key) {
                'year' => 'Year: '.$name(AcademicYear::query(), $value),
                'term' => 'Term: '.$name(AcademicTerm::query(), $value),
                'class' => 'Class: '.$name(SchoolClass::query(), $value),
                'stream' => 'Stream: '.$name(ClassStream::query(), $value),
                'subject' => 'Subject: '.$name(Subject::query(), $value),
                'examination' => 'Examination: '.Examination::query()->where('public_id', $value)->value('name'),
                'from' => 'From '.$value,
                'to' => 'To '.$value,
                default => ucfirst($key).': '.(collect($definition['choices'][$key] ?? [])->firstWhere('value', $value)['label'] ?? $value),
            };
        }

        return $labels;
    }

    private function currency(): ?string
    {
        return app(FinanceSettings::class)->currency();
    }
}
