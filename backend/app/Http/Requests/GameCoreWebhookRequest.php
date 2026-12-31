<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Exceptions\InvalidWebhookSignatureException;
use App\Services\Suppliers\GameCoreWebhookSignature;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class GameCoreWebhookRequest extends FormRequest
{
    /**
     * Before the validation, and over the raw body, which is what GameCore has signed.
     */
    public function authorize(GameCoreWebhookSignature $signature): bool
    {
        // GameCore creates the secret with the first event, so we cannot have it before. It repeats an event after a 503, but never
        // after a 401.
        if (blank(config('services.gamecore.webhook_secret'))) {
            throw new ServiceUnavailableHttpException(message: 'GAMECORE_WEBHOOK_SECRET is not set.');
        }

        return $signature->isValid(
            $this->getContent(),
            (string) $this->header('X-Webhook-Timestamp'),
            (string) $this->header('X-Webhook-Signature'),
        );
    }

    protected function failedAuthorization(): never
    {
        Log::warning('gamecore.webhook.invalid_signature', ['ip' => $this->ip()]);

        throw new InvalidWebhookSignatureException;
    }

    /**
     * Only the body is signed. Parameters in the address are not.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->json()->all();
    }

    /**
     * The body can have the code of a gift card. Only the number of the order is read from it.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['data.orderCode' => ['required', 'string', 'max:100']];
    }
}
