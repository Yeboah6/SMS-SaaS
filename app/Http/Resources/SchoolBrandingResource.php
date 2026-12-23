<?php

namespace App\Http\Resources;

use App\Models\Platform\School;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * The only school data shared with every Inertia page: identity and branding, never internal ids or settings.
 *
 * @mixin School
 */
class SchoolBrandingResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $logoPath = $this->profile?->logo_path;

        return [
            'publicId' => $this->public_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'status' => $this->status->value,
            'logoUrl' => $logoPath ? Storage::disk((string) config('tenancy.storage.logo_disk'))->url($logoPath) : null,
            // Validated #RRGGBB values (or null), so they are safe to use as inline CSS colours.
            'primaryColor' => $this->profile?->primary_color,
            'secondaryColor' => $this->profile?->secondary_color,
        ];
    }
}
