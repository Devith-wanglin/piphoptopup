<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class BakongWebhookRequest extends FormRequest
{
    /**
     * The md5_hash format is not checked here, because a wrong hash is a 401 and not a 400.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'external_ref' => ['required', 'string', 'max:50'],
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:99999999.99'],
            'currency' => ['required', 'string', 'in:USD,KHR'],
            'transaction_hash' => ['required', 'string', 'max:191'],
            'md5_hash' => ['required', 'string'],
            'timestamp' => ['required', 'date'],
            'raw' => ['nullable', 'array'],
        ];
    }
}
