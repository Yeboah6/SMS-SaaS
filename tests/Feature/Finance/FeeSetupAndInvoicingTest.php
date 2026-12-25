<?php

use App\Enums\Finance\FeeInvoiceKind;
use App\Enums\Finance\FeeInvoiceStatus;
use App\Enums\Finance\FeeStructureStatus;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeeInvoiceItem;
use App\Models\Finance\FeeStructure;
use App\Models\Finance\StudentFeeAssignment;
use App\Services\Finance\FeeInvoiceService;
use App\Services\Finance\FeeSetupService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Fee setup (categories, structures for a year or a term, class-based, mandatory or optional, due dates, activation)
| and invoicing (bulk by class, stream or student, numbering, duplicate prevention, cancellation, additional invoices).
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->year = $this->f['brightYear'];
    $this->terms = $this->f['brightTerms'];
    $this->setup = app(FeeSetupService::class);
});

it('keeps fee category names and codes unique within a school only', function () {
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/fee-categories', ['name' => 'Tuition', 'status' => 'active'])
        ->assertSessionHasErrors('name');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/fee-categories', ['name' => 'Feeding', 'code' => 'TUI', 'status' => 'active'])
        ->assertSessionHasErrors('code');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/fee-categories', ['name' => 'Feeding', 'code' => 'fdg', 'status' => 'active'])
        ->assertSessionHasNoErrors();

    // Royal Academy already has a "Tuition" category of its own; that does not stop Bright Future.
    expect(inSchool($this->bright, fn () => $this->f['tuition']->newQuery()->pluck('code')->sort()->values()->all()))->toBe(['FDG', 'TUI']);
});

it('validates fee structures: periods, classes, amounts and due dates', function () {
    $base = [
        'fee_category_id' => $this->f['tuition']->id, 'academic_year_id' => $this->year->id, 'name' => 'Tuition', 'amount' => '500.00',
        'frequency' => 'termly', 'is_mandatory' => true, 'applies_to_all_classes' => true, 'class_ids' => [],
    ];
    $create = fn (array $data) => inSchool($this->bright, fn () => $this->setup->createStructure($this->owner, $data + $base));

    expect(fn () => $create(['frequency' => 'annual', 'academic_term_id' => $this->terms[2]->id]))->toThrow(ValidationException::class, 'Only a termly fee can be limited to one term.')
        ->and(fn () => $create(['amount' => '0.00']))->toThrow(ValidationException::class, 'The amount must be more than zero.')
        ->and(fn () => $create(['applies_to_all_classes' => false]))->toThrow(ValidationException::class, 'Choose the classes this fee applies to.')
        ->and(fn () => $create(['applies_to_all_classes' => false, 'class_ids' => [$this->f['royalClass']->id]]))->toThrow(ValidationException::class, 'Choose classes of this school.')
        ->and(fn () => $create(['academic_term_id' => $this->f['royalTerms'][2]->id]))->toThrow(ValidationException::class, 'Choose a term of the selected academic year.')
        ->and(fn () => $create(['due_date' => '2027-01-31']))->toThrow(ValidationException::class, 'A fee charged every term needs a number of days');

    $structure = $create(['frequency' => 'one_time', 'name' => 'Admission fee', 'amount' => '150.5', 'due_date' => '2027-01-31']);

    expect($structure->status)->toBe(FeeStructureStatus::Draft)
        ->and((string) $structure->amount)->toBe('150.50')
        ->and($structure->currency)->toBe('GHS');
});

it('refuses to activate a second mandatory fee of the same category for overlapping classes and periods', function () {
    $first = feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->year);
    $termOnly = feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->year, ['status' => 'draft', 'academic_term_id' => $this->terms[3]->id, 'name' => 'Term 3 tuition']);

    expect(fn () => inSchool($this->bright, fn () => $this->setup->activate($this->owner, $termOnly)))
        ->toThrow(ValidationException::class, '“Tuition” already charges this fee category');

    // Two termly fees for different single terms never bill the same period, and different classes never overlap.
    inSchool($this->bright, fn () => $this->setup->deactivate($this->owner, $first));
    $t2 = feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->year, ['academic_term_id' => $this->terms[2]->id, 'name' => 'Term 2 tuition']);
    inSchool($this->bright, fn () => $this->setup->activate($this->owner, $termOnly));
    $feeding = feeCategory($this->bright, $this->owner, 'Feeding');
    feeStructure($this->bright, $this->owner, $feeding, $this->year, ['applies_to_all_classes' => false, 'class_ids' => [$this->f['basic2']->id], 'name' => 'Basic 2 feeding']);
    $basic1 = feeStructure($this->bright, $this->owner, $feeding, $this->year, ['applies_to_all_classes' => false, 'class_ids' => [$this->f['basic1']->id], 'name' => 'Basic 1 feeding']);

    expect(inSchool($this->bright, fn () => FeeStructure::query()->where('status', 'active')->count()))->toBe(4)
        ->and($t2->status)->toBe(FeeStructureStatus::Active)
        ->and($basic1->status)->toBe(FeeStructureStatus::Active);
});

