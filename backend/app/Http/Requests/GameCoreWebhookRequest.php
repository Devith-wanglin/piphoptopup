<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Exceptions\InvalidWebhookSignatureException;
use App\Services\Suppliers\GameCoreWebhookSignature;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Log;

class GameCoreWebhookRequest extends FormRequest
{
    public const string ORDER_EVENT = 'statusChange';

    /**
     * Before the validation, and over the raw body, which is what Nexus has signed.
     */
    public function authorize(GameCoreWebhookSignature $signature): bool
    {
        return $signature->isValid($this->getContent(), (string) $this->header('Sign'));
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
     * The body can have the code of a gift card. Only the kind of the event and the number of the order are read from it.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'max:50'],
            'order.id' => ['exclude_unless:type,'.self::ORDER_EVENT, 'required', 'integer', 'min:1'],
        ];
    }
}
