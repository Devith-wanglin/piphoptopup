<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Enums\AdminAlert;
use App\Exceptions\InvalidWebhookSignatureException;
use App\Exceptions\OrderNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class BakongWebhookService
{
    public function __construct(
        private readonly BakongService $bakong,
        private readonly PaymentConfirmationService $confirmation,
        private readonly PaymentAlertService $alerts,
    ) {}

    /**
     * Check the signature, then confirm the payment.
     *
     * @param  array<string, mixed>  $payload  validated fields
     * @param  array<string, mixed>  $raw  payload as received
     *
     * @throws InvalidWebhookSignatureException
     * @throws OrderNotFoundException
     * @throws ValidationException
     */
    public function handle(array $payload, array $raw): void
    {
        if (! $this->bakong->verifyWebhook($payload)) {
            Log::warning('bakong.webhook.invalid_signature', $this->alerts->details($payload));
            $this->alerts->sendOncePerMinute('invalid-signature', AdminAlert::InvalidSignature, $payload);

            throw new InvalidWebhookSignatureException;
        }

        match ($this->confirmation->confirm($payload, $raw)['status']) {
            'ok' => null,
            'not_found' => throw new OrderNotFoundException,
            'invalid' => throw ValidationException::withMessages(['payload' => ['The payment data is not usable.']]),
        };
    }
}
