<?php

namespace Tests\Feature;

use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Tratamiento;
use App\Models\User;
use Database\Seeders\InventarioDemoSeeder;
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

    public function test_shared_catalogs_still_paginate_and_search_after_legacy_route_removal(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        Producto::create(['nombre' => 'Producto adicional', 'sustancia_activa' => 'Prueba']);
        Parcela::create(['nombre' => 'Parcela adicional', 'numero_parcela' => 903, 'area' => 1]);
        $this->actingAs(User::where('role', 'admin')->firstOrFail(), 'api');

        foreach (['productos', 'parcelas'] as $module) {
            $first = $this->getJson("/api/{$module}?per_page=2")->assertOk()
                ->assertJsonCount(2, 'data')->assertJsonPath('pagination.next_page', 2);
            $second = $this->getJson("/api/{$module}?per_page=2&page=2")->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('pagination.prev_page', 1);
            $this->assertSame([], array_intersect($first->json('data.*.id'), $second->json('data.*.id')));
            $this->getJson("/api/{$module}?search=NombreInexistenteFaseCuatro")
                ->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_planting_updates_shared_sector_filters_used_by_v2_eligibility(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        $this->actingAs(User::where('role', 'admin')->firstOrFail(), 'api');
        $treatment = Tratamiento::whereHas('versionesInventario')->firstOrFail();
        $crop = $treatment->cultivos()->firstOrFail();
        $sector = Parcela::query()->firstOrFail()->sectors()->create(['numero_sector' => 8]);

        $this->getJson('/api/sectores/vacios')->assertOk()->assertJsonFragment(['id' => $sector->id]);
        $this->postJson("/api/cultivos/plantar/{$crop->id}", ['sector_id' => $sector->id])->assertOk();
        $this->getJson('/api/sectores/vacios')->assertOk()->assertJsonMissing(['id' => $sector->id]);
        $this->getJson("/api/sectores/cultivos/{$crop->tipo_id}")->assertOk()
            ->assertJsonFragment(['id' => $sector->id, 'esta_plantado' => true]);
    }

    public function test_shared_product_edit_keeps_its_catalog_price(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $product = ['nombre' => 'Producto de regresión', 'sustancia_activa' => 'Prueba', 'precio' => 5];
        $id = $this->postJson('/api/productos', $product)->assertCreated()->json('data.id');
        $this->putJson("/api/productos/{$id}", array_replace($product, ['precio' => 8]))->assertOk();
        $this->assertDatabaseHas('productos', ['id' => $id, 'precio' => 8]);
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
}
