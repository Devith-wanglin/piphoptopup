<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Exceptions\PaymentUnavailableException;
use App\Services\Payment\BakongService;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PayWay documents no signature for this request, so anybody can send it and nothing in it is trusted, not even the status.
 * It is only a reason to ask PayWay about the transaction.
 */
class PayWayWebhookRequest extends FormRequest
{
    /**
     * Laravel calls this before the validation. While ABA Pay is off, only the polling still asks about its open orders.
     */
    public function authorize(BakongService $payments): bool
    {
        return $payments->payWayProblem() === null;
    }

    protected function failedAuthorization(): never
    {
        throw new PaymentUnavailableException;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['tran_id' => ['required', 'string', 'max:20']];
    }
}
