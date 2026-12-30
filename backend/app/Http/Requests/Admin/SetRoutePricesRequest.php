<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class SetRoutePricesRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            // 0 sells at the price of the supplier. A larger number than 200 is probably a price and not a percentage.
            'markup_percent' => ['required', 'decimal:0,2', 'between:0,200'],
        ];
    }
}
