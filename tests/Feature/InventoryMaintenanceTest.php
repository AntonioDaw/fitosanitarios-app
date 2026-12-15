<?php

namespace Tests\Feature;

use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\PartidaInventario;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Notifications\IncidenciaStock;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class InventoryMaintenanceTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v2/inventario';

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::connection();
        $sqlite = $db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:';
        $mysql = $db->getDriverName() === 'mysql' && $db->getConfig('host') === 'fitosanitarios-43-db'
            && $db->getDatabaseName() === 'fitosanitarios_43_test';
        if (! app()->environment('testing') || (! $sqlite && ! $mysql)) {
            throw new LogicException('La suite de mantenimiento requiere una base descartable.');
        }
    }

    public function test_counts_and_disposals_keep_cost_history_and_reject_a_stale_count(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $this->actingAs($admin, 'api');
        $primera = $this->recepcion($producto, 'A', '1', '3.25', caducada: true);
        $segunda = $this->recepcion($producto, 'A', '2', '8', caducada: true);
        $lote = self::API.'/lotes/'.$primera['lote_id'];
        $listado = self::API."/productos/{$producto->id}/lotes";
        $version = $this->getJson($listado)->assertOk()->assertJsonPath('data.0.stock_actual_utilizable', '0.000000')
            ->json('data.0.saldo_version');
        $datos = ['saldo_version' => $version, 'existencia_fisica' => '3.000000', 'motivo' => 'Recuento'];
        $this->postJson("$lote/ajustes", $datos)->assertOk()->assertJsonPath('data.movimientos', []);
        $this->assertDatabaseCount('movimientos_inventario', 2);
        $this->postJson("$lote/ajustes", array_replace($datos, ['existencia_fisica' => '3.500000']))
            ->assertUnprocessable()->assertJsonValidationErrors('coste_unitario');
        $subida = $this->postJson("$lote/ajustes", array_replace($datos, [
            'existencia_fisica' => '3.500000', 'adquisicion_id' => $primera['id'],
        ]))->assertCreated()->assertJsonPath('data.movimientos.0.valor_delta', '1.63')
            ->assertJsonPath('data.movimientos.0.adquisicion_id', $primera['id'])->json('data');
        $this->postJson("$lote/ajustes", $datos)->assertConflict()->assertJsonPath('code', 'SALDO_DESACTUALIZADO');
        $bajada = $this->postJson("$lote/ajustes", array_replace($datos, [
            'existencia_fisica' => '2.250000', 'saldo_version' => $subida['saldo_version'],
        ]))->assertCreated()->assertJsonPath('data.movimientos.0.valor_delta', '-3.25')
            ->assertJsonPath('data.movimientos.1.valor_delta', '-0.82')->json('data');
        $this->postJson("$lote/ajustes", array_replace($datos, [
            'existencia_fisica' => '2.750000', 'saldo_version' => $bajada['saldo_version'], 'coste_unitario' => '4.500000',
        ]))->assertCreated()->assertJsonPath('data.movimientos.0.valor_delta', '2.25');
        $this->postJson("$lote/baja", ['motivo' => 'Deterioro', 'cantidad' => '0.25'])->assertCreated()
            ->assertJsonPath('data.cantidad_delta', '-0.250000')->assertJsonPath('data.stock_fisico', '2.500000');
        $this->postJson("$lote/baja", ['motivo' => 'Caducado', 'cantidad' => '4'])->assertConflict();
        $this->postJson("$lote/baja", ['motivo' => 'Caducado'])->assertCreated()->assertJsonPath('data.stock_fisico', '0.000000');
        $this->postJson("$lote/baja", ['motivo' => 'Caducado'])->assertConflict();
        $this->recepcion($producto, 'B', '1', '3');
        $this->postJson(self::API."/productos/{$producto->id}/baja", ['motivo' => 'Derrame'])->assertCreated()
            ->assertJsonPath('data.movimientos.0.valor_delta', '-3.00');
        $this->assertDatabaseHas('productos', ['id' => $producto->id, 'estado' => true]);
        $this->assertDatabaseHas('partidas_inventario', ['id' => $segunda['partida_id'], 'cantidad_disponible' => '0', 'valor_disponible' => '0']);
        $this->assertSame(0, DB::table('partidas_inventario')->where('producto_id', $producto->id)->where('valor_disponible', '<>', 0)->count());

        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        $this->getJson($listado)->assertOk()->assertJsonMissingPath('data.0.valoraciones')->assertJsonMissingPath('data.0.saldo_version');
        $this->postJson("$lote/ajustes", $datos)->assertForbidden();
        $this->postJson("$lote/baja", ['motivo' => 'Deterioro'])->assertForbidden();
        $this->getJson(self::API.'/incidencias')->assertForbidden();
        $this->getJson(self::API.'/notificaciones')->assertForbidden();
    }

    public function test_incidents_open_escalate_resolve_and_reopen_with_recipient_scoped_notifications(): void
    {
        [$admin, $segundo] = User::factory()->count(2)->create(['role' => 'admin']);
        $admin->refresh();
        $segundo->refresh();
        $inactivo = User::factory()->create(['role' => 'admin']);
        $inactivo->forceFill(['activo' => false])->save();
        $worker = User::factory()->create(['role' => 'user']);
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $this->actingAs($admin, 'api');
        $minimo = self::API."/productos/{$producto->id}/stock-minimo";
        $this->patchJson($minimo, ['stock_minimo' => '1'])->assertOk();
        $this->patchJson($minimo, ['stock_minimo' => '2'])->assertOk();
        $evento = $this->getJson(self::API.'/incidencias?estado=abierta')->assertOk()
            ->assertJsonPath('data.0.severidad', 'aviso')->assertJsonPath('data.0.stock_minimo', '2.000000')->json('data.0.id');
        $this->assertDatabaseCount('notifications', 2);
        $this->assertDatabaseCount('entregas_incidencia', 4);
        $this->assertDatabaseMissing('entregas_incidencia', ['destinatario_id' => $inactivo->id]);
        $this->assertDatabaseMissing('entregas_incidencia', ['destinatario_id' => $worker->id]);
        $aplicacion = $this->pendiente($admin, $worker, $producto);
        $this->actingAs($admin, 'api');
        $this->getJson(self::API.'/incidencias?estado=abierta')->assertOk()->assertJsonPath('data.0.id', $evento)
            ->assertJsonPath('data.0.severidad', 'prioritaria')->assertJsonPath('data.0.stock_proyectado', '-1.000000');
        $this->assertDatabaseCount('notifications', 4);
        $this->postJson("/api/v2/aplicaciones/$aplicacion/rechazar")->assertOk();
        $this->getJson(self::API.'/incidencias?estado=abierta')->assertOk()->assertJsonPath('data.0.severidad', 'aviso');
        $otra = $this->pendiente($admin, $worker, $producto);
        $this->actingAs($admin, 'api');
        $this->assertDatabaseCount('notifications', 4);
        $this->postJson("/api/v2/aplicaciones/$otra/rechazar")->assertOk();
        $this->recepcion($producto, 'SOLUCIÓN', '3', '2');
        $this->getJson(self::API.'/incidencias?estado=resuelta')->assertOk()->assertJsonPath('data.0.id', $evento);
        $this->patchJson($minimo, ['stock_minimo' => '4'])->assertOk();
        $this->getJson(self::API.'/incidencias?estado=abierta')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->assertDatabaseCount('incidencias_inventario', 2);
        $this->assertDatabaseCount('notifications', 6);

        $uri = self::API.'/notificaciones';
        $notificacion = $this->getJson("$uri?per_page=1")->assertOk()->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('data.0.producto_id', $producto->id)->json('data.0.id');
        $this->actingAs($segundo, 'api');
        $this->patchJson("$uri/$notificacion/leida")->assertNotFound();
        $this->actingAs($inactivo, 'api')->getJson($uri)->assertForbidden();
        $this->actingAs($admin, 'api')->getJson("$uri/no-leidas")->assertJsonPath('data.no_leidas', 3);
        $this->patchJson("$uri/$notificacion/leida")->assertOk();
        $this->patchJson("$uri/leidas")->assertOk()->assertJsonPath('data.marcadas', 2);
        $this->getJson("$uri/no-leidas")->assertJsonPath('data.no_leidas', 0);
    }

    public function test_mail_runs_after_the_write_retries_preparation_and_marks_uncertain_delivery(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $this->actingAs($admin, 'api');
        $this->patchJson(self::API."/productos/{$producto->id}/stock-minimo", ['stock_minimo' => '1'])->assertOk();
        $this->assertDatabaseHas('entregas_incidencia', ['canal' => 'mail', 'estado' => 'pendiente', 'intentos' => 0]);
        config(['inventory.mail_enabled' => true, 'mail.default' => 'sin-configuracion']);
        $this->artisan('inventario:enviar-avisos')->assertSuccessful();
        $this->assertDatabaseHas('entregas_incidencia', ['canal' => 'mail', 'estado' => 'pendiente', 'intentos' => 1]);
        config(['mail.default' => 'array']);
        $this->travel(6)->minutes();
        Event::listen(NotificationSending::class, function ($evento): void {
            if ($evento->channel === 'mail') {
                throw new RuntimeException('Fallo del transporte simulado.');
            }
        });
        $this->artisan('inventario:enviar-avisos')->assertSuccessful();
        $this->assertDatabaseHas('entregas_incidencia', ['canal' => 'mail', 'estado' => 'incierta', 'intentos' => 2]);
        $this->assertDatabaseHas('productos', ['id' => $producto->id, 'stock_minimo' => '1']);
        $this->recepcion($producto, 'SOLUCIÓN', '2', '2');
        $this->patchJson(self::API."/productos/{$producto->id}/stock-minimo", ['stock_minimo' => '3'])->assertOk();
        Notification::fake();
        $this->artisan('inventario:enviar-avisos')->assertSuccessful();
        Notification::assertSentTo($admin, IncidenciaStock::class, fn ($aviso, $canales) => $canales === ['mail']);
        $this->assertDatabaseHas('entregas_incidencia', ['canal' => 'mail', 'estado' => 'enviada', 'intentos' => 1]);
        $this->travelBack();
    }

    public function test_midnight_reconciliation_resolves_current_stock_without_anticipating_expiry(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $this->actingAs($admin, 'api');
        $this->recepcion($producto, 'HOY', '2', '2', caducaHoy: true);
        $this->patchJson(self::API."/productos/{$producto->id}/stock-minimo", ['stock_minimo' => '1'])->assertOk();
        $this->assertDatabaseCount('incidencias_inventario', 0);
        $this->travel(1)->days();
        $this->artisan('inventario:revisar-incidencias')->assertSuccessful();
        $this->getJson(self::API.'/incidencias?estado=abierta')->assertOk()
            ->assertJsonPath('data.0.stock_utilizable', '0.000000');
        $this->assertDatabaseCount('incidencias_inventario', 1);
        $this->assertDatabaseCount('movimientos_inventario', 1);
        $this->travelBack();
    }

    public function test_a_failure_after_an_adjustment_movement_rolls_back_stock_and_notifications(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $this->actingAs($admin, 'api');
        $recepcion = $this->recepcion($producto, 'ROLLBACK', '2', '4');
        $this->patchJson(self::API."/productos/{$producto->id}/stock-minimo", ['stock_minimo' => '1'])->assertOk();
        Event::listen(NotificationSending::class, function ($evento): void {
            if ($evento->channel === 'database') {
                throw new RuntimeException('Fallo interno simulado tras modificar el saldo.');
            }
        });
        $this->postJson(self::API.'/lotes/'.$recepcion['lote_id'].'/ajustes', [
            'saldo_version' => $recepcion['movimiento_id'], 'existencia_fisica' => '0.5', 'motivo' => 'Recuento',
        ])->assertServerError()->assertJsonMissingPath('exception');
        $this->assertDatabaseHas('partidas_inventario', ['id' => $recepcion['partida_id'], 'cantidad_disponible' => '2', 'valor_disponible' => '4']);
        foreach (['operaciones_inventario' => 1, 'movimientos_inventario' => 1, 'incidencias_inventario' => 0,
            'entregas_incidencia' => 0, 'notifications' => 0] as $tabla => $total) {
            $this->assertDatabaseCount($tabla, $total);
        }
    }

    public function test_the_complete_cycle_reconciles_the_ledger_and_keeps_costs_out_of_worker_reads(): void
    {
        $admin = User::factory()->create(['role' => 'admin'])->refresh();
        $worker = User::factory()->create(['role' => 'user']);
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true, 'precio' => 42]);
        $this->actingAs($admin, 'api');
        $compra = $this->recepcion($producto, 'CICLO', '2', '7.25');
        $minimo = self::API."/productos/{$producto->id}/stock-minimo";
        $this->patchJson($minimo, ['stock_minimo' => '1.50'])->assertOk();
        $id = $this->pendiente($admin, $worker, $producto);
        $this->getJson("/api/productos/{$producto->id}")->assertOk()->assertJsonPath('precio', null);
        $this->getJson('/api/productos?sort_by=precio')->assertUnprocessable()->assertJsonValidationErrors('sort_by');
        $this->getJson('/api/listaproductos')->assertOk()->assertJsonPath('data.0.precio', null);
        $this->getJson(self::API.'/adquisiciones')->assertForbidden();
        $this->getJson(self::API.'/movimientos')->assertForbidden();
        $this->getJson(self::API."/lotes/{$compra['lote_id']}/partidas")->assertForbidden();
        $this->getJson(self::API."?producto_id={$producto->id}")->assertOk()
            ->assertJsonPath('data.0.stock_tras_aprobacion', '1.000000')->assertJsonMissingPath('data.0.valoraciones');

        $this->actingAs($admin, 'api');
        $this->assertSame(42.0, (float) $this->getJson("/api/productos/{$producto->id}")->assertOk()->json('precio'));
        $this->postJson("/api/v2/aplicaciones/$id/aprobar", ['modo' => 'fifo'])->assertOk()
            ->assertJsonPath('data.costes.total.0.coste', '3.63');
        $this->postJson("/api/v2/aplicaciones/$id/anular", ['modalidad' => 'con_reintegro', 'motivo' => 'Conciliación'])
            ->assertOk()->assertJsonPath('data.costes.total.0.coste', '3.63');
        $lote = self::API."/lotes/{$compra['lote_id']}";
        $version = $this->getJson(self::API."/productos/{$producto->id}/lotes")->assertOk()->json('data.0.saldo_version');
        $this->postJson("$lote/ajustes", ['saldo_version' => $version, 'existencia_fisica' => '1.5', 'motivo' => 'Recuento'])
            ->assertCreated()->assertJsonPath('data.movimientos.0.valor_delta', '-1.81');
        $this->postJson("$lote/baja", ['motivo' => 'Deterioro', 'cantidad' => '0.5'])->assertCreated()
            ->assertJsonPath('data.movimientos.0.valor_delta', '-1.81');
        $this->getJson(self::API.'/notificaciones/no-leidas')->assertOk()->assertJsonPath('data.no_leidas', 2);
        $this->assertDatabaseCount('incidencias_inventario', 2);
        $partida = PartidaInventario::findOrFail($compra['partida_id']);
        $libro = $partida->movimientos()->get();
        $this->assertCount(5, $libro);
        foreach (['cantidad' => 6, 'valor' => 2] as $campo => $decimales) {
            $suma = BigDecimal::sum('0', ...$libro->pluck($campo.'_delta')->all());
            $this->assertSame($partida->getAttribute($campo.'_disponible'), (string) $suma->toScale($decimales));
        }
        $this->assertSame('3.63', $partida->valor_disponible);
    }

    private function recepcion(Producto $producto, string $lote, string $cantidad, string $valor, bool $caducada = false, bool $caducaHoy = false): array
    {
        $proveedor = Proveedor::firstOrCreate(['nif' => 'MANT-TEST'], [
            'nombre' => 'Proveedor sintético', 'direccion' => 'Prueba', 'telefono' => '000000000',
            'email' => 'mantenimiento@example.test', 'contacto' => 'Prueba',
        ]);
        $hoy = now('Europe/Madrid');

        return $this->postJson(self::API.'/adquisiciones', [
            'producto_id' => $producto->id, 'proveedor_id' => $proveedor->id, 'numero_lote' => $lote, 'cantidad' => $cantidad,
            'precio_total' => $valor, 'fecha_adquisicion' => $hoy->copy()->subDays(2)->toDateString(),
            'caducidad' => match (true) {
                $caducada => $hoy->copy()->subDay()->toDateString(), $caducaHoy => $hoy->toDateString(), default => null
            },
        ])->assertCreated()->json('data');
    }

    private function pendiente(User $admin, User $worker, Producto $producto): int
    {
        $cultivo = Cultivo::factory()->create();
        $parcela = Parcela::factory()->create();
        $sector = $parcela->sectors()->create(['numero_sector' => 1]);
        $sector->cultivos()->attach($cultivo);
        $tratamiento = $this->actingAs($admin, 'api')->postJson('/api/v2/tratamientos', [
            'tipo_id' => $cultivo->tipo_id, 'descripcion' => 'Incidencia', 'cultivos' => [$cultivo->id],
            'productos' => [['producto_id' => $producto->id, 'dosis_por_litro' => '1']],
        ])->assertCreated()->json('data');

        return $this->actingAs($worker, 'api')->postJson('/api/v2/aplicaciones', [
            'tratamiento_id' => $tratamiento['id'], 'fecha_realizacion' => now('Europe/Madrid')->toDateString(),
            'version_id' => $tratamiento['receta']['id'], 'parcelas' => [
                ['parcela_id' => $parcela->id, 'cobertura' => 'completa', 'sectores_ids' => [$sector->id], 'litros_agua' => '1000'],
            ],
        ])->assertCreated()->json('data.id');
    }
}
