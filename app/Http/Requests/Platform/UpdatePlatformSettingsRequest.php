<?php

namespace App\Http\Requests\Platform;

use App\Services\Platform\PlatformSettings;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePlatformSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(\App\Enums\Permission::PlatformSettingsManage->value);
    }

    /**
     * Rules are generated from the settings definitions, so only known keys are accepted.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        $rules = [];

        foreach (app(PlatformSettings::class)->definitions() as $key => $definition) {
            if ($key === 'general.logo_path') {
                continue;
            }

            $rules[str_replace('.', '_', $key)] = $definition['rules'];
        }

        $rules['regional_supported_currencies.*'] = ['string', 'regex:/^[A-Z]{3}$/'];

        return $rules;
    }
}
