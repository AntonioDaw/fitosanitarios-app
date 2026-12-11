<?php

namespace Tests\Feature;

use App\Models\Aplicacion;
use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Tipo;
use App\Models\Tratamiento;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class ApiContractTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = $this->app['db']->connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_read_contracts_preserve_envelopes_nullable_fields_and_display_roles(): void
    {
        $user = User::factory()->create(['role' => 'user']);
        $this->actingAs($user, 'api');
        $tipo = Tipo::create(['nombre' => 'Tipo de contrato', 'icono' => 'contrato.png']);
        $tratamiento = Tratamiento::create(['tipo_id' => $tipo->id, 'descripcion' => null]);
        $producto = Producto::create(['nombre' => 'Producto de contrato', 'sustancia_activa' => 'Prueba']);
        $aplicacion = Aplicacion::create(['user_id' => $user->id, 'tratamiento_id' => $tratamiento->id, 'litros' => 5]);

        $this->getJson("/api/productos/{$producto->id}")->assertOk()
            ->assertJsonStructure(['id', 'precio', 'presentacion', 'uso', 'cantidad_por_100_litros'])
            ->assertJsonPath('id', $producto->id)->assertJsonPath('precio', null)
            ->assertJsonPath('cantidad_por_100_litros', null)->assertJsonMissingPath('data');
        $this->getJson('/api/listaproductos')->assertOk()
            ->assertJsonPath('data.0.id', $producto->id)->assertJsonMissingPath('pagination');
        $this->getJson("/api/tratamientos/{$tratamiento->id}")->assertOk()
            ->assertJsonStructure(['id', 'tipo', 'descripcion', 'cultivos', 'productos', 'estado'])
            ->assertJsonPath('tipo.id', $tipo->id)->assertJsonPath('descripcion', null)
            ->assertJsonMissingPath('data');
        $this->getJson("/api/aplicaciones/{$aplicacion->id}")->assertOk()
            ->assertJsonStructure(['id', 'user', 'tratamiento', 'litros', 'gasto_por_producto', 'sectores', 'unidades_producto', 'created_at', 'estado'])
            ->assertJsonPath('id', $aplicacion->id)->assertJsonPath('gasto_por_producto', null)
            ->assertJsonPath('estado', 'provisional')->assertJsonMissingPath('data');
        $this->getJson('/api/aplicaciones?per_page=1')->assertOk()
            ->assertJsonStructure([
                'status', 'data' => [['id', 'gasto_por_producto']],
                'pagination' => ['total', 'per_page', 'current_page', 'last_page', 'next_page', 'prev_page'],
            ])
            ->assertJsonPath('data.0.id', $aplicacion->id)
            ->assertJsonPath('pagination.next_page', null)
            ->assertJsonPath('pagination.prev_page', null);
        $this->getJson("/api/usuarios/{$user->id}")->assertOk()
            ->assertJsonPath('data.role', 'Trabajador')
            ->assertJsonMissingPath('data.password');
    }

    public function test_sector_filter_variants_distinguish_invalid_inputs_from_empty_results(): void
    {
        $this->actingAs(User::factory()->create(), 'api');
        $tipo = Tipo::create(['nombre' => 'Tipo de contrato', 'icono' => 'contrato.png']);
        $cultivo = Cultivo::create(['nombre' => 'Cultivo de contrato', 'tipo_id' => $tipo->id]);
        $parcela = Parcela::create(['nombre' => 'Parcela de contrato', 'numero_parcela' => 44, 'area' => 5]);
        $sector = $parcela->sectors()->create(['numero_sector' => 1]);
        $cultivo->sectores()->attach($sector->id);

        $path = $this->getJson("/api/sectores/cultivos/{$tipo->id}")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $sector->id)
            ->assertJsonPath('data.0.parcela_id', $parcela->id)
            ->assertJsonPath('data.0.esta_plantado', true);
        $this->getJson("/api/sectores/tipo?tipo_id={$tipo->id}")->assertOk()->assertExactJson($path->json());
        $this->getJson('/api/sectores/tipo')->assertBadRequest()->assertJsonStructure(['error']);
        $this->getJson('/api/sectores/tipo?tipo_id=0')->assertBadRequest()->assertJsonStructure(['error']);
        $this->getJson('/api/sectores/tipo?tipo_id=999999')->assertOk()->assertJsonPath('data', []);
    }

    public function test_api_distinguishes_validation_errors_and_rejected_state_transitions(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $tipo = Tipo::create(['nombre' => 'Tipo de contrato', 'icono' => 'contrato.png']);
        $tratamiento = Tratamiento::create(['tipo_id' => $tipo->id, 'descripcion' => 'Finalizado', 'estado' => 2]);

        $this->postJson('/api/unidadproductos/lote')->assertUnprocessable()
            ->assertJsonStructure(['message', 'errors'])
            ->assertJsonValidationErrors(['cantidad', 'producto_id', 'proveedor_id']);
        $this->assertDatabaseCount('unidad_productos', 0);
        $this->getJson('/api/productos/incorrecto')->assertBadRequest()
            ->assertJsonStructure(['status', 'message']);
        $this->getJson('/api/productos/999999')->assertNotFound()
            ->assertJsonStructure(['status', 'message']);
        $this->postJson("/api/tratamientos/{$tratamiento->id}/avanzar")->assertBadRequest()
            ->assertJsonStructure(['message'])->assertJsonMissingPath('nuevo_estado');
        $this->assertDatabaseHas('tratamientos', ['id' => $tratamiento->id, 'estado' => 2]);
    }
}
