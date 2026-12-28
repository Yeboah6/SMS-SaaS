<?php

/*
| Phase 15: real concurrency checks with independent PHP processes and separate MySQL connections.
|
| Not part of the Pest suite. Each scenario is set up once, then several worker processes are started at the same
| moment (each boots the application, waits for a shared start time, and performs one operation), then the invariants
| are checked. Run it with tests/Concurrency/run.sh.
|
|   php tests/Concurrency/race.php reset
|   php tests/Concurrency/race.php setup <scenario>
|   php tests/Concurrency/race.php work  <scenario> <worker> <startAt>
|   php tests/Concurrency/race.php check <scenario>
|
| Safety: refuses to run unless DB_DATABASE is set in the environment and names a database ending in "_testing".
| Files go to a temporary disk root, mail to the array mailer, logs nowhere, cache to the in-process array store.
*/

use App\Enums\Finance\PaymentMethodType;
use App\Enums\SchoolFileCategory;
use App\Enums\SchoolRole;
use App\Enums\Storage\StorageCategory;
use App\Models\Finance\Discount;
use App\Models\Finance\Expense;
use App\Models\Finance\FeeInvoice;
use App\Models\Finance\FeePayment;
use App\Models\Inventory\InventoryItem;
use App\Models\Payments\Payment;
use App\Models\People\Student;
use App\Models\Platform\School;
use App\Models\Sms\SmsMessage;
use App\Models\User;
use App\Services\Finance\ExpenseService;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\ReductionService;
use App\Services\Inventory\SaleService;
use App\Services\Payments\PaymentService;
use App\Services\Payments\PaymentVerificationService;
use App\Services\Payments\WebhookProcessingService;
use App\Services\Sms\SmsSender;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Students\ActiveStudentCounter;
use App\Services\Students\EnrolmentService;
use App\Services\Subscriptions\SmsWalletService;
use App\Services\Tenancy\SchoolContext;
use App\Services\Tenancy\SchoolStorage;
use App\Support\Money;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

$root = dirname(__DIR__, 2);
$database = getenv('DB_DATABASE');

if (! is_string($database) || ! str_ends_with($database, '_testing')) {
    fwrite(STDERR, "Set DB_DATABASE to a *_testing database.\n");
    exit(2);
}

// The test helpers use Pest's test()->travelTo(); here it moves the process clock. Defined before Composer's autoloader
// loads Pest's own test() (which is only declared when no test() exists yet).
if (! function_exists('test')) {
    function test(): object
    {
        return new class
        {
            public function travelTo($date): void
            {
                Carbon::setTestNow($date);
                CarbonImmutable::setTestNow($date);
            }
        };
    }
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== $database) {
    fwrite(STDERR, 'Refusing to run on '.DB::connection()->getDatabaseName()."\n");
    exit(2);
}

$tmp = sys_get_temp_dir().'/sms-saas-race-'.$database;
@mkdir($tmp.'/disk', 0777, true);
config([
    'filesystems.disks.local.root' => $tmp.'/disk',
    'mail.default' => 'array',
    'logging.default' => 'null',
    'cache.default' => 'array',
    'queue.default' => 'null',
]);

foreach (glob($root.'/tests/Helpers/*.php') as $helper) {
    require_once $helper;
}

require_once $root.'/tests/Feature/Tenancy/Helpers.php';

$stateFile = $tmp.'/state.json';
$mode = $argv[1] ?? '';
$scenario = $argv[2] ?? '';
$out = fn (array $data) => print json_encode($data, JSON_UNESCAPED_SLASHES)."\n";
$state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : [];
$save = function (array $data) use ($stateFile, $out): void {
    $data['now'] = now()->toDateTimeString();
    file_put_contents($stateFile, json_encode($data));
    $out(['setup' => $data]);
};

if (isset($state['now']) && $mode !== 'setup' && $mode !== 'reset') {
    Carbon::setTestNow($state['now']);
    CarbonImmutable::setTestNow($state['now']);
}

