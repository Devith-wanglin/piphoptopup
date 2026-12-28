<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\Admin\TwoFactorService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AdminTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private const string SECRET = 'JBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->travelTo('2026-12-29 12:00:00');
    }

    public function test_an_owner_with_confirmed_2fa_needs_a_current_code_to_log_in(): void
    {
        $owner = $this->owner();
        $service = $this->app->make(TwoFactorService::class);

        $this->postJson('/api/admin/login', ['email' => $owner->email, 'password' => 'password'])
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
        $this->postJson('/api/admin/login', ['email' => $owner->email, 'password' => 'password', 'two_factor_code' => '000000'])
            ->assertStatus(401);

        $code = $service->codeAt(self::SECRET, now()->timestamp);
        $response = $this->postJson('/api/admin/login', [
            'email' => $owner->email,
            'password' => 'password',
            'two_factor_code' => $code,
        ])->assertStatus(200);

        $token = $response->json('data.token');
        $this->assertSame(['id', 'name', 'email', 'role'], array_keys($response->json('data.user')));
        $this->withToken($token)->getJson('/api/admin/orders')->assertStatus(200);
        $this->assertTrue($owner->tokens()->sole()->can('owner:2fa'));
    }

    public function test_a_plain_admin_needs_no_code_and_gets_no_owner_ability(): void
    {
        $admin = User::where('email', 'admin@topupkh.com')->firstOrFail();
        $response = $this->postJson('/api/admin/login', ['email' => $admin->email, 'password' => 'password'])->assertStatus(200);

        $token = $admin->tokens()->sole();
        $this->assertTrue($token->can('admin'));
        $this->assertFalse($token->can('owner:2fa'));
        $this->assertNotNull($response->json('data.token'));
    }

    public function test_owner_commands_promote_setup_and_confirm_the_second_factor(): void
    {
        $admin = User::where('email', 'admin@topupkh.com')->firstOrFail();

        $this->artisan('admin:owner', ['email' => $admin->email])->assertSuccessful();
        $this->assertTrue($admin->fresh()->is_owner);

        $this->assertSame(0, Artisan::call('admin:two-factor-setup', ['email' => $admin->email]));
        $output = Artisan::output();
        $this->assertSame(1, preg_match('/^Secret: ([A-Z2-7]+)$/m', $output, $matches));
        $secret = $matches[1];
        $this->assertStringContainsString('otpauth://totp/', $output);

        $service = $this->app->make(TwoFactorService::class);
        $code = $service->codeAt($secret, now()->timestamp);
        $this->artisan('admin:two-factor-confirm', ['email' => $admin->email, 'code' => '000000'])->assertFailed();
        $this->artisan('admin:two-factor-confirm', ['email' => $admin->email, 'code' => $code])->assertSuccessful();

        $admin->refresh();
        $this->assertNotNull($admin->two_factor_confirmed_at);
        $this->postJson('/api/admin/login', [
            'email' => $admin->email,
            'password' => 'password',
            'two_factor_code' => $service->codeAt($admin->two_factor_secret, now()->timestamp),
        ])->assertStatus(200);
    }

    private function owner(): User
    {
        $owner = User::where('email', 'admin@topupkh.com')->firstOrFail();
        $owner->forceFill([
            'is_owner' => true,
            'two_factor_secret' => self::SECRET,
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $owner->fresh();
    }
}
