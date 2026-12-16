<?php

namespace Tests\Feature;

use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Tipo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class InputValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = $this->app['db']->connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_paginated_endpoints_share_defaults_and_reject_invalid_bounds(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');

        foreach (['tipos', 'cultivos', 'parcelas', 'sectores', 'proveedores', 'productos',
            'usuarios'] as $module) {
            $this->getJson("/api/{$module}")
                ->assertOk()->assertJsonPath('pagination.per_page', 10)
                ->assertJsonPath('pagination.current_page', 1);
            $this->getJson("/api/{$module}?per_page=100&page=2")
                ->assertOk()->assertJsonPath('pagination.per_page', 100)
                ->assertJsonPath('pagination.current_page', 2);
            $this->getJson("/api/{$module}?per_page=101&page=0")
                ->assertUnprocessable()->assertJsonValidationErrors(['per_page', 'page']);
        }

        $this->getJson('/api/productos?per_page[]=1&page=2.5')
            ->assertUnprocessable()->assertJsonValidationErrors(['per_page', 'page']);
        $this->getJson('/api/v2/tratamientos?per_page=50')->assertOk()->assertJsonPath('pagination.per_page', 50);
    }

    public function test_search_sorting_and_type_filters_accept_only_their_documented_inputs(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        Producto::factory()->create(['nombre' => 'Producto 0 A']);
        $last = Producto::factory()->create(['nombre' => 'Producto 0 Z']);
        Producto::factory()->create(['nombre' => 'Sin coincidencia']);

        $this->getJson('/api/productos?search=0&sort_by=nombre&sort_dir=DESC')
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $last->id);
        $this->getJson('/api/usuarios?sort_by=password&sort_dir=invalid&search[]=a')
            ->assertUnprocessable()->assertJsonValidationErrors(['sort_by', 'sort_dir', 'search']);
        $this->getJson('/api/cultivos?sort_by=numero_parcela')
            ->assertUnprocessable()->assertJsonValidationErrors('sort_by');
        $this->getJson('/api/parcelas?search='.str_repeat('a', 256))
            ->assertUnprocessable()->assertJsonValidationErrors('search');
        $this->getJson('/api/sectores/cultivos/1x?tipo_id=1')->assertBadRequest()->assertJsonStructure(['error']);
        $this->getJson('/api/tipos/1x/cultivos')->assertBadRequest()->assertJsonStructure(['error']);
    }

    public function test_supplier_contact_cannot_be_null_and_an_omitted_update_preserves_it(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $provider = $this->createProvider();
        $identity = ['nombre' => $provider->nombre, 'nif' => $provider->nif];
        $url = "/api/proveedores/{$provider->id}";

        $this->postJson('/api/proveedores', ['nombre' => 'Otro proveedor', 'nif' => '12345678A'])
            ->assertUnprocessable()->assertJsonValidationErrors(['direccion', 'telefono', 'email', 'contacto']);
        $this->putJson($url, $identity + ['email' => null, 'direccion' => 'Otra calle'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('proveedors', 1);
        $this->assertDatabaseHas('proveedors', ['id' => $provider->id, 'direccion' => $provider->direccion]);

        $this->putJson($url, $identity + ['direccion' => 'Otra calle'])->assertOk()
            ->assertJsonPath('data.direccion', 'Otra calle')->assertJsonPath('data.email', $provider->email);
        $this->putJson('/api/proveedores/999999', $identity)->assertNotFound()
            ->assertExactJson(['status' => 'error', 'message' => 'Proveedor no encontrado']);
    }

    public function test_uniqueness_uses_the_bound_sector_and_type(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $plot = Parcela::factory()->create();
        $sector = $plot->sectors()->create(['numero_sector' => 1]);
        $plot->sectors()->create(['numero_sector' => 2]);
        $type = Tipo::factory()->create();
        $data = ['numero_sector' => 1, 'parcela_id' => $plot->id];

        $this->putJson("/api/sectores/{$sector->id}", $data)->assertOk()->assertJsonPath('status', 'info');
        $this->putJson("/api/sectores/{$sector->id}", array_replace($data, ['numero_sector' => 2]))
            ->assertUnprocessable()->assertJsonValidationErrors('numero_sector');
        $this->putJson("/api/sectores/{$sector->id}", array_replace($data, ['parcela_id' => [$plot->id]]))
            ->assertUnprocessable()->assertJsonValidationErrors('parcela_id');
        $this->assertDatabaseHas('sectors', ['id' => $sector->id, ...$data]);
        $this->putJson("/api/tipos/{$type->id}", ['nombre' => $type->nombre, 'icono' => 'cambiado.png'])
            ->assertOk()->assertJsonPath('data.id', $type->id);
    }

    public function test_malformed_login_and_invalid_user_role_preserve_their_error_contracts(): void
    {
        $login = $this->postJson('/api/login', ['email' => ['a@example.test'], 'password' => 'password'])
            ->assertUnauthorized()->assertExactJson(['error' => 'Credenciales inválidas']);
        $this->assertTrue($login->baseResponse->headers->hasCacheControlDirective('no-store'));

        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $user = User::factory()->create(['role' => 'user']);
        $this->putJson("/api/usuarios/{$user->id}", [
            'name' => 'Cambio', 'email' => $user->email, 'role' => 'Administrador',
        ])->assertUnprocessable()->assertJsonPath('message', 'Errores de validación.')
            ->assertJsonValidationErrors('role');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'name' => $user->name, 'role' => 'user']);
    }

    private function createProvider(): Proveedor
    {
        return Proveedor::factory()->create([
            'nombre' => 'Proveedor de prueba', 'nif' => '00000000T', 'direccion' => 'Calle Prueba',
            'telefono' => '000000000', 'email' => 'proveedor@example.test', 'contacto' => 'Prueba',
        ]);
    }
}
