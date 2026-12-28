<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;

/**
 * Phase 15: the answer to "send me a password reset link" is the same whether or not the address has an account, and
 * whether or not a link was sent a moment ago. Fortify's default answers ("We can't find a user with that email
 * address", "Please wait before retrying") told a stranger which addresses have accounts. The link itself is still sent
 * only to existing accounts, and the password broker still limits it to one per address per minute.
 */
class PasswordResetLinkResponse implements FailedPasswordResetLinkRequestResponse, SuccessfulPasswordResetLinkRequestResponse
{
    public const MESSAGE = 'If an account exists for that address, we have e-mailed a link to reset its password. The link expires in 60 minutes.';

    public function __construct(protected string $status = '') {}

    public function toResponse($request): JsonResponse|RedirectResponse
    {
        if ($request->wantsJson()) {
            return new JsonResponse(['message' => self::MESSAGE], 200);
        }

        return back()->with('status', self::MESSAGE);
    }
}