$school = fn (string $key = 'school') => School::query()->findOrFail($state[$key]);
$user = fn (string $key) => User::query()->findOrFail($state[$key]);

// ------------------------------------------------------------------------------------------------- reset
if ($mode === 'reset') {
    DB::statement('SET FOREIGN_KEY_CHECKS=0');

    foreach (DB::select('SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = \'BASE TABLE\'') as $t) {
        if ($t->t !== 'migrations') {
            DB::table($t->t)->delete();
        }
    }

    DB::statement('SET FOREIGN_KEY_CHECKS=1');
    @unlink($stateFile);
    $out(['reset' => $database]);
    exit(0);
}

// ------------------------------------------------------------------------------------------------- setup
if ($mode === 'setup') {
    match ($scenario) {
        // The last two seats of a school's student capacity; eight enrolments at once.
        'capacity' => (function () use ($save) {
            $f = peopleSchools(2);
            $class = makeClass($f['bright']);
            $manager = schoolManager($f['bright']);
            $students = collect(range(1, 8))->map(fn ($i) => makeApplicant($f['bright'], $manager, ['first_name' => "Pupil{$i}", 'last_name' => 'Race', 'gender' => 'female'])->id)->all();
            $save(['school' => $f['bright']->id, 'manager' => $manager->id, 'year' => $f['brightYear']->id, 'class' => $class->id, 'students' => $students, 'expect' => 2]);
        })(),

        // Three purchased SMS credits (and whatever the plan includes, read back below); six queued one-credit texts
        // handed to the provider by eight workers at once, two of the texts by two workers each.
        'sms-wallet' => (function () use ($save) {
            $f = peopleSchools(50);
            smsProvider();
            smsCredits($f['bright'], 3);
            $messages = collect(range(1, 6))->map(fn ($i) => queueSms($f['bright'], '+2332440000'.$i)->id)->all();
            $balance = app(SmsWalletService::class)->balance($f['bright']);
            $save(['school' => $f['bright']->id, 'messages' => $messages, 'credits' => $balance]);
        })(),

        // Three exercise books in stock; eight sales of one book at once.
        'stock' => (function () use ($save) {
            $f = financeSchools();
            $item = inventoryItem($f['bright'], $f['owner']);
            receiveStock($f['bright'], $f['owner'], $item, 3, '2.00');
            paymentMethod($f['bright']);
            $save(['school' => $f['bright']->id, 'owner' => $f['owner']->id, 'item' => $item->public_id, 'itemId' => $item->id, 'student' => $f['ama']->public_id, 'stock' => 3]);
        })(),

        // One confirmed cash payment of 500.00; eight refunds of the whole amount at once.
        'refund' => (function () use ($save) {
            $f = financeSchools();
            feeStructure($f['bright'], $f['owner'], $f['tuition'], $f['brightYear']);
            billTerm($f['bright'], $f['owner'], $f['brightTerms'][2]);
            $payment = payFees($f['bright'], $f['owner'], $f['ama'], '500.00');
            $save(['school' => $f['bright']->id, 'owner' => $f['owner']->id, 'payment' => $payment->id, 'method' => paymentMethod($f['bright'])->id]);
        })(),

        // One invoice of 500.00; eight cash payments of 300.00 at once (oldest invoice first), plus four workers
        // recording the same mobile money transaction reference.
        'allocation' => (function () use ($save) {
            $f = financeSchools();
            feeStructure($f['bright'], $f['owner'], $f['tuition'], $f['brightYear']);
            billTerm($f['bright'], $f['owner'], $f['brightTerms'][2]);
            $save(['school' => $f['bright']->id, 'owner' => $f['owner']->id, 'student' => $f['ama']->public_id, 'studentId' => $f['ama']->id,
                'cash' => paymentMethod($f['bright'])->id, 'momo' => paymentMethod($f['bright'], PaymentMethodType::MobileMoney)->id]);
        })(),

        // One pending discount requested by the accountant; two other approvers approve and reject at once.
        'approval' => (function () use ($save) {
            $f = financeSchools();
            $accountant = schoolManager($f['bright'], SchoolRole::Accountant);
            $head = schoolManager($f['bright'], SchoolRole::Headteacher);
            $discount = inSchool($f['bright'], fn () => app(ReductionService::class)->createDiscount($accountant, [
                'name' => 'Staff child', 'discount_type' => 'percentage', 'value' => '10', 'target' => 'student', 'student_id' => $f['ama']->public_id,
                'school_class_id' => null, 'fee_category_id' => null, 'academic_year_id' => $f['brightYear']->id, 'academic_term_id' => null, 'reason' => 'Parent teaches here',
            ]));
            $save(['school' => $f['bright']->id, 'owner' => $f['owner']->id, 'head' => $head->id, 'discount' => $discount->id]);
        })(),

        // An approved discount; eight revocations at once (the proprietor and the headteacher in turn).
        'revoke' => (function () use ($save) {
            $f = financeSchools();
            $accountant = schoolManager($f['bright'], SchoolRole::Accountant);
            $head = schoolManager($f['bright'], SchoolRole::Headteacher);
            $discount = inSchool($f['bright'], function () use ($f, $accountant) {
                $discount = app(ReductionService::class)->createDiscount($accountant, [
                    'name' => 'Staff child', 'discount_type' => 'percentage', 'value' => '10', 'target' => 'student', 'student_id' => $f['ama']->public_id,
                    'school_class_id' => null, 'fee_category_id' => null, 'academic_year_id' => $f['brightYear']->id, 'academic_term_id' => null, 'reason' => 'Parent teaches here',
                ]);
                app(ReductionService::class)->approve($f['owner'], $discount, 'Approved');

                return $discount->refresh();
            });
            $save(['school' => $f['bright']->id, 'owner' => $f['owner']->id, 'head' => $head->id, 'discount' => $discount->id, 'status' => $discount->status->value]);
        })(),

        // A pending expense (420.00) recorded by the accountant, and a pending discount (10%) requested by the accountant:
        // the proprietor approves while the accountant edits (the amount to 999.00, the value to 50%), from copies loaded
        // before the start, as a page request loads its record before acting.
        'expense-edit', 'discount-edit' => (function () use ($save) {
            $f = financeSchools();
            $accountant = schoolManager($f['bright'], SchoolRole::Accountant);
            [$expense, $discount] = inSchool($f['bright'], function () use ($f, $accountant) {
                $expenses = app(ExpenseService::class);
                $category = $expenses->saveCategory($f['owner'], ['name' => 'Utilities', 'status' => 'active']);
                $expense = $expenses->create($accountant, ['expense_category_id' => $category->id, 'description' => 'Electricity', 'amount' => '420.00', 'expense_date' => '2027-01-10']);
                $discount = app(ReductionService::class)->createDiscount($accountant, [
                    'name' => 'Staff child', 'discount_type' => 'percentage', 'value' => '10', 'target' => 'student', 'student_id' => $f['ama']->public_id,
                    'school_class_id' => null, 'fee_category_id' => null, 'academic_year_id' => $f['brightYear']->id, 'academic_term_id' => null, 'reason' => 'Parent teaches here',
                ]);

                return [$expense, $discount];
            });
            $save(['school' => $f['bright']->id, 'owner' => $f['owner']->id, 'accountant' => $accountant->id, 'expense' => $expense->id, 'category' => $expense->expense_category_id,
                'discount' => $discount->id, 'student' => $f['ama']->public_id, 'year' => $f['brightYear']->id]);
        })(),

        // A 1 MB storage quota (1,048,576 bytes); eight uploads of 300 KB at once: room for three.
        'storage' => (function () use ($save) {
            $f = peopleSchools(50, royalSubscribed: true);
            setStorage($f['bright'], 1);
            $save(['school' => $f['bright']->id, 'quota' => 1024 * 1024, 'size' => 300 * 1024]);
        })(),

        // A pending SaaS invoice paid at Paystack: four webhook deliveries of the same event and four return-page
        // verifications arrive at once.
        'webhook' => (function () use ($save) {
            configurePaymentProviders();
            $f = twoSchools();
            seedPlans();
            $invoice = pendingSubscriptionInvoice($f['bright']);
            $payer = schoolManager($f['bright']);
            providerApi(['api.paystack.co/transaction/initialize' => Http::response(paystackInitialized())]);
            inSchool($f['bright'], fn () => app(PaymentService::class)->checkout($payer, $invoice, 'paystack', null));
            $attempt = lastAttempt($invoice);
            $save(['school' => $f['bright']->id, 'invoice' => $invoice->id, 'reference' => $attempt->reference,
                'minor' => (int) Money::of($invoice->amount, $invoice->currency)->minor(),
                'before' => ['payments' => DB::table('payments')->where('invoice_id', $invoice->id)->pluck('status')->all(), 'receipts' => DB::table('receipts')->count(),
                    'subscription_periods' => DB::table('subscription_periods')->where('school_id', $f['bright']->id)->count(),
                    'subscription' => DB::table('school_subscriptions')->where('school_id', $f['bright']->id)->value('status'), 'invoice' => $invoice->status->value]]);
        })(),
        default => throw new InvalidArgumentException("Unknown scenario {$scenario}"),
    };

    exit(0);
}

