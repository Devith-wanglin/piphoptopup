<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Games\RobloxService;
use Illuminate\Foundation\Http\FormRequest;

class LookupRobloxRequest extends FormRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'username' => ['required', 'string', RobloxService::USERNAME_RULE],
        ];
    }

    /**
     * Roblox shows usernames as "@CoolKid123", and customers copy them like that.
     */
    protected function prepareForValidation(): void
    {
        $username = $this->input('username');

        if (is_string($username)) {
            $this->merge(['username' => preg_replace('/^\s*@/', '', $username)]);
        }
    }
}
