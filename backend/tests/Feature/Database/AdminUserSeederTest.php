<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class AdminUserSeederTest extends TestCase
{
    use RefreshDatabase, RunsLiveCode;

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
            '4 Khmer characters with 12 bytes' => ['កខគឃ'],
            '11 Khmer characters' => [str_repeat('ក', 11)],
            'one byte more than bcrypt reads' => [str_repeat('a', 73)],
            '25 Khmer characters with 75 bytes' => [str_repeat('ក', 25)],
        ];
    }

    #[DataProvider('passwordsAtTheLimits')]
    public function test_it_accepts_a_password_at_the_limits(string $password): void
    {
        $this->seedAdminIn('production', $password);

        $this->assertTrue(Hash::check($password, User::sole()->password));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function passwordsAtTheLimits(): array
    {
        return [
            '12 ASCII characters' => ['123456789012'],
            '12 Khmer characters' => [str_repeat('ក', 12)],
            '72 ASCII characters' => [str_repeat('a', 72)],
            '24 Khmer characters with 72 bytes' => [str_repeat('ក', 24)],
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

    #[DataProvider('developmentEnvironments')]
    public function test_development_with_mock_drivers_gets_the_development_password(string $environment): void
    {
        $this->seedAdminIn($environment, null);

        $this->assertTrue(Hash::check('password', User::sole()->password));
    }

    #[DataProvider('developmentEnvironments')]
    public function test_development_seeding_never_resets_a_changed_password(string $environment): void
    {
        $this->seedAdminIn($environment, null);
        User::sole()->update(['password' => 'changed-by-the-owner']);

        $this->seedAdminIn($environment, null);
        $this->seedAdminIn($environment, self::INITIAL_PASSWORD);

        $this->assertTrue(Hash::check('changed-by-the-owner', User::sole()->password));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function developmentEnvironments(): array
    {
        return ['local' => ['local'], 'testing' => ['testing']];
    }

    public function test_local_seeding_uses_the_configured_password_when_there_is_one(): void
    {
        $this->seedAdminIn('local', self::INITIAL_PASSWORD);

        $this->assertTrue(Hash::check(self::INITIAL_PASSWORD, User::sole()->password));
    }

    /**
     * @param  array<string, bool|string>  $settings
     */
    #[DataProvider('liveSettings')]
    public function test_a_live_setting_rules_out_the_development_password(array $settings): void
    {
        config($settings);

        try {
            $this->seedAdminIn('local', null);
            $this->fail('The seeder used the development password.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ADMIN_INITIAL_PASSWORD', $e->getMessage());
        }

        $this->assertDatabaseCount('users', 0);

        $this->seedAdminIn('local', self::INITIAL_PASSWORD);
        $this->assertTrue(Hash::check(self::INITIAL_PASSWORD, User::sole()->password));
    }

    /**
     * @return array<string, array{array<string, bool|string>}>
     */
    public static function liveSettings(): array
    {
        return [
            'payments' => [['services.bakong.driver' => 'anajakpay']],
            'supplier' => [['services.supplier.driver' => 'topix']],
            'Robux' => [['services.roblox.supplier_driver' => 'limblox']],
            'real PINs' => [['services.roblox.pin_driver' => 'stock']],
            'bought PINs' => [['services.roblox.pin_supplier' => 'fazercards']],
            'real PINs that are bought' => [['services.roblox.pin_driver' => 'stock', 'services.roblox.pin_supplier' => 'fazercards']],
            'real orders for mock payments' => [['services.topix.allow_mock_payments' => true]],
        ];
    }

    private function seedAdminIn(string $environment, ?string $initialPassword): void
    {
        config(['auth.admin_initial_password' => $initialPassword]);
        $this->app->detectEnvironment(fn (): string => $environment);

        // Not $this->seed(): db:seed asks for a confirmation in production.
        $this->app->make(AdminUserSeeder::class)->run();
    }
}
