<?php

namespace Tests\Feature;

use App\Enums\EstadoAplicacionInventario;
use App\Models\Adquisicion;
use App\Models\AplicacionInventario;
use App\Models\IncidenciaInventario;
use App\Models\LoteInventario;
use App\Models\MovimientoInventario;
use App\Models\OperacionInventario;
use App\Models\PartidaInventario;
use App\Models\Producto;
use App\Models\TratamientoVersion;
use Database\Seeders\InventarioDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class InventorySchemaTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_demo_ledger_reconciles_every_partition_and_costs_by_plot(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        $this->assertDatabaseCount('adquisiciones', 4);
        $this->assertDatabaseCount('partidas_inventario', 6);
        $this->assertDatabaseCount('movimientos_inventario', 15);
        $this->assertDatabaseCount('incidencias_inventario', 2);
        $this->assertDatabaseCount('entregas_incidencia', 4);
        $this->assertSame(2, DB::table('users')->whereIn('role', ['admin', 'user'])->count());

        $lot = LoteInventario::where('numero_fabricacion', 'DEMO-LIQ-A')->firstOrFail();
        $this->assertSame(['20.00', '64.00'], $lot->adquisiciones()->orderBy('id')->pluck('precio_total')->all());
        $this->assertSame(2, $lot->adquisiciones()->distinct()->count('proveedor_id'));
        $this->assertSame(['0.000000', '7.000000'], $lot->partidas()->orderBy('id')->pluck('cantidad_disponible')->all());
        $this->assertSame('6.000000', PartidaInventario::whereNull('adquisicion_id')->sole()->coste_unitario_indicado);

        foreach (PartidaInventario::all() as $part) {
            $totals = PartidaInventario::whereKey($part->id)
                ->join('movimientos_inventario as m', 'm.partida_id', '=', 'partidas_inventario.id')
                ->selectRaw('SUM(m.cantidad_delta) AS cantidad_disponible, SUM(m.valor_delta) AS valor_disponible')
                ->firstOrFail();
            $this->assertSame($part->cantidad_disponible, $totals->cantidad_disponible);
            $this->assertSame($part->valor_disponible, $totals->valor_disponible);
        }

        $approved = AplicacionInventario::where('estado_flujo', EstadoAplicacionInventario::Aprobada->value)->sole();
        $expectedCosts = ['14.00', '24.00'];
        foreach ($approved->parcelas()->orderBy('id')->get() as $index => $plot) {
            $valuation = MovimientoInventario::whereIn('consumo_id', $plot->consumos()->select('id'))
                ->selectRaw('SUM(valor_delta) AS valor_delta')->firstOrFail();
            $this->assertSame('-'.$expectedCosts[$index], $valuation->valor_delta);
        }
        $annulled = AplicacionInventario::where('estado_flujo', EstadoAplicacionInventario::Anulada->value)->sole();
        $this->assertSame(2, $annulled->operaciones()->count());
        $this->assertSame(2, MovimientoInventario::where('aplicacion_id', $annulled->id)->whereNotNull('movimiento_revertido_id')->count());
    }

    public function test_demo_has_historical_recipes_and_multi_plot_applications(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        [$approved, $annulled, $pending] = AplicacionInventario::with(['version', 'parcelas.sectores', 'productos', 'consumos'])
            ->orderBy('id')->get()->all();
        $this->assertSame(1, $approved->version->numero);
        $this->assertSame(2, $pending->version->numero);
        $this->assertSame('2.000000', $approved->productos->first()->dosis_por_litro);
        $this->assertSame('3.000000', $pending->productos->first()->dosis_por_litro);
        $this->assertSame($approved->fecha_realizacion->toDateString(), $pending->version->vigente_desde->setTimezone('Europe/Madrid')->toDateString());
        $this->assertNotSame($approved->fecha_realizacion->toDateString(), $approved->registrada_en->toDateString());
        $this->assertSame($annulled->fecha_realizacion->toDateString(), $pending->fecha_realizacion->toDateString());
        $this->assertSame(['1000.000000', '1500.000000'], $pending->parcelas->pluck('litros_agua')->all());
        $this->assertSame([2, 1], $pending->parcelas->map(fn ($plot) => $plot->sectores->count())->all());
        $this->assertSame(['3.000000', '2.000000', '4.500000', '3.000000'], $pending->consumos->pluck('cantidad')->all());
        $this->assertDatabaseMissing('operaciones_inventario', ['aplicacion_id' => $pending->id]);
    }

    public function test_foreign_keys_reject_sectors_of_another_plot_and_consumption_of_another_application(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        $application = AplicacionInventario::orderBy('id')->firstOrFail();
        [$plotA, $plotB] = $application->parcelas()->orderBy('id')->get()->all();
        $otherSector = $plotB->sectores()->firstOrFail()->sector_id;
        $this->rejected(fn () => $plotA->sectores()->create(['parcela_id' => $plotA->parcela_id, 'sector_id' => $otherSector]));
        $this->rejected(fn () => $plotA->sectores()->create(['parcela_id' => $plotB->parcela_id, 'sector_id' => $otherSector]));

        $other = AplicacionInventario::where('id', '<>', $application->id)->firstOrFail();
        $line = $other->productos()->firstOrFail();
        $this->rejected(fn () => $plotA->consumos()->create([
            'aplicacion_id' => $application->id, 'aplicacion_producto_id' => $line->id,
            'producto_id' => $line->producto_id, 'cantidad' => '1.000000',
        ]));
    }

    public function test_constraints_protect_history_and_reject_duplicate_inventory_events(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        $movement = MovimientoInventario::whereNotNull('movimiento_revertido_id')->firstOrFail();
        $this->rejected(fn () => DB::table('movimientos_inventario')->where('id', $movement->id)->update(['valor_delta' => '1.00']));
        $this->rejected(fn () => DB::table('movimientos_inventario')->where('id', $movement->id)->delete());
        $this->rejected(fn () => $movement->replicate()->save());
        $this->rejected(fn () => $movement->operacion->replicate()->save());
        $this->rejected(fn () => OperacionInventario::where('tipo', 'aprobacion')->firstOrFail()->replicate()->save());
        $this->rejected(fn () => $movement->partida->update(['cantidad_disponible' => '-0.000001']));
        $this->rejected(fn () => $movement->partida->update(['cantidad_disponible' => '0.000000', 'valor_disponible' => '0.01']));
        $this->rejected(fn () => $movement->partida->producto->update(['unidad_base' => 'kg']));
        $this->rejected(fn () => $movement->partida->lote->delete());
        $this->rejected(fn () => $movement->operacion->actor->delete());
        $this->rejected(fn () => $movement->consumo->aplicacionParcela->parcela->delete());
        $this->rejected(fn () => $movement->consumo->aplicacionParcela->sectores()->firstOrFail()->sector->delete());
        $this->rejected(fn () => $movement->consumo->aplicacion->delete());
        $this->rejected(fn () => $movement->consumo->aplicacion->update(['fecha_realizacion' => '2025-01-01']));
        $this->rejected(fn () => $movement->consumo->aplicacion->update(['estado_flujo' => 'pendiente']));
        $this->rejected(fn () => AplicacionInventario::where('estado_flujo', 'pendiente')->firstOrFail()->update(['estado_flujo' => 'aprobada']));
        $this->rejected(fn () => $movement->consumo->lineaProducto->update(['dosis_por_litro' => '1.000000']));
        $incident = IncidenciaInventario::firstOrFail();
        $this->rejected(fn () => $incident->replicate(['producto_abierto_id'])->save());
        $this->rejected(fn () => $incident->entregas()->firstOrFail()->replicate()->save());
        $incident->update(['resuelta_en' => now()->addSecond()]);
        $this->assertModelExists(IncidenciaInventario::create([
            'producto_id' => $incident->producto_id, 'severidad' => 'prioritaria',
        ]));
    }

    public function test_decimal_casts_and_mysql_precision_limits(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        $exactEngine = DB::getDriverName() === 'mysql';
        $quantity = $exactEngine ? '999999999999.999999' : '12.125001';
        $price = $exactEngine ? '999999999999999999.99' : '1234.99';
        $receipt = Adquisicion::firstOrFail();
        $origin = $receipt->operacion->replicate();
        $origin->save();
        $sample = $receipt->replicate()->fill(['operacion_id' => $origin->id, 'cantidad' => $quantity, 'precio_total' => $price]);
        $sample->save();
        $sample->refresh();
        $this->assertSame($quantity, $sample->cantidad);
        $this->assertSame($price, $sample->precio_total);

        $product = Producto::whereNotNull('unidad_base')->firstOrFail();
        $this->rejected(fn () => DB::table('productos')->where('id', $product->id)->update(['stock_minimo' => 'invalid']));
        if ($exactEngine) {
            $this->rejected(fn () => DB::table('productos')->where('id', $product->id)->update(['stock_minimo' => '1000000000000.000000']));
            $this->assertSame($quantity, $sample->getRawOriginal('cantidad'));
            $this->assertSame($price, $sample->getRawOriginal('precio_total'));
        }
    }

    public function test_factories_create_compatible_history_references(): void
    {
        $lot = LoteInventario::factory()->create();
        $version = TratamientoVersion::factory()->create();
        $this->assertSame('l', $lot->producto->unidad_base->value);

        $line = [
            'producto_id' => $lot->producto_id, 'nombre_producto' => 'Producto de prueba',
            'unidad_base' => 'l', 'dosis_por_litro' => '1.000000',
        ];
        $this->rejected(fn () => $version->productos()->create(array_replace($line, ['unidad_base' => 'kg'])));
        $version->productos()->create($line);
        $application = AplicacionInventario::factory()->for($version, 'version')->create()->refresh();
        $this->assertSame($version->tratamiento_id, $application->tratamiento_id);
        $this->assertSame(EstadoAplicacionInventario::Pendiente, $application->estado_flujo);
        $this->assertNotEmpty($application->getRawOriginal('registrada_en'));
        $this->rejected(fn () => $application->productos()->create([
            'version_id' => $version->id,
            ...array_replace($line, ['dosis_por_litro' => '2.000000']),
        ]));
        $this->assertModelExists($application->productos()->create(['version_id' => $version->id, ...$line]));
    }

    private function rejected(callable $write): void
    {
        try {
            DB::transaction($write);
        } catch (QueryException $exception) {
            $this->assertNotNull($exception->errorInfo);

            return;
        }

        $this->fail('La base aceptó una escritura que debía rechazar.');
    }
}
