<?php

namespace App\Services\People;

use App\Enums\People\GuardianRelationship;
use App\Enums\Permission;
use App\Enums\SettingValueType;
use App\Models\Platform\SchoolSetting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * School settings for people records: admission and staff number formats, the internal staff identity domain and
 * extra guardian relationship types. Stored in school_settings (category "people").
 */
class PeopleSettings
{
    use AuthorizesActions;

    public const CATEGORY = 'people';

    public function __construct(private readonly SchoolContext $context, private readonly AuditLogger $audit) {}

    /**
     * @return array<string, array{type: SettingValueType, default: mixed, rules: array<int, mixed>}>
     */
    public function definitions(): array
    {
        $prefix = ['nullable', 'string', 'max:12', 'regex:/^[A-Za-z0-9]*$/'];

        return [
            'admission_prefix' => ['type' => SettingValueType::String, 'default' => 'ADM', 'rules' => $prefix],
            'admission_include_year' => ['type' => SettingValueType::Boolean, 'default' => true, 'rules' => ['required', 'boolean']],
            'admission_digits' => ['type' => SettingValueType::Integer, 'default' => 4, 'rules' => ['required', 'integer', 'between:3,8']],
            'admission_separator' => ['type' => SettingValueType::String, 'default' => '/', 'rules' => ['nullable', 'in:/,-']],
            'allow_manual_admission_numbers' => ['type' => SettingValueType::Boolean, 'default' => false, 'rules' => ['required', 'boolean']],
            'staff_prefix' => ['type' => SettingValueType::String, 'default' => 'STF', 'rules' => $prefix],
            'staff_digits' => ['type' => SettingValueType::Integer, 'default' => 4, 'rules' => ['required', 'integer', 'between:3,8']],
            'identity_domain' => ['type' => SettingValueType::String, 'default' => null, 'rules' => ['nullable', 'string', 'max:120', 'regex:/^(?=.{3,120}$)([a-z0-9]([a-z0-9-]*[a-z0-9])?\.)+[a-z]{2,}$/']],
            'relationship_types' => ['type' => SettingValueType::Json, 'default' => [], 'rules' => ['present', 'array', 'max:20']],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $this->context->schoolOrFail();
        $stored = SchoolSetting::query()->where('category', self::CATEGORY)->get()->keyBy('setting_key');
        $values = [];

        foreach ($this->definitions() as $key => $definition) {
            $values[$key] = $stored->has($key) ? $stored[$key]->typed_value : $definition['default'];
        }

        return $values;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key];
    }

    /**
     * Relationship names offered for guardian links: the built-in ones plus the school's own.
     *
     * @return array<int, string>
     */
    public function relationshipTypes(): array
    {
        return array_values(array_unique([...GuardianRelationship::values(), ...array_map('strval', (array) $this->get('relationship_types'))]));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function update(User $actor, array $input): array
    {
        $this->authorize($actor, Permission::SchoolSettingsManage);

        if (isset($input['identity_domain'])) {
            $input['identity_domain'] = strtolower(trim((string) $input['identity_domain'])) ?: null;
        }

        $values = Validator::make($input, [
            ...array_map(fn (array $d): array => $d['rules'], $this->definitions()),
            'relationship_types.*' => ['string', 'distinct', 'min:2', 'max:40', 'regex:/^[a-z][a-z _-]*$/', 'not_in:'.implode(',', GuardianRelationship::values())],
        ])->validate();

        if (($values['identity_domain'] ?? null) !== null) {
            $this->assertNamespaceFree($values['identity_domain']);
        }

        $changed = [];

        DB::transaction(function () use ($values, &$changed): void {
            foreach ($this->definitions() as $key => $definition) {
                $value = $values[$key] ?? null;
                $raw = match ($definition['type']) {
                    SettingValueType::Boolean => $value ? '1' : '0',
                    SettingValueType::Json => json_encode(array_values((array) $value)),
                    default => $value === null || $value === '' ? null : (string) $value,
                };
                $setting = SchoolSetting::query()->where('category', self::CATEGORY)->where('setting_key', $key)->lockForUpdate()->first()
                    ?? (new SchoolSetting)->forceFill(['category' => self::CATEGORY, 'setting_key' => $key]);

                if (! $setting->exists || $setting->setting_value !== $raw) {
                    $changed[] = $key;
                }

                $setting->forceFill(['setting_value' => $raw, 'value_type' => $definition['type']])->save();
            }
        });

        $this->audit->record('school.settings.people_updated', $this->context->schoolOrFail(), ['fields' => $changed], null, $actor);

        return $this->all();
    }

    /**
     * A custom identity namespace must not belong to another school: its own setting, its default namespace or the
     * domain of identities it already holds. Otherwise one school could issue identities that look like another's.
     */
    private function assertNamespaceFree(string $domain): void
    {
        $schoolId = $this->context->idOrFail();
        $suffix = '.'.trim((string) config('people.identity.suffix'), '.');
        $label = str_ends_with($domain, $suffix) ? substr($domain, 0, -strlen($suffix)) : null;

        $taken = DB::table('school_settings')->where('school_id', '!=', $schoolId)->where('category', self::CATEGORY)
            ->where('setting_key', 'identity_domain')->where('setting_value', $domain)->exists()
            || ($label !== null && DB::table('schools')->where('id', '!=', $schoolId)->where('slug', $label)->exists())
            || DB::table('staff_identities')->where('school_id', '!=', $schoolId)->where('identity', 'like', '%@'.addcslashes($domain, '%_\\'))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['identity_domain' => 'This namespace belongs to another school. Choose one that identifies your school.']);
        }
    }
}
