<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Game;
use Illuminate\Foundation\Http\FormRequest;

class CreateOrderRequest extends FormRequest
{
    // 3 to 20 letters and digits. One underscore is allowed, but not at the start or the end.
    private const string ROBLOX_USERNAME = 'regex:/^(?=.{3,20}$)[A-Za-z0-9]+(_[A-Za-z0-9]+)?$/D';

    /**
     * Whether the package exists and is active is checked by OrderService, because it is a 404 and not a 400.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'game' => ['required', 'string', 'in:mlbb,freefire,roblox'],
            'package_id' => ['required', 'integer'],
            'player_id' => [
                'required',
                'string',
                $this->input('game') === Game::ROBLOX ? self::ROBLOX_USERNAME : 'digits_between:6,15',
            ],
            // Only MLBB has zones. A zone sent for another game is ignored.
            'zone_id' => ['exclude_unless:game,mlbb', 'required', 'string', 'digits_between:2,5'],
            // The customer is 16 or older and accepts the terms of Roblox.
            'age_verified' => ['exclude_unless:game,roblox', 'required', 'accepted'],
        ];
    }
}
