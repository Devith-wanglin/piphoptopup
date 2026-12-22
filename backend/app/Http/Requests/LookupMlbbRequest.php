<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LookupMlbbRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'string', 'digits_between:6,15'],
            'zone_id' => ['required', 'string', 'digits_between:2,5'],
        ];
    }

    /**
     * Split an ID pasted from the game, such as "123456789 (1234)", into user_id and zone_id.
     */
    protected function prepareForValidation(): void
    {
        $userId = $this->input('user_id');

        if (is_string($userId) && preg_match('/^\s*(\d+)\s*\(\s*(\d+)\s*\)\s*$/', $userId, $matches) === 1) {
            $this->merge(['user_id' => $matches[1], 'zone_id' => $matches[2]]);
        }
    }
}
