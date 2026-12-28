<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\MappingState;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMappingRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'state' => ['required', Rule::enum(MappingState::class)],
            'primary_sku' => ['required', 'string', 'max:255'],
            'region' => ['nullable', 'string', 'max:50'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }
}
