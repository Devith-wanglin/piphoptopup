<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdatePackageRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'primary_sku' => ['sometimes', 'required', 'string', 'max:255'],
            'backup_sku' => ['nullable', 'string', 'max:255'],
            'cost_price' => ['sometimes', 'required', 'decimal:0,2', 'between:0,9999.99'],
            'sell_price_usd' => ['sometimes', 'required', 'decimal:0,2', 'between:0.01,9999.99'],
            'badge_note' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
