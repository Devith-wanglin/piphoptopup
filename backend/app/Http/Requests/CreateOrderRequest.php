<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class CreateOrderRequest extends FormRequest
{
    /**
     * Whether the package exists and is active is checked by OrderService, because it is a 404 and not a 400.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'game' => ['required', 'string', 'in:mlbb,freefire'],
            'package_id' => ['required', 'integer'],
            'player_id' => ['required', 'string', 'digits_between:6,15'],
            // Only MLBB has zones. A zone sent for another game is ignored.
            'zone_id' => ['exclude_unless:game,mlbb', 'required', 'string', 'digits_between:2,5'],
        ];
    }
}