it('bills every enrolled student once per fee and period, by class, stream or student', function () {
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->year);
    feeStructure($this->bright, $this->owner, feeCategory($this->bright, $this->owner, 'Books'), $this->year, [
        'name' => 'Basic 2 books', 'amount' => '120.00', 'frequency' => 'annual', 'applies_to_all_classes' => false, 'class_ids' => [$this->f['basic2']->id],
    ]);

    // Only stream A of Basic 1 first.
    $first = billTerm($this->bright, $this->owner, $this->terms[2], ['class_ids' => [$this->f['basic1']->id], 'stream_ids' => [$this->f['streamA']->id]]);
    expect($first['created'])->toHaveCount(1)->and($first['created'][0]->student_id)->toBe($this->f['ama']->id);

    // Then everyone: Ama is skipped, Kofi gets tuition, Yaw gets tuition and the annual books fee.
    $all = billTerm($this->bright, $this->owner, $this->terms[2]);
    $yaw = invoiceOf($this->bright, $this->f['yaw']);

    expect($all['created'])->toHaveCount(2)->and($all['skipped'])->toBe(1)
        ->and((string) $yaw->total)->toBe('620.00')
        ->and($yaw->kind)->toBe(FeeInvoiceKind::Fees)
        ->and($yaw->due_date->toDateString())->toBe('2027-01-29')
        ->and(inSchool($this->bright, fn () => FeeInvoiceItem::query()->where('fee_invoice_id', $yaw->id)->count()))->toBe(2);

    // Running again bills nobody; next term bills the termly fee again but never the annual one.
    expect(billTerm($this->bright, $this->owner, $this->terms[2])['created'])->toBeEmpty();
    $t3 = billTerm($this->bright, $this->owner, $this->terms[3]);
    expect($t3['created'])->toHaveCount(3)
        ->and((string) inSchool($this->bright, fn () => FeeInvoice::query()->where('academic_term_id', $this->terms[3]->id)->where('student_id', $this->f['yaw']->id)->value('total')))->toBe('500.00');

    // Invoice numbers come from the school's sequence and are unique.
    $numbers = inSchool($this->bright, fn () => FeeInvoice::query()->orderBy('id')->pluck('number'));
    expect($numbers->unique())->toHaveCount(6)->and($numbers->first())->toStartWith('INV-');
});

it('bills optional fees only to the students assigned to them', function () {
    $bus = feeStructure($this->bright, $this->owner, feeCategory($this->bright, $this->owner, 'Transport'), $this->year, ['name' => 'School bus', 'is_mandatory' => false, 'amount' => '200.00']);

    expect(fn () => inSchool($this->bright, fn () => $this->setup->assignStudents($this->owner, $bus, [$this->f['esi']->id])))
        ->toThrow(ValidationException::class, 'Every student must be enrolled this year in a class the fee applies to.');

    inSchool($this->bright, fn () => $this->setup->assignStudents($this->owner, $bus, [$this->f['kofi']->id]));
    $result = billTerm($this->bright, $this->owner, $this->terms[2]);

    expect($result['created'])->toHaveCount(1)
        ->and($result['created'][0]->student_id)->toBe($this->f['kofi']->id)
        ->and(inSchool($this->bright, fn () => StudentFeeAssignment::query()->count()))->toBe(1);
});

it('blocks a duplicate bill at the database even if two runs race', function () {
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->year);
    billTerm($this->bright, $this->owner, $this->terms[2]);
    $line = inSchool($this->bright, fn () => FeeInvoiceItem::query()->whereNotNull('billing_key')->firstOrFail());

    // A second run that read "not billed yet" before the first committed would hit the unique billing key.
    expect(fn () => inSchool($this->bright, fn () => (new FeeInvoiceItem)->forceFill([
        'fee_invoice_id' => $line->fee_invoice_id, 'kind' => 'fee', 'description' => 'Duplicate', 'quantity' => 1,
        'unit_amount' => '500.00', 'amount' => '500.00', 'billing_key' => $line->billing_key,
    ])->save()))->toThrow(UniqueConstraintViolationException::class);
});

