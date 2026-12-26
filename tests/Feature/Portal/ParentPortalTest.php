<?php

use App\Enums\Communication\DeliveryStatus;
use App\Enums\Finance\FeeCheckoutStatus;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Communication\NotificationDelivery;
use App\Models\Examinations\ReportCard;
use App\Models\Finance\FeeCheckout;
use App\Models\Finance\FeePayment;
use App\Models\People\GuardianStudent;
use App\Services\Communication\FamilyMessages;
use App\Services\Examinations\ReportCardService;
use App\Services\Examinations\ResultPublicationService;
use App\Services\Finance\FinanceSettings;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 12 parent portal. A parent account sees only the children linked to its guardian record in the current school,
| and only what is published or the family's own: a URL, record id or document id of another family is "not found".
*/

beforeEach(function () {
    $this->f = portalSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->ama = $this->f['ama'];
    $this->kofi = $this->f['kofi'];
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][2]);
});

it('shows a parent every linked child and nobody else\'s', function () {
    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('portal/home')
            ->where('children', fn ($children) => collect($children)->pluck('profile.name')->sort()->values()->all() === ['Ama Mensah', 'Yaw Boateng'])
            ->where('teacher', null)
            ->where('student', null)
            ->where('portal.parent', true)
            ->where('portal.children', fn ($children) => collect($children)->pluck('id')->sort()->values()->all() === collect([$this->ama->public_id, $this->f['yaw']->public_id])->sort()->values()->all()));

    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/children/'.$this->ama->public_id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('portal/children/show')
            ->where('profile.name', 'Ama Mensah')
            ->where('profile.class', 'Basic 1 A')
            ->missing('profile.medicalInformation')
            ->missing('profile.supportNeeds'));
});

it('never lets parent A reach parent B\'s child, by URL, record id or document id (security test 1)', function () {
    $amaPayment = payFees($this->bright, $this->owner, $this->ama, '200.00');
    $kofiPayment = payFees($this->bright, $this->owner, $this->kofi, '100.00');
    $kofiInvoice = invoiceOf($this->bright, $this->kofi);
    $parentA = $this->f['parentA'];
    $kofi = $this->kofi->public_id;
    $ama = $this->ama->public_id;

    foreach ([
        "/children/{$kofi}",
        "/children/{$kofi}?tab=fees",
        "/children/{$kofi}/receipts/{$kofiPayment->public_id}",
        "/children/{$kofi}/invoices/{$kofiInvoice->public_id}",
        // Another family's document through one's own child.
        "/children/{$ama}/receipts/{$kofiPayment->public_id}",
        "/children/{$ama}/invoices/{$kofiInvoice->public_id}",
        // A child of another school.
        '/children/'.$this->f['esi']->public_id,
    ] as $path) {
        $this->actingAs($parentA)->get(BRIGHT_PORTAL.$path)->assertNotFound();
    }

    $this->actingAs($parentA)->post(BRIGHT_PORTAL."/children/{$kofi}/payments", [
        'provider' => 'paystack', 'email' => 'akosua@example.test',
        'allocations' => [['invoice_id' => $kofiInvoice->public_id, 'amount' => '100.00']],
    ])->assertNotFound();

    // The family's own documents are there.
    $this->actingAs($parentA)->get(BRIGHT_PORTAL."/children/{$ama}/receipts/{$amaPayment->public_id}")->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    // The school area stays closed to a parent, whatever the URL.
    foreach (['/school/students/'.$kofi, '/school/students', '/school/finance', '/school/finance/accounts/'.$kofi, '/school/parents'] as $path) {
        $this->actingAs($parentA)->get('http://brightfuture.platform.test'.$path)->assertForbidden();
    }

    expect(inSchool($this->bright, fn () => FeeCheckout::query()->count()))->toBe(0);
});

it('loses access to a child as soon as the school removes the link', function () {
    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/children/'.$this->ama->public_id)->assertOk();

    inSchool($this->bright, fn () => GuardianStudent::query()->where('student_id', $this->ama->id)->where('guardian_id', $this->f['akosua']->id)->delete());

    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/children/'.$this->ama->public_id)->assertNotFound();
});

it('shows a parent published results and report cards only', function () {
    $exam = markedExamination($this->bright, $this->owner, $this->f['basic1'], $this->f['brightTerms'], [[$this->ama, 36, 90], [$this->kofi, 20, 45]]);
    $page = fn () => $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/children/'.$this->ama->public_id.'?tab=results');

    // Marks are entered and submitted, but nothing is published yet.
    $page()->assertOk()->assertInertia(fn (Assert $p) => $p->where('tab', 'results')->where('results', []));

    inSchool($this->bright, fn () => app(ResultPublicationService::class)->publish($this->owner, $exam));

    $page()->assertInertia(fn (Assert $p) => $p->has('results', 1)
        ->where('results.0.subjects.0.score', '90.00')
        ->where('results.0.subjects.0.grade', 'A1'));

    // Report cards exist as drafts after publication; the parent sees none until they are published.
    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/children/'.$this->ama->public_id.'?tab=report-cards')
        ->assertInertia(fn (Assert $p) => $p->where('reportCards', []));
    $draft = inSchool($this->bright, fn () => ReportCard::query()->where('student_id', $this->ama->id)->sole());
    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/children/'.$this->ama->public_id.'/report-cards/'.$draft->public_id)->assertNotFound();

    inSchool($this->bright, fn () => app(ReportCardService::class)->publish($this->owner, $exam->fresh()));

    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/children/'.$this->ama->public_id.'?tab=report-cards')
        ->assertInertia(fn (Assert $p) => $p->has('reportCards', 1));
    $card = inSchool($this->bright, fn () => ReportCard::query()->where('student_id', $this->ama->id)->where('status', 'published')->sole());
    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/children/'.$this->ama->public_id.'/report-cards/'.$card->public_id)->assertOk();

    // Kofi's card is not Akosua's, even through her own child's URL.
    $kofiCard = inSchool($this->bright, fn () => ReportCard::query()->where('student_id', $this->kofi->id)->where('status', 'published')->sole());
    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/children/'.$this->ama->public_id.'/report-cards/'.$kofiCard->public_id)->assertNotFound();
});

