<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\Payments\WebhookProcessingService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Provider webhooks. Registered outside the web middleware group (no session, no CSRF, no tenant): the provider's
 * signature over the raw body is the only authentication, and the event is re-verified with the provider's API.
 */
class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, WebhookProcessingService $webhooks): Response
    {
        return $webhooks->receive($request, $provider);
    }
}
