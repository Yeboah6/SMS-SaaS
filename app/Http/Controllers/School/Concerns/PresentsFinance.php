<?php

namespace App\Http\Controllers\School\Concerns;

use App\Enums\People\RecordStatus;
use App\Models\Finance\ExpenseCategory;
use App\Models\Finance\FeeCategory;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\Supplier;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Services\Finance\FinanceSettings;
use Illuminate\Http\Request;

/**
 * Shared props for the finance and inventory pages. Option ids are school-scoped internal ids (looked up again by the
 * services through school-scoped models) or public ids for records reached by URL.
 */
trait PresentsFinance
{
    use PresentsAcademics;

    protected function currency(): string
    {
        return app(FinanceSettings::class)->currency();
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function studentBrief(?Student $student): ?array
    {
        if ($student === null) {
            return null;
        }

        $enrolment = $student->relationLoaded('currentEnrolment') ? $student->currentEnrolment : null;

        return [
            'id' => $student->public_id,
            'name' => $student->full_name,
            'admissionNumber' => $student->admission_number,
            'status' => $student->status?->value,
            'class' => $enrolment ? trim(($enrolment->schoolClass?->name ?? '').' '.($enrolment->stream?->name ?? '')) : null,
        ];
    }

    /** The class the student is in now (active enrolment, latest year first), for display. */
    protected function currentClass(Student $student): ?string
    {
        $enrolment = StudentEnrolment::query()->where('student_id', $student->getKey())->active()->with(['schoolClass:id,name', 'stream:id,name'])
            ->latest('id')->first();

        return $enrolment ? trim(($enrolment->schoolClass?->name ?? '').' '.($enrolment->stream?->name ?? '')) : null;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    protected function feeCategoryOptions(bool $activeOnly = true): array
    {
        return FeeCategory::query()->when($activeOnly, fn ($q) => $q->where('status', RecordStatus::Active->value))->orderBy('name')->get(['id', 'name'])
            ->map(fn (FeeCategory $c) => ['value' => (string) $c->getKey(), 'label' => $c->name])->all();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    protected function expenseCategoryOptions(bool $activeOnly = true): array
    {
        return ExpenseCategory::query()->when($activeOnly, fn ($q) => $q->where('status', RecordStatus::Active->value))->orderBy('name')->get(['id', 'name'])
            ->map(fn (ExpenseCategory $c) => ['value' => (string) $c->getKey(), 'label' => $c->name])->all();
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    protected function supplierOptions(): array
    {
        return Supplier::query()->where('status', RecordStatus::Active->value)->orderBy('name')->get(['public_id', 'name'])
            ->map(fn (Supplier $s) => ['value' => $s->public_id, 'label' => $s->name])->all();
    }

    /**
     * Terms of every year, newest first, as flat options ("Term 2 · 2026/2027").
     *
     * @return array<int, array{value: string, label: string}>
     */
    protected function termOptions(): array
    {
        return collect($this->yearOptions())->flatMap(fn (array $year) => collect($year['terms'])
            ->map(fn (array $term) => ['value' => $term['value'], 'label' => $term['label'].' · '.$year['label']]))->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    protected function invoiceRow(FeeInvoice $invoice): array
    {
        return [
            'id' => $invoice->public_id,
            'number' => $invoice->number,
            'kind' => $invoice->kind->value,
            'kindLabel' => $invoice->kind->label(),
            'student' => $this->studentBrief($invoice->student),
            'class' => trim(($invoice->schoolClass?->name ?? '').' '.($invoice->stream?->name ?? '')) ?: null,
            'term' => $invoice->term ? $invoice->term->name.($invoice->academicYear ? ' · '.$invoice->academicYear->name : '') : $invoice->academicYear?->name,
            'issueDate' => $invoice->issue_date->toDateString(),
            'dueDate' => $invoice->due_date->toDateString(),
            'total' => (string) $invoice->total,
            'paid' => (string) $invoice->amount_paid,
            'balance' => $invoice->status->isOpen() ? $invoice->balance()->amount() : '0.00',
            'status' => $invoice->displayStatus(),
            'currency' => $invoice->currency,
        ];
    }

    /**
     * Validated list filters with empty strings for the ones not given (the shape the filter hooks expect).
     *
     * @param  array<string, array<int, mixed>|string>  $rules
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    protected function filters(Request $request, array $rules): array
    {
        $data = $request->validate($rules);
        $values = array_map(fn ($v) => $v === null ? '' : (string) $v, array_merge(array_fill_keys(array_keys($rules), ''), array_filter($data, fn ($v) => $v !== null && ! is_array($v))));
        unset($values['page']);

        return [array_filter($data, fn ($v) => $v !== null && $v !== ''), $values];
    }
}
