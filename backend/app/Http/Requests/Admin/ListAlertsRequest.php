<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\AlertSeverity;
use App\Enums\AlertStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ListAlertsRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(AlertStatus::class)],
            'severity' => ['nullable', Rule::enum(AlertSeverity::class)],
            'type' => ['nullable', 'string', 'max:50'],
            'supplier' => ['nullable', 'string', 'in:topix,limblox,gamecore'],
            'package_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:100'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ];
    }
}
