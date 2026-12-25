<?php

namespace App\Services\Finance;

use App\Enums\Permission;
use App\Enums\SettingValueType;
use App\Models\Platform\School;
use App\Models\Platform\SchoolSetting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\People\AuthorizesActions;
use App\Services\People\SequenceGenerator;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * The school's finance preferences. Numbering, receipt texts and the currency are the Phase 8 "finance" settings
 * (Settings → Finance); the Phase 11 policies (credit sales, default due days) are kept in their own category and
 * changed with finance.manage. The provider subaccount that receives online fee payments is set by the platform
 * operator only (school-fees:settlement), never by school users, so nobody in a school can redirect online payments.
 */
class FinanceSettings
{
    use AuthorizesActions;

    public const POLICY = 'finance_policy';

    public const ONLINE = 'finance_online';

    public const PROVIDERS = ['paystack', 'flutterwave'];

    /** @var array<string, mixed>|null */
    private ?array $finance = null;

    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolConfigurationService $configuration,
        private readonly SequenceGenerator $sequences,
        private readonly AuditLogger $audit,
    ) {}

    public function currency(): string
    {
        return $this->context->schoolOrFail()->currency ?: 'GHS';
    }

    /**
     * Next number in a per-school series, e.g. INV-00012. Prefixes for invoices and receipts come from the finance
     * settings; the others are fixed.
     */
    public function nextNumber(string $series): string
    {
        $prefix = match ($series) {
            'fee_invoice' => $this->finance()['invoice_prefix'] ?: 'INV',
            'fee_receipt' => $this->finance()['receipt_prefix'] ?: 'RCT',
            'fee_refund' => 'RFD',
            'expense' => 'EXP',
            'inventory_purchase' => 'PUR',
            'inventory_sale' => 'SAL',
        };
        $digits = (int) ($this->finance()['invoice_number_digits'] ?? 5);

        return $prefix.'-'.str_pad((string) $this->sequences->next($series), max(3, $digits), '0', STR_PAD_LEFT);
    }

    /**
     * @return array{footer: ?string, instructions: ?string, showLogo: bool, reference: string}
     */
    public function documentTexts(): array
    {
        $finance = $this->finance();

        return [
            'footer' => $finance['receipt_footer'] ?? null,
            'instructions' => $finance['payment_instructions'] ?? null,
            'showLogo' => (bool) ($finance['receipt_show_logo'] ?? true),
            'reference' => (string) ($finance['payment_reference'] ?? 'student_number'),
        ];
    }

    /**
     * @return array{allow_credit_sales: bool, default_due_days: int}
     */
    public function policy(): array
    {
        $stored = SchoolSetting::query()->where('category', self::POLICY)->get()->keyBy('setting_key');

        return [
            'allow_credit_sales' => (bool) ($stored['allow_credit_sales']?->typed_value ?? false),
            'default_due_days' => (int) ($stored['default_due_days']?->typed_value ?? 14),
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{allow_credit_sales: bool, default_due_days: int}
     */
    public function updatePolicy(User $actor, array $input): array
    {
        $this->authorize($actor, Permission::FinanceManage);
        $values = Validator::make($input, [
            'allow_credit_sales' => ['required', 'boolean'],
            'default_due_days' => ['required', 'integer', 'between:0,365'],
        ])->validate();
        $before = $this->policy();

        DB::transaction(function () use ($values): void {
            $this->store(self::POLICY, 'allow_credit_sales', $values['allow_credit_sales'] ? '1' : '0', SettingValueType::Boolean);
            $this->store(self::POLICY, 'default_due_days', (string) $values['default_due_days'], SettingValueType::Integer);
        });

        $after = $this->policy();
        $this->audit->record('finance.settings.updated', $this->context->schoolOrFail(), [
            'fields' => array_keys(array_filter($after, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH)),
        ], null, $actor);

        return $after;
    }

    /** The provider subaccount that receives this school's online fee payments, if the platform has linked one. */
    public function subaccount(string $provider): ?string
    {
        $value = SchoolSetting::query()->where('category', self::ONLINE)->where('setting_key', $provider.'_subaccount')->value('setting_value');

        return is_string($value) && $value !== '' ? $value : null;
    }

    /** Platform operator only (artisan command): links or unlinks the subaccount. Audited in the platform log. */
    public function setSubaccount(School $school, string $provider, ?string $code): void
    {
        $this->context->runAs($school, function () use ($provider, $code): void {
            $this->store(self::ONLINE, $provider.'_subaccount', $code, SettingValueType::String);
        });

        $this->context->runAsPlatform(fn () => $this->audit->record('platform.school_fees.settlement_updated', $school, [
            'provider' => $provider,
            'linked' => $code !== null,
        ], $school));
    }

    /**
     * @return array<string, mixed>
     */
    private function finance(): array
    {
        return $this->finance ??= $this->configuration->settings('finance')['values'];
    }

    private function store(string $category, string $key, ?string $value, SettingValueType $type): void
    {
        $setting = SchoolSetting::query()->where('category', $category)->where('setting_key', $key)->lockForUpdate()->first()
            ?? (new SchoolSetting)->forceFill(['category' => $category, 'setting_key' => $key]);
        $setting->forceFill(['setting_value' => $value, 'value_type' => $type])->save();
    }
}
