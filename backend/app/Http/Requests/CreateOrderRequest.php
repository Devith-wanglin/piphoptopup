<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\PaymentMethod;
use App\Models\Game;
use App\Services\Games\RobloxService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Enum;

class CreateOrderRequest extends FormRequest
{
    /**
     * The key comes from the header only. A field with this name in the body is ignored.
     *
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return [...parent::validationData(), 'idempotency_key' => $this->header('Idempotency-Key')];
    }

    /**
     * Whether the package exists and is active is checked by OrderService, because it is a 404 and not a 400.
     *
     * @return array<string, list<string|Enum>>
     */
    public function rules(): array
    {
        return [
            'game' => ['required', 'string', 'in:mlbb,freefire,roblox'],
            'package_id' => ['required', 'integer'],
            'player_id' => [
                'required',
                'string',
                $this->input('game') === Game::ROBLOX ? RobloxService::USERNAME_RULE : 'digits_between:6,15',
            ],
            // Only MLBB has zones. A zone sent for another game is ignored.
            'zone_id' => ['exclude_unless:game,mlbb', 'required', 'string', 'digits_between:2,5'],
            // The customer accepts the terms of Roblox and is old enough: 18 for Robux Send, 16 for a gift card.
            'age_verified' => ['exclude_unless:game,roblox', 'required', 'accepted'],
            // Only a package of the route Gamepass needs it.
            'gamepass_id' => ['exclude_unless:game,roblox', 'sometimes', 'required', 'string', 'regex:/^[1-9]\d{0,17}$/D'],
            // Without it, the order gets a Bakong KHQR, like before there was a choice.
            'payment_method' => ['sometimes', 'required', new Enum(PaymentMethod::class)],
            'idempotency_key' => $this->hasHeader('Idempotency-Key')
                ? ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,64}$/D']
                : ['exclude'],
        ];
    }
}
