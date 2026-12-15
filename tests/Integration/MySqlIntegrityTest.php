<?php

namespace Tests\Integration;

use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Tipo;
use App\Models\Tratamiento;
use App\Models\UnidadProducto;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MySqlIntegrityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();
        if (!$this->app->environment('testing') || $connection->getDriverName() !== 'mysql'
            || $connection->getConfig('host') !== 'fitosanitarios-43-db'
            || $connection->getDatabaseName() !== 'fitosanitarios_43_test') {
            throw new LogicException('Ejecute esta suite con run-mysql.ps1 y su MySQL descartable.');
        }
    }

    public function test_two_batches_and_a_single_acquisition_get_distinct_codes(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $product = Producto::factory()->create();
        $stock = ['producto_id' => $product->id, 'proveedor_id' => $this->provider('00000001A')->id];
        $results = $this->runConcurrently($admin, 'productos', $product->id, [
            ['POST', '/api/unidadproductos/lote', $stock + ['cantidad' => 3]],
            ['POST', '/api/unidadproductos/lote', $stock + ['cantidad' => 2]],
            ['POST', '/api/unidadproductos', $stock],
        ]);

        $this->assertSame([201, 201, 201], array_column($results, 'status'));
        $units = UnidadProducto::where('producto_id', $product->id)->orderBy('codigo_interno')->get();
        $prefix = UnidadProducto::prefijoCodigo($product->id, $stock['proveedor_id']);
        $this->assertSame(array_map(fn ($number) => $prefix.'00'.$number, range(1, 6)), $units->pluck('codigo_interno')->all());
        $this->assertSame(5, $units->where('estado', 0)->count());
        $this->assertSame(1, $units->where('estado', 2)->count());
    }

    public function test_identical_applications_contending_for_a_unit_only_consume_once(): void
    {
        $worker = User::factory()->create(['role' => 'user']);
        $product = Producto::factory()->create();
        $provider = $this->provider('00000002A');
        $unit = UnidadProducto::create(['producto_id' => $product->id, 'proveedor_id' => $provider->id, 'estado' => 0]);
        $treatment = $this->treatment(1);
        $treatment->productos()->attach($product, ['cantidad_por_100_litros' => 1.5]);
        $sector = Parcela::factory()->create()->sectors()->create(['numero_sector' => 1]);
        $data = [
            'user_id' => $worker->id, 'tratamiento_id' => $treatment->id, 'litros' => 500.5,
            'sectors' => [['id' => $sector->id, 'litros_aplicados' => 500.5]],
            'unidad_productos' => [['id' => $unit->id, 'estado' => 1]],
        ];
        $request = ['POST', '/api/aplicaciones', $data];
        $results = $this->runConcurrently($worker, 'unidad_productos', $unit->id, [$request, $request]);
        usort($results, fn ($left, $right) => $left['status'] <=> $right['status']);

        $this->assertSame([201, 422], array_column($results, 'status'));
        $this->assertSame(7.51, $results[0]['body']['aplicacion']['gasto_por_producto'][0]['cantidad']);
        $this->assertArrayHasKey('unidad_productos.0.estado', $results[1]['body']['errors']);
        $this->assertSame(1, DB::table('aplicacions')->where('tratamiento_id', $treatment->id)->count());
        $this->assertSame(1, DB::table('aplicacion_unidad_producto')->where('unidad_producto_id', $unit->id)->count());
        $this->assertSame(1, DB::table('aplicacion_sector')->where('sector_id', $sector->id)->count());
        $this->assertSame(1, $unit->refresh()->estado);
    }

    public function test_two_competing_advances_observe_the_latest_treatment_state(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $treatment = $this->treatment(0);
        $request = ['POST', "/api/tratamientos/{$treatment->id}/avanzar", []];
        $results = $this->runConcurrently($admin, 'tratamientos', $treatment->id, [$request, $request]);
        $states = array_map(fn ($result) => $result['body']['nuevo_estado'] ?? null, $results);
        sort($states);

        $this->assertSame([200, 200], array_column($results, 'status'));
        $this->assertSame([1, 2], $states);
        $this->assertSame(2, $treatment->refresh()->estado);
    }

    public function test_a_treatment_edit_racing_with_activation_keeps_both_pivots_consistent(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $treatment = $this->treatment(0);
        [$firstCrop, $secondCrop] = Cultivo::factory()->count(2)->create(['tipo_id' => $treatment->tipo_id])->all();
        [$firstProduct, $secondProduct] = Producto::factory()->count(2)->create()->all();
        $treatment->cultivos()->attach($firstCrop);
        $treatment->productos()->attach($firstProduct, ['cantidad_por_100_litros' => 1.25]);
        $data = [
            'tipo_id' => $treatment->tipo_id, 'descripcion' => 'Edición', 'cultivos' => [$secondCrop->id],
            'productos' => [['id' => $secondProduct->id, 'cantidad_por_100_litros' => '2.5']],
        ];
        [$edit, $advance] = $this->runConcurrently($admin, 'tratamientos', $treatment->id, [
            ['PUT', "/api/tratamientos/{$treatment->id}", $data],
            ['POST', "/api/tratamientos/{$treatment->id}/avanzar", []],
        ]);
        $this->assertSame(200, $advance['status']);
        $this->assertContains($edit['status'], [200, 403]);
        $edited = $edit['status'] === 200;
        $this->assertSame(1, $treatment->refresh()->estado);
        $this->assertSame($edited ? 'Edición' : 'Tratamiento de prueba', $treatment->descripcion);
        $this->assertSame([$edited ? $secondCrop->id : $firstCrop->id], $treatment->cultivos()->get()->modelKeys());
        $this->assertSame([$edited ? $secondProduct->id : $firstProduct->id], $treatment->productos()->get()->modelKeys());
    }

    public function test_mysql_rolls_back_a_batch_on_a_failure_after_the_first_insert(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $product = Producto::factory()->create();
        $stock = ['producto_id' => $product->id, 'proveedor_id' => $this->provider('00000003A')->id];
        DB::unprepared("CREATE TRIGGER integrity_fail_batch BEFORE INSERT ON unidad_productos FOR EACH ROW
            BEGIN IF NEW.codigo_interno LIKE '%-002' THEN
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fallo inducido de la segunda unidad';
            END IF; END");
        try {
            $this->postJson('/api/unidadproductos/lote', $stock + ['cantidad' => 2])
                ->assertServerError()->assertJsonStructure(['message', 'error']);
            $this->assertSame(0, UnidadProducto::where('producto_id', $product->id)->count());
        } finally {
            DB::unprepared('DROP TRIGGER integrity_fail_batch');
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

    /** Retiene una fila hasta observar en InnoDB que todos los procesos están esperando su bloqueo. */
    public function test_concurrent_publications_do_not_overwrite_the_same_expected_recipe(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $version = \App\Models\TratamientoVersion::factory()->create(['actor_id' => $admin->id]);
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
        $version = \App\Models\TratamientoVersion::factory()->create(['actor_id' => $admin->id]);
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
        $results = $this->runConcurrently($admin, 'tratamientos', $tratamiento->id, [
            ['PUT', "/api/v2/tratamientos/{$tratamiento->id}/receta", [
                'version_esperada' => $version->id, 'productos' => [['producto_id' => $producto->id, 'dosis_por_litro' => '2']],
            ]],
            ['POST', '/api/v2/aplicaciones', [
                'tratamiento_id' => $tratamiento->id, 'fecha_realizacion' => $realizada->toDateString(),
                'realizada_en' => $realizada->format('Y-m-d\TH:i:sP'),
                'parcelas' => [['parcela_id' => $parcela->id, 'cobertura' => 'completa',
                    'sectores_ids' => [$sector->id], 'litros_agua' => '1000']],
            ]],
        ]);

        $this->assertSame([201, 201], array_column($results, 'status'));
        $this->assertSame($version->id, $results[1]['body']['data']['version_id']);
        $this->assertSame('1.000000', $results[1]['body']['data']['productos'][0]['cantidad_total']);
        $this->assertSame(0, DB::table('movimientos_inventario')->where('producto_id', $producto->id)->count());
    }

    private function runConcurrently(User $actor, string $table, int $id, array $requests): array
    {
        $token = auth('api')->login($actor);
        $processes = [];

        try {
            DB::transaction(function () use ($token, $table, $id, $requests, &$processes): void {
                DB::table($table)->where('id', $id)->lockForUpdate()->first();
                foreach ($requests as [$method, $uri, $data]) {
                    $process = new Process([
                        PHP_BINARY, __DIR__.'/mysql-request-worker.php', $method, $uri,
                        json_encode($data, JSON_THROW_ON_ERROR),
                    ], env: ['INTEGRITY_TEST_JWT' => $token], timeout: 20);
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
                         WHERE locks.OBJECT_SCHEMA = DATABASE() AND locks.OBJECT_NAME = ? AND locks.LOCK_TYPE = ?',
                        [$table, 'RECORD']
                    );
                    if ((int) $waiters->waiting === count($requests)) {
                        return;
                    }
                    foreach ($processes as $process) {
                        if (!$process->isRunning()) {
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

    private function treatment(int $state): Tratamiento
    {
        return Tratamiento::create([
            'tipo_id' => Tipo::factory()->create()->id, 'descripcion' => 'Tratamiento de prueba', 'estado' => $state,
        ]);
    }
}
