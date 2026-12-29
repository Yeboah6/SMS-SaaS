<?php

use App\Enums\InvitationPurpose;
use App\Enums\SchoolRole;
use App\Models\Access\SchoolInvitation;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Examinations\ExaminationPaper;
use App\Models\Finance\FeeRefund;
use App\Models\User;
use App\Notifications\SchoolInvitationNotification;
use App\Services\Authorization\InvitationService;
use App\Services\Finance\ExpenseService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 12 dashboards and access rules across roles: what each role's home shows, that no role gains a permission
| through navigation or dashboards, that platform and school users stay apart, and that portal accounts are linked
| only through an accepted invitation sent to the address on the record.
*/

beforeEach(function () {
    $this->f = portalSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
});

it('builds the school administrator dashboard from real records without academic permissions (security test 6)', function () {
    $admin = schoolManager($this->bright, SchoolRole::SchoolAdministrator);
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][2]);
    payFees($this->bright, $this->owner, $this->f['ama'], '200.00');

    $this->actingAs($admin)->get(BRIGHT_SCHOOL)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/dashboard')
            ->where('financeFocused', false)
            ->where('authorization.permissions', fn ($permissions) => ! collect($permissions)->intersect(['marks.enter', 'report_cards.remark', 'results.publish'])->count()
                && collect($permissions)->contains('announcements.publish'))
            // The summary is a deferred prop: loaded by the browser in a second request once the page is shown.
            ->missing('summary')
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('summary.students.total', 3)
                ->where('summary.students.active', 3)
                ->where('summary.classes.classes', 2)
                ->where('summary.classes.streams', 2)
                ->where('summary.fees.outstanding', '1300.00')
                ->where('summary.fees.collectedToday', '200.00')
                ->has('summary.activity')));

    // The marks and remarks pages stay closed to the administrator, whatever the URL.
    $exam = markedExamination($this->bright, $this->owner, $this->f['basic1'], $this->f['brightTerms'], [[$this->f['ama'], 30, 70], [$this->f['kofi'], 25, 60]]);
    $paper = inSchool($this->bright, fn () => ExaminationPaper::query()->where('examination_id', $exam->id)->firstOrFail());
    $this->actingAs($admin)->get(BRIGHT_SCHOOL."/examinations/{$exam->public_id}/papers/{$paper->public_id}/marks")->assertForbidden();
    $this->actingAs($admin)->post(BRIGHT_SCHOOL."/examinations/{$exam->public_id}/publish")->assertForbidden();
    expect(inSchool($this->bright, fn () => $admin->fresh()->hasPermissionTo('marks.enter')))->toBeFalse();
});

it('gives the accountant a finance workspace without approval rights, and keeps the bursar restricted (security test 5)', function () {
    $accountant = schoolManager($this->bright, SchoolRole::Accountant);
    $bursar = schoolManager($this->bright, SchoolRole::Bursar);
    $expenses = app(ExpenseService::class);
    $category = inSchool($this->bright, fn () => $expenses->saveCategory($this->owner, ['name' => 'Utilities', 'status' => 'active']));
    $expense = inSchool($this->bright, fn () => $expenses->create($accountant, ['expense_category_id' => $category->id, 'description' => 'Electricity', 'amount' => '420.00', 'expense_date' => '2027-01-10', 'payee' => 'ECG']));
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][2]);
    $payment = payFees($this->bright, $this->owner, $this->f['ama'], '200.00');

    $this->actingAs($accountant)->get(BRIGHT_SCHOOL)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/dashboard')->where('financeFocused', true)
            ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('summary.activity', null)));

    $this->actingAs($accountant)->get(BRIGHT_SCHOOL.'/finance')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/finance/dashboard')->missing('dashboard')
            ->loadDeferredProps(fn (Assert $deferred) => $deferred
                ->where('dashboard.invoiceStatus.partiallyPaid', 1)
                ->where('dashboard.invoiceStatus.unpaid', 2)
                ->where('dashboard.expenseSummary.pending.count', 1)
                ->where('dashboard.expenseSummary.pending.amount', '420.00')
                ->where('dashboard.refundsCompleted.count', 0)
                ->has('dashboard.reports', 4)
                ->where('dashboard.activity', fn ($activity) => collect($activity)->pluck('action')->contains('finance.expense.recorded')
                    && collect($activity)->every(fn ($row) => ! array_key_exists('metadata', (array) $row)))));

    // No approval, whatever the URL: the accountant recorded the expense and does not hold expenses.approve.
    $this->actingAs($accountant)->post(BRIGHT_SCHOOL."/finance/expenses/{$expense->public_id}/approve")->assertForbidden();
    expect(inSchool($this->bright, fn () => $expense->fresh()->status->value))->toBe('pending');

    // The bursar cannot refund or reverse.
    $this->actingAs($bursar)->post(BRIGHT_SCHOOL."/finance/payments/{$payment->public_id}/refunds", ['amount' => '50.00', 'reason' => 'Overpaid by mistake', 'channel' => 'cash'])->assertForbidden();
    expect(inSchool($this->bright, fn () => FeeRefund::query()->count()))->toBe(0);

    // Neither reaches the school's communication settings or academic pages.
    foreach (['/communication/templates', '/communication/deliveries', '/communication/announcements/create', '/examinations'] as $path) {
        $this->actingAs($accountant)->get(BRIGHT_SCHOOL.$path)->assertForbidden();
        $this->actingAs($bursar)->get(BRIGHT_SCHOOL.$path)->assertForbidden();
    }
});