it('shows the family\'s invoices and payments and starts online payment only through provider verification', function () {
    payFees($this->bright, $this->owner, $this->ama, '200.00');
    configurePaymentProviders();
    app(FinanceSettings::class)->setSubaccount($this->bright, 'paystack', 'ACCT_brightfuture01');
    providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized('https://checkout.paystack.com/portal-access'))]);
    $invoice = invoiceOf($this->bright, $this->ama);

    $this->actingAs($this->f['parentA'])->get(BRIGHT_PORTAL.'/children/'.$this->ama->public_id.'?tab=fees')->assertOk()
        ->assertInertia(fn (Assert $p) => $p->where('fees.summary.balance', '300.00')
            ->has('fees.invoices', 1)->has('fees.payments', 1)
            ->where('payOnline.providers.0.value', 'paystack')
            ->where('payOnline.invoices.0.balance', '300.00'));

    $this->actingAs($this->f['parentA'])->post(BRIGHT_PORTAL.'/children/'.$this->ama->public_id.'/payments', [
        'provider' => 'paystack', 'email' => 'akosua@example.test',
        'allocations' => [['invoice_id' => $invoice->public_id, 'amount' => '300.00']],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $checkout = inSchool($this->bright, fn () => FeeCheckout::query()->sole());
    expect($checkout->status)->toBe(FeeCheckoutStatus::Pending)
        ->and($checkout->initiated_by)->toBe($this->f['parentA']->id)
        // Nothing is recorded as paid until the provider confirms it.
        ->and(inSchool($this->bright, fn () => FeePayment::query()->count()))->toBe(1);

    // Another parent cannot open, verify or follow this checkout.
    $this->actingAs($this->f['parentB'])->get(BRIGHT_PORTAL.'/payments/'.$checkout->public_id)->assertNotFound();
    $this->actingAs($this->f['parentB'])->post(BRIGHT_PORTAL.'/payments/'.$checkout->public_id.'/refresh')->assertNotFound();

    // The provider reports the payment as abandoned: nothing is recorded.
    providerApi(['api.paystack.co/transaction/verify/*' => Http::response(paystackTransaction($checkout->reference, 30000, 'abandoned'))]);
    $this->actingAs($this->f['parentA'])->post(BRIGHT_PORTAL.'/payments/'.$checkout->public_id.'/refresh')->assertRedirect();
    expect(inSchool($this->bright, fn () => FeePayment::query()->count()))->toBe(1);
});

it('confirms a fee payment to the guardians who receive financial messages, once, in their own school', function () {
    $payment = payFees($this->bright, $this->owner, $this->ama, '150.00');

    $notice = $this->f['parentA']->notifications()->sole();
    expect($notice->data['category'])->toBe('payments')
        ->and($notice->school_id)->toBe($this->bright->id)
        ->and($notice->data['url'])->toBe('/portal/children/'.$this->ama->public_id.'?tab=fees')
        ->and($this->f['parentB']->notifications()->count())->toBe(0);

    $deliveries = inSchool($this->bright, fn () => NotificationDelivery::query()->where('dedupe_key', 'payment:'.$payment->id)->get());
    expect($deliveries->pluck('status')->unique()->all())->toBe([DeliveryStatus::Sent])
        ->and($deliveries->where('channel', 'in_app')->count())->toBe(1);

    // Sending the same confirmation again reaches nobody twice.
    inSchool($this->bright, fn () => app(FamilyMessages::class)->paymentReceived($payment));
    expect($this->f['parentA']->notifications()->count())->toBe(1);
});

it('lets a parent update their own contact details but not the links to children', function () {
    $this->actingAs($this->f['parentA'])->put(BRIGHT_PORTAL.'/account/contact', [
        'phone' => '0249998888', 'alternative_phone' => null, 'address_line' => '12 Palm Street', 'city' => 'Kumasi',
        'preferred_contact_method' => 'phone',
    ])->assertSessionHasNoErrors()->assertRedirect();

    $guardian = inSchool($this->bright, fn () => $this->f['akosua']->fresh());
    expect($guardian->phone)->toBe('0249998888')
        ->and($guardian->city)->toBe('Kumasi')
        ->and(inSchool($this->bright, fn () => GuardianStudent::query()->where('guardian_id', $guardian->id)->count()))->toBe(2);

    $log = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'guardians.contact_updated')->sole());
    expect($log->metadata['fields'])->toContain('phone')
        ->and(json_encode($log->metadata))->not->toContain('0249998888');

    // A teacher or other member without a guardian record has no contact form to change.
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->owner));
    $this->actingAs($teacher)->put(BRIGHT_PORTAL.'/account/contact', ['phone' => '0200000000'])->assertNotFound();
});
