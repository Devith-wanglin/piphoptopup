<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateSupplierRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'low_balance_usd' => ['required_without:balance_usd', 'decimal:0,2', 'between:0,99999.99'],
            // Only for a supplier that cannot tell us the balance, see SupplierBalanceService.
            'balance_usd' => ['sometimes', 'required', 'decimal:0,2', 'between:0,99999.99'],
        ];
    }
}