it('cancels an unpaid invoice with a reason and lets its fees be billed again', function () {
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->year);
    billTerm($this->bright, $this->owner, $this->terms[2], ['student_ids' => [$this->f['ama']->public_id]]);
    $invoice = invoiceOf($this->bright, $this->f['ama']);

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/invoices/{$invoice->public_id}/cancel", ['reason' => 'no'])->assertSessionHasErrors('reason');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/finance/invoices/{$invoice->public_id}/cancel", ['reason' => 'Billed in the wrong class'])->assertSessionHasNoErrors();

    expect($invoice->refresh()->status)->toBe(FeeInvoiceStatus::Cancelled)
        ->and($invoice->cancellation_reason)->toBe('Billed in the wrong class')
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'finance.invoice.cancelled')->count()))->toBe(1)
        ->and(billTerm($this->bright, $this->owner, $this->terms[2])['created'])->toHaveCount(3);

    // A paid invoice cannot be cancelled.
    $kofi = invoiceOf($this->bright, $this->f['kofi']);
    payFees($this->bright, $this->owner, $this->f['kofi'], '100.00');
    expect(fn () => inSchool($this->bright, fn () => app(FeeInvoiceService::class)->cancel($this->owner, $kofi, 'Wrong student')))
        ->toThrow(ValidationException::class, 'Money has been paid on this invoice.');
});

it('creates an additional invoice only as an explicit, reasoned extra charge', function () {
    $data = [
        'student_id' => $this->f['ama']->public_id, 'issue_date' => '2027-01-15', 'due_date' => '2027-01-31', 'notes' => 'Replacement of a lost textbook',
        'lines' => [['description' => 'Lost Mathematics textbook', 'quantity' => 1, 'unit_amount' => '85.00'], ['description' => 'Library card', 'quantity' => 2, 'unit_amount' => '2.50']],
    ];

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/invoices', ['notes' => ''] + $data)->assertSessionHasErrors('notes');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL.'/finance/invoices', $data)->assertSessionHasNoErrors()->assertRedirect();

    $invoice = invoiceOf($this->bright, $this->f['ama']);
    expect($invoice->kind)->toBe(FeeInvoiceKind::Additional)
        ->and((string) $invoice->total)->toBe('90.00')
        ->and(inSchool($this->bright, fn () => FeeInvoiceItem::query()->where('fee_invoice_id', $invoice->id)->whereNotNull('billing_key')->count()))->toBe(0);
});

it('marks unpaid invoices overdue after their due date and shows them over HTTP', function () {
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->year, ['due_days' => 3]);
    billTerm($this->bright, $this->owner, $this->terms[2]);
    $invoice = invoiceOf($this->bright, $this->f['ama']);

    expect($invoice->displayStatus())->toBe('issued');
    $this->travelTo(now()->addDays(5));
    expect($invoice->refresh()->displayStatus())->toBe('overdue');

    $this->actingAs($this->owner);
    $this->get(BRIGHT_SCHOOL.'/finance/invoices?status=overdue')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/finance/invoices/index')->has('invoices.data', 3));
    $pdf = $this->get(BRIGHT_SCHOOL."/finance/invoices/{$invoice->public_id}/pdf")->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')->and(str_starts_with($pdf->getContent(), '%PDF-'))->toBeTrue();
});

it('locks the amount and period of a fee once it has been billed, and keeps billed fees', function () {
    $structure = feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->year);
    billTerm($this->bright, $this->owner, $this->terms[2]);
    $data = [
        'fee_category_id' => $structure->fee_category_id, 'academic_year_id' => $this->year->id, 'name' => 'Tuition (renamed)', 'amount' => '550.00',
        'frequency' => 'termly', 'is_mandatory' => true, 'applies_to_all_classes' => true, 'class_ids' => [], 'due_days' => 14,
    ];

    expect(fn () => inSchool($this->bright, fn () => $this->setup->updateStructure($this->owner, $structure, $data)))
        ->toThrow(ValidationException::class, 'This fee has already been billed')
        ->and(inSchool($this->bright, fn () => $this->setup->updateStructure($this->owner, $structure, ['amount' => '500.00'] + $data))->name)->toBe('Tuition (renamed)');

    $this->actingAs($this->owner)->delete(BRIGHT_SCHOOL."/finance/fee-structures/{$structure->public_id}")->assertSessionHasErrors('status');
    expect(inSchool($this->bright, fn () => FeeStructure::query()->whereKey($structure->id)->exists()))->toBeTrue();
});
