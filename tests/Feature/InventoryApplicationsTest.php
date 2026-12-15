<?php

namespace Tests\Feature;

use App\Models\AplicacionInventarioConsumo;
use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Tipo;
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

    protected function beforeRefreshingDatabase(): void
    {
        $db = DB::connection();
        $sqlite = $db->getDriverName() === 'sqlite' && $db->getDatabaseName() === ':memory:';
        $mysql = $db->getDriverName() === 'mysql' && $db->getConfig('host') === 'fitosanitarios-43-db'
            && $db->getDatabaseName() === 'fitosanitarios_43_test';
        if (!app()->environment('testing') || (!$sqlite && !$mysql)) {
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
        $this->getJson('/api/tratamientos')->assertOk()->assertJsonPath('pagination.total', 0);
        $this->assertDatabaseCount('producto_tratamiento', 0);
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
        $this->postJson("$uri/$id/rechazar", ['motivo' => 'Error de registro'])->assertOk()->assertJsonPath('data.estado', 'rechazada')
            ->assertJsonPath('data.rechazada_por', $admin->id);
        $this->postJson("$uri/$id/rechazar")->assertConflict();
        $this->getJson($inventario)->assertOk()->assertJsonPath('data.0.consumo_pendiente', '0.000000')
            ->assertJsonPath('data.0.stock_tras_aprobacion', '0.000000');
        $this->assertDatabaseCount('movimientos_inventario', 0);
        $this->assertDatabaseCount('aplicacions', 0);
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
        $this->postJson(self::API.'/inventario/adquisiciones', [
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