it('enforces the same permissions on direct URLs as in the navigation (security test 11)', function () {
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->owner));
    $parent = $this->f['parentA'];
    $nonTeaching = schoolManager($this->bright, SchoolRole::NonTeachingStaff);

    foreach (['/communication/announcements', '/communication/templates', '/communication/deliveries', '/finance', '/access', '/settings/branding', '/parents'] as $path) {
        $this->actingAs($teacher)->get(BRIGHT_SCHOOL.$path)->assertForbidden();
        $this->actingAs($parent)->get(BRIGHT_SCHOOL.$path)->assertForbidden();
    }

    // Portal areas that do not belong to the member are "not found", not empty pages.
    $this->actingAs($parent)->get(BRIGHT_PORTAL.'/teaching')->assertNotFound();
    $this->actingAs($parent)->get(BRIGHT_PORTAL.'/my')->assertNotFound();
    $this->actingAs($teacher)->get(BRIGHT_PORTAL.'/children/'.$this->f['ama']->public_id)->assertNotFound();
    $this->actingAs($nonTeaching)->get(BRIGHT_PORTAL.'/teaching')->assertNotFound();

    // Without the dashboard and without portal access, the school home is refused.
    $none = User::factory()->create();
    joinSchool($none, $this->bright, SchoolRole::NonTeachingStaff);
    inSchool($this->bright, fn () => $none->syncRoles([]));
    $this->actingAs($none)->get(BRIGHT_SCHOOL)->assertForbidden();
    $this->actingAs($none)->get(BRIGHT_PORTAL)->assertForbidden();
});

it('keeps platform and school users apart (security test 10)', function () {
    $platform = makePlatformUser();

    $this->actingAs($platform)->get(BRIGHT_PORTAL)->assertForbidden();
    $this->actingAs($platform)->get(BRIGHT_SCHOOL.'/notifications')->assertForbidden();
    $this->actingAs($platform)->get(BRIGHT_PORTAL.'/children/'.$this->f['ama']->public_id)->assertForbidden();

    $this->actingAs($this->f['parentA'])->get('http://admin.platform.test/platform')->assertForbidden();
    $this->actingAs($this->f['parentA'])->get('http://admin.platform.test/portal')->assertNotFound();
    $this->actingAs($this->owner)->get('http://admin.platform.test/platform')->assertForbidden();
});

