<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class UsuarioApiTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = $this->app['db']->connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_users_can_be_searched_by_name_without_exposing_passwords(): void
    {
        $reader = User::factory()->create(['name' => 'Persona lectora']);
        $target = User::factory()->create(['name' => 'Persona de prueba']);

        $this->actingAs($reader, 'api');

        $this->getJson('/api/usuarios?search=prueba')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $target->id)
            ->assertJsonMissingPath('data.0.password');

        $this->getJson("/api/usuarios/{$target->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonMissingPath('data.password');
    }

    public function test_only_an_administrator_can_delete_a_user(): void
    {
        $target = User::factory()->create();
        $url = "/api/usuarios/{$target->id}";

        $this->deleteJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        $this->deleteJson($url)->assertForbidden();
        $this->assertModelExists($target);

        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $this->deleteJson($url)
            ->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonMissingPath('data.password');
        $this->assertModelMissing($target);
    }

    public function test_user_writes_and_login_do_not_return_passwords(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');

        $credentials = ['email' => 'cuenta@example.test', 'password' => 'clave-de-prueba'];
        $created = $this->postJson('/api/usuarios', $credentials + ['name' => 'Cuenta de prueba', 'role' => 'user'])
            ->assertCreated()
            ->assertJsonMissingPath('data.password');

        $id = $created->json('data.id');
        $this->putJson("/api/usuarios/$id", $credentials + ['name' => 'Cuenta editada', 'role' => 'user'])
            ->assertOk()
            ->assertJsonMissingPath('data.password');

        $this->postJson('/api/login', $credentials)
            ->assertOk()
            ->assertJsonPath('id', $id)
            ->assertJsonMissingPath('password');
    }

    public function test_a_failed_user_write_does_not_return_database_details(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        User::creating(static function (User $user): void {
            throw new QueryException('sqlite', 'INSERT INTO users (password) VALUES (?)', [
                $user->password,
            ], new RuntimeException('Fallo de prueba'));
        });

        $this->postJson('/api/usuarios', [
            'name' => 'Cuenta de prueba',
            'email' => 'cuenta@example.test',
            'role' => 'user',
            'password' => 'clave-de-prueba',
        ])->assertStatus(500)->assertExactJson(['message' => 'No se pudo guardar el usuario.']);
    }
}
