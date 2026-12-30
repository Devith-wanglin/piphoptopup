<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class CustomerAuthTest extends TestCase
{
    use RefreshDatabase;

    private const array SHOP = ['Origin' => 'http://localhost:5173'];

    private const array CREDENTIALS = ['email' => 'sok@example.com', 'password' => 'correct-password'];

    private const array ADMIN_ROUTES = [
        ['GET', '/api/admin/orders'],
        ['GET', '/api/admin/orders/1/routing-candidates'],
        ['PATCH', '/api/admin/orders/1/status'],
        ['POST', '/api/admin/packages'],
        ['GET', '/api/admin/reports/daily'],
        ['POST', '/api/admin/logout'],
    ];

    public function test_a_customer_registers_and_is_logged_in(): void
    {
        $response = $this->postJson('/api/auth/register', $this->registration(['email' => 'Sok@Example.com']), self::SHOP);
        $user = User::sole();

        $response->assertStatus(201)
            ->assertExactJson(['data' => ['id' => $user->id, 'name' => 'Sok', 'email' => 'sok@example.com']]);
        $this->assertNotSame('correct-password', $user->password);
        $this->sendCookiesOf($response)->getJson('/api/auth/me', self::SHOP)
            ->assertStatus(200)
            ->assertExactJson(['data' => ['id' => $user->id, 'name' => 'Sok', 'email' => 'sok@example.com']]);
    }

    public function test_nobody_can_register_as_admin_or_with_money(): void
    {
        $this->postJson('/api/auth/register', $this->registration([
            'role' => 'admin',
            'is_owner' => 1,
            'wallet_balance' => '999.00',
        ]), self::SHOP)->assertStatus(201);

        $user = User::sole();
        $this->assertSame('customer', $user->role);
        $this->assertFalse($user->is_owner);
        $this->assertSame('0.00', $user->wallet_balance);
    }

    public function test_it_rejects_a_bad_registration(): void
    {
        User::factory()->create(['email' => 'sok@example.com']);
        $tooLong = str_repeat('ក', 25); // 75 bytes

        $this->postJson('/api/auth/register', $this->registration(['email' => 'SOK@example.com']), self::SHOP)
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['email']]]);
        foreach ([['short77', 'short77'], [$tooLong, $tooLong], ['correct-password', 'another-password']] as [$password, $again]) {
            $this->postJson('/api/auth/register', $this->registration([
                'email' => 'new@example.com',
                'password' => $password,
                'password_confirmation' => $again,
            ]), self::SHOP)->assertStatus(400)->assertJsonStructure(['error' => ['details' => ['password']]]);
        }
        $this->assertSame(1, User::count());
    }

    public function test_a_customer_logs_in_and_out(): void
    {
        $user = $this->customer();

        $login = $this->postJson('/api/auth/login', ['email' => 'SOK@example.com'] + self::CREDENTIALS, self::SHOP)
            ->assertStatus(200)
            ->assertExactJson(['data' => ['id' => $user->id, 'name' => $user->name, 'email' => 'sok@example.com']]);
        $this->sendCookiesOf($login)->postJson('/api/auth/logout', [], self::SHOP)
            ->assertStatus(200)
            ->assertExactJson(['ok' => true]);

        // The old cookies, the remember cookie included, open nothing any more.
        $this->sendCookiesOf($login)->getJson('/api/auth/me', self::SHOP)
            ->assertStatus(401)
            ->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_the_sixth_login_attempt_in_a_minute_is_refused(): void
    {
        $this->customer();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['password' => 'wrong'] + self::CREDENTIALS, self::SHOP)
                ->assertStatus(401)
                ->assertExactJson(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Invalid credentials']]);
        }

        $this->postJson('/api/auth/login', ['email' => 'SOK@example.com'] + self::CREDENTIALS, self::SHOP)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('error.code', 'RATE_LIMITED');

        $this->travel(61)->seconds();
        $this->postJson('/api/auth/login', self::CREDENTIALS, self::SHOP)->assertStatus(200);
    }

    public function test_an_admin_cannot_log_in_as_a_customer(): void
    {
        $this->customer(['role' => 'admin']);

        $this->postJson('/api/auth/login', self::CREDENTIALS, self::SHOP)
            ->assertStatus(401)
            ->assertExactJson(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Invalid credentials']]);
        $this->assertGuest('web');
    }

    public function test_a_request_from_another_website_gets_no_session(): void
    {
        $this->customer();

        foreach ([[], ['Origin' => 'https://evil.example']] as $headers) {
            $this->postJson('/api/auth/login', self::CREDENTIALS, $headers)
                ->assertStatus(403)
                ->assertJsonPath('error.code', 'FORBIDDEN');
            $this->postJson('/api/auth/register', $this->registration(['email' => 'new@example.com']), $headers)
                ->assertStatus(403);
        }
        $this->assertSame(1, User::count());
        $this->assertNotContains(
            $this->getJson('/api/games', ['Origin' => 'https://evil.example'])->headers->get('Access-Control-Allow-Origin'),
            ['*', 'https://evil.example'],
        );
    }

    public function test_the_cookies_of_a_customer_open_no_admin_route(): void
    {
        $this->customer();
        $login = $this->postJson('/api/auth/login', self::CREDENTIALS, self::SHOP)->assertStatus(200);

        foreach (self::ADMIN_ROUTES as [$method, $url]) {
            $this->sendCookiesOf($login)->json($method, $url, [], self::SHOP)
                ->assertStatus(401)
                ->assertCookieMissing(config('session.cookie'));
        }
    }

    /**
     * Admin routes start no session, so this can only happen after a mistake in the routes. The role check still refuses it.
     */
    public function test_a_session_opens_no_admin_route_even_for_an_admin(): void
    {
        foreach (['customer', 'admin'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role]), 'web');

            foreach (self::ADMIN_ROUTES as [$method, $url]) {
                $this->json($method, $url, [], self::SHOP)->assertStatus(403)->assertJsonPath('error.code', 'FORBIDDEN');
            }
        }
    }

    public function test_the_shop_needs_a_csrf_token_and_the_admin_panel_does_not(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->customer(['email' => 'boss@example.com', 'role' => 'admin']);
        // Laravel skips the check in the environment "testing".
        $this->app->detectEnvironment(fn (): string => 'local');

        foreach (['/api/auth/login', '/api/auth/register', '/api/orders'] as $url) {
            $this->postJson($url, [], self::SHOP)
                ->assertStatus(419)
                ->assertJsonPath('error.code', 'CSRF_TOKEN_MISMATCH');
        }

        $token = $this->postJson('/api/admin/login', ['email' => 'boss@example.com'] + self::CREDENTIALS, self::SHOP)
            ->assertStatus(200)
            ->json('data.token');
        $this->postJson('/api/admin/logout', [], [...self::SHOP, 'Authorization' => "Bearer {$token}"])->assertStatus(200);
    }

    /**
     * In production, the shop and the API are on two subdomains.
     */
    public function test_a_shop_on_another_subdomain_gets_a_csrf_token_that_it_can_read(): void
    {
        $origin = 'https://www.piphoptopup.com.de';
        config([
            'cors.allowed_origins' => [$origin],
            'sanctum.stateful' => ['www.piphoptopup.com.de'],
            'session.domain' => '.piphoptopup.com.de',
        ]);
        // Laravel skips the check in the environment "testing".
        $this->app->detectEnvironment(fn (): string => 'local');

        $response = $this->get('/sanctum/csrf-cookie', ['Origin' => $origin])
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', $origin)
            ->assertHeader('Access-Control-Allow-Credentials', 'true')
            ->assertHeader('Access-Control-Expose-Headers', 'Date, Retry-After');
        $token = $response->getCookie('XSRF-TOKEN', decrypt: false);
        $this->assertSame(['.piphoptopup.com.de', false], [$token->getDomain(), $token->isHttpOnly()]);

        $this->sendCookiesOf($response)
            ->postJson('/api/orders', [], ['Origin' => $origin, 'X-XSRF-TOKEN' => $token->getValue()])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED');
    }

    public function test_a_guest_gets_401(): void
    {
        $this->getJson('/api/auth/me', self::SHOP)->assertStatus(401);
        $this->postJson('/api/auth/logout', [], self::SHOP)->assertStatus(401);
    }

    /**
     * Forgets the user and the session that the test keeps in memory, so only the cookies count, as in a browser.
     */
    private function sendCookiesOf(TestResponse $response): static
    {
        $this->app['auth']->forgetGuards();
        $this->app['session.store']->flush();

        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }
        $this->assertArrayHasKey(config('session.cookie'), $cookies);

        return $this->withCredentials()->withUnencryptedCookies($cookies);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function customer(array $attributes = []): User
    {
        return User::factory()->create([...self::CREDENTIALS, 'role' => 'customer', ...$attributes]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function registration(array $overrides = []): array
    {
        return ['name' => 'Sok', 'password_confirmation' => 'correct-password', ...self::CREDENTIALS, ...$overrides];
    }
}
