<?php

namespace App\Services\Sms;

use App\Enums\Permission;
use App\Models\Platform\SystemSetting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Validator;

/**
 * Phase 13. The platform's SMS policy (no secrets): charging, allowance expiry and limits. Stored in system_settings
 * under "sms.*"; config/sms.php gives the defaults. Changed by holders of platform.sms.manage, audited.
 */
class SmsSettings
{
    /** @var array<string, string|null>|null */
    private ?array $stored = null;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'credits_per_segment' => ['required', 'integer', 'min:1', 'max:10'],
            'refund_undelivered' => ['required', 'boolean'],
            'allowance_expiry' => ['required', 'in:carry_over,term_end'],
            'allowance_during_trial' => ['required', 'boolean'],
            'automatic_max_segments' => ['required', 'integer', 'min:1', 'max:4'],
            'bulk_max_segments' => ['required', 'integer', 'min:1', 'max:10'],
            'bulk_max_recipients' => ['required', 'integer', 'min:1', 'max:20000'],
            'delivery_report_window_hours' => ['required', 'integer', 'min:1', 'max:720'],
        ];
    }

    /**
     * @return array<string, int|bool|string>
     */
    public function all(): array
    {
        return array_combine(array_keys(self::rules()), array_map(fn (string $key) => $this->get($key), array_keys(self::rules())));
    }

    public function get(string $key): int|bool|string
    {
        $default = $key === 'allowance_during_trial'
            ? (bool) config('subscriptions.sms.allowance_during_trial')
            : config('sms.defaults.'.$key);
        $raw = $this->stored()['sms.'.$key] ?? null;

        if ($raw === null) {
            return $default;
        }

        return match (true) {
            is_bool($default) => $raw === '1',
            is_int($default) => (int) $raw,
            default => $raw,
        };
    }

    public function creditsPerSegment(): int
    {
        return (int) $this->get('credits_per_segment');
    }

    public function refundUndelivered(): bool
    {
        return (bool) $this->get('refund_undelivered');
    }

    public function allowanceExpires(): bool
    {
        return $this->get('allowance_expiry') === 'term_end';
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function update(User $actor, array $values): void
    {
        if (! $actor->hasPermissionTo(Permission::PlatformSmsManage->value)) {
            throw new AuthorizationException;
        }

        $data = Validator::make($values, self::rules())->validate();
        $changed = [];

        $text = fn (mixed $v, string $key): string => in_array($key, ['refund_undelivered', 'allowance_during_trial'], true) ? (filter_var($v, FILTER_VALIDATE_BOOLEAN) ? '1' : '0') : (string) $v;

        foreach ($data as $key => $value) {
            $stored = $text($value, $key);

            if ($text($this->get($key), $key) === $stored) {
                continue;
            }

            $setting = SystemSetting::query()->where('setting_key', 'sms.'.$key)->first() ?? (new SystemSetting)->forceFill(['setting_key' => 'sms.'.$key]);
            $setting->forceFill(['setting_value' => $stored, 'value_type' => 'string', 'updated_by' => $actor->getKey()])->save();
            $changed[$key] = $stored;
        }

        $this->stored = null;

        if ($changed !== []) {
            $this->audit->record('platform.sms.settings_updated', null, ['changes' => $changed], null, $actor);
        }
    }

    /**
     * @return array<string, string|null>
     */
    private function stored(): array
    {
        return $this->stored ??= SystemSetting::query()->where('setting_key', 'like', 'sms.%')->pluck('setting_value', 'setting_key')->all();
    }
}
