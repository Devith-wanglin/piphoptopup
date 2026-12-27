<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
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

    public function test_it_refuses_a_short_password(): void
    {
        $this->artisan(self::COMMAND)->expectsQuestion('New password', '12345678901')->assertFailed();

        $this->assertPasswordIsUnchanged();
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
