<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Admin\AdminAuthService;
use App\Services\Admin\TwoFactorService;
use Illuminate\Console\Command;

class ConfirmTwoFactorCommand extends Command
{
    protected $signature = 'admin:two-factor-confirm {email : The email address of an admin} {code : The 6 digit code of the authenticator app}';

    protected $description = 'Confirm the 2FA secret of an admin with a current code';

    public function handle(TwoFactorService $twoFactor, AdminAuthService $auth): int
    {
        $admin = User::where('email', $this->argument('email'))->where('role', 'admin')->first();

        if ($admin === null) {
            $this->error('There is no admin with this email address.');

            return self::FAILURE;
        }
        if ($admin->two_factor_secret === null) {
            $this->error('Run admin:two-factor-setup first.');

            return self::FAILURE;
        }
        if (! $twoFactor->verify($admin->two_factor_secret, (string) $this->argument('code'))) {
            $this->error('The code is not correct.');

            return self::FAILURE;
        }

        $admin->forceFill(['two_factor_confirmed_at' => now()])->save();
        // Every older login was made without a 2FA code, or with the code of an older secret.
        $auth->endAllAccess($admin);
        $this->info('2FA is confirmed. All open logins have ended; sign in with a code from now on.');

        return self::SUCCESS;
    }
}
