<?php

namespace App\Services\Platform;

use App\Models\Platform\SystemSetting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Platform-level configuration. Only keys listed in definitions() can be stored; credentials and provider
 * secrets are deliberately not part of this table (payment and SMS providers arrive in later phases).
 */
class PlatformSettings
{
    /** @var array<string, string|null>|null */
    private ?array $stored = null;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<string, array{type: string, default: mixed, rules: array<int, string>}>
     */
    public function definitions(): array
    {
        return [
            'general.platform_name' => ['type' => 'string', 'default' => config('app.name'), 'rules' => ['required', 'string', 'max:100']],
            'general.platform_description' => ['type' => 'string', 'default' => '', 'rules' => ['nullable', 'string', 'max:500']],
            'general.support_email' => ['type' => 'string', 'default' => '', 'rules' => ['nullable', 'email', 'max:255']],
            'general.support_phone' => ['type' => 'string', 'default' => '', 'rules' => ['nullable', 'string', 'max:32']],
            'general.logo_path' => ['type' => 'string', 'default' => null, 'rules' => ['nullable', 'string']],
            'general.default_timezone' => ['type' => 'string', 'default' => config('app.timezone'), 'rules' => ['required', 'timezone:all']],
            'general.default_currency' => ['type' => 'string', 'default' => 'GHS', 'rules' => ['required', 'string', 'regex:/^[A-Z]{3}$/']],
            'regional.default_country' => ['type' => 'string', 'default' => 'GH', 'rules' => ['required', 'string', 'regex:/^[A-Z]{2}$/']],
            'regional.default_locale' => ['type' => 'string', 'default' => 'en', 'rules' => ['required', 'string', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/']],
            'regional.supported_currencies' => ['type' => 'json', 'default' => ['GHS'], 'rules' => ['required', 'array', 'min:1', 'max:20']],
            'notifications.school_registration' => ['type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
            'notifications.school_status' => ['type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
            'notifications.support' => ['type' => 'boolean', 'default' => true, 'rules' => ['boolean']],
            'notifications.admin_email' => ['type' => 'string', 'default' => '', 'rules' => ['nullable', 'email', 'max:255']],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $values = [];

        foreach (array_keys($this->definitions()) as $key) {
            $values[$key] = $this->get($key);
        }

        return $values;
    }

    public function get(string $key): mixed
    {
        $definition = $this->definitions()[$key] ?? throw new InvalidArgumentException("Unknown platform setting [{$key}].");
        $raw = $this->stored()[$key] ?? null;

        if ($raw === null) {
            return $definition['default'];
        }

        return match ($definition['type']) {
            'boolean' => filter_var($raw, FILTER_VALIDATE_BOOLEAN),
            'json' => json_decode($raw, true) ?? $definition['default'],
            default => $raw,
        };
    }

    public function logoUrl(): ?string
    {
        $path = $this->get('general.logo_path');

        return $path ? Storage::disk('public')->url($path) : null;
    }

    /**
     * @param  array<string, mixed>  $values  keys must exist in definitions()
     */
    public function update(User $actor, array $values): void
    {
        $changed = [];

        foreach ($values as $key => $value) {
            $definition = $this->definitions()[$key] ?? throw new InvalidArgumentException("Unknown platform setting [{$key}].");
            $serialised = $this->serialise($definition['type'], $value);

            if (($this->stored()[$key] ?? null) === $serialised) {
                continue;
            }

            $this->write($key, $serialised, $definition['type'], $actor);
            $changed[] = $key;
        }

        $this->stored = null;

        if ($changed !== []) {
            $this->audit->record('platform.settings.updated', null, ['keys' => $changed], null, $actor);
        }
    }

    public function storeLogo(User $actor, UploadedFile $file): void
    {
        $previous = $this->get('general.logo_path');
        $path = $file->storeAs('platform', 'logo-'.bin2hex(random_bytes(8)).'.'.$file->extension(), 'public');

        $this->write('general.logo_path', $path, 'string', $actor);
        $this->stored = null;

        if ($previous) {
            Storage::disk('public')->delete($previous);
        }

        $this->audit->record('platform.settings.logo_changed', null, [], null, $actor);
    }

    public function removeLogo(User $actor): void
    {
        $previous = $this->get('general.logo_path');

        SystemSetting::query()->where('setting_key', 'general.logo_path')->delete();
        $this->stored = null;

        if ($previous) {
            Storage::disk('public')->delete($previous);
        }

        $this->audit->record('platform.settings.logo_removed', null, [], null, $actor);
    }

    private function write(string $key, ?string $value, string $type, User $actor): void
    {
        $setting = SystemSetting::query()->where('setting_key', $key)->first() ?? (new SystemSetting)->forceFill(['setting_key' => $key]);

        $setting->forceFill(['setting_value' => $value, 'value_type' => $type, 'updated_by' => $actor->getKey()])->save();
    }

    /**
     * @return array<string, string|null>
     */
    private function stored(): array
    {
        return $this->stored ??= SystemSetting::query()->pluck('setting_value', 'setting_key')->all();
    }

    private function serialise(string $type, mixed $value): string
    {
        return match ($type) {
            'boolean' => $value ? '1' : '0',
            'json' => json_encode(array_values((array) $value)),
            default => $value === null ? '' : (string) $value,
        };
    }
}
