<?php

namespace Tests\Feature;

use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Tipo;
use App\Models\Tratamiento;
use App\Models\UnidadProducto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class TransactionRollbackTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_a_failure_updating_the_second_unit_rolls_back_the_application_and_first_unit(): void
    {
        $worker = User::factory()->create(['role' => 'user']);
        $this->actingAs($worker, 'api');
        $treatment = Tratamiento::create([
            'tipo_id' => Tipo::factory()->create()->id, 'descripcion' => 'Aplicación de prueba', 'estado' => 1,
        ]);
        $product = Producto::factory()->create();
        $treatment->productos()->attach($product, ['cantidad_por_100_litros' => 1.5]);
        $sector = Parcela::factory()->create()->sectors()->create(['numero_sector' => 1]);
        $stock = ['producto_id' => $product->id, 'proveedor_id' => $this->provider()->id, 'estado' => 0];
        $first = UnidadProducto::create($stock);
        $second = UnidadProducto::create($stock);
        DB::unprepared("CREATE TEMP TRIGGER fail_second_update BEFORE UPDATE ON unidad_productos
            WHEN OLD.id = {$second->id} BEGIN SELECT RAISE(ABORT, 'Segundo consumo fallido'); END");

        $this->postJson('/api/aplicaciones', [
            'user_id' => $worker->id, 'tratamiento_id' => $treatment->id, 'litros' => 500.5,
            'sectors' => [['id' => $sector->id, 'litros_aplicados' => 500.5]],
            'unidad_productos' => [['id' => $first->id, 'estado' => 1], ['id' => $second->id, 'estado' => 1]],
        ])->assertServerError()->assertExactJson(['message' => 'Error interno del servidor']);

        foreach (['aplicacions', 'aplicacion_sector', 'aplicacion_unidad_producto'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame(0, $first->refresh()->estado);
        $this->assertSame(0, $second->refresh()->estado);
    }

    public function test_a_treatment_pivot_failure_rolls_back_creation_and_changes_to_an_existing_treatment(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $tipo = Tipo::factory()->create();
        [$firstCrop, $secondCrop] = Cultivo::factory()->count(2)->create(['tipo_id' => $tipo->id])->all();
        [$firstProduct, $secondProduct] = Producto::factory()->count(2)->create()->all();
        $original = [
            'tipo_id' => $tipo->id, 'descripcion' => 'Original', 'cultivos' => [$firstCrop->id],
            'productos' => [['id' => $firstProduct->id, 'cantidad_por_100_litros' => '1.25']],
        ];
        $changed = array_replace($original, [
            'descripcion' => 'Edición', 'cultivos' => [$secondCrop->id],
            'productos' => [['id' => $secondProduct->id, 'cantidad_por_100_litros' => '2.5']],
        ]);
        $id = $this->postJson('/api/tratamientos', $original)->assertCreated()
            ->assertJsonStructure(['message', 'tratamiento' => ['cultivos', 'productos']])->json('tratamiento.id');
        DB::unprepared("CREATE TEMP TRIGGER fail_pivot BEFORE INSERT ON producto_tratamiento
            WHEN NEW.producto_id = {$secondProduct->id} BEGIN SELECT RAISE(ABORT, 'Pivote fallido'); END");

        $this->postJson('/api/tratamientos', $changed)->assertServerError();
        $this->putJson("/api/tratamientos/{$id}", $changed)->assertServerError();
        $this->assertDatabaseCount('tratamientos', 1);
        $this->assertDatabaseCount('cultivo_tratamiento', 1);
        $this->assertDatabaseCount('producto_tratamiento', 1);
        $this->assertDatabaseHas('tratamientos', ['id' => $id, 'descripcion' => 'Original', 'estado' => 0]);
        $this->assertDatabaseHas('cultivo_tratamiento', ['tratamiento_id' => $id, 'cultivo_id' => $firstCrop->id]);
        $this->assertDatabaseHas('producto_tratamiento', [
            'tratamiento_id' => $id, 'producto_id' => $firstProduct->id, 'cantidad_por_100_litros' => 1.25,
        ]);

        DB::unprepared('DROP TRIGGER fail_pivot');
        $this->putJson("/api/tratamientos/{$id}", $changed)->assertOk()
            ->assertJsonPath('data.descripcion', 'Edición')->assertJsonPath('data.productos.0.id', $secondProduct->id);
        $this->assertDatabaseHas('cultivo_tratamiento', ['tratamiento_id' => $id, 'cultivo_id' => $secondCrop->id]);
        $this->assertDatabaseMissing('producto_tratamiento', ['tratamiento_id' => $id, 'producto_id' => $firstProduct->id]);
    }

    public function test_batch_failure_rolls_back_all_units_and_deletion_of_a_middle_code_does_not_cause_a_collision(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin']), 'api');
        $product = Producto::factory()->create();
        $stock = ['producto_id' => $product->id, 'proveedor_id' => $this->provider()->id];
        DB::unprepared("CREATE TEMP TRIGGER fail_second_insert BEFORE INSERT ON unidad_productos
            WHEN NEW.codigo_interno LIKE '%-002' BEGIN SELECT RAISE(ABORT, 'Segunda unidad fallida'); END");

        $this->postJson('/api/unidadproductos/lote', $stock + ['cantidad' => 3])
            ->assertServerError()->assertJsonStructure(['message', 'error']);
        $this->assertDatabaseCount('unidad_productos', 0);

        DB::unprepared('DROP TRIGGER fail_second_insert');
        $this->postJson('/api/unidadproductos/lote', $stock + ['cantidad' => 3])->assertCreated();
        $middle = UnidadProducto::where('codigo_interno', 'like', '%-002')->firstOrFail();
        $this->deleteJson("/api/unidadproductos/{$middle->id}")->assertOk();
        $expectedCode = UnidadProducto::prefijoCodigo($product->id, $stock['proveedor_id']).'004';
        $this->postJson('/api/unidadproductos', $stock)->assertCreated()
            ->assertJsonPath('data.codigo_interno', $expectedCode);
        $this->assertDatabaseHas('unidad_productos', ['codigo_interno' => $expectedCode, 'estado' => 2]);
    }

    private function provider(): Proveedor
    {
        return Proveedor::create([
            'nombre' => 'Proveedor de pruebas', 'nif' => '00000000T', 'direccion' => 'Calle Prueba',
            'telefono' => '000000000', 'email' => 'proveedor@example.test', 'contacto' => 'Prueba',
        ]);
    }
}
