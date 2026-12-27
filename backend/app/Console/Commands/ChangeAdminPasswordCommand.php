<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Admin\AdminAuthService;
use Illuminate\Console\Command;

/**
 * The password is typed and never an argument, because arguments end up in the history of the shell.
 */
class ChangeAdminPasswordCommand extends Command
{
    protected $signature = 'admin:password {email : The email address of the admin}';

    protected $description = 'Change the password of an admin and end all open logins of that admin';

    public function handle(AdminAuthService $auth): int
    {
        $admin = User::where('email', $this->argument('email'))->where('role', 'admin')->first();

        if ($admin === null) {
            $this->error('There is no admin with this email address.');

            return self::FAILURE;
        }

        $password = (string) $this->secret('New password');

        if (strlen($password) < AdminAuthService::MIN_PASSWORD_LENGTH) {
            $this->error(sprintf('The password needs at least %d characters.', AdminAuthService::MIN_PASSWORD_LENGTH));

            return self::FAILURE;
        }

        if ($password !== (string) $this->secret('The same password again')) {
            $this->error('The two passwords are not the same.');

            return self::FAILURE;
        }

        $auth->changePassword($admin, $password);
        $this->info('The password is changed. All open logins of this admin have ended.');

        return self::SUCCESS;
    }
}
