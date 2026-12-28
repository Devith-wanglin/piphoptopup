<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ChangeAdminPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const string COMMAND = 'admin:password owner@example.com';

    private const string NEW_PASSWORD = 'a-new-long-password';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['email' => 'owner@example.com', 'role' => 'admin', 'password' => 'password']);
    }

    public function test_it_changes_the_password_and_ends_only_the_logins_of_this_admin(): void
    {
        $other = User::factory()->create(['role' => 'admin']);
        $this->admin->createToken('admin-panel');
        $other->createToken('admin-panel');

        $this->artisan(self::COMMAND)
            ->expectsQuestion('New password', self::NEW_PASSWORD)
            ->expectsQuestion('The same password again', self::NEW_PASSWORD)
            ->doesntExpectOutputToContain(self::NEW_PASSWORD)
            ->assertSuccessful();

        $this->assertSame(0, $this->admin->tokens()->count());
        $this->assertSame(1, $other->tokens()->count());
        $this->login('password')->assertStatus(401);
        $this->login(self::NEW_PASSWORD)->assertStatus(200);
    }

    #[DataProvider('unusablePasswords')]
    public function test_it_refuses_an_unusable_password(string $password, string $problem): void
    {
        $this->artisan(self::COMMAND)
            ->expectsQuestion('New password', $password)
            ->expectsOutputToContain($problem)
            ->assertFailed();

        $this->assertPasswordIsUnchanged();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unusablePasswords(): array
    {
        return [
            '11 ASCII characters' => ['12345678901', 'at least 12 characters'],
            '4 Khmer characters with 12 bytes' => ['កខគឃ', 'at least 12 characters'],
            '11 Khmer characters' => [str_repeat('ក', 11), 'at least 12 characters'],
            '73 ASCII characters' => [str_repeat('a', 73), 'longer than 72 bytes'],
            '25 Khmer characters with 75 bytes' => [str_repeat('ក', 25), 'longer than 72 bytes'],
        ];
    }

    public function test_it_accepts_12_khmer_characters(): void
    {
        $password = str_repeat('ក', 12);

        $this->artisan(self::COMMAND)
            ->expectsQuestion('New password', $password)
            ->expectsQuestion('The same password again', $password)
            ->assertSuccessful();

        $this->login($password)->assertStatus(200);
    }

    public function test_it_refuses_two_different_passwords(): void
    {
        $this->artisan(self::COMMAND)
            ->expectsQuestion('New password', self::NEW_PASSWORD)
            ->expectsQuestion('The same password again', self::NEW_PASSWORD.'x')
            ->assertFailed();

        $this->assertPasswordIsUnchanged();
    }

    public function test_it_only_works_for_an_admin(): void
    {
        User::factory()->create(['email' => 'customer@example.com', 'role' => 'customer']);

        $this->artisan('admin:password customer@example.com')->assertFailed();
        $this->artisan('admin:password nobody@example.com')->assertFailed();
    }

    private function assertPasswordIsUnchanged(): void
    {
        $this->assertTrue(Hash::check('password', $this->admin->refresh()->password));
    }

    private function login(string $password): TestResponse
    {
        return $this->postJson('/api/admin/login', ['email' => 'owner@example.com', 'password' => $password]);
    }
}
