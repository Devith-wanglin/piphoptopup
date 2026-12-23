<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Roblox\PinStockService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AddPinsRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(PinStockService $pins): array
    {
        return [
            // A value without a package could never be sold.
            'value_usd' => ['required', 'integer', Rule::in($pins->values())],
            'codes' => ['required', 'array', 'list', 'max:500'],
            'codes.*' => ['required', 'string', 'regex:/^[A-Za-z0-9-]{8,40}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'codes.*' => 'Code :position is not valid. A code has 8 to 40 letters, digits or dashes.',
        ];
    }
}
