<?php

namespace Tests\Feature;

use App\Models\AplicacionInventarioConsumo;
use App\Models\Cultivo;
use App\Models\MovimientoInventario;
use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Sector;
use App\Models\Tipo;
use App\Models\Tratamiento;
use App\Models\TratamientoVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\TestCase;

class InventoryApplicationsTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v2';

    public function test_variety_links_survive_unplanting_renaming_and_finalization(): void
    {
        [$admin, $worker, $input] = $this->fixtures();
        $cultivo = Cultivo::factory()->create(['tipo_id' => $input['tipo_id']]);
        $input['cultivos'][] = $cultivo->id;
        $ruta = "/api/cultivos/{$cultivo->id}";
        $cambio = ['nombre' => 'Cambio parcial', 'tipo_id' => Tipo::factory()->create()->id];
        $this->actingAs($admin, 'api');
        $id = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data.id');
        $sector = Parcela::factory()->create()->sectors()->create(['numero_sector' => 1]);
        $this->postJson("/api/cultivos/plantar/{$cultivo->id}", ['sector_id' => $sector->id])->assertOk();
        $this->putJson($ruta, $cambio)->assertForbidden();
        $this->deleteJson($ruta)->assertConflict()->assertJsonPath('code', 'CULTIVO_PLANTADO')
            ->assertJsonPath('message', 'La variedad está plantada y vinculada a un tratamiento. Aunque la desplantes, no podrás eliminarla.');
        $this->postJson("/api/sectores/{$sector->id}/desplantar")->assertOk();

        foreach (['Activa', 'Finalizada'] as $nombre) {
            if ($nombre === 'Finalizada') {
                $this->travel(1)->second();
                $this->postJson(self::API."/tratamientos/$id/finalizar")->assertOk()->assertJsonPath('data.estado', 2);
            }
            $this->actingAs($worker, 'api');
            $this->putJson($ruta, $cambio)->assertForbidden();
            $this->deleteJson($ruta)->assertForbidden();
            $this->deleteJson('/api/tipos/'.$cultivo->tipo_id)->assertForbidden();
            $this->actingAs($admin, 'api');
            $this->putJson($ruta, $cambio)->assertConflict()->assertJsonPath('code', 'CULTIVO_VINCULADO_A_TRATAMIENTO');
            $this->deleteJson($ruta)->assertConflict()->assertJsonPath('code', 'CULTIVO_VINCULADO_A_TRATAMIENTO');
            $this->deleteJson('/api/tipos/'.$cultivo->tipo_id)->assertConflict()->assertJsonPath('code', 'CULTIVO_VINCULADO_A_TRATAMIENTO');
            $this->assertDatabaseHas('cultivos', $cultivo->only('id', 'nombre', 'tipo_id'));
            $datos = ['nombre' => $nombre, 'tipo_id' => (string) $cultivo->tipo_id];
            $this->putJson($ruta, $datos)->assertOk()->assertJsonPath('data.nombre', $nombre);
            $this->putJson($ruta, $datos)->assertOk()->assertJsonPath('status', 'info');
            $cultivo->refresh();
            $this->getJson(self::API."/tratamientos/$id")->assertOk()->assertJsonCount(2, 'data.cultivos')
                ->assertJsonFragment(['id' => $cultivo->id, 'nombre' => $nombre]);
        }

        $segundo = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data.id');
        $this->deleteJson($ruta)->assertConflict();
        $this->assertEqualsCanonicalizing([$id, $segundo], $cultivo->tratamientos()->pluck('tratamientos.id')->all());
    }

    public function test_only_unreferenced_varieties_can_change_type_or_be_removed(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $libre = Cultivo::factory()->create();
        $otro = Tipo::factory()->create();
        $ruta = "/api/cultivos/{$libre->id}";
        $this->putJson($ruta, ['nombre' => 'Libre', 'tipo_id' => $otro->id])->assertOk()
            ->assertJsonPath('data.tipo_id', $otro->id)->assertJsonPath('data.nombre', 'Libre');
        $this->deleteJson($ruta)->assertOk();
        $this->assertModelMissing($libre);
        $this->deleteJson('/api/tipos/'.$otro->id)->assertOk();

        // Vínculo legado con tipos distintos y sin versiones de receta.
        $vinculada = Cultivo::factory()->create();
        $tratamiento = Tratamiento::create(['tipo_id' => $libre->tipo_id, 'descripcion' => 'Legado', 'estado' => 0]);
        $tratamiento->cultivos()->attach($vinculada);
        $this->deleteJson('/api/tipos/'.$vinculada->tipo_id)->assertConflict();
        $this->deleteJson('/api/tipos/'.$tratamiento->tipo_id)->assertConflict();
        $this->deleteJson('/api/cultivos/'.$vinculada->id)->assertConflict();
        $this->assertDatabaseHas('cultivo_tratamiento', ['cultivo_id' => $vinculada->id, 'tratamiento_id' => $tratamiento->id]);
    }

    public function test_registration_copies_each_variety_and_rejects_inactive_or_incompatible_territory(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $this->travelTo(CarbonImmutable::parse('2025-08-03T10:00:00+02:00'));
        $this->actingAs($admin, 'api');
        $tratamiento = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data.id');
        $this->travelTo(CarbonImmutable::parse('2025-08-03T11:00:00+02:00'));
        $this->actingAs($worker, 'api');
        $datos = ['tratamiento_id' => $tratamiento, 'fecha_realizacion' => '2025-08-03',
            'realizada_en' => '2025-08-03T10:30:00+02:00', 'parcelas' => $parcelas];
        $previa = $this->postJson(self::API.'/aplicaciones/previsualizar', $datos)->assertOk()->json('data');
        $this->assertCount(2, $previa['parcelas']);
        $this->assertCount(2, $previa['parcelas'][0]['variedades_por_sector']);
        $this->assertSame($input['cultivos'][0], $previa['parcelas'][0]['variedades_por_sector'][0]['cultivo_id']);

        $sector = Sector::findOrFail($parcelas[0]['sectores_ids'][0]);
        DB::table('sectors')->where('id', $sector->id)->update(['activo' => false]);
        $this->postJson(self::API.'/aplicaciones', $datos)->assertUnprocessable()
            ->assertJsonValidationErrors('parcelas.0.sectores_ids');
        DB::table('sectors')->where('id', $sector->id)->update(['activo' => true]);
        $plot = Parcela::findOrFail($parcelas[1]['parcela_id']);
        DB::table('parcelas')->where('id', $plot->id)->update(['activo' => false]);
        $this->postJson(self::API.'/aplicaciones', $datos)->assertUnprocessable()
            ->assertJsonValidationErrors('parcelas.1.parcela_id');
        $this->getJson(self::API."/tratamientos/$tratamiento/parcelas-elegibles?fecha_realizacion=2025-08-03&realizada_en=2025-08-03T10:30:00%2B02:00")
            ->assertOk()->assertJsonPath('pagination.total', 1);
        DB::table('parcelas')->where('id', $plot->id)->update(['activo' => true]);

        $incompatible = Cultivo::factory()->create(['tipo_id' => $input['tipo_id']]);
        $sector->cultivos()->detach();
        $sector->cultivos()->attach($incompatible);
        $this->postJson(self::API.'/aplicaciones', $datos)->assertUnprocessable()
            ->assertJsonValidationErrors('parcelas.0.sectores_ids');
        $sector->cultivos()->detach();
        $otroTipo = Tipo::factory()->create();
        $tipoIncompatible = Cultivo::factory()->create(['tipo_id' => $otroTipo->id]);
        DB::table('cultivo_tratamiento')->insert([
            'tratamiento_id' => $tratamiento, 'cultivo_id' => $tipoIncompatible->id,
        ]);
        $sector->cultivos()->attach($tipoIncompatible);
        $this->postJson(self::API.'/aplicaciones', $datos)->assertUnprocessable()
            ->assertJsonValidationErrors('parcelas.0.sectores_ids');
        $sector->cultivos()->detach();
        $sector->cultivos()->attach($input['cultivos'][0]);

        $guardada = $this->postJson(self::API.'/aplicaciones', $datos)->assertCreated()->json('data');
        $this->assertSame($previa['parcelas'][0]['variedades_por_sector'], $guardada['parcelas'][0]['variedades_por_sector']);
        $this->assertSame($previa['parcelas'][1]['variedades_por_sector'], $guardada['parcelas'][1]['variedades_por_sector']);
        $nombre = $guardada['parcelas'][0]['variedades_por_sector'][0]['nombre'];
        $consumos = DB::table('aplicacion_inventario_consumos')->where('aplicacion_id', $guardada['id'])->orderBy('id')->get()->toArray();
        $movimientos = DB::table('movimientos_inventario')->count();
        $this->actingAs($admin, 'api');
        $this->postJson('/api/sectores/'.$sector->id.'/desplantar')->assertOk();
        $nuevoCultivo = Cultivo::factory()->create(['tipo_id' => $input['tipo_id']]);
        $this->postJson('/api/cultivos/plantar/'.$nuevoCultivo->id, ['sector_id' => $sector->id])->assertOk();
        Cultivo::whereKey($input['cultivos'][0])->update(['nombre' => 'Variedad renombrada']);
        $this->actingAs($worker, 'api');
        $this->getJson(self::API.'/aplicaciones/'.$guardada['id'])->assertOk()
            ->assertJsonPath('data.parcelas.0.variedades_por_sector.0.nombre', $nombre);
        $this->assertEquals($consumos, DB::table('aplicacion_inventario_consumos')->where('aplicacion_id', $guardada['id'])->orderBy('id')->get()->toArray());
        $this->assertSame($movimientos, DB::table('movimientos_inventario')->count());
        $this->assertDatabaseCount('aplicaciones_inventario', 1);
    }

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::connection();
        $sqlite = $db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:';
        $mysql = $db->getDriverName() === 'mysql' && $db->getConfig('host') === 'fitosanitarios-43-db'
            && $db->getDatabaseName() === 'fitosanitarios_43_test';
        if (! app()->environment('testing') || (! $sqlite && ! $mysql)) {
            throw new LogicException('La suite de tratamientos requiere una base descartable.');
        }
    }

    public function test_admin_versions_active_recipe_only_when_it_changes_and_legacy_cannot_edit_it(): void
    {
        [$admin, $worker, $input] = $this->fixtures();
        $this->actingAs($worker, 'api');
        $this->postJson(self::API.'/tratamientos', $input)->assertForbidden();
        $this->actingAs($admin, 'api');
        $invalid = $input;
        $invalid['productos'][0]['unidad_dosis'] = 'g/L';
        $this->postJson(self::API.'/tratamientos', $invalid)->assertUnprocessable()
            ->assertJsonValidationErrors('productos.0.unidad_dosis');
        $this->assertDatabaseCount('tratamientos', 0);

        $tratamiento = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data');
        $ruta = self::API.'/tratamientos/'.$tratamiento['id'];
        $version = $tratamiento['receta']['id'];
        $this->patchJson($ruta, ['descripcion' => 'Cambio secundario'])->assertOk()->assertJsonPath('data.receta.id', $version);
        $this->assertDatabaseHas('tratamiento_inventario_cambios', ['actor_id' => $admin->id, 'descripcion_nueva' => 'Cambio secundario']);
        $this->putJson("$ruta/receta", ['version_esperada' => $version, 'productos' => array_reverse($input['productos'])])
            ->assertOk()->assertJsonPath('data.id', $version);
        $receta = $input['productos'];
        $receta[0]['dosis_por_litro'] = '2.5';
        $this->putJson("$ruta/receta", ['version_esperada' => $version, 'productos' => $receta])
            ->assertCreated()->assertJsonPath('data.numero', 2);
        $this->putJson("$ruta/receta", ['version_esperada' => $version, 'productos' => $receta])->assertConflict();
        $this->getJson("$ruta/versiones")->assertOk()->assertJsonPath('pagination.total', 2);
        $this->getJson('/api/tratamientos/'.$tratamiento['id'])->assertNotFound();
        $this->getJson('/api/tratamientos')->assertNotFound();
        $this->assertDatabaseCount('tratamiento_versiones', 2);
        $tercero = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        try {
            TratamientoVersion::findOrFail($version)->productos()->create([
                'producto_id' => $tercero->id, 'nombre_producto' => $tercero->nombre,
                'unidad_base' => 'l', 'dosis_por_litro' => '1.000000',
            ]);
            $this->fail('Se añadió un producto a una receta histórica.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('tratamiento_version_productos', ['version_id' => $version, 'producto_id' => $tercero->id]);
        }
        $this->expectException(QueryException::class);
        TratamientoVersion::findOrFail($version)->productos()->firstOrFail()->update(['dosis_por_litro' => '99.000000']);
    }

    public function test_historical_and_ambiguous_dates_require_valid_explicit_versions_and_keep_snapshots(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $this->actingAs($admin, 'api');
        $this->travelTo(CarbonImmutable::parse('2025-08-03 08:00:00', 'Europe/Madrid'));
        $tratamiento = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data');
        $first = $tratamiento['receta']['id'];
        $payload = ['tratamiento_id' => $tratamiento['id'], 'fecha_realizacion' => '2025-08-03', 'parcelas' => $parcelas];
        $this->travelTo(CarbonImmutable::parse('2025-08-03 10:00:00', 'Europe/Madrid'));
        $this->actingAs($worker, 'api');
        $guardada = $this->postJson(self::API.'/aplicaciones', $payload + ['realizada_en' => '2025-08-03T09:00:00+02:00'])
            ->assertCreated()->assertJsonPath('data.litros_totales', '1125.125000')
            ->assertJsonPath('data.parcelas.0.consumos.0.cantidad', '1.000125')
            ->assertJsonPath('data.productos.1.cantidad_total', '2.250250')->json('data');
        $this->travelTo(CarbonImmutable::parse('2025-08-03 16:00:00', 'Europe/Madrid'));
        $this->actingAs($admin, 'api');
        $newRecipe = $input['productos'];
        $newRecipe[0]['dosis_por_litro'] = '4';
        $second = $this->putJson(self::API.'/tratamientos/'.$tratamiento['id'].'/receta', [
            'version_esperada' => $first, 'productos' => $newRecipe,
        ])->assertCreated()->json('data.id');
        $this->travelBack();
        $this->actingAs($worker, 'api');
        $this->postJson(self::API.'/aplicaciones', $payload)->assertConflict()
            ->assertJsonPath('code', 'RECETA_AMBIGUA')->assertJsonPath('versiones_validas.1.id', $second);
        $this->postJson(self::API.'/aplicaciones', $payload + ['version_id' => $second])->assertCreated()
            ->assertJsonPath('data.productos.0.cantidad_total', '4.500500');
        $this->postJson(self::API.'/aplicaciones', $payload + [
            'version_id' => $second, 'realizada_en' => '2025-08-03T09:00:00+02:00',
        ])->assertUnprocessable()->assertJsonValidationErrors('version_id');
        $this->postJson(self::API.'/aplicaciones', array_replace($payload, ['fecha_realizacion' => '2025-08-02', 'version_id' => $first]))
            ->assertUnprocessable()->assertJsonValidationErrors('version_id');
        $this->getJson(self::API.'/aplicaciones/'.$guardada['id'])->assertOk()
            ->assertJsonPath('data.version_id', $first)->assertJsonPath('data.productos.0.cantidad_total', '1.125125');
        $this->assertDatabaseCount('movimientos_inventario', 0);
        $this->assertDatabaseCount('partidas_inventario', 0);
    }

    public function test_recipe_matches_the_civil_day_across_midnight_and_the_repeated_hour(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $this->actingAs($admin, 'api');
        $this->travelTo(CarbonImmutable::parse('2025-10-25T23:59:00+02:00'));
        $tratamiento = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data');
        $primera = $tratamiento['receta']['id'];
        $this->travelTo(CarbonImmutable::parse('2025-10-26T02:15:00+01:00'));
        $receta = $input['productos'];
        $receta[0]['dosis_por_litro'] = '4';
        $segunda = $this->putJson(self::API.'/tratamientos/'.$tratamiento['id'].'/receta', [
            'version_esperada' => $primera, 'productos' => $receta,
        ])->assertCreated()->json('data.id');

        $this->travelTo(CarbonImmutable::parse('2025-10-26T03:00:00+01:00'));
        $this->actingAs($worker, 'api');
        $datos = ['tratamiento_id' => $tratamiento['id'], 'fecha_realizacion' => '2025-10-26', 'parcelas' => $parcelas];
        $this->postJson(self::API.'/aplicaciones', $datos + ['realizada_en' => '2025-10-26T00:00:00+02:00'])
            ->assertCreated()->assertJsonPath('data.version_id', $primera);
        $this->postJson(self::API.'/aplicaciones', $datos + ['realizada_en' => '2025-10-26T02:30:00+02:00'])
            ->assertCreated()->assertJsonPath('data.version_id', $primera);
        $this->postJson(self::API.'/aplicaciones', $datos + ['realizada_en' => '2025-10-26T02:30:00+01:00'])
            ->assertCreated()->assertJsonPath('data.version_id', $segunda);
        $this->postJson(self::API.'/aplicaciones', $datos + ['realizada_en' => '2025-10-25T23:59:30+02:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('realizada_en');
    }

    public function test_application_validates_territory_and_demand_rejects_without_touching_stock(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $this->travelTo(CarbonImmutable::parse('2025-08-02 08:00:00', 'Europe/Madrid'));
        $this->actingAs($admin, 'api');
        $tratamiento = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data.id');
        $this->travelBack();
        $this->actingAs($worker, 'api');
        $payload = ['tratamiento_id' => $tratamiento, 'fecha_realizacion' => '2025-08-03', 'parcelas' => $parcelas, 'observaciones' => 'Observación sintética'];
        $uri = self::API.'/aplicaciones';
        $this->postJson($uri, array_replace($payload, ['fecha_realizacion' => '2099-12-31']))->assertUnprocessable()
            ->assertJsonValidationErrors('fecha_realizacion');
        $this->postJson($uri, $payload + ['productos' => [['dosis_por_litro' => '7']]])->assertUnprocessable()
            ->assertJsonValidationErrors('productos');
        $incorrecta = $payload;
        $ajeno = Parcela::factory()->create()->sectors()->create(['numero_sector' => 1]);
        $incorrecta['parcelas'][1]['sectores_ids'] = [$ajeno->id];
        $this->postJson($uri, $incorrecta)->assertUnprocessable()->assertJsonValidationErrors('parcelas.1.sectores_ids');
        $this->assertDatabaseCount('aplicaciones_inventario', 0);

        $id = $this->postJson($uri, $payload)->assertCreated()->assertJsonPath('data.observaciones', 'Observación sintética')
            ->assertJsonPath('data.aprobada_en', null)->assertJsonPath('data.anulada_en', null)->json('data.id');
        $inventario = self::API.'/inventario?producto_id='.$input['productos'][0]['producto_id'];
        $this->getJson($inventario)->assertOk()->assertJsonPath('data.0.stock_fisico', '0.000000')
            ->assertJsonPath('data.0.consumo_pendiente', '1.125125')->assertJsonPath('data.0.stock_tras_aprobacion', '-1.125125')
            ->assertJsonPath('data.0.estado_inventario', 'deficit_proyectado')->assertJsonMissingPath('data.0.valoraciones');
        $this->postJson("$uri/$id/rechazar")->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        $this->getJson("$uri/$id")->assertForbidden();
        $this->getJson($uri)->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($admin, 'api');
        $this->postJson('/api/parcelas/'.$parcelas[0]['parcela_id'].'/desactivar', ['motivo' => 'Descanso posterior'])
            ->assertOk();
        $this->postJson("$uri/$id/rechazar", ['motivo' => 'Error de registro'])->assertOk()->assertJsonPath('data.estado', 'rechazada')
            ->assertJsonPath('data.rechazada_por', $admin->id);
        $this->postJson("$uri/$id/rechazar")->assertConflict();
        $this->getJson($inventario)->assertOk()->assertJsonPath('data.0.consumo_pendiente', '0.000000')
            ->assertJsonPath('data.0.stock_tras_aprobacion', '0.000000');
        $this->assertDatabaseCount('movimientos_inventario', 0);
    }

    public function test_failure_writing_a_later_plot_rolls_back_the_application_and_its_lines(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $this->actingAs($admin, 'api');
        $tratamiento = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data');
        $this->actingAs($worker, 'api');
        $lineas = 0;
        AplicacionInventarioConsumo::creating(function () use (&$lineas): void {
            if (++$lineas === 3) {
                throw new RuntimeException('Fallo de prueba al guardar el consumo.');
            }
        });
        $this->postJson(self::API.'/aplicaciones', [
            'tratamiento_id' => $tratamiento['id'], 'fecha_realizacion' => now('Europe/Madrid')->toDateString(),
            'version_id' => $tratamiento['receta']['id'], 'parcelas' => $parcelas,
        ])->assertServerError();
        foreach (['aplicaciones_inventario', 'aplicacion_inventario_parcelas', 'aplicacion_inventario_sectores',
            'aplicacion_inventario_productos', 'aplicacion_inventario_consumos', 'movimientos_inventario'] as $tabla) {
            $this->assertDatabaseCount($tabla, 0);
        }
    }

    public function test_equal_decimal_stock_and_demand_is_not_a_deficit(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $this->actingAs($admin, 'api');
        $tratamiento = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data');
        $proveedor = Proveedor::create([
            'nombre' => 'Proveedor sintético', 'nif' => 'SINTETICO-01', 'direccion' => 'Prueba',
            'telefono' => '000000000', 'email' => 'proveedor@example.test', 'contacto' => 'Prueba',
        ]);
        $producto = $input['productos'][0]['producto_id'];
        $fecha = now('Europe/Madrid')->toDateString();
        $this->recibirInventario([
            'producto_id' => $producto, 'proveedor_id' => $proveedor->id, 'numero_lote' => 'FRACCIONES',
            'cantidad' => '0.300000', 'precio_total' => '1.00', 'fecha_adquisicion' => $fecha,
        ])->assertCreated();
        $this->actingAs($worker, 'api');
        $parcelas[0]['litros_agua'] = '100.000000';
        foreach (range(1, 3) as $ignored) {
            $this->postJson(self::API.'/aplicaciones', [
                'tratamiento_id' => $tratamiento['id'], 'fecha_realizacion' => $fecha,
                'version_id' => $tratamiento['receta']['id'], 'parcelas' => [$parcelas[0]],
            ])->assertCreated();
        }

        $this->getJson(self::API."/inventario?producto_id=$producto")->assertOk()
            ->assertJsonPath('data.0.consumo_pendiente', '0.300000')
            ->assertJsonPath('data.0.stock_tras_aprobacion', '0.000000')->assertJsonPath('data.0.estado_inventario', 'sin_minimo');
        $this->assertDatabaseCount('movimientos_inventario', 1);
    }

    public function test_fifo_approves_all_plots_at_exact_cost_and_reinstates_original_quantities_and_value(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $parcelas[0]['litros_agua'] = $parcelas[1]['litros_agua'] = '1000';
        $uri = $this->pendiente($admin, $worker, $input, $parcelas);
        $liquido = $input['productos'][0]['producto_id'];
        $solido = $input['productos'][1]['producto_id'];
        $this->getJson("$uri/propuesta-consumo")->assertForbidden();
        $this->postJson("$uri/aprobar", ['modo' => 'fifo'])->assertForbidden();
        $this->postJson("$uri/anular", [])->assertForbidden();
        $this->actingAs($admin, 'api');
        $this->postJson('/api/parcelas/'.$parcelas[0]['parcela_id'].'/desactivar', ['motivo' => 'Descanso de parcela'])
            ->assertOk();
        $this->postJson('/api/sectores/'.$parcelas[1]['sectores_ids'][0].'/desactivar', ['motivo' => 'Descanso de sector'])
            ->assertOk();
        $vencido = $this->recepcion($liquido, 'VENCIDO', '1', '99', caducidad: now('Europe/Madrid')->subDay()->toDateString());
        $primera = $this->recepcion($liquido, 'LOTE A', '0.500000', '1');
        $segunda = $this->recepcion($liquido, 'LOTE A', '3', '0.02');
        $this->recepcion($solido, 'SÓLIDO', '4', '14');
        $this->getJson(self::API."/inventario?producto_id=$liquido")->assertOk()
            ->assertJsonPath('data.0.stock_fisico', '4.500000')->assertJsonPath('data.0.stock_actual_utilizable', '3.500000')
            ->assertJsonPath('data.0.stock_tras_aprobacion', '1.500000')->assertJsonPath('data.0.consumo_pendiente', '2.000000');
        $plan = $this->getJson("$uri/propuesta-consumo")->assertOk()->assertJsonPath('data.faltantes', [])->json('data');
        $this->assertSame('15.01', $plan['coste_estimado'][0]['coste']);
        $this->assertSame($primera['id'], $plan['asignaciones'][0]['adquisicion_id']);
        $this->assertSame($segunda['id'], $plan['asignaciones'][1]['adquisicion_id']);
        $this->assertDatabaseCount('movimientos_inventario', 4);

        $this->postJson("$uri/aprobar", ['modo' => 'fifo', 'propuesta_id' => $plan['propuesta_id']])->assertOk()
            ->assertJsonPath('data.estado', 'aprobada')->assertJsonPath('data.aprobada_por', $admin->id)
            ->assertJsonPath('data.costes.total.0.coste', '15.01')
            ->assertJsonPath('data.costes.por_producto.0.importes.0.coste', '1.01')
            ->assertJsonPath('data.costes.por_parcela.0.importes.0.coste', '8.00')
            ->assertJsonPath('data.costes.por_parcela.1.importes.0.coste', '7.01');
        $this->assertDatabaseHas('partidas_inventario', ['id' => $vencido['partida_id'], 'cantidad_disponible' => '1']);
        $this->postJson("$uri/aprobar", ['modo' => 'fifo'])->assertConflict();
        $this->postJson("$uri/rechazar")->assertConflict();
        $this->getJson(self::API."/inventario?producto_id=$liquido")->assertOk()
            ->assertJsonPath('data.0.stock_fisico', '2.500000')->assertJsonPath('data.0.stock_actual_utilizable', '1.500000')
            ->assertJsonPath('data.0.consumo_pendiente', '0.000000')->assertJsonPath('data.0.stock_tras_aprobacion', '1.500000')
            ->assertJsonPath('data.0.valoraciones.0.valor_utilizable', '0.01');
        $this->postJson("$uri/anular", ['modalidad' => 'con_reintegro'])->assertUnprocessable();
        $this->postJson("$uri/anular", ['modalidad' => 'con_reintegro', 'motivo' => 'duplicado'])->assertOk()
            ->assertJsonPath('data.estado', 'anulada')->assertJsonPath('data.anulada_por', $admin->id)
            ->assertJsonPath('data.costes.total.0.coste', '15.01');
        $this->postJson("$uri/anular", ['modalidad' => 'con_reintegro', 'motivo' => 'reintento'])->assertConflict();
        $this->assertSame(5, MovimientoInventario::whereNotNull('movimiento_revertido_id')->count());
        $this->assertDatabaseHas('partidas_inventario', ['id' => $segunda['partida_id'], 'cantidad_disponible' => '3', 'valor_disponible' => '0.02']);
        $this->getJson(self::API."/inventario?producto_id=$liquido")->assertOk()
            ->assertJsonPath('data.0.stock_fisico', '4.500000')->assertJsonPath('data.0.stock_actual_utilizable', '3.500000')
            ->assertJsonPath('data.0.stock_tras_aprobacion', '3.500000')->assertJsonPath('data.0.valoraciones.0.valor_utilizable', '1.02');

        $this->actingAs($worker, 'api');
        $this->getJson($uri)->assertOk()->assertJsonMissingPath('data.costes')->assertJsonMissingPath('data.asignaciones');
        $this->getJson(self::API.'/inventario/movimientos')->assertForbidden();
        $this->getJson(self::API.'/inventario/lotes/'.$segunda['lote_id'].'/partidas')->assertForbidden();
    }

    public function test_fifo_shortages_link_each_missing_consumption_to_its_original_parcel(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $uri = $this->pendiente($admin, $worker, $input, $parcelas);
        $aplicacion = $this->getJson($uri)->assertOk()->assertJsonMissingPath('data.costes')->json('data');
        $this->getJson("$uri/propuesta-consumo")->assertForbidden();
        $this->actingAs($admin, 'api');
        $vacia = $this->getJson("$uri/propuesta-consumo")->assertOk()
            ->assertJsonPath('data.asignaciones', [])->assertJsonCount(4, 'data.faltantes')->json('data.faltantes');
        $originales = collect($aplicacion['parcelas'])->flatMap(fn ($parcela) => array_map(
            fn ($consumo) => $consumo + ['parcela_id' => $parcela['parcela_id']], $parcela['consumos'],
        ))->keyBy('consumo_id');
        foreach ($vacia as $faltante) {
            $original = $originales[$faltante['consumo_id']];
            $this->assertSame($original['parcela_id'], $faltante['parcela_id']);
            $this->assertSame($original['producto_id'], $faltante['producto_id']);
            $this->assertSame($original['cantidad'], $faltante['faltante']);
        }
        $this->recepcion($input['productos'][0]['producto_id'], 'PARCIAL', '0.5', '12.30');
        $parcial = $this->getJson("$uri/propuesta-consumo")->assertOk()->json('data');
        $this->assertSame($parcial['asignaciones'][0]['consumo_id'], $parcial['faltantes'][0]['consumo_id']);
        $this->assertSame($parcial['asignaciones'][0]['parcela_id'], $parcial['faltantes'][0]['parcela_id']);
        $this->assertSame('0.500000', $parcial['faltantes'][0]['utilizable']);
        $this->assertSame('12.30', $parcial['coste_estimado'][0]['coste']);
        $this->assertDatabaseCount('movimientos_inventario', 1);
        $this->assertDatabaseHas('partidas_inventario', ['cantidad_disponible' => '0.500000', 'valor_disponible' => '12.30']);
    }

    public function test_manual_lots_require_exact_quantities_and_current_stock_then_cancel_without_return(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $input['productos'] = [$input['productos'][0]];
        $parcelas[0]['litros_agua'] = '1000';
        $uri = $this->pendiente($admin, $worker, $input, [$parcelas[0]]);
        $producto = $input['productos'][0]['producto_id'];
        $this->actingAs($admin, 'api');
        $this->postJson("$uri/aprobar", ['modo' => 'fifo'])->assertConflict()->assertJsonPath('code', 'STOCK_INSUFICIENTE');
        $this->getJson($uri)->assertOk()->assertJsonPath('data.estado', 'pendiente');
        $this->assertDatabaseCount('movimientos_inventario', 0);
        $this->recepcion($producto, 'PRIMERO', '2', '2');
        $plan = $this->getJson("$uri/propuesta-consumo")->assertOk()->json('data');
        $elegido = $this->recepcion($producto, 'MANUAL', '1', '7.20');
        $linea = ['consumo_id' => $plan['asignaciones'][0]['consumo_id'], 'lote_id' => $elegido['lote_id'], 'cantidad' => '1'];
        $this->postJson("$uri/aprobar", [
            'modo' => 'manual', 'asignaciones' => [array_replace($linea, ['consumo_id' => 99999])],
        ])->assertUnprocessable();
        $this->postJson("$uri/aprobar", [
            'modo' => 'manual', 'asignaciones' => [array_replace($linea, ['cantidad' => '0.5'])],
        ])->assertUnprocessable();
        $this->postJson("$uri/aprobar", ['modo' => 'manual', 'asignaciones' => [$linea], 'propuesta_id' => $plan['propuesta_id']])
            ->assertConflict()->assertJsonPath('code', 'PROPUESTA_DESACTUALIZADA');
        $this->assertDatabaseCount('movimientos_inventario', 2);
        $this->postJson("$uri/aprobar", ['modo' => 'manual', 'asignaciones' => [$linea]])->assertOk()
            ->assertJsonPath('data.asignaciones.0.lote_id', $elegido['lote_id'])->assertJsonPath('data.costes.total.0.coste', '7.20');
        $this->postJson("$uri/anular", ['modalidad' => 'sin_reintegro', 'motivo' => 'uso real'])->assertOk()
            ->assertJsonPath('data.modalidad_anulacion', 'sin_reintegro')->assertJsonPath('data.motivo_anulacion', 'uso real')
            ->assertJsonPath('data.costes.total.0.coste', '7.20');
        $this->assertDatabaseHas('partidas_inventario', ['id' => $elegido['partida_id'], 'cantidad_disponible' => '0', 'valor_disponible' => '0']);
        $this->assertDatabaseCount('movimientos_inventario', 3);

        $otra = $this->pendiente($admin, $worker, $input, [$parcelas[0]]);
        $this->actingAs($admin, 'api');
        $nuevoPlan = $this->getJson("$otra/propuesta-consumo")->assertOk()->json('data');
        $this->postJson("$otra/aprobar", [
            'modo' => 'manual', 'asignaciones' => [array_replace($linea, ['consumo_id' => $nuevoPlan['asignaciones'][0]['consumo_id']])],
        ])->assertConflict()->assertJsonPath('code', 'STOCK_INSUFICIENTE')->assertJsonPath('faltantes.0.lote_id', $elegido['lote_id'])
            ->assertJsonPath('faltantes.0.consumo_id', $nuevoPlan['asignaciones'][0]['consumo_id'])
            ->assertJsonPath('faltantes.0.parcela_id', $nuevoPlan['asignaciones'][0]['parcela_id']);
        $this->getJson($otra)->assertOk()->assertJsonPath('data.estado', 'pendiente');
        $this->assertDatabaseCount('movimientos_inventario', 3);
    }

    public function test_manual_preview_matches_approved_cost_and_rejects_a_different_reviewed_selection(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $input['productos'] = [$input['productos'][0]];
        $parcelas[0]['litros_agua'] = '1000';
        $uri = $this->pendiente($admin, $worker, $input, [$parcelas[0]]);
        $this->actingAs($admin, 'api');
        $producto = $input['productos'][0]['producto_id'];
        $primera = $this->recepcion($producto, 'A', '1', '2.40');
        $segunda = $this->recepcion($producto, 'B', '1', '7.20');
        $consumo = $this->getJson("$uri/propuesta-consumo")->assertOk()->json('data.asignaciones.0.consumo_id');
        $a = ['modo' => 'manual', 'asignaciones' => [['consumo_id' => $consumo, 'lote_id' => $primera['lote_id'], 'cantidad' => '1']]];
        $b = ['modo' => 'manual', 'asignaciones' => [['consumo_id' => $consumo, 'lote_id' => $segunda['lote_id'], 'cantidad' => '1']]];
        $this->actingAs($worker, 'api');
        $this->postJson("$uri/previsualizar-asignaciones", $a)->assertForbidden();
        $this->actingAs($admin, 'api');
        $previa = $this->postJson("$uri/previsualizar-asignaciones", $a)->assertOk()
            ->assertJsonPath('data.costes.total.0.coste', '2.40')
            ->assertJsonPath('data.costes.por_producto.0.producto_id', $producto)
            ->assertJsonPath('data.costes.por_producto.0.importes.0.coste', '2.40')
            ->assertJsonPath('data.costes.por_parcela.0.parcela_id', $parcelas[0]['parcela_id'])
            ->assertJsonPath('data.costes.por_parcela.0.importes.0.coste', '2.40')
            ->assertJsonPath('data.asignaciones.0.partida_id', $primera['partida_id'])
            ->assertJsonPath('data.faltantes', [])->json('data');
        $this->assertDatabaseCount('movimientos_inventario', 2);
        $this->assertDatabaseHas('partidas_inventario', ['id' => $primera['partida_id'], 'cantidad_disponible' => '1']);
        $this->postJson("$uri/aprobar", $b + ['valoracion_id' => $previa['valoracion_id']])
            ->assertConflict()->assertJsonPath('code', 'VALORACION_DESACTUALIZADA');
        $this->assertDatabaseCount('movimientos_inventario', 2);
        $this->postJson("$uri/aprobar", $a + ['propuesta_id' => $previa['propuesta_id'], 'valoracion_id' => $previa['valoracion_id']])
            ->assertOk()->assertJsonPath('data.costes.total.0.coste', '2.40');
        $this->assertDatabaseCount('movimientos_inventario', 3);
    }

    public function test_returns_to_the_original_lot_even_if_it_expired_after_approval(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $input['productos'] = [$input['productos'][0]];
        $parcelas[0]['litros_agua'] = '1000';
        $uri = $this->pendiente($admin, $worker, $input, [$parcelas[0]]);
        $this->actingAs($admin, 'api');
        $producto = $input['productos'][0]['producto_id'];
        $hoy = now('Europe/Madrid');
        $this->recepcion($producto, 'CADUCA HOY', '1', '3.50', caducidad: $hoy->toDateString());
        $this->postJson("$uri/aprobar", ['modo' => 'fifo'])->assertOk();
        $this->travelTo($hoy->copy()->addDay());
        $this->postJson("$uri/anular", ['modalidad' => 'con_reintegro', 'motivo' => 'duplicado'])->assertOk()
            ->assertJsonPath('data.costes.total.0.coste', '3.50');
        $this->getJson(self::API."/inventario?producto_id=$producto")->assertOk()
            ->assertJsonPath('data.0.stock_fisico', '1.000000')->assertJsonPath('data.0.stock_actual_utilizable', '0.000000')
            ->assertJsonPath('data.0.consumo_pendiente', '0.000000')->assertJsonPath('data.0.valoraciones.0.valor_fisico', '3.50');
        $this->travelBack();
    }

    public function test_an_error_after_a_compensating_movement_rolls_back_the_whole_annulment(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $input['productos'] = [$input['productos'][0]];
        $parcelas[0]['litros_agua'] = '1000';
        $uri = $this->pendiente($admin, $worker, $input, [$parcelas[0]]);
        $this->actingAs($admin, 'api');
        $producto = $input['productos'][0]['producto_id'];
        $primera = $this->recepcion($producto, 'A', '0.5', '2');
        $segunda = $this->recepcion($producto, 'B', '0.5', '4');
        $this->postJson("$uri/aprobar", ['modo' => 'fifo'])->assertOk();
        $reintegros = 0;
        MovimientoInventario::creating(function (MovimientoInventario $movimiento) use (&$reintegros): void {
            if ($movimiento->movimiento_revertido_id !== null && ++$reintegros === 2) {
                throw new RuntimeException('Fallo de prueba al guardar el segundo reintegro.');
            }
        });
        $this->postJson("$uri/anular", ['modalidad' => 'con_reintegro', 'motivo' => 'Fallará la segunda salida'])
            ->assertServerError()->assertJsonMissingPath('exception');
        $this->getJson($uri)->assertOk()->assertJsonPath('data.estado', 'aprobada')
            ->assertJsonPath('data.anulada_en', null)->assertJsonPath('data.costes.total.0.coste', '6.00');
        $this->assertDatabaseMissing('operaciones_inventario', ['tipo' => 'anulacion']);
        $this->assertDatabaseCount('movimientos_inventario', 4);
        foreach ([$primera, $segunda] as $recepcion) {
            $this->assertDatabaseHas('partidas_inventario', ['id' => $recepcion['partida_id'], 'cantidad_disponible' => '0', 'valor_disponible' => '0']);
        }
    }

    public function test_finished_treatment_accepts_late_reports_only_for_sectors_that_still_have_a_compatible_crop(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $this->travelTo(CarbonImmutable::parse('2025-08-03T08:00:00+02:00'));
        $this->actingAs($admin, 'api');
        $tratamiento = $this->postJson(self::API.'/tratamientos', $input + ['motivo' => 'Inicio'])->assertCreated()
            ->assertJsonPath('data.receta.motivo', 'Inicio')->json('data.id');
        $this->travelTo(CarbonImmutable::parse('2025-08-04T17:00:00+02:00'));
        $this->postJson(self::API."/tratamientos/$tratamiento/finalizar")->assertOk()
            ->assertJsonPath('data.finalizado_en', '2025-08-04T15:00:00.000000Z');
        $this->postJson(self::API."/tratamientos/$tratamiento/finalizar")->assertConflict();
        $this->travelBack();
        $this->actingAs($worker, 'api');
        $solicitud = ['tratamiento_id' => $tratamiento, 'fecha_realizacion' => '2025-08-04', 'parcelas' => $parcelas];
        $this->postJson(self::API.'/aplicaciones', $solicitud)->assertUnprocessable()->assertJsonValidationErrors('realizada_en');
        $atrasada = $solicitud + ['realizada_en' => '2025-08-04T16:30:00+02:00'];
        $aplicacion = $this->postJson(self::API.'/aplicaciones', $atrasada)->assertCreated()->json('data.id');
        $this->postJson(self::API.'/aplicaciones', $solicitud + ['realizada_en' => '2025-08-04T17:00:00+02:00'])
            ->assertUnprocessable()->assertJsonValidationErrors('realizada_en');
        $sector = Sector::findOrFail($parcelas[0]['sectores_ids'][0]);
        $sector->cultivos()->detach();
        $this->postJson(self::API.'/aplicaciones', $atrasada)->assertUnprocessable()->assertJsonValidationErrors('parcelas.0.sectores_ids');
        $sector->cultivos()->attach(Cultivo::factory()->create(['tipo_id' => $input['tipo_id']]));
        $this->postJson(self::API.'/aplicaciones', $atrasada)->assertUnprocessable()->assertJsonValidationErrors('parcelas.0.sectores_ids');
        $this->getJson(self::API."/aplicaciones/$aplicacion")->assertOk()
            ->assertJsonPath('data.parcelas.0.sectores_ids', $parcelas[0]['sectores_ids']);
        $this->assertDatabaseCount('aplicaciones_inventario', 1);
    }

    public function test_worker_previews_mixed_parcels_without_writes_and_registers_the_same_quantities(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $this->getJson(self::API.'/tratamientos/1/parcelas-elegibles')->assertUnauthorized();
        $this->postJson(self::API.'/aplicaciones/previsualizar')->assertUnauthorized();
        $incompatible = Cultivo::factory()->create(['tipo_id' => $input['tipo_id']]);
        $parcela = Parcela::findOrFail($parcelas[1]['parcela_id']);
        $parcela->sectors()->where('numero_sector', 2)->firstOrFail()->cultivos()->sync([$incompatible->id]);
        $parcela->sectors()->create(['numero_sector' => 3]);
        $this->travelTo(CarbonImmutable::parse('2025-08-03T08:00:00+02:00'));
        $this->actingAs($admin, 'api');
        $tratamiento = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data');
        $this->travelTo(CarbonImmutable::parse('2025-08-04T11:00:00+02:00'));
        $this->postJson(self::API.'/tratamientos/'.$tratamiento['id'].'/finalizar')->assertOk();
        $this->travelBack();
        $this->actingAs($worker, 'api');
        $elegibilidad = self::API.'/tratamientos/'.$tratamiento['id'].'/parcelas-elegibles';
        $this->getJson("$elegibilidad?".http_build_query([
            'fecha_realizacion' => '2025-08-03', 'realizada_en' => '2025-08-03T09:00:00+02:00', 'per_page' => 1, 'page' => 2,
        ]))->assertOk()
            ->assertJsonPath('version.id', $tratamiento['receta']['id'])->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('data.0.cobertura_completa', false)
            ->assertJsonPath('data.0.sectores.0.compatible', true)
            ->assertJsonPath('data.0.sectores.1.compatible', false)
            ->assertJsonPath('data.0.sectores.1.plantado', true)
            ->assertJsonPath('data.0.sectores.2.plantado', false);
        $this->getJson("$elegibilidad?fecha_realizacion=2025-08-04")->assertUnprocessable()
            ->assertJsonValidationErrors('realizada_en');
        $entrada = ['tratamiento_id' => $tratamiento['id'], 'fecha_realizacion' => '2025-08-03',
            'realizada_en' => '2025-08-03T09:00:00+02:00', 'parcelas' => $parcelas];
        $previa = $this->postJson(self::API.'/aplicaciones/previsualizar', $entrada)->assertOk()
            ->assertJsonPath('data.productos.0.unidad_dosis', 'ml/L')->assertJsonPath('data.productos.1.unidad_dosis', 'g/L')
            ->assertJsonMissingPath('data.costes')->json('data');
        foreach (['aplicaciones_inventario', 'movimientos_inventario', 'partidas_inventario', 'incidencias_inventario'] as $tabla) {
            $this->assertDatabaseCount($tabla, 0);
        }
        $confirmada = $this->postJson(self::API.'/aplicaciones', $entrada + ['huella_previsualizacion' => $previa['huella_previsualizacion']])
            ->assertCreated()->assertJsonPath('data.estado', 'pendiente')->json('data');
        $parcelasConfirmadas = $confirmada['parcelas'];
        foreach ($parcelasConfirmadas as &$parcelaConfirmada) {
            foreach ($parcelaConfirmada['consumos'] as &$consumoConfirmado) {
                unset($consumoConfirmado['consumo_id']);
            }
            unset($consumoConfirmado);
        }
        unset($parcelaConfirmada);
        $this->assertSame($previa['parcelas'], $parcelasConfirmadas);
        $this->assertSame($previa['litros_totales'], $confirmada['litros_totales']);
        $this->assertSame(array_column($previa['productos'], 'cantidad_total'), array_column($confirmada['productos'], 'cantidad_total'));
        $this->assertDatabaseCount('movimientos_inventario', 0);
    }

    public function test_registration_rechecks_the_reviewed_input_recipe_and_eligibility(): void
    {
        [$admin, $worker, $input, $parcelas] = $this->fixtures();
        $this->travelTo(CarbonImmutable::parse('2025-08-02T08:00:00+02:00'));
        $this->actingAs($admin, 'api');
        $tratamiento = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data');
        $version = $tratamiento['receta']['id'];
        $this->travelTo(CarbonImmutable::parse('2025-08-03T10:00:00+02:00'));
        $this->actingAs($worker, 'api');
        $datos = ['tratamiento_id' => $tratamiento['id'], 'fecha_realizacion' => '2025-08-03', 'parcelas' => $parcelas];
        $ruta = self::API.'/aplicaciones';
        $firma = $this->postJson("$ruta/previsualizar", $datos)->assertOk()->json('data.huella_previsualizacion');
        $this->postJson($ruta, $datos + ['huella_previsualizacion' => $firma, 'observaciones' => 'Modificadas'])->assertConflict()
            ->assertJsonPath('code', 'PREVISUALIZACION_DESACTUALIZADA');
        $sector = Sector::where('parcela_id', $parcelas[1]['parcela_id'])->where('numero_sector', 2)->firstOrFail();
        $sector->cultivos()->detach();
        $this->postJson($ruta, $datos + ['huella_previsualizacion' => $firma])->assertConflict()
            ->assertJsonPath('code', 'PREVISUALIZACION_DESACTUALIZADA');

        $this->actingAs($admin, 'api');
        $input['productos'][0]['dosis_por_litro'] = '4';
        $segunda = $this->putJson(self::API.'/tratamientos/'.$tratamiento['id'].'/receta', [
            'version_esperada' => $version, 'productos' => $input['productos'],
        ])->assertCreated()->json('data.id');
        $this->actingAs($worker, 'api');
        $this->postJson($ruta, $datos + ['huella_previsualizacion' => $firma])->assertConflict()
            ->assertJsonPath('code', 'RECETA_AMBIGUA')->assertJsonPath('versiones_validas.1.id', $segunda);
        $this->postJson($ruta, $datos + ['version_id' => $segunda, 'huella_previsualizacion' => $firma])->assertConflict()
            ->assertJsonPath('code', 'PREVISUALIZACION_DESACTUALIZADA');
        $this->assertDatabaseCount('aplicaciones_inventario', 0);
        $this->assertDatabaseCount('movimientos_inventario', 0);
    }

    private function pendiente(User $admin, User $worker, array $input, array $parcelas): string
    {
        $this->actingAs($admin, 'api');
        $tratamiento = $this->postJson(self::API.'/tratamientos', $input)->assertCreated()->json('data');
        $this->actingAs($worker, 'api');
        $id = $this->postJson(self::API.'/aplicaciones', [
            'tratamiento_id' => $tratamiento['id'], 'fecha_realizacion' => now('Europe/Madrid')->toDateString(),
            'version_id' => $tratamiento['receta']['id'], 'parcelas' => $parcelas,
        ])->assertCreated()->json('data.id');

        return self::API."/aplicaciones/$id";
    }

    private function recepcion(int $producto, string $lote, string $cantidad, string $precio, ?string $caducidad = null): array
    {
        $proveedor = Proveedor::firstOrCreate(['nif' => 'SINTETICO-01'], [
            'nombre' => 'Proveedor sintético', 'direccion' => 'Prueba',
            'telefono' => '000000000', 'email' => 'proveedor@example.test', 'contacto' => 'Prueba',
        ]);

        return $this->recibirInventario([
            'producto_id' => $producto, 'proveedor_id' => $proveedor->id, 'numero_lote' => $lote,
            'cantidad' => $cantidad, 'precio_total' => $precio,
            'fecha_adquisicion' => now('Europe/Madrid')->subDays(2)->toDateString(), 'caducidad' => $caducidad,
        ])->assertCreated()->json('data');
    }

    private function fixtures(): array
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $worker = User::factory()->create(['role' => 'user']);
        $tipo = Tipo::factory()->create();
        $cultivo = Cultivo::factory()->create(['tipo_id' => $tipo->id]);
        $liquido = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $solido = Producto::factory()->create(['unidad_base' => 'kg', 'estado' => true]);
        $parcelas = [];
        foreach (['completa' => '1000.125000', 'parcial' => '125.000000'] as $cobertura => $agua) {
            $parcela = Parcela::factory()->create();
            $sectores = $parcela->sectors()->createMany([['numero_sector' => 1], ['numero_sector' => 2]]);
            foreach ($sectores as $sector) {
                $sector->cultivos()->attach($cultivo);
            }
            $parcelas[] = [
                'parcela_id' => $parcela->id, 'cobertura' => $cobertura, 'litros_agua' => $agua,
                'sectores_ids' => ($cobertura === 'completa' ? $sectores : $sectores->take(1))->modelKeys(),
            ];
        }

        return [$admin, $worker, [
            'tipo_id' => $tipo->id, 'descripcion' => 'Receta sintética nueva', 'cultivos' => [$cultivo->id],
            'productos' => [
                ['producto_id' => $liquido->id, 'dosis_por_litro' => '1', 'unidad_dosis' => 'ml/L'],
                ['producto_id' => $solido->id, 'dosis_por_litro' => '2', 'unidad_dosis' => 'g/L'],
            ],
        ], $parcelas];
    }
}
