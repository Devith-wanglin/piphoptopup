<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminAuthTest extends TestCase
{
    use RefreshDatabase;

    private const array CREDENTIALS = ['email' => 'admin@topupkh.com', 'password' => 'password'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);
    }

    public function test_the_seeded_admin_can_log_in_and_use_the_token(): void
    {
        $admin = User::where('email', 'admin@topupkh.com')->firstOrFail();
        $response = $this->postJson('/api/admin/login', self::CREDENTIALS)->assertStatus(200);
        $token = $response->json('data.token');

        $response->assertExactJson([
            'data' => [
                'user' => ['id' => $admin->id, 'name' => 'Admin', 'email' => 'admin@topupkh.com', 'role' => 'admin'],
                'token' => $token,
            ],
        ]);
        $this->withToken($token)->getJson('/api/admin/orders')->assertStatus(200);
        $this->assertDatabaseMissing('personal_access_tokens', ['token' => $token]);
    }

    /**
     * @param  array<string, string>  $credentials
     */
    #[DataProvider('badCredentials')]
    public function test_it_gives_the_same_answer_to_all_bad_credentials(array $credentials): void
    {
        User::factory()->create(['email' => 'customer@example.com', 'role' => 'customer']);

        $this->postJson('/api/admin/login', $credentials)
            ->assertStatus(401)
            ->assertExactJson(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Invalid credentials']]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function badCredentials(): array
    {
        return [
            'wrong password' => [['email' => 'admin@topupkh.com', 'password' => 'wrong']],
            'unknown email' => [['email' => 'nobody@example.com', 'password' => 'password']],
            'customer with the right password' => [['email' => 'customer@example.com', 'password' => 'password']],
        ];
    }

    public function test_it_validates_the_login(): void
    {
        $this->postJson('/api/admin/login', ['email' => 'admin'])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['error' => ['details' => ['email', 'password']]]);
    }

    public function test_public_requests_do_not_use_up_the_login_attempts(): void
    {
        for ($i = 0; $i < 11; $i++) {
            $this->getJson('/api/games')->assertStatus(200);
        }
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/admin/login')->assertStatus(400);
        }

        $this->postJson('/api/admin/login', self::CREDENTIALS)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('error.code', 'RATE_LIMITED');
        $this->getJson('/api/games')->assertStatus(200);
    }

    public function test_every_admin_route_needs_an_admin_token(): void
    {
        $routes = $this->protectedRoutes();
<<<<<<< HEAD
        $this->assertCount(9, $routes);
=======
        $this->assertCount(10, $routes);
>>>>>>> origin/main

        foreach ($routes as [$method, $uri]) {
            $this->json($method, $uri)
                ->assertStatus(401)
                ->assertExactJson(['error' => ['code' => 'UNAUTHENTICATED', 'message' => 'Please log in']]);
        }

        Sanctum::actingAs(User::factory()->create(['role' => 'customer']));

        foreach ($routes as [$method, $uri]) {
            $this->json($method, $uri)
                ->assertStatus(403)
                ->assertExactJson(['error' => ['code' => 'FORBIDDEN', 'message' => 'You are not allowed to do this']]);
        }
    }

    public function test_it_answers_in_json_when_the_client_does_not_ask_for_it(): void
    {
        $this->get('/api/admin/orders')->assertStatus(401)->assertJsonPath('error.code', 'UNAUTHENTICATED');
    }

    public function test_a_token_expires_after_12_hours(): void
    {
        $token = $this->login();

        $this->travel(719)->minutes();
        $this->withToken($token)->getJson('/api/admin/orders')->assertStatus(200);

        $this->travel(2)->minutes();
        $this->forgetUser();
        $this->withToken($token)->getJson('/api/admin/orders')->assertStatus(401);
    }

    public function test_logout_revokes_only_the_current_token(): void
    {
        $phone = $this->login();
        $laptop = $this->login();

        $this->withToken($phone)->postJson('/api/admin/logout')->assertStatus(200)->assertExactJson(['ok' => true]);

        $this->forgetUser();
        $this->withToken($phone)->getJson('/api/admin/orders')->assertStatus(401);
        $this->forgetUser();
        $this->withToken($laptop)->getJson('/api/admin/orders')->assertStatus(200);
    }

    private function login(): string
    {
        return $this->postJson('/api/admin/login', self::CREDENTIALS)->assertStatus(200)->json('data.token');
    }

    /**
     * All requests of one test share the application, so the guard would remember the user of the last request.
     */
    private function forgetUser(): void
    {
        $this->app->make('auth')->forgetGuards();
    }

    /**
     * Read from the router, so that a new admin route cannot be left unprotected by accident.
     *
     * @return list<array{string, string}>
     */
    private function protectedRoutes(): array
    {
        return collect(Router::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => str_starts_with($route->uri(), 'api/admin/') && $route->uri() !== 'api/admin/login')
            ->map(fn (Route $route): array => [$route->methods()[0], str_replace('{id}', '1', $route->uri())])
            ->values()
            ->all();
    }
}
