<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\StockStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListStockRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'supplier' => ['nullable', 'string', 'in:topix,limblox,gamecore'],
            'game' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::enum(StockStatus::class)],
            'freshness' => ['nullable', 'in:fresh,stale'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }
}
