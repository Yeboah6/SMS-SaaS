<?php

namespace App\Services\Configuration;

use App\Enums\EducationLevel;
use App\Enums\Permission;
use App\Enums\SchoolCategory;
use App\Enums\SchoolFileCategory;
use App\Enums\SchoolType;
use App\Enums\SettingValueType;
use App\Enums\Storage\StorageCategory;
use App\Models\Platform\School;
use App\Models\Platform\SchoolProfile;
use App\Models\Platform\SchoolSetting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Storage\SchoolStorageUsage;
use App\Services\Tenancy\SchoolContext;
use App\Services\Tenancy\SchoolStorage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use InvalidArgumentException;

/**
 * The current school's own configuration: identity and contact details, profile and branding, and the attendance,
 * financial and notification preferences kept in school_settings. Every write needs school.settings.manage in the
 * school context and is audited in the school's log. Nothing here sends SMS, charges SMS credits or touches the
 * SaaS subscription and payment tables.
 */
class SchoolConfigurationService
{
    public const CATEGORIES = ['attendance', 'finance', 'notifications', 'academics'];

    public const WEEKDAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public const ATTENDANCE_STATUSES = ['present', 'absent', 'late', 'excused', 'sick', 'holiday'];

    public const CHANNELS = ['in_app', 'email', 'sms'];

    public const REFERENCE_PREFERENCES = ['student_number', 'invoice_number', 'student_name'];

