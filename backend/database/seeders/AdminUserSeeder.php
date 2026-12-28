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
     * The only values with which nothing real is connected. With any other one, an admin can cause orders that cost real
     * money, or sell real gift card codes. `stock` as the PIN supplier means that no PIN is bought.
     */
    private const array HARMLESS_SETTINGS = [
        'services.bakong.driver' => ['', 'mock'],
        'services.supplier.driver' => ['', 'mock'],
        'services.roblox.supplier_driver' => ['', 'mock'],
        'services.roblox.pin_driver' => ['', 'mock'],
        'services.roblox.pin_supplier' => ['', 'stock'],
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

        $problem = AdminAuthService::passwordProblem($password);

        if ($problem !== null) {
            throw new RuntimeException("Set ADMIN_INITIAL_PASSWORD to create the first admin. It {$problem}.");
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

        // Topix then takes real money for the test orders of the mock, also for gift cards while SUPPLIER_DRIVER is mock.
        if (config('services.topix.allow_mock_payments')) {
            return false;
        }

        foreach (self::HARMLESS_SETTINGS as $setting => $harmless) {
            if (! in_array((string) config($setting), $harmless, true)) {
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
