<?php

namespace Tests\Feature;

use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TratamientoVersion;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use PDOException;
use Tests\TestCase;

class InventoryConsolidationTest extends TestCase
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
            throw new LogicException('La suite de consolidación requiere una base descartable.');
        }
    }

    public function test_catalogue_requires_a_compatible_unit_and_keeps_it_after_the_first_receipt(): void
    {
        $this->admin();
        $datos = ['nombre' => 'Producto prueba', 'sustancia_activa' => 'Prueba', 'precio' => '12.30', 'presentacion' => 'liquido'];
        $this->postJson(self::API.'/productos', $datos)->assertUnprocessable()->assertJsonValidationErrors('unidad_base');
        $this->postJson(self::API.'/productos', $datos + ['unidad_base' => 'kg'])
            ->assertUnprocessable()->assertJsonValidationErrors('unidad_base');
        $id = $this->postJson(self::API.'/productos', $datos + ['unidad_base' => 'l'])->assertCreated()->assertJsonPath('data.unidad_base', 'l')->json('data.id');
        $pendiente = Producto::factory()->create(['unidad_base' => null, 'presentacion' => null]);
        $this->getJson("/api/productos/{$pendiente->id}")->assertOk()->assertJsonPath('unidad_base', null);
        $cambio = self::API."/productos/{$pendiente->id}/unidad-base";
        $this->patchJson($cambio, ['unidad_base' => 'kg'])->assertOk()->assertJsonPath('data.unidad_base', 'kg');
        $this->patchJson($cambio, ['unidad_base' => 'l'])->assertOk();
        $this->getJson("/api/productos/{$pendiente->id}")->assertOk()->assertJsonPath('unidad_base', 'l');
        $this->recibirInventario($this->entrada($pendiente->id))->assertCreated();
        $this->patchJson($cambio, ['unidad_base' => 'kg'])->assertConflict()->assertJsonPath('code', 'UNIDAD_BASE_EN_USO');
        $this->patchJson($cambio, ['unidad_base' => 'l'])->assertOk();
        $this->assertDatabaseHas('productos', ['id' => $id, 'unidad_base' => 'l']);
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api')->patchJson($cambio, ['unidad_base' => 'kg'])->assertForbidden();
    }

    public function test_direct_edits_validate_the_stored_unit_and_never_accept_inventory_fields(): void
    {
        $this->admin();
        foreach (['liquido' => 'l', 'grano' => 'kg', 'polvo' => 'kg'] as $presentacion => $unidad) {
            $otra = $unidad === 'l' ? 'kg' : 'l';
            $datos = ['nombre' => "Producto $presentacion", 'sustancia_activa' => 'Prueba', 'precio' => '12.30'];
            $id = $this->postJson(self::API.'/productos', $datos + ['unidad_base' => $unidad])->assertCreated()->json('data.id');
            $ruta = "/api/productos/$id";
            $this->putJson($ruta, $datos + ['presentacion' => $presentacion, 'unidad_base' => $otra, 'stock_minimo' => '10'])
                ->assertOk()->assertJsonPath('data.presentacion', $presentacion)->assertJsonPath('data.unidad_base', $unidad);
            $incompatible = $datos + ['presentacion' => $unidad === 'l' ? 'polvo' : 'liquido', 'unidad_base' => $otra, 'uso' => 'Descartar'];
            $this->putJson($ruta, $incompatible)->assertUnprocessable()->assertJsonValidationErrors('presentacion');
            $this->patchJson($ruta, $incompatible)->assertUnprocessable()->assertJsonValidationErrors('presentacion');
            $this->assertDatabaseHas('productos', ['id' => $id, 'presentacion' => $presentacion, 'uso' => null, 'stock_minimo' => null]);
            $this->patchJson($ruta, $datos + ['presentacion' => null])->assertOk()->assertJsonPath('data.presentacion', null);
        }
    }

    public function test_pending_product_can_be_edited_and_only_explicitly_classified(): void
    {
        $this->admin();
        $datos = ['nombre' => 'Pendiente', 'sustancia_activa' => 'Prueba', 'precio' => '10'];
        $id = $this->postJson('/api/productos', $datos + ['unidad_base' => 'l'])->assertCreated()->json('data.id');
        $this->putJson("/api/productos/$id", $datos + ['presentacion' => 'grano', 'unidad_base' => 'kg'])
            ->assertOk()->assertJsonPath('data.unidad_base', null);
        $ruta = self::API."/productos/$id/unidad-base";
        $this->patchJson($ruta, ['unidad_base' => 'l'])->assertUnprocessable()->assertJsonValidationErrors('unidad_base');
        $this->patchJson($ruta, ['unidad_base' => 'kg'])->assertOk()->assertJsonPath('data.unidad_base', 'kg');
    }

    public function test_usage_limit_is_255_unicode_characters_in_both_creates_and_edits(): void
    {
        $this->admin();
        $uso = str_repeat('🌱', 255);
        foreach (['/api/productos', self::API.'/productos'] as $i => $ruta) {
            $datos = ['nombre' => "Producto $i", 'sustancia_activa' => 'Prueba', 'precio' => '12.30', 'unidad_base' => 'l'];
            $this->postJson($ruta, $datos + ['uso' => $uso.'x'])->assertUnprocessable()
                ->assertJsonPath('errors.uso.0', 'El uso admite hasta 255 caracteres.');
            $id = $this->postJson($ruta, $datos + ['uso' => $uso])->assertCreated()->json('data.id');
            $this->assertDatabaseHas('productos', ['id' => $id, 'uso' => $uso]);
            $this->putJson("/api/productos/$id", $datos + ['uso' => str_repeat('ñ', 255)])->assertOk();
            $this->patchJson("/api/productos/$id", $datos + ['uso' => $uso.'x'])->assertUnprocessable()->assertJsonValidationErrors('uso');
            $this->assertDatabaseHas('productos', ['id' => $id, 'uso' => str_repeat('ñ', 255)]);
        }
    }

    public function test_zero_minimum_and_previous_recipe_versions_protect_the_unit(): void
    {
        $admin = $this->admin();
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'presentacion' => null]);
        $ruta = self::API."/productos/{$producto->id}";
        $this->patchJson("$ruta/stock-minimo", ['stock_minimo' => '0'])->assertOk();
        $this->patchJson("$ruta/unidad-base", ['unidad_base' => 'kg'])->assertConflict()->assertJsonPath('code', 'UNIDAD_BASE_EN_USO');
        $this->patchJson("$ruta/stock-minimo", ['stock_minimo' => null])->assertOk();
        $version = TratamientoVersion::factory()->create(['actor_id' => $admin->id]);
        $version->productos()->create([
            'producto_id' => $producto->id, 'nombre_producto' => $producto->nombre, 'unidad_base' => 'l', 'dosis_por_litro' => '1',
        ]);
        TratamientoVersion::factory()->create([
            'tratamiento_id' => $version->tratamiento_id, 'numero' => 2, 'vigente_desde' => now(), 'actor_id' => $admin->id,
        ]);
        $this->patchJson("$ruta/unidad-base", ['unidad_base' => 'kg'])->assertConflict()->assertJsonPath('code', 'UNIDAD_BASE_EN_USO');
        $this->assertDatabaseHas('productos', ['id' => $producto->id, 'unidad_base' => 'l', 'stock_minimo' => null]);
    }

    public function test_worker_cannot_write_or_read_catalogue_prices(): void
    {
        $producto = Producto::factory()->create(['precio' => '9876.55']);
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        $ruta = "/api/productos/{$producto->id}";
        $this->postJson('/api/productos')->assertForbidden();
        $this->postJson(self::API.'/productos')->assertForbidden();
        $this->putJson($ruta)->assertForbidden();
        $this->patchJson($ruta)->assertForbidden();
        $this->deleteJson($ruta)->assertForbidden();
        $this->patchJson(self::API."/productos/{$producto->id}/unidad-base")->assertForbidden();
        $this->patchJson(self::API."/productos/{$producto->id}/stock-minimo")->assertForbidden();
        $this->getJson('/api/productos?sort_by=precio')->assertUnprocessable();
        $this->getJson($ruta)->assertOk()->assertJsonPath('precio', null);
        foreach (['/api/productos', '/api/listaproductos'] as $lista) {
            $this->getJson($lista)->assertOk()->assertJsonPath('data.0.precio', null)->assertDontSee('9876.55');
        }
    }

    public function test_unexpected_delete_integrity_error_is_not_a_reference_conflict(): void
    {
        $this->admin();
        $producto = Producto::factory()->create();
        DB::connection()->beforeExecuting(function (string $sql) {
            if (str_starts_with($sql, 'delete from') && str_contains($sql, 'productos')) {
                $error = new PDOException('Detalle interno');
                $error->errorInfo = ['23000', 1062];
                throw new QueryException('mysql', $sql, [], $error);
            }
        });
        $this->deleteJson("/api/productos/{$producto->id}")->assertInternalServerError()
            ->assertHeader('X-Error-Id')->assertExactJson(['message' => 'Error interno del servidor']);
        $this->assertModelExists($producto);
    }

    public function test_receipt_reuses_the_committed_body_for_equivalent_data_and_rejects_reuse_with_different_data(): void
    {
        $this->admin();
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $datos = $this->entrada($producto->id);
        $clave = (string) Str::uuid();
        $this->postJson(self::API.'/adquisiciones', $datos)->assertUnprocessable()->assertJsonValidationErrors('clave_idempotencia');
        $this->recibirInventario(array_replace($datos, ['moneda' => 'USD']), $clave)->assertUnprocessable()
            ->assertJsonValidationErrors('moneda');
        $primera = $this->recibirInventario($datos, $clave)->assertCreated()->assertHeader('Idempotency-Replayed', 'false')->json();
        $this->recibirInventario(array_replace($datos, ['cantidad' => '2.000000', 'precio_total' => '7.00', 'moneda' => 'EUR']), $clave)
            ->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertExactJson($primera);
        $this->recibirInventario(array_replace($datos, ['cantidad' => '3']), $clave)
            ->assertConflict()->assertJsonPath('code', 'CLAVE_IDEMPOTENCIA_REUTILIZADA');
        foreach (['adquisiciones', 'partidas_inventario', 'movimientos_inventario', 'idempotencia_recepciones'] as $tabla) {
            $this->assertDatabaseCount($tabla, 1);
        }
        $this->recibirInventario($datos)->assertCreated();
        $this->assertDatabaseCount('adquisiciones', 2);
        $this->assertDatabaseCount('lotes_inventario', 1);
    }

    public function test_expiry_correction_revalues_usable_stock_and_episodes_without_touching_the_ledger(): void
    {
        $admin = $this->admin();
        $producto = Producto::factory()->create(['unidad_base' => 'kg', 'estado' => true]);
        $datos = $this->entrada($producto->id);
        $compra = $this->recibirInventario($datos)->assertCreated()->json('data');
        $this->patchJson(self::API."/productos/{$producto->id}/stock-minimo", ['stock_minimo' => '1'])->assertOk();
        $uri = self::API."/lotes/{$compra['lote_id']}";
        $caduca = now('Europe/Madrid')->subDay()->toDateString();
        $rectificar = ['caduca_el' => $caduca, 'caducidad_version' => 0, 'motivo' => 'Comprobación de etiqueta'];
        $version = $this->patchJson("$uri/caducidad", $rectificar)->assertOk()->json('data.caducidad_version');
        $this->patchJson("$uri/caducidad", $rectificar)->assertConflict()->assertJsonPath('code', 'CADUCIDAD_DESACTUALIZADA');
        $this->getJson(self::API."?producto_id={$producto->id}")->assertOk()
            ->assertJsonPath('data.0.stock_fisico', '2.000000')->assertJsonPath('data.0.stock_actual_utilizable', '0.000000')
            ->assertJsonPath('data.0.stock_tras_aprobacion', '0.000000')->assertJsonPath('data.0.valoraciones.0.valor_fisico', '7.00');
        $this->getJson(self::API.'/incidencias?estado=abierta')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson("$uri/rectificaciones-caducidad")->assertOk()
            ->assertJsonPath('data.0.actor_id', $admin->id)->assertJsonPath('data.0.caducidad_anterior', null)
            ->assertJsonPath('data.0.caducidad_nueva', $caduca);
        $this->patchJson("$uri/caducidad", ['caduca_el' => null, 'caducidad_version' => $version, 'motivo' => 'Revisión'])
            ->assertOk()->assertJsonPath('data.caduca_el', null);
        $this->getJson(self::API.'/incidencias?estado=resuelta')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->assertDatabaseCount('movimientos_inventario', 1);
        $this->assertDatabaseHas('movimientos_inventario', ['id' => $compra['movimiento_id'], 'valor_delta' => '7']);
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        $this->patchJson("$uri/caducidad", $rectificar)->assertForbidden();
        $this->getJson("$uri/rectificaciones-caducidad")->assertForbidden();
    }

    public function test_operations_reject_oversized_batches_before_writing(): void
    {
        $this->admin();
        $producto = Producto::factory()->create(['unidad_base' => 'l', 'estado' => true]);
        $datos = $this->entrada($producto->id);
        $this->postJson('/api/v2/aplicaciones', [
            'tratamiento_id' => 1, 'fecha_realizacion' => now('Europe/Madrid')->toDateString(),
            'parcelas' => array_fill(0, 51, ['parcela_id' => 1, 'cobertura' => 'parcial', 'sectores_ids' => [1], 'litros_agua' => '1']),
        ])->assertUnprocessable()->assertJsonValidationErrors('parcelas');
        $this->postJson('/api/v2/aplicaciones', [
            'tratamiento_id' => 1, 'fecha_realizacion' => now('Europe/Madrid')->toDateString(),
            'parcelas' => [
                ['parcela_id' => 1, 'cobertura' => 'parcial', 'sectores_ids' => range(1, 125), 'litros_agua' => '1'],
                ['parcela_id' => 2, 'cobertura' => 'parcial', 'sectores_ids' => range(126, 251), 'litros_agua' => '1'],
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors('parcelas');
        $this->assertDatabaseCount('aplicaciones_inventario', 0);
    }

    public function test_administrators_cannot_disable_or_remove_their_own_account_and_inactive_accounts_cannot_log_in(): void
    {
        $admin = $this->admin();
        $uri = "/api/usuarios/{$admin->id}";
        $datos = ['name' => $admin->name, 'email' => $admin->email, 'role' => 'admin', 'activo' => false];
        $this->patchJson($uri, $datos)->assertMethodNotAllowed();
        $this->putJson($uri, $datos)->assertConflict()->assertJsonPath('code', 'ULTIMO_ADMIN_ACTIVO');
        $this->deleteJson($uri)->assertConflict()->assertJsonPath('code', 'ULTIMO_ADMIN_ACTIVO');
        $this->putJson($uri, array_replace($datos, ['role' => 'user', 'activo' => true]))
            ->assertConflict()->assertJsonPath('code', 'ULTIMO_ADMIN_ACTIVO');
        $segundo = User::factory()->create(['role' => 'admin']);
        $this->deleteJson($uri)->assertConflict()->assertJsonPath('code', 'CUENTA_PROPIA_PROTEGIDA');
        $this->putJson("/api/usuarios/{$segundo->id}", [
            'name' => $segundo->name, 'email' => $segundo->email, 'role' => 'admin', 'activo' => false,
        ])->assertOk();
        $this->actingAs($segundo->refresh(), 'api')->getJson('/api/me')->assertForbidden();
        $this->postJson('/api/login', ['email' => $segundo->email, 'password' => 'password'])->assertUnauthorized();
        $this->assertSame(1, User::where('role', 'admin')->where('activo', true)->count());
    }

    private function admin(): User
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'api');

        return $admin;
    }

    private function entrada(int $producto): array
    {
        $proveedor = Proveedor::create(['nombre' => 'Prueba', 'nif' => 'CONSOLIDA', 'direccion' => 'Prueba',
            'telefono' => '123456789', 'email' => 'inventario@example.test', 'contacto' => 'Prueba']);

        return ['producto_id' => $producto, 'proveedor_id' => $proveedor->id, 'numero_lote' => 'LOTE',
            'cantidad' => '2', 'precio_total' => '7', 'fecha_adquisicion' => now('Europe/Madrid')->subDays(2)->toDateString()];
    }
}
