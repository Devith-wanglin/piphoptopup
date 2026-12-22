<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminUserSeeder extends Seeder
{
    private const string EMAIL = 'admin@topupkh.com';

    private const int MIN_PASSWORD_LENGTH = 12;

    public function run(): void
    {
        // Only these two environments get the public default password. Any other name counts as production.
        if (app()->environment('local', 'testing')) {
            User::updateOrCreate(['email' => self::EMAIL], $this->attributes('password'));

            return;
        }

        // Never touch an existing admin, and never bring the first one back after it was replaced by another.
        if (User::where('email', self::EMAIL)->orWhere('role', 'admin')->exists()) {
            return;
        }

        $password = (string) config('auth.admin_initial_password');

        if (strlen($password) < self::MIN_PASSWORD_LENGTH) {
            throw new RuntimeException(sprintf(
                'Set ADMIN_INITIAL_PASSWORD to at least %d characters to create the first admin.',
                self::MIN_PASSWORD_LENGTH,
            ));
        }

        User::create(['email' => self::EMAIL, ...$this->attributes($password)]);
    }

    /**
     * @return array<string, string>
     */
    private function attributes(string $password): array
    {
        return [
            'name' => 'Admin',
            'password' => Hash::make($password),
            'role' => 'admin',
        ];
    }
}