    /** Ghana's sixteen regions, offered as choices when the country is GH (other countries type their region). */
    public const GHANA_REGIONS = [
        'Ahafo', 'Ashanti', 'Bono', 'Bono East', 'Central', 'Eastern', 'Greater Accra', 'North East', 'Northern', 'Oti',
        'Savannah', 'Upper East', 'Upper West', 'Volta', 'Western', 'Western North',
    ];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolStorage $storage,
        private readonly AuditLogger $audit,
        private readonly SchoolStorageUsage $usage,
    ) {}

    // ---------------------------------------------------------------- validation rules shared with registration

    /**
     * School information: the same rules for public registration, platform creation, the wizard and settings.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function informationRules(): array
    {
        return [
            'name' => ['required', 'string', 'min:3', 'max:160'],
            'category' => ['required', Rule::enum(SchoolCategory::class)],
            'education_levels' => ['required', 'array', 'min:1'],
            'education_levels.*' => ['distinct', Rule::enum(EducationLevel::class)],
            'ownership' => ['required', Rule::enum(SchoolType::class)],
            'country' => ['required', 'string', 'size:2', 'regex:/^[A-Z]{2}$/'],
            'region' => ['required', 'string', 'max:100'],
            'district' => ['required', 'string', 'max:100'],
            'city' => ['required', 'string', 'max:100'],
            'address_line' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
            'email' => ['required', 'email:rfc', 'max:255'],
            'website' => ['nullable', 'url:http,https', 'max:255'],
        ];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function profileRules(): array
    {
        return [
            'motto' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'postal_address' => ['nullable', 'string', 'max:255'],
            'primary_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'secondary_color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ];
    }

    /**
     * Logo: raster images only (SVG can carry scripts), at most 1 MB and 1000 x 1000 pixels.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function logoRules(): array
    {
        return ['logo' => ['required', File::image()->types(['png', 'jpg', 'jpeg', 'webp'])->max(1024)->dimensions(Rule::dimensions()->minWidth(64)->minHeight(64)->maxWidth(1000)->maxHeight(1000))]];
    }

    /**
     * Choices for the school information and settings forms.
     *
     * @return array<string, mixed>
     */
    public static function options(): array
    {
        $pairs = fn (array $cases): array => array_map(fn ($case): array => ['value' => $case->value, 'label' => $case->label()], $cases);

        return [
            'categories' => $pairs(SchoolCategory::cases()),
            'levels' => $pairs(EducationLevel::cases()),
            'ownership' => array_map(fn (SchoolType $t): array => ['value' => $t->value, 'label' => ucwords(str_replace('_', ' ', $t->value))], SchoolType::cases()),
            'regions' => self::GHANA_REGIONS,
            'weekdays' => self::WEEKDAYS,
            'attendanceStatuses' => self::ATTENDANCE_STATUSES,
            'channels' => self::CHANNELS,
            'referencePreferences' => self::REFERENCE_PREFERENCES,
        ];
    }

    // ---------------------------------------------------------------- reading

    /**
     * @return array<string, mixed>
     */
    public function information(School $school): array
    {
        $profile = $this->profileOf($school);

        return [
            'name' => $school->name,
            'category' => $profile?->category?->value,
            'education_levels' => $profile?->education_levels ?? [],
            'ownership' => $school->type->value,
            'country' => $school->country,
            'region' => $school->region,
            'district' => $profile?->district,
            'city' => $school->city,
            'address_line' => $school->address_line,
            'phone' => $school->phone,
            'email' => $school->email,
            'website' => $profile?->website,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function profile(School $school): array
    {
        $profile = $this->profileOf($school);

        return [
            'motto' => $profile?->motto,
            'description' => $profile?->description,
            'postal_address' => $profile?->postal_address,
            'primary_color' => $profile?->primary_color,
            'secondary_color' => $profile?->secondary_color,
            'logo_url' => $this->logoUrl($profile),
        ];
    }

    public function logoUrl(?SchoolProfile $profile): ?string
    {
        return $profile?->logo_path ? Storage::disk((string) config('tenancy.storage.logo_disk'))->url($profile->logo_path) : null;
    }

    /**
     * Stored values of a settings category merged over the defaults, and whether the school has saved it yet.
     *
     * @return array{values: array<string, mixed>, configured: bool}
     */
    public function settings(string $category): array
    {
        $definitions = $this->definitions($category);
        $stored = SchoolSetting::query()->where('category', $category)->get()->keyBy('setting_key');
        $values = [];

        foreach ($definitions as $key => $definition) {
            $values[$key] = $stored->has($key) ? $stored[$key]->typed_value : $definition['default'];
        }

        if ($category === 'finance') {
            $values['currency'] = $this->context->schoolOrFail()->currency;
        }

        return ['values' => $values, 'configured' => $stored->isNotEmpty()];
    }

    public function isConfigured(string $category): bool
    {
        $this->definitions($category);

        return SchoolSetting::query()->where('category', $category)->exists();
    }

    // ---------------------------------------------------------------- writing

    /**
     * @param  array<string, mixed>  $data  validated with informationRules()
     */
    public function updateInformation(User $actor, array $data): School
    {
        $school = $this->authorizedSchool($actor);

        DB::transaction(function () use ($actor, $school, $data): void {
            $school->fill([
                'name' => $data['name'],
                'type' => SchoolType::from($data['ownership']),
                'country' => strtoupper($data['country']),
                'region' => $data['region'],
                'city' => $data['city'],
                'address_line' => $data['address_line'],
                'phone' => $data['phone'],
                'email' => strtolower($data['email']),
            ]);
            $changed = array_keys($school->getDirty());
            $school->save();

            $profile = $school->profile()->firstOrNew();
            $profile->fill([
                'category' => SchoolCategory::from($data['category']),
                'education_levels' => array_values(array_unique($data['education_levels'])),
                'district' => $data['district'],
                'website' => $data['website'] ?? null,
            ]);
            $changed = [...$changed, ...array_keys($profile->getDirty())];
            $profile->save();

            if ($changed !== []) {
                $this->audit->record('school.profile.updated', $school, ['section' => 'information', 'fields' => array_values(array_unique($changed))], $school, $actor);
            }
        });

        return $school;
    }

    /**
     * @param  array<string, mixed>  $data  validated with profileRules()
     */
    public function updateProfile(User $actor, array $data): SchoolProfile
    {
        $school = $this->authorizedSchool($actor);
        $profile = $school->profile()->firstOrNew();

        $profile->fill([
            'motto' => $data['motto'] ?? null,
            'description' => $data['description'] ?? null,
            'postal_address' => $data['postal_address'] ?? null,
            'primary_color' => isset($data['primary_color']) ? strtolower($data['primary_color']) : null,
            'secondary_color' => isset($data['secondary_color']) ? strtolower($data['secondary_color']) : null,
        ]);
        $changed = array_keys($profile->getDirty());
        $profile->save();

        if ($changed !== []) {
            $branding = array_values(array_intersect($changed, ['primary_color', 'secondary_color']));
            $this->audit->record($branding !== [] ? 'school.branding.updated' : 'school.profile.updated', $profile, ['section' => 'profile', 'fields' => $changed], $school, $actor);
        }

        return $profile;
    }

    /** Stores a validated logo under the school's own path with a random name; the client never chooses the path. */
    public function uploadLogo(User $actor, UploadedFile $file): SchoolProfile
    {
        $school = $this->authorizedSchool($actor);
        $disk = (string) config('tenancy.storage.logo_disk');
        $directory = $this->storage->directory(SchoolFileCategory::Logos, $school);
        $profile = $school->profile()->firstOrNew();
        $previous = $profile->logo_path;
        // Phase 13: counted against the school's storage quota; the replaced logo is released.
        $path = $this->usage->store(StorageCategory::Branding, $directory, $file, Str::random(40).'.'.$file->extension(), $actor, $previous, disk: $disk, field: 'logo');

        $profile->forceFill(['logo_path' => $path])->save();

        if ($previous !== null && $previous !== $path) {
            $this->usage->delete($previous, $actor, $disk);
        }

        $this->audit->record('school.branding.logo_updated', $profile, ['size' => $file->getSize(), 'type' => $file->extension()], $school, $actor);

        return $profile;
    }

    public function removeLogo(User $actor): void
    {
        $school = $this->authorizedSchool($actor);
        $profile = $school->profile()->first();

        if ($profile?->logo_path === null) {
            return;
        }

        $this->usage->delete($profile->logo_path, $actor, (string) config('tenancy.storage.logo_disk'));
        $profile->forceFill(['logo_path' => null])->save();

        $this->audit->record('school.branding.logo_removed', $profile, [], $school, $actor);
    }

    /**
     * Validates and stores a settings category. Unknown keys are ignored; values are stored with their declared type.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the stored values
     */
    public function updateSettings(User $actor, string $category, array $input): array
    {
        $school = $this->authorizedSchool($actor);
        $definitions = $this->definitions($category);
        $rules = array_map(fn (array $d): array => $d['rules'], $definitions);

        if ($category === 'finance') {
            $rules['currency'] = ['required', 'string', 'regex:/^[A-Z]{3}$/'];
        }

        $validator = Validator::make($input, $rules + $this->nestedRules($category));
        $validator->after(fn ($v) => $this->crossCheck($category, $v->getData(), $v));
        $values = $validator->validate();

        $changed = [];

        DB::transaction(function () use ($school, $category, $definitions, $values, &$changed): void {
            foreach ($definitions as $key => $definition) {
                $value = $values[$key] ?? ($definition['type'] === 'boolean' ? false : null);
                $setting = SchoolSetting::query()->where('category', $category)->where('setting_key', $key)->lockForUpdate()->first()
                    ?? (new SchoolSetting)->forceFill(['category' => $category, 'setting_key' => $key]);
                $raw = $this->toRaw($definition['type'], $value);

                if (! $setting->exists || $setting->setting_value !== $raw) {
                    $changed[] = $key;
                }

                $setting->forceFill(['setting_value' => $raw, 'value_type' => $this->valueType($definition['type'])])->save();
            }

            if ($category === 'finance' && $school->currency !== $values['currency']) {
                $school->forceFill(['currency' => $values['currency']])->save();
                $changed[] = 'currency';
            }
        });

        // Values are preferences, not secrets; only the changed keys are logged.
        $this->audit->record("school.settings.{$category}_updated", $school, ['fields' => $changed], $school, $actor);

        return $this->settings($category)['values'];
    }

    // ---------------------------------------------------------------- definitions

    /**
     * Keys, types, defaults and rules per settings category. Defaults are neutral (nothing school-specific is
     * invented): times and texts start empty and are shown as "not configured" until the school saves them.
     *
     * @return array<string, array{type: string, default: mixed, rules: array<int, mixed>}>
     */
    public function definitions(string $category): array
    {
        $time = ['nullable', 'date_format:H:i'];

        return match ($category) {
            'attendance' => [
                'tracking_enabled' => ['type' => 'boolean', 'default' => true, 'rules' => ['required', 'boolean']],
                'days' => ['type' => 'json', 'default' => ['mon', 'tue', 'wed', 'thu', 'fri'], 'rules' => ['required_if_accepted:tracking_enabled', 'array']],
                'opening_time' => ['type' => 'string', 'default' => null, 'rules' => [...$time, 'required_if_accepted:tracking_enabled']],
                'closing_time' => ['type' => 'string', 'default' => null, 'rules' => [...$time, 'required_if_accepted:tracking_enabled']],
                'recording_start_time' => ['type' => 'string', 'default' => null, 'rules' => $time],
                'recording_cutoff_time' => ['type' => 'string', 'default' => null, 'rules' => $time],
                'late_after_time' => ['type' => 'string', 'default' => null, 'rules' => $time],
                'statuses' => ['type' => 'json', 'default' => ['present', 'absent', 'late', 'excused'], 'rules' => ['required', 'array', 'min:2']],
                'notifications_enabled' => ['type' => 'boolean', 'default' => false, 'rules' => ['required', 'boolean']],
            ],
            'finance' => [
                'payment_instructions' => ['type' => 'string', 'default' => null, 'rules' => ['nullable', 'string', 'max:2000']],
                'payment_reference' => ['type' => 'string', 'default' => 'student_number', 'rules' => ['required', 'in:'.implode(',', self::REFERENCE_PREFERENCES)]],
                'invoice_prefix' => ['type' => 'string', 'default' => null, 'rules' => ['nullable', 'string', 'max:10', 'regex:/^[A-Z0-9-]+$/']],
                'invoice_number_digits' => ['type' => 'integer', 'default' => 5, 'rules' => ['required', 'integer', 'between:3,10']],
                'receipt_prefix' => ['type' => 'string', 'default' => null, 'rules' => ['nullable', 'string', 'max:10', 'regex:/^[A-Z0-9-]+$/']],
                'receipt_footer' => ['type' => 'string', 'default' => null, 'rules' => ['nullable', 'string', 'max:500']],
                'receipt_show_logo' => ['type' => 'boolean', 'default' => true, 'rules' => ['required', 'boolean']],
                'financial_year_start_month' => ['type' => 'integer', 'default' => null, 'rules' => ['nullable', 'integer', 'between:1,12']],
                // Phase 12: whether students see their own fee balance, invoices and receipts in the student portal.
                'show_fees_to_students' => ['type' => 'boolean', 'default' => false, 'rules' => ['sometimes', 'boolean']],
            ],
            'notifications' => [
                'in_app_enabled' => ['type' => 'boolean', 'default' => true, 'rules' => ['required', 'boolean']],
                'email_enabled' => ['type' => 'boolean', 'default' => true, 'rules' => ['required', 'boolean']],
                // Phase 13: the school's own SMS switch. Texts also need a platform SMS provider and an active subscription.
                'sms_enabled' => ['type' => 'boolean', 'default' => false, 'rules' => ['required', 'boolean']],
                'parent_channels' => ['type' => 'json', 'default' => ['in_app', 'email'], 'rules' => ['present', 'array']],
                'attendance_alerts_enabled' => ['type' => 'boolean', 'default' => false, 'rules' => ['required', 'boolean']],
                'attendance_alert_channels' => ['type' => 'json', 'default' => [], 'rules' => ['present', 'array']],
                'announcements_enabled' => ['type' => 'boolean', 'default' => true, 'rules' => ['required', 'boolean']],
                'announcement_channels' => ['type' => 'json', 'default' => ['in_app', 'email'], 'rules' => ['present', 'array']],
                'contact_email' => ['type' => 'string', 'default' => null, 'rules' => ['nullable', 'email:rfc', 'max:255']],
                'contact_phone' => ['type' => 'string', 'default' => null, 'rules' => ['nullable', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,20}$/']],
            ],
            // Academic policies (Phase 10). Every default is the strict choice; nothing about grading is assumed.
            'academics' => [
                // More than one teacher may hold the same subject in the same class (or stream) at once.
                'shared_subject_teaching' => ['type' => 'boolean', 'default' => false, 'rules' => ['required', 'boolean']],
                // Authorised staff may publish results with missing marks, giving a reason. Off: every mark is needed.
                'publish_incomplete_results' => ['type' => 'boolean', 'default' => false, 'rules' => ['required', 'boolean']],
                // Promotion preview: students below these figures are flagged for a decision (blank: not checked).
                'promotion_minimum_average' => ['type' => 'integer', 'default' => null, 'rules' => ['nullable', 'integer', 'between:1,100']],
                'promotion_minimum_attendance' => ['type' => 'integer', 'default' => null, 'rules' => ['nullable', 'integer', 'between:1,100']],
                // Class and subject positions on results and report cards.
                'show_positions' => ['type' => 'boolean', 'default' => false, 'rules' => ['required', 'boolean']],
            ],
            default => throw new InvalidArgumentException("Unknown settings category [{$category}]."),
        };
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function nestedRules(string $category): array
    {
        $channels = ['string', 'distinct', 'in:'.implode(',', self::CHANNELS)];

        return match ($category) {
            'attendance' => ['days.*' => ['string', 'distinct', 'in:'.implode(',', self::WEEKDAYS)], 'statuses.*' => ['string', 'distinct', 'in:'.implode(',', self::ATTENDANCE_STATUSES)]],
            'notifications' => ['parent_channels.*' => $channels, 'attendance_alert_channels.*' => $channels, 'announcement_channels.*' => $channels],
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function crossCheck(string $category, array $data, \Illuminate\Validation\Validator $validator): void
    {
        if ($category === 'attendance') {
            $open = $data['opening_time'] ?? null;
            $close = $data['closing_time'] ?? null;
            $start = $data['recording_start_time'] ?? null;
            $cutoff = $data['recording_cutoff_time'] ?? null;
            $late = $data['late_after_time'] ?? null;
            $valid = fn (?string $t): bool => is_string($t) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t) === 1;

            if ($valid($open) && $valid($close) && $close <= $open) {
                $validator->errors()->add('closing_time', 'Closing time must be after opening time.');
            }

            if ($valid($start) && $valid($cutoff) && $cutoff <= $start) {
                $validator->errors()->add('recording_cutoff_time', 'The recording cut-off must be after recording starts.');
            }

            if ($valid($late) && (($valid($open) && $late < $open) || ($valid($close) && $late > $close))) {
                $validator->errors()->add('late_after_time', 'The late-arrival time must fall between opening and closing time.');
            }

            $statuses = (array) ($data['statuses'] ?? []);

            if (! in_array('present', $statuses, true) || ! in_array('absent', $statuses, true)) {
                $validator->errors()->add('statuses', 'Present and Absent are always needed.');
            }

            if (filter_var($data['tracking_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN) && empty($data['days'])) {
                $validator->errors()->add('days', 'Choose at least one attendance day.');
            }
        }

        if ($category === 'notifications') {
            $sms = filter_var($data['sms_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);

            foreach (['parent_channels', 'attendance_alert_channels', 'announcement_channels'] as $key) {
                if (! $sms && in_array('sms', (array) ($data[$key] ?? []), true)) {
                    $validator->errors()->add($key, 'Turn on SMS notifications before choosing SMS here.');
                }
            }

            if (filter_var($data['attendance_alerts_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN) && empty($data['attendance_alert_channels'])) {
                $validator->errors()->add('attendance_alert_channels', 'Choose how attendance alerts are sent.');
            }
        }
    }

    private function toRaw(string $type, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return match ($type) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0',
            'json' => json_encode(array_values((array) $value), JSON_THROW_ON_ERROR),
            default => (string) $value,
        };
    }

    private function valueType(string $type): SettingValueType
    {
        return match ($type) {
            'boolean' => SettingValueType::Boolean,
            'integer' => SettingValueType::Integer,
            'json' => SettingValueType::Json,
            default => SettingValueType::String,
        };
    }

    private function profileOf(School $school): ?SchoolProfile
    {
        return SchoolProfile::query()->forSchool($school)->first();
    }

    private function authorizedSchool(User $actor): School
    {
        $school = $this->context->schoolOrFail();

        if (! $actor->hasPermissionTo(Permission::SchoolSettingsManage->value)) {
            throw new AuthorizationException('You do not have permission to change school settings.');
        }

        return $school;
    }
}
