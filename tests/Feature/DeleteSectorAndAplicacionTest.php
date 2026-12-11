<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class DeleteSectorAndAplicacionTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = $this->app['db']->connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_admin_deletes_the_requested_sector(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $parcela = $this->insert('parcelas', ['nombre' => 'Parcela de prueba', 'numero_parcela' => 1, 'area' => 10]);
        $sector = $this->insert('sectors', ['numero_sector' => 1, 'parcela_id' => $parcela]);
        $otroSector = $this->insert('sectors', ['numero_sector' => 2, 'parcela_id' => $parcela]);
        $route = "/api/sectores/{$sector}";

        $this->assertDeleteRequiresAdmin($route);
        $this->actingAs($admin, 'api');
        $this->deleteJson($route)->assertOk()->assertJsonPath('status', 'success');
        $this->assertDatabaseMissing('sectors', ['id' => $sector]);
        $this->assertDatabaseHas('sectors', ['id' => $otroSector]);
        $this->deleteJson($route)->assertNotFound();
    }

    public function test_admin_deletes_an_approved_application_and_its_links_while_preserving_inventory(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $tipo = $this->insert('tipos', ['nombre' => 'Tipo de prueba', 'icono' => 'prueba.png']);
        $tratamiento = $this->insert('tratamientos', ['tipo_id' => $tipo]);
        $parcela = $this->insert('parcelas', ['nombre' => 'Parcela de prueba', 'numero_parcela' => 1, 'area' => 10]);
        $sector = $this->insert('sectors', ['numero_sector' => 1, 'parcela_id' => $parcela]);
        $producto = $this->insert('productos', ['nombre' => 'Producto de prueba', 'sustancia_activa' => 'Prueba']);
        $proveedor = $this->insert('proveedors', [
            'nombre' => 'Proveedor de prueba', 'nif' => '00000000T', 'direccion' => 'Prueba',
            'telefono' => '000000000', 'email' => 'proveedor@example.test', 'contacto' => 'Prueba',
        ]);
        $unidad = $this->insert('unidad_productos', [
            'producto_id' => $producto, 'proveedor_id' => $proveedor, 'codigo_interno' => 'prueba', 'estado' => 0,
        ]);
        DB::table('producto_tratamiento')->insert([
            'tratamiento_id' => $tratamiento, 'producto_id' => $producto, 'cantidad_por_100_litros' => 10,
        ]);

        $this->deleteJson('/api/aplicaciones/1')->assertUnauthorized();
        $worker = User::factory()->create(['role' => 'user']);
        $this->actingAs($worker, 'api');
        $created = $this->postJson('/api/aplicaciones', [
            'user_id' => $worker->id,
            'tratamiento_id' => $tratamiento,
            'litros' => 10,
            'sectors' => [['id' => $sector, 'litros_aplicados' => 10]],
            'unidad_productos' => [['id' => $unidad, 'estado' => 1]],
        ])->assertCreated();
        $aplicacion = $created->json('aplicacion.id');
        $route = "/api/aplicaciones/{$aplicacion}";
        $approveRoute = "/api/aplicaciones/aprobar/{$aplicacion}";
        $this->assertDatabaseHas('aplicacions', ['id' => $aplicacion, 'estado' => 'provisional']);
        $this->assertDatabaseHas('unidad_productos', ['id' => $unidad, 'estado' => 1]);
        $this->assertDatabaseHas('aplicacion_sector', ['aplicacion_id' => $aplicacion, 'sector_id' => $sector]);
        $this->assertDatabaseHas('aplicacion_unidad_producto', ['aplicacion_id' => $aplicacion, 'unidad_producto_id' => $unidad]);
        $this->deleteJson($route)->assertForbidden();
        $this->postJson($approveRoute)->assertForbidden();

        $this->actingAs($admin, 'api');
        $this->postJson($approveRoute)->assertOk();
        $this->assertDatabaseHas('aplicacions', ['id' => $aplicacion, 'estado' => 'validada']);
        $this->deleteJson($route)->assertNoContent();
        $this->assertDatabaseMissing('aplicacions', ['id' => $aplicacion]);
        $this->assertDatabaseMissing('aplicacion_sector', ['aplicacion_id' => $aplicacion]);
        $this->assertDatabaseMissing('aplicacion_unidad_producto', ['aplicacion_id' => $aplicacion]);
        $this->assertDatabaseHas('sectors', ['id' => $sector]);
        $this->assertDatabaseHas('unidad_productos', ['id' => $unidad, 'estado' => 1]);
        $this->deleteJson($route)->assertNotFound();
    }

    private function assertDeleteRequiresAdmin(string $route): void
    {
        $this->deleteJson($route)->assertUnauthorized();
        $this->actingAs(User::factory()->create(['role' => 'user']), 'api');
        $this->deleteJson($route)->assertForbidden();
    }

    private function insert(string $table, array $attributes): int
    {
        return DB::table($table)->insertGetId($attributes);
    }
}
