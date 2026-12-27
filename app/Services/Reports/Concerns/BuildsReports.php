<?php

namespace App\Services\Reports\Concerns;

use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Phase 14. The report format shared with the Phase 11 finance and inventory reports, so one page and one exporter
 * serve every report: columns (key, label, type), rows, optional totals, summary chips, the period and scope the
 * figures cover, an optional chart over the rows, notes, and pagination for reports that list individual records.
 *
 * Column types: text, number, percent, money, date, datetime, status.
 */
trait BuildsReports
{
    /**
     * @return array{key: string, label: string, type: string}
     */
    protected function col(string $key, string $label, string $type = 'text'): array
    {
        return ['key' => $key, 'label' => $label, 'type' => $type];
    }

    /** Percentage with one decimal, or null when there is nothing to divide by (never a misleading 0 %). */
    protected function rate(int|float $part, int|float $whole): ?float
    {
        return $whole > 0 ? round($part * 100 / $whole, 1) : null;
    }

    /**
     * Pages a query of individual records. With $page null (a download) every row is returned, up to $limit + 1 so the
     * caller can tell that the download is too big.
     *
     * @param  array{page: int, perPage: int}|null  $page
     * @return array{rows: array<int, array<string, mixed>>, pagination: array<string, int|null>|null}
     */
    protected function pageOf(Builder $query, ?array $page, callable $map, ?int $limit = null): array
    {
        if ($page === null) {
            $limit ??= (int) config('reports.export_max_rows');

            return ['rows' => $query->limit($limit + 1)->get()->map($map)->values()->all(), 'pagination' => null];
        }

        $paginator = $query->paginate($page['perPage'], ['*'], 'page', $page['page']);

        return [
            'rows' => collect($paginator->items())->map($map)->values()->all(),
            'pagination' => [
                'currentPage' => $paginator->currentPage(), 'lastPage' => $paginator->lastPage(),
                'from' => $paginator->firstItem(), 'to' => $paginator->lastItem(), 'total' => $paginator->total(),
            ],
        ];
    }

    /** Pages an already-built list (a computed report rather than a query). */
    protected function pageArray(array $rows, ?array $page): array
    {
        if ($page === null) {
            return ['rows' => $rows, 'pagination' => null];
        }

        $total = count($rows);
        $last = max(1, (int) ceil($total / $page['perPage']));
        $current = min(max(1, $page['page']), $last);
        $slice = array_slice($rows, ($current - 1) * $page['perPage'], $page['perPage']);

        return ['rows' => $slice, 'pagination' => ['currentPage' => $current, 'lastPage' => $last,
            'from' => $slice === [] ? null : ($current - 1) * $page['perPage'] + 1, 'to' => $slice === [] ? null : ($current - 1) * $page['perPage'] + count($slice), 'total' => $total]];
    }

    /**
     * Date range of a term or year filter, else the from/to filters, else $default (days back from today) when given.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: ?string, 1: ?string, 2: ?string} from, to and a label
     */
    protected function range(array $filters, ?int $defaultDays = null): array
    {
        if (! empty($filters['term'])) {
            $term = AcademicTerm::query()->with('academicYear:id,name')->find($filters['term']);

            if ($term !== null) {
                return [$term->start_date->toDateString(), $term->end_date->toDateString(), $term->name.' · '.$term->academicYear?->name];
            }
        }

        if (! empty($filters['year'])) {
            $year = AcademicYear::query()->find($filters['year']);

            if ($year !== null) {
                return [$year->start_date->toDateString(), $year->end_date->toDateString(), $year->name];
            }
        }

        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? null;

        if ($from === null && $to === null && $defaultDays !== null) {
            $to = Carbon::today()->toDateString();
            $from = Carbon::today()->subDays($defaultDays - 1)->toDateString();
        }

        return [$from, $to, $from || $to ? null : 'All time'];
    }

    /**
     * @return array{from: ?string, to: ?string, label: ?string}
     */
    protected function period(?string $from, ?string $to, ?string $label = null): array
    {
        return ['from' => $from, 'to' => $to, 'label' => $label];
    }

    /** "Kofi A. Asante" style name from a row that has first/middle/last name columns. */
    protected function personName(object $row): string
    {
        return trim(implode(' ', array_filter([$row->first_name ?? null, $row->middle_name ?? null, $row->last_name ?? null])));
    }
}
