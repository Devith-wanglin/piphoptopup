<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AdminUserSeederTest extends TestCase
{
    use RefreshDatabase;

    private const string EMAIL = 'admin@topupkh.com';

    private const string INITIAL_PASSWORD = 'a-long-initial-password';

    #[DataProvider('protectedEnvironments')]
    public function test_it_creates_the_first_admin_with_the_configured_password(string $environment): void
    {
        $this->seedAdminIn($environment, self::INITIAL_PASSWORD);

        $admin = User::sole();
        $this->assertSame(self::EMAIL, $admin->email);
        $this->assertSame('admin', $admin->role);
        $this->assertTrue(Hash::check(self::INITIAL_PASSWORD, $admin->password));
    }

    #[DataProvider('protectedEnvironments')]
    public function test_it_keeps_the_password_of_an_existing_admin(string $environment): void
    {
        $this->seedAdminIn($environment, self::INITIAL_PASSWORD);
        User::sole()->update(['name' => 'Owner', 'password' => 'changed-by-the-owner']);
        $before = User::sole()->getAttributes();

        $this->seedAdminIn($environment, 'another-initial-password');
        $this->seedAdminIn($environment, null);

        $this->assertSame($before, User::sole()->getAttributes());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function protectedEnvironments(): array
    {
        return [
            'production' => ['production'],
            'any other name' => ['staging'],
        ];
    }

    #[DataProvider('unusablePasswords')]
    public function test_it_refuses_to_create_an_admin_without_a_usable_password(?string $password): void
    {
        try {
            $this->seedAdminIn('production', $password);
            $this->fail('The seeder accepted the password.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ADMIN_INITIAL_PASSWORD', $e->getMessage());
        }

        $this->assertDatabaseCount('users', 0);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function unusablePasswords(): array
    {
        return [
            'not set' => [null],
            'empty' => [''],
            'the development password' => ['password'],
            'one character too short' => ['12345678901'],
        ];
    }

    public function test_it_does_not_bring_back_an_admin_who_was_replaced(): void
    {
        User::factory()->create(['email' => 'owner@example.com', 'role' => 'admin']);

        $this->seedAdminIn('production', self::INITIAL_PASSWORD);

        $this->assertSame('owner@example.com', User::sole()->email);
    }

    public function test_it_does_not_promote_an_existing_user_with_the_admin_email(): void
    {
        User::factory()->create(['email' => self::EMAIL, 'role' => 'customer']);

        $this->seedAdminIn('production', self::INITIAL_PASSWORD);

        $this->assertSame('customer', User::sole()->role);
    }

    public function test_local_seeding_resets_the_development_password(): void
    {
        $this->seedAdminIn('local', null);
        User::sole()->update(['password' => 'something-else']);

        $this->seedAdminIn('local', null);

        $this->assertTrue(Hash::check('password', User::sole()->password));
    }

    private function seedAdminIn(string $environment, ?string $initialPassword): void
    {
        config(['auth.admin_initial_password' => $initialPassword]);
        $this->app->detectEnvironment(fn (): string => $environment);

        // Not $this->seed(): db:seed asks for a confirmation in production.
        $this->app->make(AdminUserSeeder::class)->run();
    }
}
