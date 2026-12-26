<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Exceptions\InvalidWebhookSignatureException;
use App\Services\Payment\AnajakPayDriver;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Log;

class AnajakPayWebhookRequest extends FormRequest
{
    /**
     * Laravel calls this before the validation, so nobody without the secret learns what a valid request looks like.
     */
    public function authorize(AnajakPayDriver $anajakPay): bool
    {
        return $anajakPay->isSignedWebhook($this->validationData());
    }

    protected function failedAuthorization(): never
    {
        Log::warning('anajakpay.webhook.invalid_signature', ['ip' => $this->ip()]);

        throw new InvalidWebhookSignatureException;
    }

    /**
     * Parameters in the address are not signed.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->json()->all();
    }

    /**
     * The other fields are not used: the gateway is asked for the status and the amount.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['transaction_id' => ['required', 'string', 'max:50']];
    }
}
