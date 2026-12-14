<?php

namespace Tests\Feature;

use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Tipo;
use App\Models\Tratamiento;
use App\Models\UnidadProducto;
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
            'unidadproductos', 'tratamientos', 'aplicaciones', 'usuarios'] as $module) {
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
        $this->getJson('/api/tratamientos?per_page=50')->assertOk()->assertJsonPath('pagination.per_page', 50);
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
        $this->getJson('/api/tratamientos/tipo/1?sort_by=descripcion&sort_dir=asc')
            ->assertOk()->assertJsonMissingPath('pagination');
        $this->getJson('/api/tratamientos/tipo/1?sort_by=nombre')
            ->assertUnprocessable()->assertJsonValidationErrors('sort_by');
        $this->getJson('/api/tratamientos/tipo/1x?tipo_id=1')->assertUnprocessable()
            ->assertJsonValidationErrors('tipo_id');
        $this->getJson('/api/sectores/cultivos/1x?tipo_id=1')->assertBadRequest()->assertJsonStructure(['error']);
        $this->getJson('/api/tipos/1x/cultivos')->assertBadRequest()->assertJsonStructure(['error']);
    }

    public function test_invalid_or_unauthorized_batch_acquisitions_do_not_write_inventory(): void
    {
        $product = Producto::factory()->create();
        $provider = $this->createProvider();
        $lot = ['producto_id' => $product->id, 'proveedor_id' => $provider->id, 'cantidad' => 2];
        $this->postJson('/api/unidadproductos/lote', $lot)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        $this->postJson('/api/unidadproductos/lote', $lot)->assertForbidden()->assertExactJson(['error' => 'No autorizado']);
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');

        foreach ([
            ['cantidad', 0], ['cantidad', 1.5], ['cantidad', true], ['producto_id', '1x'],
            ['producto_id', 999999], ['proveedor_id', [$provider->id]], ['proveedor_id', null],
        ] as [$field, $value]) {
            $this->postJson('/api/unidadproductos/lote', array_replace($lot, [$field => $value]))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseCount('unidad_productos', 0);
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

    public function test_application_policy_and_nested_validation_leave_no_partial_writes(): void
    {
        $worker = User::factory()->create(['role' => 'user']);
        $other = User::factory()->create(['role' => 'user']);
        $type = Tipo::factory()->create();
        $treatment = Tratamiento::create(['tipo_id' => $type->id, 'descripcion' => 'Prueba', 'estado' => 1]);
        $sector = Parcela::factory()->create()->sectors()->create(['numero_sector' => 1]);
        [$product, $unrelatedProduct] = Producto::factory()->count(2)->create()->all();
        $treatment->productos()->attach($product, ['cantidad_por_100_litros' => 10]);
        $provider = $this->createProvider();
        $unit = UnidadProducto::create(['producto_id' => $product->id, 'proveedor_id' => $provider->id, 'estado' => 0]);
        $unrelatedUnit = UnidadProducto::create([
            'producto_id' => $unrelatedProduct->id, 'proveedor_id' => $provider->id, 'estado' => 0,
        ]);
        $data = [
            'user_id' => $worker->id,
            'tratamiento_id' => $treatment->id,
            'litros' => 10,
            'sectors' => [['id' => $sector->id, 'litros_aplicados' => 10]],
            'unidad_productos' => [['id' => $unit->id, 'estado' => 1]],
        ];

        $this->actingAs($worker, 'api');
        $this->postJson('/api/aplicaciones', array_replace($data, ['user_id' => (string) $other->id]))
            ->assertForbidden();
        $this->postJson('/api/aplicaciones', array_replace($data, ['user_id' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');
        $this->postJson('/api/aplicaciones', array_replace($data, ['unidad_productos' => [42]]))
            ->assertUnprocessable()->assertJsonValidationErrors('unidad_productos.0');
        $this->postJson('/api/aplicaciones', array_replace($data, ['litros' => 1000000]))
            ->assertUnprocessable()->assertJsonValidationErrors('litros');
        $this->postJson('/api/aplicaciones', array_replace($data, ['unidad_productos' => [
            ['id' => $unit->id, 'estado' => 3],
        ]]))->assertUnprocessable()->assertJsonValidationErrors('unidad_productos.0.estado');
        $this->postJson('/api/aplicaciones', array_replace($data, [
            'unidad_productos' => [...$data['unidad_productos'], ['id' => $unrelatedUnit->id, 'estado' => 1]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('unidad_productos.1.id');
        foreach (['aplicacions', 'aplicacion_sector', 'aplicacion_unidad_producto'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('unidad_productos', 2);
        $this->assertSame(0, $unit->refresh()->estado);
        $this->assertSame(0, $unrelatedUnit->refresh()->estado);

        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $id = $this->postJson('/api/aplicaciones', array_replace($data, ['user_id' => $other->id]))
            ->assertCreated()->json('aplicacion.id');
        $this->assertDatabaseHas('aplicacions', ['id' => $id, 'user_id' => $other->id]);
    }

    public function test_mutations_reject_malformed_or_missing_record_ids(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'api');
        $target = User::factory()->create(['role' => 'user']);
        $type = Tipo::factory()->create();
        $crop = Cultivo::factory()->create(['tipo_id' => $type->id]);
        $product = Producto::factory()->create();
        $treatment = Tratamiento::create(['tipo_id' => $type->id, 'descripcion' => 'Prueba', 'estado' => 0]);
        $treatmentData = [
            'tipo_id' => $type->id,
            'descripcion' => 'Cambio',
            'cultivos' => [$crop->id],
            'productos' => [['id' => $product->id, 'cantidad_por_100_litros' => 10]],
        ];

        $this->deleteJson("/api/usuarios/{$target->id}x")->assertNotFound();
        $this->deleteJson("/api/productos/{$product->id}e0")->assertBadRequest();
        $this->putJson("/api/tratamientos/{$treatment->id}x", $treatmentData)->assertNotFound();
        $this->putJson('/api/tratamientos/999999', $treatmentData)->assertNotFound();
        $this->deleteJson('/api/tratamientos/999999')->assertNotFound();
        $this->postJson('/api/tratamientos', array_replace($treatmentData, ['cultivos' => [[$crop->id]]]))
            ->assertUnprocessable()->assertJsonValidationErrors('cultivos.0');
        $this->postJson('/api/tratamientos', $treatmentData + ['estado' => 99])
            ->assertUnprocessable()->assertJsonValidationErrors('estado');
        $this->postJson('/api/tratamientos', array_replace($treatmentData, ['descripcion' => str_repeat('á', 32768)]))
            ->assertUnprocessable()->assertJsonValidationErrors('descripcion');
        $treatment->update(['estado' => 1]);
        $this->putJson("/api/tratamientos/{$treatment->id}", $treatmentData)
            ->assertForbidden()->assertJsonStructure(['error']);
        $this->assertModelExists($target);
        $this->assertModelExists($product);
        $this->assertDatabaseCount('tratamientos', 1);
        $this->assertDatabaseHas('tratamientos', ['id' => $treatment->id, 'descripcion' => 'Prueba', 'estado' => 1]);
        $this->assertDatabaseCount('producto_tratamiento', 0);
        $this->assertDatabaseCount('cultivo_tratamiento', 0);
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
