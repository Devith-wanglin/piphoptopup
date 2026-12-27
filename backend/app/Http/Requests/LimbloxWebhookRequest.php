<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Exceptions\InvalidWebhookSignatureException;
use App\Services\Suppliers\LimbloxWebhookSignature;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Log;

class LimbloxWebhookRequest extends FormRequest
{
    /**
     * Laravel calls this before the validation, so nobody without the secret learns what a valid request looks like. The
     * signature covers the raw body, which is why it is checked here and not with a rule.
     */
    public function authorize(LimbloxWebhookSignature $signature): bool
    {
        return $signature->isValid(
            $this->getContent(),
            (string) $this->header('webhook-id'),
            (string) $this->header('webhook-timestamp'),
            (string) $this->header('webhook-signature'),
        );
    }

    protected function failedAuthorization(): never
    {
        Log::warning('limblox.webhook.invalid_signature', ['ip' => $this->ip()]);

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
     * The five order events all carry `data.order`. Other events, and test events, are accepted too: they are ignored
     * after the signature check, with a log line.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'event' => ['required', 'string', 'max:100'],
            'test' => ['sometimes', 'boolean'],
            'data' => ['sometimes', 'nullable', 'array'],
            'data.order' => ['sometimes', 'nullable', 'array'],
            'data.order.id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'data.order.status' => ['sometimes', 'nullable', 'string', 'max:50'],
        ];
    }
}
