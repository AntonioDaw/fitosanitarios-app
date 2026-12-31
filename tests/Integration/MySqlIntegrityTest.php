<?php

namespace Tests\Integration;

use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Tipo;
use App\Models\Tratamiento;
use App\Models\TratamientoVersion;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Tymon\JWTAuth\JWTGuard;

class MySqlIntegrityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        if (! $this->app->environment('testing') || $connection->getDriverName() !== 'mysql'
            || $connection->getConfig('host') !== 'fitosanitarios-43-db'
            || $connection->getDatabaseName() !== 'fitosanitarios_43_test') {
            throw new LogicException('Ejecute esta suite con run-mysql.ps1 y su MySQL descartable.');
        }
    }

    public function test_new_concurrent_receipts_share_a_lot_but_keep_independent_costs(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $product = Producto::factory()->create(['estado' => true, 'unidad_base' => 'l']);
        $provider = $this->provider('00000004A');
        $base = [
            'producto_id' => $product->id, 'proveedor_id' => $provider->id, 'numero_lote' => 'CONCURRENTE',
            'fecha_adquisicion' => now('Europe/Madrid')->toDateString(), 'cantidad' => '1.000001',
        ];
        $results = $this->runConcurrently($admin, 'productos', $product->id, [
            ['POST', '/api/v2/inventario/adquisiciones', $base + ['precio_total' => '1.30']],
            ['POST', '/api/v2/inventario/adquisiciones', $base + ['precio_total' => '2.30']],
        ]);

        $this->assertSame([201, 201], array_column($results, 'status'));
        $this->assertSame($results[0]['body']['data']['lote_id'], $results[1]['body']['data']['lote_id']);
        $this->assertDatabaseCount('lotes_inventario', 1);
        $this->assertDatabaseCount('adquisiciones', 2);
        $this->assertDatabaseCount('movimientos_inventario', 2);
        $this->assertSame(['1.30', '2.30'], DB::table('partidas_inventario')->orderBy('valor_disponible')->pluck('valor_disponible')->all());
    }

    public function test_concurrent_deactivations_write_exactly_one_audit_event(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $parcela = Parcela::factory()->create();
        $sector = $parcela->sectors()->create(['numero_sector' => 1]);
        $sector->cultivos()->attach(Cultivo::factory()->create());
        $request = ['POST', "/api/parcelas/{$parcela->id}/desactivar", ['motivo' => 'Descanso']];

        $respuestas = $this->runConcurrently($admin, 'parcelas', $parcela->id, [$request, $request]);
        $this->assertEstados([200, 409], $respuestas);
        $this->assertDatabaseHas('parcelas', ['id' => $parcela->id, 'activo' => false]);
        $this->assertDatabaseHas('sectors', ['id' => $sector->id, 'activo' => true]);
        $this->assertDatabaseHas('cultivo_sector', ['sector_id' => $sector->id]);
        $this->assertSame(1, DB::table('cambios_estado_territorio')->where('parcela_id', $parcela->id)->count());
    }

    public function test_planting_and_deactivation_serialize_on_the_parcel(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $parcela = Parcela::factory()->create();
        $sector = $parcela->sectors()->create(['numero_sector' => 1]);
        $cultivo = Cultivo::factory()->create();
        $respuestas = $this->runConcurrently($admin, 'parcelas', $parcela->id, [
            ['POST', "/api/parcelas/{$parcela->id}/desactivar", ['motivo' => 'Descanso']],
            ['POST', "/api/cultivos/plantar/{$cultivo->id}", ['sector_id' => $sector->id]],
        ]);

        $this->assertSame(200, $respuestas[0]['status']);
        $this->assertContains($respuestas[1]['status'], [200, 409]);
        $this->assertDatabaseHas('parcelas', ['id' => $parcela->id, 'activo' => false]);
        $this->assertSame($respuestas[1]['status'] === 200 ? 1 : 0,
            DB::table('cultivo_sector')->where('sector_id', $sector->id)->count());
        $this->assertSame(1, DB::table('cambios_estado_territorio')->where('parcela_id', $parcela->id)->count());
    }

    public function test_overlapping_multi_plantings_commit_only_one_complete_batch(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plot = Parcela::factory()->create();
        $first = $plot->sectors()->create(['numero_sector' => 1]);
        $shared = $plot->sectors()->create(['numero_sector' => 2]);
        $last = $plot->sectors()->create(['numero_sector' => 3]);
        $cropA = Cultivo::factory()->create();
        $cropB = Cultivo::factory()->create();
        $uri = "/api/parcelas/{$plot->id}/plantar-sectores";

        $results = $this->runConcurrently($admin, 'parcelas', $plot->id, [
            ['POST', $uri, ['cultivo_id' => $cropA->id, 'sector_ids' => [$first->id, $shared->id]]],
            ['POST', $uri, ['cultivo_id' => $cropB->id, 'sector_ids' => [$shared->id, $last->id]]],
        ]);
        $this->assertEstados([200, 409], $results);
        $winner = $results[0]['status'] === 200 ? $cropA : $cropB;
        $expected = $results[0]['status'] === 200 ? [$first->id, $shared->id] : [$shared->id, $last->id];
        $links = DB::table('cultivo_sector')->whereIn('sector_id', [$first->id, $shared->id, $last->id]);
        $this->assertSame($expected, (clone $links)->orderBy('sector_id')->pluck('sector_id')->all());
        $this->assertSame([$winner->id, $winner->id], (clone $links)->orderBy('sector_id')->pluck('cultivo_id')->all());
    }

    public function test_planting_and_unplanting_serialize_without_losing_other_links(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plot = Parcela::factory()->create();
        $sector = $plot->sectors()->create(['numero_sector' => 1]);
        $other = $plot->sectors()->create(['numero_sector' => 2]);
        $oldCrop = Cultivo::factory()->create();
        $newCrop = Cultivo::factory()->create();
        $sector->cultivos()->attach($oldCrop);
        $other->cultivos()->attach($oldCrop);

        $results = $this->runConcurrently($admin, 'parcelas', $plot->id, [
            ['POST', "/api/sectores/{$sector->id}/desplantar", []],
            ['POST', "/api/parcelas/{$plot->id}/plantar-sectores", [
                'cultivo_id' => $newCrop->id, 'sector_ids' => [$sector->id],
            ]],
        ]);
        $this->assertSame(200, $results[0]['status']);
        $this->assertContains($results[1]['status'], [200, 409]);
        $this->assertDatabaseMissing('cultivo_sector', ['sector_id' => $sector->id, 'cultivo_id' => $oldCrop->id]);
        $this->assertDatabaseHas('cultivo_sector', ['sector_id' => $other->id, 'cultivo_id' => $oldCrop->id]);
        $this->assertSame($results[1]['status'] === 200 ? 1 : 0,
            DB::table('cultivo_sector')->where('sector_id', $sector->id)->where('cultivo_id', $newCrop->id)->count());
    }

    public function test_catalog_deletion_cannot_cascade_a_new_planting(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plot = Parcela::factory()->create();
        $sector = $plot->sectors()->create(['numero_sector' => 1]);
        $crop = Cultivo::factory()->create();

        $results = $this->runConcurrently($admin, 'cultivos', $crop->id, [
            ['DELETE', "/api/cultivos/{$crop->id}", []],
            ['POST', "/api/parcelas/{$plot->id}/plantar-sectores", [
                'cultivo_id' => $crop->id, 'sector_ids' => [$sector->id],
            ]],
        ]);
        if ($results[0]['status'] === 200) {
            $this->assertContains($results[1]['status'], [404, 422]);
            $this->assertDatabaseMissing('cultivos', ['id' => $crop->id]);
            $this->assertDatabaseMissing('cultivo_sector', ['sector_id' => $sector->id]);
        } else {
            $this->assertSame(409, $results[0]['status']);
            $this->assertSame(200, $results[1]['status']);
            $this->assertDatabaseHas('cultivo_sector', ['sector_id' => $sector->id, 'cultivo_id' => $crop->id]);
        }
    }

    /** Retiene una fila hasta observar en InnoDB que todos los procesos están esperando su bloqueo. */
    public function test_concurrent_publications_do_not_overwrite_the_same_expected_recipe(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $version = TratamientoVersion::factory()->create(['actor_id' => $admin->id]);
        $product = Producto::factory()->create(['estado' => true, 'unidad_base' => 'l']);
        $version->productos()->create([
            'producto_id' => $product->id, 'nombre_producto' => $product->nombre,
            'unidad_base' => 'l', 'dosis_por_litro' => '1.000000',
        ]);
        $uri = "/api/v2/tratamientos/{$version->tratamiento_id}/receta";
        $requests = array_map(fn (string $dosis) => ['PUT', $uri, [
            'version_esperada' => $version->id,
            'productos' => [['producto_id' => $product->id, 'dosis_por_litro' => $dosis]],
        ]], ['2', '3']);
        $results = $this->runConcurrently($admin, 'tratamientos', $version->tratamiento_id, $requests);
        $estados = array_column($results, 'status');
        sort($estados);

        $this->assertSame([201, 409], $estados);
        $this->assertSame(2, $version->tratamiento->versionesInventario()->count());
        $this->assertSame('1.000000', $version->productos()->sole()->dosis_por_litro);
    }

    public function test_registration_waits_for_publication_but_keeps_the_recipe_for_its_effective_instant(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $version = TratamientoVersion::factory()->create(['actor_id' => $admin->id]);
        $tratamiento = $version->tratamiento;
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $version->productos()->create([
            'producto_id' => $producto->id, 'nombre_producto' => $producto->nombre, 'unidad_base' => 'l', 'dosis_por_litro' => '1.000000',
        ]);
        $cultivo = Cultivo::factory()->create(['tipo_id' => $tratamiento->tipo_id]);
        $tratamiento->cultivos()->attach($cultivo);
        $parcela = Parcela::factory()->create();
        $sector = $parcela->sectors()->create(['numero_sector' => 1]);
        $sector->cultivos()->attach($cultivo);
        $realizada = now('Europe/Madrid')->subHour();
        $datos = [
            'tratamiento_id' => $tratamiento->id, 'fecha_realizacion' => $realizada->toDateString(),
            'realizada_en' => $realizada->format('Y-m-d\TH:i:sP'),
            'parcelas' => [['parcela_id' => $parcela->id, 'cobertura' => 'completa',
                'sectores_ids' => [$sector->id], 'litros_agua' => '1000']],
        ];
        $this->actingAs($admin, 'api');
        $previa = $this->postJson('/api/v2/aplicaciones/previsualizar', $datos)->assertOk()->json('data');
        $results = $this->runConcurrently($admin, 'tratamientos', $tratamiento->id, [
            ['PUT', "/api/v2/tratamientos/{$tratamiento->id}/receta", [
                'version_esperada' => $version->id, 'productos' => [['producto_id' => $producto->id, 'dosis_por_litro' => '2']],
            ]],
            ['POST', '/api/v2/aplicaciones', $datos + ['huella_previsualizacion' => $previa['huella_previsualizacion']]],
        ]);

        $this->assertSame([201, 201], array_column($results, 'status'));
        $this->assertSame($version->id, $results[1]['body']['data']['version_id']);
        $this->assertSame('1.000000', $results[1]['body']['data']['productos'][0]['cantidad_total']);
        $confirmada = $results[1]['body']['data']['parcelas'][0];
        $this->assertIsInt($confirmada['consumos'][0]['consumo_id']);
        unset($confirmada['consumos'][0]['consumo_id']);
        $this->assertSame($previa['parcelas'], [$confirmada]);
        $this->assertSame(0, DB::table('movimientos_inventario')->where('producto_id', $producto->id)->count());
    }

    public function test_registration_rechecks_locked_territory_and_catalog_snapshot(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $version = TratamientoVersion::factory()->create(['actor_id' => $admin->id]);
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $version->productos()->create([
            'producto_id' => $producto->id, 'nombre_producto' => $producto->nombre,
            'unidad_base' => 'l', 'dosis_por_litro' => '1.000000',
        ]);
        $cultivo = Cultivo::factory()->create(['tipo_id' => $version->tratamiento->tipo_id]);
        $version->tratamiento->cultivos()->attach($cultivo);
        $parcela = Parcela::factory()->create();
        $sector = $parcela->sectors()->create(['numero_sector' => 1]);
        $sector->cultivos()->attach($cultivo);
        $realizada = now('Europe/Madrid')->subMinute();
        $datos = [
            'tratamiento_id' => $version->tratamiento_id,
            'fecha_realizacion' => $realizada->toDateString(),
            'realizada_en' => $realizada->format('Y-m-d\TH:i:sP'),
            'parcelas' => [['parcela_id' => $parcela->id, 'cobertura' => 'completa',
                'sectores_ids' => [$sector->id], 'litros_agua' => '1000']],
        ];
        $peticion = ['POST', '/api/v2/aplicaciones', $datos];

        $parcelaBloqueada = $this->runConcurrently($admin, 'parcelas', $parcela->id, [$peticion],
            beforeRelease: fn () => DB::table('parcelas')->where('id', $parcela->id)->update(['activo' => false]));
        $this->assertSame(422, $parcelaBloqueada[0]['status']);
        DB::table('parcelas')->where('id', $parcela->id)->update(['activo' => true]);

        $sectorBloqueado = $this->runConcurrently($admin, 'sectors', $sector->id, [$peticion],
            beforeRelease: fn () => DB::table('sectors')->where('id', $sector->id)->update(['activo' => false]));
        $this->assertSame(422, $sectorBloqueado[0]['status']);
        DB::table('sectors')->where('id', $sector->id)->update(['activo' => true]);

        $this->actingAs($admin, 'api');
        $previa = $this->postJson('/api/v2/aplicaciones/previsualizar', $datos)->assertOk()->json('data');
        $nombre = 'Variedad renombrada con el cultivo bloqueado';
        $aplicacionesAntes = DB::table('aplicaciones_inventario')->count();
        $cambio = $this->runConcurrently($admin, 'cultivos', $cultivo->id, [[
            'POST', '/api/v2/aplicaciones', $datos + ['huella_previsualizacion' => $previa['huella_previsualizacion']],
        ]], beforeRelease: fn () => DB::table('cultivos')->where('id', $cultivo->id)->update(['nombre' => $nombre]));
        $this->assertSame(409, $cambio[0]['status']);
        $this->assertSame('PREVISUALIZACION_DESACTUALIZADA', $cambio[0]['body']['code']);
        $this->assertDatabaseCount('aplicaciones_inventario', $aplicacionesAntes);

        $nueva = $this->postJson('/api/v2/aplicaciones/previsualizar', $datos)->assertOk()->json('data');
        $this->postJson('/api/v2/aplicaciones', $datos + ['huella_previsualizacion' => $nueva['huella_previsualizacion']])
            ->assertCreated()->assertJsonPath('data.parcelas.0.variedades_por_sector.0.nombre', $nombre);
    }

    public function test_same_application_has_one_approval_and_one_compensating_annulment_under_contention(): void
    {
        [$admin, $producto, [$id]] = $this->inventarioAplicaciones([['0.5', '2'], ['1', '7']], ['1000']);
        $uri = "/api/v2/aplicaciones/$id";
        $aprobar = ['POST', "$uri/aprobar", ['modo' => 'fifo']];
        $this->assertEstados([200, 409], $this->runConcurrently($admin, 'aplicaciones_inventario', $id, [$aprobar, $aprobar]));
        $this->assertSame(2, DB::table('movimientos_inventario')->where('aplicacion_id', $id)->count());
        $this->assertSame('0.500000', DB::table('partidas_inventario')->where('producto_id', $producto)->orderByDesc('id')->value('cantidad_disponible'));

        $anular = ['POST', "$uri/anular", ['modalidad' => 'con_reintegro', 'motivo' => 'Duplicada']];
        $this->assertEstados([200, 409], $this->runConcurrently($admin, 'aplicaciones_inventario', $id, [$anular, $anular]));
        $this->assertSame(2, DB::table('movimientos_inventario')->where('aplicacion_id', $id)->whereNotNull('movimiento_revertido_id')->count());
        $this->assertSame('1.000000', DB::table('partidas_inventario')->where('producto_id', $producto)->orderByDesc('id')->value('cantidad_disponible'));
    }

    public function test_two_applications_compete_across_multiple_parts_without_partial_consumption(): void
    {
        [$admin, $producto, [$primera, $segunda]] = $this->inventarioAplicaciones(
            [['0.6', '2'], ['0.6', '5'], ['0.3', '3']], ['1000', '1000'],
        );
        $this->assertEstados([200, 409], $this->runConcurrently($admin, 'productos', $producto, [
            ['POST', "/api/v2/aplicaciones/$primera/aprobar", ['modo' => 'fifo']],
            ['POST', "/api/v2/aplicaciones/$segunda/aprobar", ['modo' => 'fifo']],
        ]));
        $this->assertSame(1, DB::table('operaciones_inventario')->whereIn('aplicacion_id', [$primera, $segunda])->count());
        $this->assertSame(2, DB::table('movimientos_inventario')->whereIn('aplicacion_id', [$primera, $segunda])->count());
        $this->assertSame('0.500000', DB::table('partidas_inventario')->where('producto_id', $producto)->sum('cantidad_disponible'));
        $this->assertSame(0, DB::table('partidas_inventario')->where('producto_id', $producto)->where('cantidad_disponible', '<', 0)->count());
        $this->assertSame(['aprobada', 'pendiente'], DB::table('aplicaciones_inventario')
            ->whereIn('id', [$primera, $segunda])->pluck('estado_flujo')->sort()->values()->all());
    }

    public function test_two_applications_can_both_approve_with_current_balances_across_multiple_parts(): void
    {
        [$admin, $producto, [$primera, $segunda]] = $this->inventarioAplicaciones(
            [['0.5', '2'], ['1', '7'], ['1', '8']], ['1000', '1000'],
        );
        $this->assertEstados([200, 200], $this->runConcurrently($admin, 'productos', $producto, [
            ['POST', "/api/v2/aplicaciones/$primera/aprobar", ['modo' => 'fifo']],
            ['POST', "/api/v2/aplicaciones/$segunda/aprobar", ['modo' => 'fifo']],
        ]));
        $this->assertSame(2, DB::table('operaciones_inventario')->whereIn('aplicacion_id', [$primera, $segunda])->count());
        $this->assertSame(4, DB::table('movimientos_inventario')->whereIn('aplicacion_id', [$primera, $segunda])->count());
        $this->assertSame('0.500000', DB::table('partidas_inventario')->where('producto_id', $producto)->sum('cantidad_disponible'));
        $this->assertSame('4.00', DB::table('partidas_inventario')->where('producto_id', $producto)->sum('valor_disponible'));
    }

    public function test_approval_and_rejection_serialize_on_the_application(): void
    {
        [$admin, $producto, [$id]] = $this->inventarioAplicaciones([['1', '5']], ['1000']);
        $uri = "/api/v2/aplicaciones/$id";
        $this->assertEstados([200, 409], $this->runConcurrently($admin, 'aplicaciones_inventario', $id, [
            ['POST', "$uri/aprobar", ['modo' => 'fifo']], ['POST', "$uri/rechazar", ['motivo' => 'Prueba']],
        ]));
        $aprobada = DB::table('aplicaciones_inventario')->where('id', $id)->value('estado_flujo') === 'aprobada';
        $this->assertSame($aprobada ? 1 : 0, DB::table('movimientos_inventario')->where('aplicacion_id', $id)->count());
        $this->assertSame($aprobada ? '0.000000' : '1.000000', DB::table('partidas_inventario')->where('producto_id', $producto)->value('cantidad_disponible'));
    }

    public function test_mysql_rolls_back_movements_and_the_first_balance_if_the_second_balance_update_fails(): void
    {
        [$admin, $producto, [$id]] = $this->inventarioAplicaciones([['0.5', '2'], ['0.5', '7']], ['1000']);
        $segunda = (int) DB::table('partidas_inventario')->where('producto_id', $producto)->max('id');
        DB::unprepared("CREATE TRIGGER test_fallo_saldo BEFORE UPDATE ON partidas_inventario FOR EACH ROW
            BEGIN IF NEW.id = $segunda THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fallo inducido'; END IF; END");
        try {
            $this->actingAs($admin, 'api')->postJson("/api/v2/aplicaciones/$id/aprobar", ['modo' => 'fifo'])
                ->assertServerError()->assertJsonMissingPath('exception');
        } finally {
            DB::unprepared('DROP TRIGGER test_fallo_saldo');
        }
        $this->assertDatabaseHas('aplicaciones_inventario', ['id' => $id, 'estado_flujo' => 'pendiente']);
        $this->assertSame(0, DB::table('movimientos_inventario')->where('aplicacion_id', $id)->count());
        $this->assertSame(0, DB::table('operaciones_inventario')->where('aplicacion_id', $id)->count());
        $this->assertSame('1.000000', DB::table('partidas_inventario')->where('producto_id', $producto)->sum('cantidad_disponible'));
        $this->assertSame('9.00', DB::table('partidas_inventario')->where('producto_id', $producto)->sum('valor_disponible'));
    }

    private function assertEstados(array $esperados, array $respuestas): void
    {
        $estados = array_column($respuestas, 'status');
        sort($estados);
        $this->assertSame($esperados, $estados, json_encode($respuestas, JSON_THROW_ON_ERROR));
    }

    public function test_a_count_serializes_with_receipt_and_approval_without_overwriting_stock(): void
    {
        [$admin, $producto, [$id]] = $this->inventarioAplicaciones([['2', '4']], ['1000']);
        $this->patchJson("/api/v2/inventario/productos/$producto/stock-minimo", ['stock_minimo' => '2.25'])->assertOk();
        $lote = DB::table('lotes_inventario')->where('producto_id', $producto)->value('id');
        $version = DB::table('movimientos_inventario')->where('producto_id', $producto)->max('id');
        $resultados = $this->runConcurrently($admin, 'productos', $producto, [
            ['POST', "/api/v2/inventario/lotes/$lote/ajustes", [
                'saldo_version' => (int) $version, 'existencia_fisica' => '1.500000', 'motivo' => 'Recuento',
            ]],
            ['POST', '/api/v2/inventario/adquisiciones', [
                'producto_id' => $producto, 'proveedor_id' => $this->provider('RACE-'.$producto)->id, 'numero_lote' => 'TEST-0',
                'cantidad' => '1', 'precio_total' => '2', 'fecha_adquisicion' => now('Europe/Madrid')->toDateString(),
            ]],
            ['POST', "/api/v2/aplicaciones/$id/aprobar", ['modo' => 'fifo']],
        ]);
        $this->assertSame([201, 200], array_column(array_slice($resultados, 1), 'status'));
        $this->assertContains($resultados[0]['status'], [201, 409]);
        $ajustado = $resultados[0]['status'] === 201;
        if (! $ajustado) {
            $this->assertSame('SALDO_DESACTUALIZADO', $resultados[0]['body']['code']);
        }
        $this->assertSame($ajustado ? '1.500000' : '2.000000',
            DB::table('partidas_inventario')->where('producto_id', $producto)->sum('cantidad_disponible'));
        $this->assertSame($ajustado ? 4 : 3, DB::table('movimientos_inventario')->where('producto_id', $producto)->count());
        $this->assertSame($ajustado ? '1.500000' : '2.000000',
            DB::table('incidencias_inventario')->where('producto_abierto_id', $producto)->value('stock_proyectado'));
    }

    private function inventarioAplicaciones(array $recepciones, array $litros): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'api');
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $cultivo = Cultivo::factory()->create();
        $parcela = Parcela::factory()->create();
        $sector = $parcela->sectors()->create(['numero_sector' => 1]);
        $sector->cultivos()->attach($cultivo);
        // Una receta creada el día anterior evita la carrera entre publicación y vigencia civil.
        $this->travelTo(now('Europe/Madrid')->subDay()->setTime(12, 0));
        $version = $this->postJson('/api/v2/tratamientos', [
            'tipo_id' => $cultivo->tipo_id, 'descripcion' => 'Prueba de aprobaciones', 'cultivos' => [$cultivo->id],
            'productos' => [['producto_id' => $producto->id, 'dosis_por_litro' => '1']],
        ])->assertCreated()->json('data');
        $this->travelBack();
        $fecha = now('Europe/Madrid')->toDateString();
        $proveedor = $this->provider('INVENTARIO-'.$producto->id);
        foreach ($recepciones as $indice => [$cantidad, $valor]) {
            $this->recibirInventario([
                'producto_id' => $producto->id, 'proveedor_id' => $proveedor->id, 'numero_lote' => "TEST-$indice",
                'cantidad' => $cantidad, 'precio_total' => $valor, 'fecha_adquisicion' => $fecha,
            ])->assertCreated();
        }
        $aplicaciones = [];
        foreach ($litros as $agua) {
            $aplicaciones[] = $this->postJson('/api/v2/aplicaciones', [
                'tratamiento_id' => $version['id'], 'fecha_realizacion' => $fecha, 'version_id' => $version['receta']['id'],
                'parcelas' => [['parcela_id' => $parcela->id, 'cobertura' => 'completa',
                    'sectores_ids' => [$sector->id], 'litros_agua' => $agua]],
            ])->assertCreated()->json('data.id');
        }

        return [$admin, $producto->id, $aplicaciones];
    }

    public function test_two_retries_with_the_same_key_share_one_inventory_receipt(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $datos = [
            'producto_id' => $producto->id, 'proveedor_id' => $this->provider('IDEMP-477')->id,
            'numero_lote' => 'IDEMP', 'cantidad' => '3', 'precio_total' => '5', 'fecha_adquisicion' => now('Europe/Madrid')->toDateString(),
        ];
        $clave = (string) Str::uuid();
        $peticion = ['POST', '/api/v2/inventario/adquisiciones', $datos, $clave];
        $respuestas = $this->runConcurrently($admin, 'productos', $producto->id, [$peticion, $peticion], 'idempotencia_recepciones');
        $this->assertEstados([201, 201], $respuestas);
        $this->assertSame($respuestas[0]['body'], $respuestas[1]['body']);
        $this->assertSame(1, DB::table('idempotencia_recepciones')->where('actor_id', $admin->id)->count());
        $this->assertSame(1, DB::table('partidas_inventario')->where('producto_id', $producto->id)->count());
        $this->assertSame(1, DB::table('movimientos_inventario')->where('producto_id', $producto->id)->count());
    }

    public function test_concurrent_expiry_corrections_allow_only_one_version(): void
    {
        [$admin, $producto] = $this->inventarioAplicaciones([['2', '4']], []);
        $lote = DB::table('lotes_inventario')->where('producto_id', $producto)->value('id');
        $uri = "/api/v2/inventario/lotes/$lote/caducidad";
        $respuestas = $this->runConcurrently($admin, 'productos', $producto, [
            ['PATCH', $uri, ['caduca_el' => '2025-01-01', 'caducidad_version' => 0, 'motivo' => 'Primera']],
            ['PATCH', $uri, ['caduca_el' => '2025-02-01', 'caducidad_version' => 0, 'motivo' => 'Segunda']],
        ]);
        $this->assertEstados([200, 409], $respuestas);
        $this->assertSame(1, DB::table('rectificaciones_caducidad')->where('lote_id', $lote)->count());
        $this->assertSame(1, DB::table('movimientos_inventario')->where('producto_id', $producto)->count());
    }

    public function test_unit_changes_and_receipts_serialize_on_the_product(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'presentacion' => null, 'estado' => true]);
        $respuestas = $this->runConcurrently($admin, 'productos', $producto->id, [
            ['PATCH', "/api/v2/inventario/productos/{$producto->id}/unidad-base", ['unidad_base' => 'kg']],
            ['POST', '/api/v2/inventario/adquisiciones', [
                'producto_id' => $producto->id, 'proveedor_id' => $this->provider('UNIT-477')->id,
                'numero_lote' => 'UNIT', 'cantidad' => '2', 'precio_total' => '3', 'fecha_adquisicion' => now('Europe/Madrid')->toDateString(),
            ]],
        ]);
        $this->assertSame(201, $respuestas[1]['status']);
        $this->assertContains($respuestas[0]['status'], [200, 409]);
        $this->assertSame($respuestas[0]['status'] === 200 ? 'kg' : 'l', $producto->refresh()->unidad_base?->value);
        $this->actingAs($admin, 'api')->patchJson("/api/v2/inventario/productos/{$producto->id}/unidad-base", [
            'unidad_base' => $producto->unidad_base?->value === 'l' ? 'kg' : 'l',
        ])->assertConflict()->assertJsonPath('code', 'UNIDAD_BASE_EN_USO');
    }

    public function test_incompatible_presentation_and_unit_writes_cannot_both_commit(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        foreach (['l', null] as $inicial) {
            $producto = Producto::factory()->create(['unidad_base' => $inicial, 'presentacion' => null, 'uso' => null]);
            $respuestas = $this->runConcurrently($admin, 'productos', $producto->id, [
                ['PUT', "/api/productos/{$producto->id}", [
                    'nombre' => $producto->nombre, 'sustancia_activa' => 'Prueba', 'precio' => '10',
                    'presentacion' => 'liquido', 'uso' => 'Edición',
                ]],
                ['PATCH', "/api/v2/inventario/productos/{$producto->id}/unidad-base", ['unidad_base' => 'kg']],
            ]);
            $this->assertEstados([200, 422], $respuestas);
            $editado = $respuestas[0]['status'] === 200;
            $this->assertArrayHasKey($editado ? 'unidad_base' : 'presentacion', $respuestas[$editado ? 1 : 0]['body']['errors']);
            $this->assertDatabaseHas('productos', [
                'id' => $producto->id, 'unidad_base' => $editado ? $inicial : 'kg',
                'presentacion' => $editado ? 'liquido' : null, 'uso' => $editado ? 'Edición' : null,
            ]);
        }
    }

    public function test_variety_writes_observe_links_committed_while_waiting(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cultivo = Cultivo::factory()->create();
        $tipo = Tipo::factory()->create();
        $ruta = "/api/cultivos/{$cultivo->id}";
        $tratamiento = Tratamiento::create(['tipo_id' => $cultivo->tipo_id, 'descripcion' => 'Concurrente', 'estado' => 1]);
        $resultados = $this->runConcurrently($admin, 'cultivos', $cultivo->id, [
            ['PUT', $ruta, ['nombre' => 'No guardar', 'tipo_id' => $tipo->id]],
            ['DELETE', $ruta, []],
        ], beforeRelease: fn () => $tratamiento->cultivos()->attach($cultivo));
        $this->assertEstados([409, 409], $resultados);
        foreach ($resultados as $resultado) {
            $this->assertSame('CULTIVO_VINCULADO_A_TRATAMIENTO', $resultado['body']['code']);
        }
        $this->assertDatabaseHas('cultivos', $cultivo->only('id', 'nombre', 'tipo_id'));
        $this->assertDatabaseHas('cultivo_tratamiento', ['cultivo_id' => $cultivo->id, 'tratamiento_id' => $tratamiento->id]);
    }

    public function test_type_delete_waits_for_varieties_and_cannot_cascade_a_new_link(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cultivo = Cultivo::factory()->create();
        $hermano = Cultivo::factory()->create(['tipo_id' => $cultivo->tipo_id]);
        $tratamiento = Tratamiento::create(['tipo_id' => $cultivo->tipo_id, 'descripcion' => 'Histórico', 'estado' => 2]);
        $respuestas = $this->runConcurrently($admin, 'cultivos', $cultivo->id, [
            ['DELETE', "/api/tipos/{$cultivo->tipo_id}", []],
        ], beforeRelease: fn () => $tratamiento->cultivos()->attach($cultivo));
        $this->assertEstados([409], $respuestas);
        $this->assertSame('CULTIVO_VINCULADO_A_TRATAMIENTO', $respuestas[0]['body']['code']);
        $this->assertModelExists($hermano);
        $this->assertDatabaseHas('cultivo_tratamiento', ['cultivo_id' => $cultivo->id, 'tratamiento_id' => $tratamiento->id]);
    }

    public function test_treatment_creation_serializes_with_type_change_and_delete_without_partial_writes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $producto = Producto::factory()->create(['estado' => true, 'unidad_base' => 'l']);
        $tipo = Tipo::factory()->create();
        foreach (['PUT', 'DELETE'] as $metodo) {
            $cultivo = Cultivo::factory()->create();
            $otro = Cultivo::factory()->create(['tipo_id' => $cultivo->tipo_id]);
            $alta = ['tipo_id' => $cultivo->tipo_id, 'descripcion' => 'Alta simultánea', 'cultivos' => [$cultivo->id, $otro->id],
                'productos' => [['producto_id' => $producto->id, 'dosis_por_litro' => '1.000001']]];
            $cambio = ['nombre' => 'Otro tipo', 'tipo_id' => $tipo->id];
            [$creacion, $edicion] = $this->runConcurrently($admin, 'cultivos', $cultivo->id, [
                ['POST', '/api/v2/tratamientos', $alta],
                [$metodo, "/api/cultivos/{$cultivo->id}", $metodo === 'PUT' ? $cambio : []],
            ]);
            if ($creacion['status'] === 201) {
                $this->assertSame(409, $edicion['status']);
                $this->assertSame('CULTIVO_VINCULADO_A_TRATAMIENTO', $edicion['body']['code']);
                $this->assertDatabaseHas('cultivos', $cultivo->only('id', 'nombre', 'tipo_id'));
                $tratamiento = Tratamiento::findOrFail($creacion['body']['data']['id']);
                $this->assertEqualsCanonicalizing($alta['cultivos'], $tratamiento->cultivos()->pluck('cultivos.id')->all());
                $this->assertSame(1, $tratamiento->versionesInventario()->count());
            } else {
                $this->assertSame(422, $creacion['status']);
                $this->assertSame(200, $edicion['status']);
                $this->assertDatabaseMissing('tratamientos', ['tipo_id' => $cultivo->tipo_id]);
                $this->assertFalse($otro->tratamientos()->exists());
                if ($metodo === 'PUT') {
                    $this->assertDatabaseHas('cultivos', ['id' => $cultivo->id] + $cambio);
                } else {
                    $this->assertModelMissing($cultivo);
                }
            }
        }
    }

    public function test_delete_observes_a_reference_committed_while_waiting_for_the_product(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $producto = Producto::factory()->create(['unidad_base' => 'kg', 'presentacion' => 'grano']);
        $ruta = "/api/productos/{$producto->id}";
        $respuestas = $this->runConcurrently($admin, 'productos', $producto->id, [
            ['DELETE', $ruta, []],
        ], beforeRelease: function () use ($producto) {
            $producto->lotesInventario()->create(['numero_fabricacion' => 'ALTA-CONCURRENTE']);
        });
        $this->assertEstados([409], $respuestas);
        $this->assertSame('PRODUCTO_REFERENCIADO', $respuestas[0]['body']['code']);
        $this->assertModelExists($producto);
        $this->assertDatabaseHas('lotes_inventario', ['producto_id' => $producto->id, 'numero_fabricacion' => 'ALTA-CONCURRENTE']);
    }

    public function test_delete_only_removes_unreferenced_products_and_preserves_recipe_history(): void
    {
        $this->actingAs($admin = User::factory()->create(['role' => 'admin']), 'api');
        $libre = Producto::factory()->create();
        $this->deleteJson("/api/productos/{$libre->id}")->assertOk();
        $this->assertModelMissing($libre);
        $this->deleteJson("/api/productos/{$libre->id}")->assertNotFound();

        $producto = Producto::factory()->create(['unidad_base' => 'l', 'presentacion' => 'liquido']);
        $version = TratamientoVersion::factory()->create(['actor_id' => $admin->id]);
        $version->productos()->create([
            'producto_id' => $producto->id, 'nombre_producto' => $producto->nombre,
            'unidad_base' => 'l', 'dosis_por_litro' => '1.000000',
        ]);
        $this->deleteJson("/api/productos/{$producto->id}")->assertConflict()->assertExactJson([
            'code' => 'PRODUCTO_REFERENCIADO',
            'message' => 'No se puede eliminar el producto porque está vinculado al inventario o a una receta.',
        ]);
        $this->assertModelExists($producto);
        $this->assertDatabaseHas('tratamiento_version_productos', ['producto_id' => $producto->id, 'version_id' => $version->id]);
    }

    public function test_two_administrators_cannot_deactivate_each_other_concurrently(): void
    {
        User::where('role', 'admin')->update(['activo' => false]);
        [$primero, $segundo] = User::factory()->count(2)->create(['role' => 'admin']);
        $datos = fn (User $cuenta) => ['name' => $cuenta->name, 'email' => $cuenta->email, 'role' => 'admin', 'activo' => false];
        $respuestas = $this->runConcurrently($primero, 'users', $primero->id, [
            ['PUT', "/api/usuarios/{$segundo->id}", $datos($segundo), null, $primero],
            ['PUT', "/api/usuarios/{$primero->id}", $datos($primero), null, $segundo],
        ]);
        $this->assertEstados([200, 403], $respuestas);
        $this->assertSame(1, User::where('role', 'admin')->where('activo', true)->count());
    }

    private function runConcurrently(User $actor, string $table, int $id, array $requests,
        ?string $otraTabla = null, ?callable $beforeRelease = null): array
    {
        $guard = auth('api');
        $this->assertInstanceOf(JWTGuard::class, $guard);
        // Los procesos validan JWT reales con su propio reloj. La emisión queda fuera del borde de arranque.
        $emitido = now('UTC')->subSeconds(3)->timestamp;
        $guard->claims(['iat' => $emitido, 'nbf' => $emitido]);
        $tokens = array_map(fn ($peticion) => $guard->login($peticion[4] ?? $actor), $requests);
        $processes = [];

        try {
            DB::transaction(function () use ($tokens, $table, $id, $requests, $otraTabla, $beforeRelease, &$processes): void {
                DB::table($table)->where('id', $id)->lockForUpdate()->first();
                foreach ($requests as $indice => $peticion) {
                    [$method, $uri, $data] = $peticion;
                    $process = new Process([
                        PHP_BINARY, __DIR__.'/mysql-request-worker.php', $method, $uri,
                        json_encode($data, JSON_THROW_ON_ERROR),
                    ], env: ['INTEGRITY_TEST_JWT' => $tokens[$indice],
                        'INTEGRITY_TEST_IDEMPOTENCY' => $peticion[3] ?? (string) Str::uuid()], timeout: 20);
                    $processes[] = $process;
                    $process->start();
                }

                $deadline = microtime(true) + 10;
                do {
                    $waiters = DB::selectOne(
                        'SELECT COUNT(DISTINCT waits.REQUESTING_THREAD_ID) AS waiting
                         FROM performance_schema.data_lock_waits AS waits
                         JOIN performance_schema.data_locks AS locks
                           ON waits.REQUESTING_ENGINE_LOCK_ID = locks.ENGINE_LOCK_ID AND waits.ENGINE = locks.ENGINE
                         WHERE locks.OBJECT_SCHEMA = DATABASE() AND locks.OBJECT_NAME IN (?, ?) AND locks.LOCK_TYPE = ?',
                        [$table, $otraTabla ?? $table, 'RECORD']
                    );
                    if ((int) $waiters->waiting === count($requests)) {
                        if ($beforeRelease !== null) {
                            $beforeRelease();
                        }

                        return;
                    }
                    foreach ($processes as $process) {
                        if (! $process->isRunning()) {
                            $this->fail($process->getErrorOutput().$process->getOutput());
                        }
                    }
                    usleep(50_000);
                } while (microtime(true) < $deadline);

                $this->fail("InnoDB no registró todos los bloqueos esperados en {$table}.");
            });

            return array_map(function (Process $process): array {
                $this->assertSame(0, $process->wait(), $process->getErrorOutput());

                return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }, $processes);
        } finally {
            foreach ($processes as $process) {
                $process->stop(0);
            }
        }
    }

    private function provider(string $nif): Proveedor
    {
        return Proveedor::create([
            'nombre' => "Proveedor {$nif}", 'nif' => $nif, 'direccion' => 'Calle Prueba',
            'telefono' => '000000000', 'email' => 'proveedor@example.test', 'contacto' => 'Prueba',
        ]);
    }
}
