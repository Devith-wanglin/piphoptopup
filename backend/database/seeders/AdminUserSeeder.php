<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Services\Admin\AdminAuthService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class AdminUserSeeder extends Seeder
{
    private const string EMAIL = 'admin@topupkh.com';

    private const string DEVELOPMENT_PASSWORD = 'password';

    /**
     * With anything else than the mock in one of these, an admin can cause orders that cost real money.
     */
    private const array DRIVER_SETTINGS = [
        'services.bakong.driver',
        'services.supplier.driver',
        'services.roblox.supplier_driver',
    ];

    public function run(): void
    {
        // Never touch an existing admin, and never bring the first one back after it was replaced by another.
        if (User::where('email', self::EMAIL)->orWhere('role', 'admin')->exists()) {
            return;
        }

        $password = (string) config('auth.admin_initial_password');

        if ($password === '' && $this->mayUseDevelopmentPassword()) {
            User::create(['email' => self::EMAIL, ...$this->attributes(self::DEVELOPMENT_PASSWORD)]);

            return;
        }

        if (strlen($password) < AdminAuthService::MIN_PASSWORD_LENGTH) {
            throw new RuntimeException(sprintf(
                'Set ADMIN_INITIAL_PASSWORD to at least %d characters to create the first admin.',
                AdminAuthService::MIN_PASSWORD_LENGTH,
            ));
        }

        User::create(['email' => self::EMAIL, ...$this->attributes($password)]);
    }

    /**
     * Everybody who has the code knows that password. So it is only for automated tests, and for local while nothing real is
     * connected. Any other name of an environment counts as production.
     */
    private function mayUseDevelopmentPassword(): bool
    {
        if (app()->environment('testing')) {
            return true;
        }

        foreach (self::DRIVER_SETTINGS as $setting) {
            if (! in_array((string) config($setting), ['', 'mock'], true)) {
                return false;
            }
        }

        return app()->environment('local');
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