// ------------------------------------------------------------------------------------------------- work
if ($mode === 'work') {
    $worker = (int) ($argv[3] ?? 0);
    $startAt = (float) ($argv[4] ?? 0);
    $context = app(SchoolContext::class);

    // Everything is loaded before the start, so that the workers really meet in the database.
    $operation = match ($scenario) {
        'capacity' => (function () use ($state, $school, $user, $worker, $context) {
            $context->set($school());
            $actor = $user('manager');
            $student = Student::query()->findOrFail($state['students'][$worker]);

            return fn () => app(EnrolmentService::class)->enrol($actor, $student, ['academic_year_id' => $state['year'], 'school_class_id' => $state['class']]);
        })(),
        'sms-wallet' => (function () use ($state, $school, $worker, $context) {
            $context->set($school());

            return fn () => app(SmsSender::class)->send($state['messages'][$worker % count($state['messages'])]);
        })(),
        'stock' => (function () use ($state, $school, $user, $context) {
            $context->set($school());
            $actor = $user('owner');
            $method = paymentMethod($school());

            return fn () => app(SaleService::class)->sell($actor, [
                'student_id' => $state['student'], 'sale_date' => now()->toDateString(), 'payment' => 'paid', 'school_payment_method_id' => $method->id,
                'items' => [['inventory_item_id' => $state['item'], 'quantity' => 1]],
            ]);
        })(),
        'refund' => (function () use ($state, $school, $user, $context) {
            $context->set($school());
            $actor = $user('owner');
            $payment = FeePayment::query()->findOrFail($state['payment']);

            return fn () => app(FeePaymentService::class)->refund($actor, $payment, [
                'amount' => '500.00', 'channel' => 'school', 'school_payment_method_id' => $state['method'],
                'refunded_on' => now()->toDateString(), 'reason' => 'Left the school',
            ]);
        })(),
        'allocation' => (function () use ($state, $school, $user, $worker, $context) {
            $context->set($school());
            $actor = $user('owner');
            $momo = $worker >= 8;

            return fn () => app(FeePaymentService::class)->record($actor, [
                'student_id' => $state['student'], 'amount' => $momo ? '50.00' : '300.00', 'payment_date' => now()->toDateString(),
                'school_payment_method_id' => $momo ? $state['momo'] : $state['cash'], 'transaction_reference' => $momo ? 'MOMO-RACE-1' : null, 'allocations' => [],
            ]);
        })(),
        'approval' => (function () use ($state, $school, $user, $worker, $context) {
            $context->set($school());
            $actor = $user($worker % 2 === 0 ? 'owner' : 'head');
            $discount = Discount::query()->findOrFail($state['discount']);

            return $worker % 2 === 0
                ? fn () => app(ReductionService::class)->approve($actor, $discount, "Approved by worker {$worker}")
                : fn () => app(ReductionService::class)->reject($actor, $discount, "Rejected by worker {$worker}");
        })(),
        'revoke' => (function () use ($state, $school, $user, $worker, $context) {
            $context->set($school());
            $actor = $user($worker % 2 === 0 ? 'owner' : 'head');
            $discount = Discount::query()->findOrFail($state['discount']);

            return fn () => app(ReductionService::class)->revoke($actor, $discount, "Revoked by worker {$worker}");
        })(),
        'expense-edit' => (function () use ($state, $school, $user, $worker, $context) {
            $context->set($school());
            $expense = Expense::query()->findOrFail($state['expense']);

            return $worker % 2 === 0
                ? fn () => app(ExpenseService::class)->approve($user('owner'), $expense, "Approved by worker {$worker}")->status->value
                : fn () => app(ExpenseService::class)->update($user('accountant'), $expense, [
                    'expense_category_id' => $state['category'], 'description' => 'Electricity', 'amount' => '999.00', 'expense_date' => '2027-01-10',
                ])->amount;
        })(),
        'discount-edit' => (function () use ($state, $school, $user, $worker, $context) {
            $context->set($school());
            $discount = Discount::query()->findOrFail($state['discount']);

            return $worker % 2 === 0
                ? fn () => app(ReductionService::class)->approve($user('owner'), $discount, "Approved by worker {$worker}")
                : fn () => app(ReductionService::class)->updateDiscount($user('accountant'), $discount, [
                    'name' => 'Staff child', 'discount_type' => 'percentage', 'value' => '50', 'target' => 'student', 'student_id' => $state['student'],
                    'school_class_id' => null, 'fee_category_id' => null, 'academic_year_id' => $state['year'], 'academic_term_id' => null, 'reason' => 'Parent teaches here',
                ])->value;
        })(),
        'storage' => (function () use ($state, $school, $worker, $context) {
            $context->set($school());
            $file = UploadedFile::fake()->create("upload-{$worker}.pdf", (int) ($state['size'] / 1024), 'application/pdf');
            $directory = app(SchoolStorage::class)->directory(SchoolFileCategory::Documents).'/race';

            return fn () => app(SchoolStorageUsage::class)->store(StorageCategory::StudentDocuments, $directory, $file, "race-{$worker}.pdf");
        })(),
        'webhook' => (function () use ($state, $worker) {
            configurePaymentProviders();
            config(['queue.default' => 'sync']);
            providerApi(['api.paystack.co/transaction/verify/*' => fn (ClientRequest $r) => Http::response(paystackTransaction($state['reference'], $state['minor']))]);

            if ($worker % 2 === 0) {
                $body = paystackWebhook('charge.success', $state['reference'], $state['minor']);
                $request = Request::create('/webhooks/payments/paystack', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_PAYSTACK_SIGNATURE' => paystackSignature($body)], $body);

                return fn () => app(WebhookProcessingService::class)->receive($request, 'paystack')->getStatusCode();
            }

            $payment = app(SchoolContext::class)->runAsPlatform(fn () => Payment::query()->where('invoice_id', $state['invoice'])->firstOrFail());

            return fn () => app(SchoolContext::class)->runAsPlatform(fn () => app(PaymentVerificationService::class)->verifyPayment($payment, 'return'))?->status?->value;
        })(),
        default => throw new InvalidArgumentException("Unknown scenario {$scenario}"),
    };

    while (microtime(true) < $startAt) {
        usleep(500);
    }

    $started = microtime(true);

    try {
        $result = $operation();
        $out(['worker' => $worker, 'ok' => true, 'result' => is_scalar($result) ? $result : (is_object($result) ? class_basename($result) : null), 'started' => round($started - $startAt, 3), 'ms' => (int) ((microtime(true) - $started) * 1000)]);
    } catch (Throwable $e) {
        $out(['worker' => $worker, 'ok' => false, 'error' => class_basename($e).': '.mb_substr($e->getMessage(), 0, 160), 'started' => round($started - $startAt, 3), 'ms' => (int) ((microtime(true) - $started) * 1000)]);
    }

    exit(0);
}

// ------------------------------------------------------------------------------------------------- check
if ($mode === 'check') {
    $context = app(SchoolContext::class);
    $context->set($school());

    $facts = match ($scenario) {
        'capacity' => [
            'active_enrolments' => DB::table('student_enrolments')->where('school_id', $state['school'])->where('status', 'active')->count(),
            'counter' => $context->runAsPlatform(fn () => app(ActiveStudentCounter::class)->activeCount($school())),
            'permitted' => $state['expect'],
        ],
        'sms-wallet' => [
            'balance' => app(SmsWalletService::class)->balance($school()),
            'charged_messages' => SmsMessage::query()->where('charged_credits', '>', 0)->count(),
            'charged_credits' => (int) SmsMessage::query()->sum('charged_credits'),
            'statuses' => SmsMessage::query()->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status')->all(),
            'consume_entries' => DB::table('sms_wallet_transactions')->where('school_id', $state['school'])->where('type', 'consumption')->count(),
            'wallet_check' => app(SmsWalletService::class)->check($school()),
        ],
        'stock' => [
            'on_hand' => InventoryItem::query()->findOrFail($state['itemId'])->quantity_on_hand,
            'completed_sales' => DB::table('inventory_sales')->where('school_id', $state['school'])->where('status', 'completed')->count(),
            'sale_movements' => DB::table('inventory_stock_movements')->where('school_id', $state['school'])->where('type', 'sale')->sum('quantity'),
            'ledger_last' => DB::table('inventory_stock_movements')->where('inventory_item_id', $state['itemId'])->orderByDesc('id')->value('quantity_after'),
        ],
        'refund' => [
            'payment' => FeePayment::query()->findOrFail($state['payment'])->only(['amount', 'refunded_amount', 'status']),
            'refunds' => DB::table('fee_refunds')->where('fee_payment_id', $state['payment'])->count(),
            'refunded_total' => (string) DB::table('fee_refunds')->where('fee_payment_id', $state['payment'])->sum('amount'),
            'allocations_refunded' => (string) DB::table('fee_payment_allocations')->where('fee_payment_id', $state['payment'])->sum('refunded_amount'),
            'invoice_paid' => FeeInvoice::query()->where('student_id', FeePayment::query()->findOrFail($state['payment'])->student_id)->value('amount_paid'),
        ],
        'allocation' => [
            'invoices' => FeeInvoice::query()->where('student_id', $state['studentId'])->get(['total', 'amount_paid', 'status'])->map(fn ($i) => $i->only(['total', 'amount_paid', 'status']))->all(),
            'allocated_per_invoice' => DB::table('fee_payment_allocations')->join('fee_invoices', 'fee_invoices.id', '=', 'fee_payment_allocations.fee_invoice_id')
                ->where('fee_invoices.student_id', $state['studentId'])->groupBy('fee_invoice_id')->selectRaw('fee_invoice_id, SUM(fee_payment_allocations.amount) as allocated')->pluck('allocated', 'fee_invoice_id')->all(),
            'payments' => FeePayment::query()->where('student_id', $state['studentId'])->count(),
            'paid_total' => (string) FeePayment::query()->where('student_id', $state['studentId'])->sum('amount'),
            'momo_payments' => FeePayment::query()->where('transaction_reference', 'MOMO-RACE-1')->count(),
            'receipt_numbers_unique' => FeePayment::query()->count() === FeePayment::query()->distinct()->count('receipt_number'),
        ],
        'approval' => [
            'discount' => Discount::query()->findOrFail($state['discount'])->only(['status', 'decided_by', 'decision_note']),
            'decision_audits' => DB::table('school_audit_logs')->where('school_id', $state['school'])->whereIn('action', ['finance.discount.approved', 'finance.discount.rejected'])->count(),
        ],
        'revoke' => [
            'discount' => Discount::query()->findOrFail($state['discount'])->only(['status', 'decided_by', 'decision_note']),
            'revocation_audits' => DB::table('school_audit_logs')->where('school_id', $state['school'])->where('action', 'finance.discount.revoked')->count(),
        ],
        'expense-edit' => (function () use ($state) {
            $expense = Expense::query()->findOrFail($state['expense']);
            $approval = DB::table('school_audit_logs')->where('auditable_type', $expense->getMorphClass())->where('auditable_id', $expense->id)->where('action', 'finance.expense.approved')->first();

            return [
                'status' => $expense->status->value, 'amount' => (string) $expense->amount,
                'approved_amount' => $approval ? json_decode($approval->metadata, true)['amount'] ?? null : null,
                'approvals' => DB::table('school_audit_logs')->where('auditable_id', $expense->id)->where('action', 'finance.expense.approved')->count(),
                'edits' => DB::table('school_audit_logs')->where('auditable_id', $expense->id)->where('action', 'finance.expense.updated')->count(),
                'edits_after_approval' => $approval ? DB::table('school_audit_logs')->where('auditable_id', $expense->id)->where('action', 'finance.expense.updated')->where('id', '>', $approval->id)->count() : 0,
            ];
        })(),
        'discount-edit' => (function () use ($state) {
            $discount = Discount::query()->findOrFail($state['discount']);
            $approval = DB::table('school_audit_logs')->where('auditable_id', $discount->id)->where('action', 'finance.discount.approved')->first();

            return [
                'status' => $discount->status->value, 'value' => (string) $discount->value,
                'approvals' => DB::table('school_audit_logs')->where('auditable_id', $discount->id)->where('action', 'finance.discount.approved')->count(),
                'edits' => DB::table('school_audit_logs')->where('auditable_id', $discount->id)->where('action', 'finance.discount.updated')->count(),
                'edits_after_approval' => $approval ? DB::table('school_audit_logs')->where('auditable_id', $discount->id)->where('action', 'finance.discount.updated')->where('id', '>', $approval->id)->count() : 0,
            ];
        })(),
        'storage' => [
            'used_bytes' => app(SchoolStorageUsage::class)->usedBytes($school()),
            'quota_bytes' => app(SchoolStorageUsage::class)->quotaBytes($school()),
            'files_recorded' => DB::table('stored_files')->where('school_id', $state['school'])->whereNull('deleted_at')->count(),
            'files_on_disk' => count(Storage::disk('local')->files(app(SchoolStorage::class)->directory(SchoolFileCategory::Documents).'/race')),
        ],
        'webhook' => $context->runAsPlatform(fn () => [
            'payments' => Payment::query()->where('invoice_id', $state['invoice'])->get(['status'])->pluck('status')->map(fn ($s) => $s->value)->all(),
            'webhook_events' => DB::table('payment_webhook_events')->count(),
            'receipts' => DB::table('receipts')->count(),
            'subscription_periods' => DB::table('subscription_periods')->where('school_id', $state['school'])->count(),
            'subscription' => DB::table('school_subscriptions')->where('school_id', $state['school'])->value('status'),
            'invoice' => DB::table('invoices')->where('id', $state['invoice'])->value('status'),
        ]),
        default => throw new InvalidArgumentException("Unknown scenario {$scenario}"),
    };

    $out(['check' => $scenario, 'facts' => $facts]);
    exit(0);
}

fwrite(STDERR, "Unknown mode {$mode}\n");
exit(1);
