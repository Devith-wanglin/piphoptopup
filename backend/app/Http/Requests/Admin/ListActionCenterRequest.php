<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\AlertSeverity;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListActionCenterRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'in:ACTIVE,OPEN,ACKNOWLEDGED,RESOLVED,SUPPRESSED,ALL'],
            'severity' => ['nullable', Rule::enum(AlertSeverity::class)],
            'item_type' => ['nullable', 'in:alert,order'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }
}
