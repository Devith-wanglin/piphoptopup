<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Admin\TwoFactorService;
use Illuminate\Console\Command;

/**
 * Run this on your own machine or over SSH. The secret is printed once and is never written to a log.
 */
class SetupTwoFactorCommand extends Command
{
    protected $signature = 'admin:two-factor-setup {email : The email address of an admin}';

    protected $description = 'Create a new TOTP secret for an admin; confirm it with admin:two-factor-confirm';

    public function handle(TwoFactorService $twoFactor): int
    {
        $admin = User::where('email', $this->argument('email'))->where('role', 'admin')->first();

        if ($admin === null) {
            $this->error('There is no admin with this email address.');

            return self::FAILURE;
        }
        if ($admin->two_factor_confirmed_at !== null) {
            $this->error('2FA is already confirmed for this admin.');

            return self::FAILURE;
        }

        $secret = $twoFactor->generateSecret();
        $admin->forceFill(['two_factor_secret' => $secret, 'two_factor_confirmed_at' => null])->save();

        $this->line('Secret: '.$secret);
        $this->line($twoFactor->uri($admin->email, $secret));
        $this->line('Add it to your authenticator app, then run admin:two-factor-confirm with a code.');

        return self::SUCCESS;
    }
}
