<?php

namespace Tests\Feature;

use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Tipo;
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

    public function test_shared_product_and_user_reads_keep_their_public_envelopes(): void
    {
        $worker = User::factory()->create(['role' => 'user']);
        $this->actingAs($worker, 'api');
        $product = Producto::create(['nombre' => 'Producto de contrato', 'sustancia_activa' => 'Prueba', 'precio' => 12]);

        $this->getJson("/api/productos/{$product->id}")->assertOk()
            ->assertJsonPath('id', $product->id)->assertJsonPath('precio', null)
            ->assertJsonPath('unidad_base', null)->assertJsonMissingPath('data')
            ->assertJsonMissingPath('cantidad_por_100_litros');
        $this->getJson('/api/listaproductos')->assertOk()
            ->assertJsonPath('data.0.id', $product->id)->assertJsonMissingPath('pagination');
        $this->getJson("/api/usuarios/{$worker->id}")->assertOk()
            ->assertJsonPath('data.role', 'Trabajador')->assertJsonMissingPath('data.password');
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
}
