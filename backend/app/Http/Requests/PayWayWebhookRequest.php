<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * PayWay documents no signature for this request, so anybody can send it and nothing in it is trusted, not even the status.
 * It is only a reason to ask PayWay about the transaction.
 */
class PayWayWebhookRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['tran_id' => ['required', 'string', 'max:20']];
    }
}
