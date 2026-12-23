<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class CreatePackageRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'game_id' => ['required', 'integer'],
            'name' => ['required', 'string', 'max:255'],
            'primary_sku' => ['required', 'string', 'max:255'],
            'backup_sku' => ['nullable', 'string', 'max:255'],
            // Only accepted for older clients. The game decides: every Roblox package is pin_stock.
            'delivery_type' => ['sometimes', 'in:api_direct'],
            'cost_price' => ['required', 'decimal:0,2', 'between:0,9999.99'],
            'sell_price_usd' => ['required', 'decimal:0,2', 'between:0.01,9999.99'],
            'badge_note' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
