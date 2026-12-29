<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Admin\AdminAuthService;
use Illuminate\Console\Command;

class RevokeTrustedDevicesCommand extends Command
{
    protected $signature = 'admin:trusted-devices-revoke {email : The email address of an admin}';

    protected $description = 'Forget all trusted devices of an admin and end all open logins, for example when a device is lost';

    public function handle(AdminAuthService $auth): int
    {
        $admin = User::where('email', $this->argument('email'))->where('role', 'admin')->first();

        if ($admin === null) {
            $this->error('There is no admin with this email address.');

            return self::FAILURE;
        }

        $auth->endAllAccess($admin);
        $this->info('All trusted devices are forgotten and all open logins have ended. The next login needs a 2FA code again.');

        return self::SUCCESS;
    }
}
