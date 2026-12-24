<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Exceptions\InvalidWebhookSignatureException;
use App\Services\Suppliers\TopixWebhookSignature;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Log;

class TopixWebhookRequest extends FormRequest
{
    /**
     * Laravel calls this before the validation, so nobody without the secret learns what a valid request looks like.
     */
    public function authorize(TopixWebhookSignature $signature): bool
    {
        return $signature->isValid($this->getContent(), (string) $this->header('X-Topix-Signature'));
    }

    protected function failedAuthorization(): never
    {
        Log::warning('topix.webhook.invalid_signature', ['ip' => $this->ip()]);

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
     * Topix documents the field as `order_reference`. Its answers to our own requests call the same value `reference`.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'order_reference' => ['required_without:reference', 'string', 'max:100'],
            'reference' => ['required_without:order_reference', 'string', 'max:100'],
            'order_status' => ['required', 'string', 'max:50'],
            'message' => ['nullable', 'string'],
        ];
    }
}
