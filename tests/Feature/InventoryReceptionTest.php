<?php

namespace Tests\Feature;

use App\Actions\RegistrarMovimientoInventario;
use App\Models\Adquisicion;
use App\Models\LoteInventario;
use App\Models\OperacionInventario;
use App\Models\PartidaInventario;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Database\Seeders\InventarioDemoSeeder;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class InventoryReceptionTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v2/inventario';

    protected function beforeRefreshingDatabase(): void
    {
        $connection = DB::connection();
        $sqlite = $connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:';
        $mysql = $connection->getDriverName() === 'mysql' && $connection->getConfig('host') === 'fitosanitarios-43-db'
            && $connection->getDatabaseName() === 'fitosanitarios_43_test';
        if (! app()->environment('testing') || (! $sqlite && ! $mysql)) {
            throw new LogicException('La suite de inventario requiere la base descartable de pruebas.');
        }
    }

    public function test_same_lot_receives_independent_quantities_and_prices_without_writing_legacy_stock(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'api');
        $data = $this->payload();
        $data['caducidad'] = now('Europe/Madrid')->addMonth()->toDateString();
        $first = $this->recibirInventario($data)->assertCreated()
            ->assertJsonPath('data.coste_unitario', '3.333333')->json('data');
        $second = $this->recibirInventario(array_replace($data, ['cantidad' => '1.000001', 'precio_total' => '2.30', 'caducidad' => null]))
            ->assertCreated()->assertJsonPath('data.coste_unitario', '2.299998')
            ->assertJsonPath('data.lote_id', $first['lote_id'])->json('data');

        $this->assertNotSame($first['partida_id'], $second['partida_id']);
        $this->assertDatabaseCount('lotes_inventario', 1);
        $this->assertDatabaseCount('unidad_productos', 0);
        $this->assertDatabaseHas('lotes_inventario', ['caduca_el' => $data['caducidad']]);

        foreach (Adquisicion::with('partidas.movimientos', 'operacion')->get() as $receipt) {
            $part = $receipt->partidas->sole();
            $entry = $part->movimientos->sole();
            $this->assertSame($receipt->cantidad, $part->cantidad_disponible);
            $this->assertSame($part->cantidad_disponible, $entry->cantidad_delta);
            $this->assertSame($receipt->precio_total, $part->valor_disponible);
            $this->assertSame($part->valor_disponible, $entry->valor_delta);
            $this->assertSame($admin->id, $receipt->operacion->actor_id);
        }
        $this->getJson(self::API.'/adquisiciones?per_page=1&search=LOTE&hasta='.$data['fecha_adquisicion'])
            ->assertOk()->assertJsonPath('pagination.total', 2)->assertJsonPath('data.0.coste_unitario', '2.299998');
        $this->getJson(self::API.'/lotes/'.$first['lote_id'].'/partidas?sort_by=id&sort_dir=desc')
            ->assertOk()->assertJsonPath('data.0.id', $second['partida_id']);
        $this->getJson(self::API.'/movimientos?tipo=adquisicion&lote_id='.$first['lote_id'])
            ->assertOk()->assertJsonPath('pagination.total', 2)->assertJsonPath('data.0.actor_id', $admin->id);
    }

    public function test_input_and_permissions_reject_invalid_acquisitions_and_conflicting_expiry(): void
    {
        $data = $this->payload();
        $this->recibirInventario($data)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        $this->recibirInventario($data)->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');

        foreach ([
            'cantidad' => '0.000000', 'precio_total' => '1.001', 'numero_lote' => '',
            'fecha_adquisicion' => '2099-01-01', 'caducidad' => '2025-02-31', 'moneda' => 'USD',
            'proveedor_id' => 999999, 'producto_id' => Producto::factory()->create(['unidad_base' => null])->id,
        ] as $field => $value) {
            $this->recibirInventario(array_replace($data, [$field => $value]))
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->assertDatabaseCount('operaciones_inventario', 0);
        $this->recibirInventario($data)->assertCreated();
        $this->recibirInventario($data + ['caducidad' => '2030-01-01'])->assertConflict()
            ->assertExactJson(['message' => 'La caducidad indicada difiere de la registrada para este lote.', 'code' => 'CADUCIDAD_LOTE_INCOMPATIBLE']);
        $this->assertNull(LoteInventario::sole()->caduca_el);
        $this->assertDatabaseCount('adquisiciones', 1);
    }

    public function test_stock_has_paginated_expiry_and_never_exposes_money_to_workers(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $row = $this->getJson(self::API.'?search=líquido&estado=deficit_proyectado&per_page=1')
            ->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.stock_fisico', '9.000000')->assertJsonPath('data.0.stock_actual_utilizable', '7.000000')
            ->assertJsonPath('data.0.valoraciones.0.valor_fisico', '70.00')->assertJsonPath('data.0.valoraciones.0.valor_utilizable', '56.00')
            ->assertJsonPath('data.0.consumo_pendiente', '7.500000')->assertJsonPath('data.0.stock_tras_aprobacion', '-0.500000')->json('data.0');
        $this->getJson(self::API.'?sort_by=precio')->assertUnprocessable();
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $list = $this->getJson(self::API.'?per_page=100')->assertOk()->assertJsonCount(2, 'data');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThanOrEqual(3, count($queries));
        $this->assertStringNotContainsString('valor_disponible', implode(' ', array_column($queries, 'query')));
        $list->assertJsonMissingPath('data.0.valoraciones');
        $this->getJson(self::API.'/productos/'.$row['id'].'/lotes?caducado=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.stock_fisico', '2.000000')
            ->assertJsonPath('data.0.stock_actual_utilizable', '0.000000')->assertJsonMissingPath('data.0.valoraciones');
        foreach (['/adquisiciones', '/movimientos', '/lotes/'.LoteInventario::firstOrFail()->id.'/partidas'] as $path) {
            $this->getJson(self::API.$path)->assertForbidden();
        }
    }

    public function test_receipt_rolls_back_an_error_updating_stock_after_inserting_history(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $primerIntento = true;
        PartidaInventario::updating(function () use (&$primerIntento): void {
            if ($primerIntento) {
                $primerIntento = false;
                throw new RuntimeException('Fallo de prueba al guardar el saldo.');
            }
        });
        $clave = (string) Str::uuid();
        $datos = $this->payload();
        $this->recibirInventario($datos, $clave)->assertServerError()
            ->assertExactJson(['message' => 'Error interno del servidor']);
        foreach (['lotes_inventario', 'adquisiciones', 'partidas_inventario', 'operaciones_inventario', 'movimientos_inventario', 'idempotencia_recepciones'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->recibirInventario($datos, $clave)->assertCreated()->assertHeader('Idempotency-Replayed', 'false');
        $this->assertDatabaseCount('movimientos_inventario', 1);
    }

    public function test_common_action_rejects_negative_stock_before_writing(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        $part = PartidaInventario::where('cantidad_disponible', '>', 0)->firstOrFail();
        $operation = OperacionInventario::firstOrFail();
        $quantity = $part->cantidad_disponible;
        try {
            DB::transaction(fn () => app(RegistrarMovimientoInventario::class)($operation, $part, '-999.000000', '-1.00'));
            $this->fail('Se aceptó un saldo negativo.');
        } catch (DomainException) {
            $this->assertSame($quantity, $part->refresh()->cantidad_disponible);
            $this->assertDatabaseCount('movimientos_inventario', 15);
        }
    }

    private function payload(): array
    {
        $product = Producto::factory()->create(['estado' => true, 'unidad_base' => 'l']);
        $provider = Proveedor::create([
            'nombre' => 'Proveedor sintético', 'nif' => 'SINTETICO-001', 'direccion' => 'Prueba',
            'telefono' => '000000000', 'email' => 'proveedor@example.test', 'contacto' => 'Prueba',
        ]);

        return [
            'producto_id' => $product->id, 'proveedor_id' => $provider->id, 'numero_lote' => 'LOTE-1',
            'cantidad' => '3.000000', 'precio_total' => '10.00', 'fecha_adquisicion' => now('Europe/Madrid')->toDateString(),
        ];
    }
}