it('links a portal account only through an accepted invitation to the address on the record', function () {
    Notification::fake();
    $esi = $this->f['esi'];
    $royal = $this->f['royal'];
    $guardian = guardianOf($royal, $this->f['royalOwner'], [$esi], ['first_name' => 'Yaa', 'last_name' => 'Owusu', 'phone' => '0277000001', 'email' => 'yaa@example.test']);
    $royalAdmin = schoolManager($royal, SchoolRole::SchoolAdministrator);
    $base = 'http://royalacademy.platform.test';

    // A record without an account gets no account automatically, and no access.
    expect(inSchool($royal, fn () => $guardian->fresh()->user_id))->toBeNull();

    $this->actingAs($royalAdmin)->post("{$base}/school/parents/{$guardian->public_id}/portal-invitation")->assertSessionHasNoErrors()->assertRedirect();

    $invitation = inSchool($royal, fn () => SchoolInvitation::query()->sole());
    expect($invitation->purpose)->toBe(InvitationPurpose::GuardianPortal)
        ->and($invitation->guardian_id)->toBe($guardian->id)
        ->and($invitation->email)->toBe('yaa@example.test');

    $token = null;
    Notification::assertSentOnDemand(SchoolInvitationNotification::class, function (SchoolInvitationNotification $n, array $channels, AnonymousNotifiable $notifiable) use (&$token) {
        $token = basename($n->url);

        return $notifiable->routes['mail'] === 'yaa@example.test' && str_contains(implode(' ', $n->intro), 'Esi Owusu');
    });
    $audit = inSchool($royal, fn () => SchoolAuditLog::query()->where('action', 'guardians.portal_invited')->sole());
    expect(json_encode($audit->metadata))->not->toContain($token);

    // If the address on the record changes before acceptance, the invitation no longer links the record.
    inSchool($royal, fn () => $guardian->forceFill(['email' => 'someone.else@example.test'])->save());
    app('auth')->forgetGuards();
    $this->post("{$base}/invitations/{$token}/accept", ['name' => 'Yaa Owusu', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'])
        ->assertSessionHasErrors('invitation');
    expect(inSchool($royal, fn () => $guardian->fresh()->user_id))->toBeNull()
        ->and(User::query()->where('email', 'yaa@example.test')->exists())->toBeFalse();

    // Sent again to the address now on the record, and accepted: the account is linked and sees only Esi.
    $this->actingAs($royalAdmin)->post("{$base}/school/parents/{$guardian->public_id}/portal-invitation")->assertSessionHasNoErrors();
    $token = null;
    Notification::assertSentOnDemand(SchoolInvitationNotification::class, function (SchoolInvitationNotification $n, array $channels, AnonymousNotifiable $notifiable) use (&$token) {
        if ($notifiable->routes['mail'] === 'someone.else@example.test') {
            $token = basename($n->url);
        }

        return true;
    });
    app('auth')->forgetGuards();
    $this->post("{$base}/invitations/{$token}/accept", ['name' => 'Yaa Owusu', 'password' => 'a-strong-password', 'password_confirmation' => 'a-strong-password'])
        ->assertSessionHasNoErrors()->assertRedirect();

    $user = User::query()->where('email', 'someone.else@example.test')->sole();
    expect(inSchool($royal, fn () => $guardian->fresh()->user_id))->toBe($user->id)
        ->and(inSchool($royal, fn () => $user->fresh()->getRoleNames()->all()))->toBe([SchoolRole::Parent->value]);
    $this->actingAs($user)->get(ROYAL_PORTAL.'/children/'.$esi->public_id)->assertOk();
    $this->actingAs($user)->get(BRIGHT_PORTAL)->assertForbidden();

    // Removing access unlinks the record and takes the parent role away; the account itself stays.
    $this->actingAs($royalAdmin)->delete("{$base}/school/parents/{$guardian->public_id}/portal-access")->assertSessionHasNoErrors();
    expect(inSchool($royal, fn () => $guardian->fresh()->user_id))->toBeNull()
        ->and(inSchool($royal, fn () => $user->fresh()->getRoleNames()->all()))->toBe([]);
    $this->actingAs($user->fresh())->get(ROYAL_PORTAL.'/children/'.$esi->public_id)->assertForbidden();
});

it('refuses portal invitations without permission, without an email or without a linked child', function () {
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->owner));
    $admissions = schoolManager($this->bright, SchoolRole::AdmissionsOfficer);
    $loner = guardianOf($this->bright, $this->owner, [], ['first_name' => 'Kojo', 'last_name' => 'Badu', 'phone' => '0277000002', 'email' => 'kojo@example.test']);
    $noEmail = guardianOf($this->bright, $this->owner, [$this->f['kofi']], ['first_name' => 'Ama', 'last_name' => 'Badu', 'phone' => '0277000003']);
    $service = app(InvitationService::class);

    $this->actingAs($teacher)->post(BRIGHT_SCHOOL."/parents/{$loner->public_id}/portal-invitation")->assertForbidden();
    // Managing relationships is not enough: giving accounts needs users.manage as well.
    expect(fn () => inSchool($this->bright, fn () => $service->invitePortal($admissions, $loner, 'http://brightfuture.platform.test')))
        ->toThrow(AuthorizationException::class);

    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/parents/{$loner->public_id}/portal-invitation")->assertSessionHasErrors('portal');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/parents/{$noEmail->public_id}/portal-invitation")->assertSessionHasErrors('portal');
    $this->actingAs($this->owner)->post(BRIGHT_SCHOOL."/parents/{$this->f['akosua']->public_id}/portal-invitation")->assertSessionHasErrors('portal');

    expect(inSchool($this->bright, fn () => SchoolInvitation::query()->count()))->toBe(0);
});
