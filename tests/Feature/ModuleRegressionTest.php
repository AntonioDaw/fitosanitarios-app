<?php

namespace Tests\Feature;

use App\Models\Aplicacion;
use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Tratamiento;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class ModuleRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = $this->app['db']->connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_catalogs_paginate_and_existing_searches_and_filters_return_matching_rows(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'api');
        $tratamiento = Tratamiento::query()->firstOrFail();
        foreach (range(1, 3) as $index) {
            Aplicacion::create(['user_id' => $admin->id, 'tratamiento_id' => $tratamiento->id, 'litros' => $index]);
        }

        foreach (['cultivos', 'parcelas', 'productos', 'usuarios', 'unidadproductos', 'tratamientos', 'aplicaciones'] as $module) {
            $first = $this->getJson("/api/{$module}?per_page=2")
                ->assertOk()->assertJsonCount(2, 'data')
                ->assertJsonPath('pagination.current_page', 1)->assertJsonPath('pagination.next_page', 2);
            $second = $this->getJson("/api/{$module}?per_page=2&page=2")
                ->assertOk()->assertJsonPath('pagination.current_page', 2)->assertJsonPath('pagination.prev_page', 1)
                ->assertJsonPath('pagination.total', $first->json('pagination.total'));
            $this->assertNotEmpty($second->json('data'), $module);
            $this->assertSame([], array_intersect($first->json('data.*.id'), $second->json('data.*.id')), $module);
        }

        foreach (['cultivos', 'parcelas', 'productos'] as $module) {
            $this->getJson("/api/{$module}?search=NombreInexistenteFaseTres")
                ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('pagination.total', 0);
        }
        $this->getJson('/api/cultivos?search=Biloxi')->assertOk()->assertJsonPath('data.0.nombre', 'Biloxi');
        $producto = Producto::query()->firstOrFail();
        $this->getJson('/api/productos?search='.rawurlencode($producto->nombre))
            ->assertOk()->assertJsonPath('data.0.id', $producto->id);
        $this->getJson("/api/tratamientos/tipo/{$tratamiento->tipo_id}?search=".rawurlencode($tratamiento->descripcion))
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $tratamiento->id);
    }

    public function test_plot_creation_creates_requested_sectors_and_update_preserves_its_number(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $newPlot = ['nombre' => 'Parcela de regresión', 'numero_parcela' => 999, 'area' => 10, 'n_sectores' => 3];
        $created = $this->postJson('/api/parcelas', $newPlot)->assertCreated()
            ->assertJsonPath('data.n_sectores', 3)->assertJsonCount(3, 'data.sectors');
        $id = $created->json('data.id');

        $this->putJson("/api/parcelas/{$id}", ['nombre' => $newPlot['nombre'], 'numero_parcela' => 999, 'area' => 12])
            ->assertOk()->assertJsonPath('data.numero_parcela', 999);
        $this->assertDatabaseHas('parcelas', ['id' => $id, 'area' => 12]);
        $this->putJson('/api/parcelas/999999', ['nombre' => $newPlot['nombre'], 'numero_parcela' => 999, 'area' => 12])
            ->assertNotFound();
        $this->getJson('/api/parcelas?search=999')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);
        $this->getJson('/api/parcelas?search=3')->assertOk()->assertJsonPath('data.0.id', $id);

        $invalidPlot = array_replace($newPlot, ['nombre' => 'Otra parcela', 'numero_parcela' => 998, 'n_sectores' => 6]);
        $this->postJson('/api/parcelas', $invalidPlot)->assertUnprocessable()->assertJsonValidationErrors('n_sectores');
        $this->assertDatabaseMissing('parcelas', ['numero_parcela' => 998]);
    }

    public function test_product_edit_and_stock_acquisition_make_new_units_available(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $product = ['nombre' => 'Producto de regresion', 'sustancia_activa' => 'Prueba', 'precio' => 5];
        $id = $this->postJson('/api/productos', $product)->assertCreated()->json('data.id');
        $this->putJson("/api/productos/{$id}", array_replace($product, ['precio' => 8]))->assertOk();
        $this->assertDatabaseHas('productos', ['id' => $id, 'precio' => 8]);

        $supplier = Proveedor::factory()->create([
            'nombre' => 'Proveedor de regresión', 'nif' => '00000000T', 'direccion' => 'Prueba',
            'telefono' => '000000000', 'email' => 'proveedor@example.test', 'contacto' => 'Prueba',
        ]);
        $this->postJson('/api/unidadproductos/lote', ['producto_id' => $id, 'proveedor_id' => $supplier->id, 'cantidad' => 2])
            ->assertCreated();
        $units = $this->getJson('/api/unidadproductos')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.estado', 0)->assertJsonPath('data.1.estado', 0);
        $this->assertNotSame($units->json('data.0.codigo_interno'), $units->json('data.1.codigo_interno'));
    }

    public function test_planting_updates_the_sector_filters_and_treatment_advances_to_active(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $tratamiento = Tratamiento::query()->firstOrFail();
        $cultivo = $tratamiento->cultivos()->firstOrFail();
        $sector = Parcela::query()->firstOrFail()->sectors()->create(['numero_sector' => 8]);

        $this->getJson('/api/sectores/vacios')->assertOk()->assertJsonFragment(['id' => $sector->id]);
        $this->postJson("/api/cultivos/plantar/{$cultivo->id}", ['sector_id' => $sector->id])->assertOk();
        $this->getJson('/api/sectores/vacios')->assertOk()->assertJsonMissing(['id' => $sector->id]);
        $this->getJson("/api/sectores/cultivos/{$cultivo->tipo_id}")->assertOk()
            ->assertJsonFragment(['id' => $sector->id, 'esta_plantado' => true]);
        $this->putJson("/api/cultivos/{$cultivo->id}", ['nombre' => 'Cambio prohibido', 'tipo_id' => $cultivo->tipo_id])
            ->assertForbidden()->assertJsonStructure(['message']);
        $this->assertDatabaseHas('cultivos', ['id' => $cultivo->id, 'nombre' => $cultivo->nombre]);
        $this->postJson("/api/cultivos/plantar/{$cultivo->id}", ['sector_id' => $sector->id])->assertBadRequest();
        $this->postJson("/api/tratamientos/{$tratamiento->id}/avanzar")->assertOk()->assertJsonPath('nuevo_estado', 1);
        $this->deleteJson("/api/tratamientos/{$tratamiento->id}")->assertForbidden()->assertJsonStructure(['error']);
        $this->assertModelExists($tratamiento);
        $this->getJson('/api/tratamientos/form')->assertOk()
            ->assertJsonFragment(['id' => $tratamiento->id, 'estado' => 1]);
    }
}
