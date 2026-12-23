<?php

namespace App\Services\Payments\Gateways;

use App\Enums\Payments\RefundStatus;

final readonly class GatewayRefund
{
    public function __construct(
        public ?string $providerReference,
        public RefundStatus $status,
        public ?string $message = null,
    ) {}
}
