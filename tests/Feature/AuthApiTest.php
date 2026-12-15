<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use LogicException;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = $this->app['db']->connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_credentials_and_token_lifecycle(): void
    {
        $user = User::factory()->create(['role' => 'admin', 'password' => 'clave-de-prueba']);
        $credentials = ['email' => $user->email, 'password' => 'clave-de-prueba'];

        $this->getJson('/api/me')->assertUnauthorized();
        $this->postJson('/api/login', array_replace($credentials, ['password' => 'incorrecta']))
            ->assertUnauthorized()->assertJsonMissingPath('token');

        $login = $this->postJson('/api/login', $credentials)->assertOk();
        $this->assertTrue($login->baseResponse->headers->hasCacheControlDirective('no-store'));
        $headers = ['Authorization' => 'Bearer '.$login->json('token')];
        $this->assertGreaterThan(now()->timestamp, $login->json('expires_at'));

        $this->resetJwtGuard();
        $identity = $this->getJson('/api/me', $headers)->assertOk()->assertExactJson([
            'id' => $user->id,
            'name' => $user->name,
            'role' => 'admin',
            'expires_at' => $login->json('expires_at'),
        ]);
        $this->assertTrue($identity->baseResponse->headers->hasCacheControlDirective('no-store'));

        $this->resetJwtGuard();
        $this->postJson('/api/logout', [], $headers)->assertOk();
        $this->resetJwtGuard();
        $this->getJson('/api/me', $headers)->assertUnauthorized();
    }

    public function test_invalid_and_expired_tokens_are_rejected(): void
    {
        $user = User::factory()->create();
        $guard = auth('api');
        $this->assertInstanceOf(\Tymon\JWTAuth\JWTGuard::class, $guard);
        $token = $guard->setTTL(1)->login($user);

        $this->resetJwtGuard();
        $this->getJson('/api/me', ['Authorization' => 'Bearer token-invalido'])->assertUnauthorized();

        $this->travel(2)->minutes();
        $this->resetJwtGuard();
        $this->getJson('/api/me', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->travelBack();
    }

    public function test_logout_persists_jwt_revocation_in_database_cache(): void
    {
        config(['cache.default' => 'database']);
        $user = User::factory()->create();
        $guard = auth('api');
        $this->assertInstanceOf(\Tymon\JWTAuth\JWTGuard::class, $guard);
        $token = $guard->login($user);
        $jti = $guard->payload()->get('jti');
        $headers = ['Authorization' => 'Bearer '.$token];

        $this->resetJwtGuard();
        $this->getJson('/api/me', $headers)->assertOk();
        $this->resetJwtGuard();
        $this->postJson('/api/logout', [], $headers)->assertOk();

        $cachePrefix = Cache::store('database')->getStore()->getPrefix();
        $this->assertDatabaseHas('cache', ['key' => $cachePrefix.$jti]);
        $this->resetJwtGuard();
        $this->getJson('/api/me', $headers)->assertUnauthorized();
    }

    public function test_regular_users_cannot_plant_or_assign_another_person(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->actingAs($user, 'api');

        $this->postJson('/api/cultivos/plantar/1')->assertForbidden();
        $this->postJson('/api/aplicaciones', ['user_id' => $other->id])->assertForbidden();
        $this->postJson('/api/aplicaciones', ['user_id' => $user->id])->assertUnprocessable();
    }

    /** Simula peticiones HTTP independientes dentro de la misma aplicación de pruebas. */
    private function resetJwtGuard(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['tymon.jwt']->unsetToken();
    }
}
