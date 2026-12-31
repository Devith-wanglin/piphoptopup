<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\MappingState;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListMappingsRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'supplier' => ['nullable', 'string', 'in:topix,limblox,gamecore'],
            'state' => ['nullable', Rule::enum(MappingState::class)],
            'game' => ['nullable', 'string', 'max:255'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }
}
