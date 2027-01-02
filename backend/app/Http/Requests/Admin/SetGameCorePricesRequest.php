<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\Suppliers\GameCoreCatalog;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

class SetGameCorePricesRequest extends SetRoutePricesRequest
{
    /**
     * @return array<string, list<string|In>>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'kind' => ['required', Rule::in([GameCoreCatalog::CARD, GameCoreCatalog::TOP_UP])]];
    }
}
