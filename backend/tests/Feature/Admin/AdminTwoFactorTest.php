<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\Admin\TrustedDeviceService;
use App\Services\Admin\TwoFactorService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RunsLiveCode;
use Tests\TestCase;

class AdminTwoFactorTest extends TestCase
{
    use RefreshDatabase, RunsLiveCode;

    private const string SECRET = 'JBSWY3DPEHPK3PXP';

    private const string BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/143.0.0.0 Safari/537.36';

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

    public function test_mock_mode_asks_for_no_code(): void
    {
        $owner = $this->owner();
        config(['services.mode' => 'mock']);

        $this->getJson('/api/admin/login')->assertStatus(200)->assertExactJson(['data' => ['two_factor' => 'off']]);
        $token = $this->logIn()->assertStatus(200)->assertCookieMissing(TrustedDeviceService::COOKIE)->json('data.token');

        $this->withToken($token)->getJson('/api/admin/orders')->assertStatus(200);
        // Live mode must not take this login for one with a code.
        $this->assertFalse($owner->tokens()->sole()->can('owner:2fa'));
    }

    public function test_production_asks_for_the_code_even_in_mock_mode(): void
    {
        $this->owner();
        config(['services.mode' => 'mock']);
        $this->app->detectEnvironment(fn (): string => 'production');

        $this->getJson('/api/admin/login')->assertJsonPath('data.two_factor', 'code');
        $this->logIn()->assertStatus(401);
    }

    public function test_a_trusted_device_needs_no_code_for_30_days(): void
    {
        $owner = $this->owner();
        $this->getJson('/api/admin/login')->assertExactJson(['data' => ['two_factor' => 'code']]);

        $response = $this->logIn(['two_factor_code' => $this->code(), 'remember_device' => true])->assertStatus(200);
        $this->assertSame(['user', 'token'], array_keys($response->json('data')));

        $cookie = $response->getCookie(TrustedDeviceService::COOKIE);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame('/api/admin/login', $cookie->getPath());
        $this->assertSame(now()->addDays(30)->timestamp, $cookie->getExpiresTime());
        // The browser gets it encrypted, and the database only has a hash.
        $this->assertNotSame($cookie->getValue(), $response->getCookie(TrustedDeviceService::COOKIE, false)->getValue());
        $this->assertDatabaseHas('trusted_devices', ['user_id' => $owner->id, 'token_hash' => hash('sha256', $cookie->getValue())]);

        $this->useCookie($cookie->getValue());
        $this->getJson('/api/admin/login', ['User-Agent' => self::BROWSER])->assertJsonPath('data.two_factor', 'trusted_device');
        $this->logIn()->assertStatus(200)->assertCookieMissing(TrustedDeviceService::COOKIE);
        // Routing spends money, so it still needs a login with a code.
        $this->assertFalse($owner->tokens()->latest('id')->first()->can('owner:2fa'));

        $this->logIn(['password' => 'wrong'])->assertStatus(401);
        $this->logIn(['two_factor_code' => '000000'])->assertStatus(401);
        // An update of the browser keeps the trust.
        $this->logIn(browser: str_replace('143', '144', self::BROWSER))->assertStatus(200);

        $this->travel(30)->days();
        $this->getJson('/api/admin/login', ['User-Agent' => self::BROWSER])->assertJsonPath('data.two_factor', 'code');
        $this->logIn()->assertStatus(401);
    }

    public function test_an_untrusted_device_still_needs_the_code(): void
    {
        $owner = $this->owner();
        $token = $this->trustedToken();
        $this->logIn()->assertStatus(401);

        $this->useCookie('a-made-up-token');
        $this->logIn()->assertStatus(401);

        // The cookie was copied to another browser.
        $this->useCookie($token);
        $this->logIn(browser: 'Mozilla/5.0 (iPhone) Safari/604.1')->assertStatus(401);

        // The device of one admin is not trusted for another one.
        $other = User::factory()->create(['role' => 'admin', 'password' => 'password']);
        $other->forceFill(['two_factor_secret' => self::SECRET, 'two_factor_confirmed_at' => now()])->save();
        $this->logIn(['email' => $other->email])->assertStatus(401);

        $this->assertDatabaseCount('personal_access_tokens', 1);
        $this->assertSame(1, $owner->trustedDevices()->count());
    }

    public function test_a_device_is_only_remembered_when_the_admin_wants_it(): void
    {
        $this->owner();

        $this->logIn(['two_factor_code' => $this->code(), 'remember_device' => false])
            ->assertStatus(200)
            ->assertCookieMissing(TrustedDeviceService::COOKIE);
        $this->logIn(['two_factor_code' => $this->code()])->assertStatus(200)->assertCookieMissing(TrustedDeviceService::COOKIE);
        $this->assertDatabaseCount('trusted_devices', 0);
    }

    #[DataProvider('commandsThatEndTheTrust')]
    public function test_the_trust_ends_with(string $command, array $arguments, array $answers): void
    {
        $owner = $this->owner();
        $this->useCookie($this->trustedToken());
        $this->logIn()->assertStatus(200);

        $run = $this->artisan($command, ['email' => $owner->email, ...$arguments]);
        foreach ($answers as $question => $answer) {
            $run->expectsQuestion($question, $answer);
        }
        $run->assertSuccessful()->run();

        $this->assertDatabaseCount('trusted_devices', 0);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->logIn(['password' => $answers['New password'] ?? 'password'])->assertStatus(401);
    }

    /**
     * @return array<string, array{string, array<string, string>, array<string, string>}>
     */
    public static function commandsThatEndTheTrust(): array
    {
        return [
            'the command for it' => ['admin:trusted-devices-revoke', [], []],
            'a new password' => ['admin:password', [], [
                'New password' => 'a-new-long-password',
                'The same password again' => 'a-new-long-password',
            ]],
            // The code of the secret at the time of setUp().
            'a new confirmation of 2FA' => ['admin:two-factor-confirm', ['code' => (new TwoFactorService)->codeAt(
                self::SECRET,
                (int) strtotime('2026-12-29 12:00:00 UTC'),
            )], []],
        ];
    }

    public function test_the_revoke_command_needs_an_admin(): void
    {
        $this->artisan('admin:trusted-devices-revoke', ['email' => 'nobody@example.com'])->assertFailed();
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function logIn(array $fields = [], string $browser = self::BROWSER): TestResponse
    {
        return $this->postJson(
            '/api/admin/login',
            ['email' => 'admin@topupkh.com', 'password' => 'password', ...$fields],
            ['User-Agent' => $browser],
        );
    }

    private function trustedToken(): string
    {
        return $this->logIn(['two_factor_code' => $this->code(), 'remember_device' => true])
            ->assertStatus(200)
            ->getCookie(TrustedDeviceService::COOKIE)
            ->getValue();
    }

    private function useCookie(string $value): void
    {
        $this->withCredentials()->withCookie(TrustedDeviceService::COOKIE, $value);
    }

    private function code(): string
    {
        return $this->app->make(TwoFactorService::class)->codeAt(self::SECRET, now()->timestamp);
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
