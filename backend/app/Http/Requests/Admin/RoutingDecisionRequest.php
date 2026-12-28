<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RoutingDecisionRequest extends FormRequest
{
    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'supplier' => ['required', 'string', Rule::in(['topix', 'limblox'])],
            'package_supplier_mapping_id' => ['required', 'integer', 'min:1'],
            // Explicit confirmation from the owner is required for every routing approval.
            'confirmed' => ['required', 'accepted'],
            // D4: required by the service for a robux_viaid order routed to Topix.
            'customer_consent_note' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
