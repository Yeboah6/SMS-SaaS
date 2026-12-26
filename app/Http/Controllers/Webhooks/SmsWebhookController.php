<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Sms\SmsDeliveryReports;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 13. SMS delivery reports. Outside the web middleware group (no session, CSRF or tenant): the provider
 * adapter's signature check with the provider's own webhook secret is the only authentication.
 */
class SmsWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, SmsDeliveryReports $reports): Response
    {
        return $reports->receive($request, $provider);
    }
}
