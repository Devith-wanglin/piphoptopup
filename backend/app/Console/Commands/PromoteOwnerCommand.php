<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class PromoteOwnerCommand extends Command
{
    protected $signature = 'admin:owner {email : The email address of an admin}';

    protected $description = 'Make an admin the owner, the only account that may approve supplier routing';

    public function handle(): int
    {
        $admin = User::where('email', $this->argument('email'))->where('role', 'admin')->first();

        if ($admin === null) {
            $this->error('There is no admin with this email address.');

            return self::FAILURE;
        }

        $admin->forceFill(['is_owner' => true])->save();
        // An older login has no `owner:2fa` ability. The owner logs in again, with 2FA once it is confirmed.
        $admin->tokens()->delete();
        $this->info('This admin is now the owner. All open logins have ended.');

        return self::SUCCESS;
    }
}
