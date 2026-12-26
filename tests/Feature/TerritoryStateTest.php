<?php

namespace Tests\Feature;

use App\Actions\CambiarEstadoTerritorio;
use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class TerritoryStateTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_admin_transitions_preserve_planting_and_individual_sector_state(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $parcela = Parcela::factory()->create();
        $activo = Sector::factory()->create(['parcela_id' => $parcela->id]);
        $inactivo = Sector::factory()->create(['parcela_id' => $parcela->id]);
        $cultivo = Cultivo::factory()->create();
        $activo->cultivos()->attach($cultivo);
        $this->actingAs($admin, 'api');

        $this->postJson("/api/sectores/{$inactivo->id}/desactivar", ['motivo' => '  Sin acceso  '])
            ->assertOk()->assertJsonPath('data.activo', false)
            ->assertJsonPath('cambio_estado.actor.id', $admin->id);
        $this->deleteJson("/api/parcelas/{$parcela->id}")->assertUnprocessable();
        $this->deleteJson("/api/parcelas/{$parcela->id}", ['motivo' => 'Descanso'])
            ->assertOk()->assertJsonPath('data.activo', false)
            ->assertJsonPath('data.sectors.0.disponible', false);
        $this->assertDatabaseHas('cultivo_sector', ['sector_id' => $activo->id, 'cultivo_id' => $cultivo->id]);
        $this->assertDatabaseHas('sectors', ['id' => $activo->id, 'activo' => true]);
        $this->assertDatabaseHas('sectors', ['id' => $inactivo->id, 'activo' => false]);
        $this->postJson("/api/sectores/{$activo->id}/desactivar", ['motivo' => 'Bloqueado'])->assertConflict();
        $this->postJson("/api/parcelas/{$parcela->id}/reactivar")
            ->assertOk()->assertJsonPath('data.sectors.0.disponible', true)
            ->assertJsonPath('data.sectors.1.disponible', false);
        $this->postJson("/api/sectores/{$inactivo->id}/reactivar")
            ->assertOk()->assertJsonPath('data.disponible', true);
        $this->deleteJson("/api/sectores/{$inactivo->id}")->assertUnprocessable();
        $this->deleteJson("/api/sectores/{$inactivo->id}", ['motivo' => 'Cambio de disponibilidad'])
            ->assertOk()->assertJsonPath('data.activo', false);
        $this->assertDatabaseHas('sectors', ['id' => $inactivo->id, 'activo' => false]);
        $this->postJson("/api/sectores/{$inactivo->id}/desactivar", ['motivo' => 'Repetida'])->assertConflict();
        $this->assertDatabaseCount('cambios_estado_territorio', 5);
        $this->getJson("/api/parcelas/{$parcela->id}/cambios-estado")
            ->assertOk()->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('data.0.accion', 'reactivacion');
        $this->getJson("/api/sectores/{$inactivo->id}/cambios-estado")
            ->assertOk()->assertJsonPath('pagination.total', 3)
            ->assertJsonPath('data.2.motivo', 'Sin acceso');
    }

    public function test_permissions_filters_details_and_operational_selectors(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $worker = User::factory()->create(['role' => 'user']);
        $parcela = Parcela::factory()->create();
        $sector = Sector::factory()->create(['parcela_id' => $parcela->id]);
        $otra = Parcela::factory()->create();
        $vacio = Sector::factory()->create(['parcela_id' => $otra->id]);
        $cultivo = Cultivo::factory()->create();
        $sector->cultivos()->attach($cultivo);
        $uri = "/api/parcelas/{$parcela->id}/desactivar";

        $this->postJson($uri, ['motivo' => 'Pausa'])->assertUnauthorized();
        $this->actingAs($worker, 'api');
        $this->postJson($uri, ['motivo' => 'Pausa'])->assertForbidden();
        $this->getJson("/api/parcelas/{$parcela->id}/cambios-estado")->assertForbidden();
        $this->getJson("/api/sectores/{$sector->id}/cambios-estado")->assertForbidden();
        $this->actingAs($admin, 'api');
        $this->postJson($uri, ['motivo' => ' '])->assertUnprocessable();
        $this->postJson($uri, ['motivo' => 'Pausa'])->assertOk();

        $this->getJson('/api/parcelas')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/parcelas?estado=inactivos&search=1')->assertOk()
            ->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/parcelas?estado=todos')->assertOk()->assertJsonPath('pagination.total', 2);
        $this->getJson('/api/parcelas?estado=otro')->assertUnprocessable();
        $this->getJson('/api/sectores')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson('/api/sectores?estado=inactivos')->assertOk()->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.activo', true)->assertJsonPath('data.0.disponible', false);
        $this->getJson('/api/sectores?estado=todos')->assertOk()->assertJsonPath('pagination.total', 2);
        $this->getJson("/api/parcelas/{$parcela->id}")->assertOk()
            ->assertJsonPath('data.sectors.0.cultivo_actual.id', $cultivo->id)
            ->assertJsonPath('data.ultimo_cambio_estado.motivo', 'Pausa');
        $this->getJson("/api/sectores/{$sector->id}")->assertOk()
            ->assertJsonPath('data.disponible', false);
        $this->getJson('/api/sectores/vacios')->assertOk()->assertJsonPath('data.0.id', $vacio->id);
        $this->getJson('/api/sectores/tipo?tipo_id='.$cultivo->tipo_id)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson("/api/cultivos/plantar/{$cultivo->id}", ['sector_id' => $sector->id])->assertConflict();
        $this->postJson('/api/sectores', ['parcela_id' => $parcela->id, 'numero_sector' => 999])->assertConflict();
        $this->putJson("/api/sectores/{$sector->id}", ['parcela_id' => $parcela->id, 'numero_sector' => 999])->assertConflict();
    }

    public function test_failed_audit_insert_rolls_back_state_change(): void
    {
        $parcela = Parcela::factory()->create();

        try {
            app(CambiarEstadoTerritorio::class)->ejecutar('parcela', $parcela->id, false, 999999, 'Prueba');
            $this->fail('Se aceptó un actor inexistente.');
        } catch (QueryException) {
            $this->assertDatabaseHas('parcelas', ['id' => $parcela->id, 'activo' => true]);
            $this->assertDatabaseCount('cambios_estado_territorio', 0);
        }
    }
}
