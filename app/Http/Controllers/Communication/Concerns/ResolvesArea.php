<?php

namespace App\Http\Controllers\Communication\Concerns;

use Illuminate\Http\Request;

/** Phase 12. These pages exist in the school area (/school) and the portal (/portal) with the same data. */
trait ResolvesArea
{
    protected function area(Request $request): string
    {
        return $request->is('portal', 'portal/*') ? 'portal' : 'school';
    }
}
