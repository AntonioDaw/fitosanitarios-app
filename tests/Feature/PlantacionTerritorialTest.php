<?php

namespace Tests\Feature;

use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class PlantacionTerritorialTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'sqlite' || $connection->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_admin_plants_one_or_many_and_unplants_only_the_selected_link(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plot = Parcela::factory()->create();
        [$first, $second, $third] = $this->sectors($plot, 3);
        $crop = Cultivo::factory()->create();
        $this->actingAs($admin, 'api');

        $this->postJson("/api/cultivos/plantar/{$crop->id}", ['sector_id' => $first->id])
            ->assertOk()->assertExactJson(['message' => 'Cultivo plantado correctamente']);
        $this->postJson("/api/parcelas/{$plot->id}/plantar-sectores", [
            'cultivo_id' => $crop->id, 'sector_ids' => [$third->id, $second->id],
        ])->assertOk()->assertJsonPath('data', [
            'parcela_id' => $plot->id, 'cultivo_id' => $crop->id, 'sector_ids' => [$second->id, $third->id],
        ]);
        $this->assertDatabaseCount('cultivo_sector', 3);

        $this->postJson("/api/sectores/{$second->id}/desplantar")
            ->assertOk()->assertJsonPath('data.sector_id', $second->id)
            ->assertJsonPath('data.cultivo_id', $crop->id);
        $this->assertDatabaseHas('sectors', ['id' => $second->id, 'activo' => true]);
        $this->assertDatabaseHas('cultivo_sector', ['sector_id' => $first->id, 'cultivo_id' => $crop->id]);
        $this->assertDatabaseHas('cultivo_sector', ['sector_id' => $third->id, 'cultivo_id' => $crop->id]);
        $this->assertDatabaseMissing('cultivo_sector', ['sector_id' => $second->id]);
        $this->postJson("/api/sectores/{$second->id}/desplantar")
            ->assertConflict()->assertJsonPath('code', 'SECTOR_VACIO');
        $this->deleteJson("/api/cultivos/{$crop->id}")->assertConflict()->assertJsonPath('code', 'CULTIVO_PLANTADO');
        $this->postJson("/api/sectores/{$first->id}/desplantar")->assertOk();
        $this->postJson("/api/sectores/{$third->id}/desplantar")->assertOk();
        $this->deleteJson("/api/cultivos/{$crop->id}")->assertOk();
    }

    public function test_all_inputs_and_availability_are_checked_before_any_link_is_written(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $plot = Parcela::factory()->create();
        [$first, $second, $third] = $this->sectors($plot, 3);
        $otherPlot = Parcela::factory()->create();
        [$foreign] = $this->sectors($otherPlot, 1);
        $crop = Cultivo::factory()->create();
        $this->actingAs($admin, 'api');
        $uri = "/api/parcelas/{$plot->id}/plantar-sectores";
        $body = ['cultivo_id' => $crop->id, 'sector_ids' => [$first->id, $second->id]];

        $this->postJson($uri, $body + ['ignored' => true])->assertOk();
        $this->postJson($uri, ['cultivo_id' => $crop->id, 'sector_ids' => [$first->id, $first->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('sector_ids.1');
        $this->postJson($uri, ['cultivo_id' => $crop->id, 'sector_ids' => []])
            ->assertUnprocessable()->assertJsonValidationErrors('sector_ids');
        $this->postJson($uri, ['cultivo_id' => $crop->id, 'sector_ids' => array_fill(0, 251, $third->id)])
            ->assertUnprocessable()->assertJsonValidationErrors('sector_ids');
        $this->postJson($uri, ['cultivo_id' => $crop->id, 'sector_ids' => [$third->id, 999999]])
            ->assertUnprocessable()->assertJsonValidationErrors('sector_ids.1');
        $this->postJson($uri, ['cultivo_id' => $crop->id, 'sector_ids' => [$third->id, $foreign->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('sector_ids');
        $this->postJson($uri, ['cultivo_id' => $crop->id, 'sector_ids' => [$third->id, $first->id]])
            ->assertConflict()->assertJsonPath('code', 'SECTOR_OCUPADO');
        $this->postJson("/api/cultivos/plantar/{$crop->id}", ['sector_id' => $first->id])->assertBadRequest()
            ->assertJsonPath('code', 'SECTOR_OCUPADO');
        $this->assertDatabaseMissing('cultivo_sector', ['sector_id' => $third->id]);

        $this->postJson("/api/sectores/{$third->id}/desactivar", ['motivo' => 'Sin acceso'])->assertOk();
        $this->postJson($uri, ['cultivo_id' => $crop->id, 'sector_ids' => [$third->id]])
            ->assertConflict()->assertJsonPath('code', 'SECTOR_INACTIVO');
        $this->postJson("/api/sectores/{$third->id}/desplantar")
            ->assertConflict()->assertJsonPath('code', 'SECTOR_NO_DISPONIBLE');
        $this->postJson("/api/parcelas/{$plot->id}/desactivar", ['motivo' => 'Pausa'])->assertOk();
        $this->postJson($uri, ['cultivo_id' => $crop->id, 'sector_ids' => [$first->id]])
            ->assertConflict()->assertJsonPath('code', 'PARCELA_INACTIVA');
        $this->postJson("/api/sectores/{$first->id}/desplantar")
            ->assertConflict()->assertJsonPath('code', 'SECTOR_NO_DISPONIBLE');
        $this->assertDatabaseCount('cultivo_sector', 2);
    }

    public function test_only_active_admin_can_change_plantings(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $worker = User::factory()->create(['role' => 'user']);
        $plot = Parcela::factory()->create();
        [$sector] = $this->sectors($plot, 1);
        $crop = Cultivo::factory()->create();
        $multiple = "/api/parcelas/{$plot->id}/plantar-sectores";
        $individual = "/api/cultivos/plantar/{$crop->id}";
        $unplant = "/api/sectores/{$sector->id}/desplantar";
        $payload = ['cultivo_id' => $crop->id, 'sector_ids' => [$sector->id]];

        foreach ([$multiple => $payload, $individual => ['sector_id' => $sector->id], $unplant => []] as $route => $data) {
            $this->postJson($route, $data)->assertUnauthorized();
        }
        $this->actingAs($worker, 'api');
        foreach ([$multiple => $payload, $individual => ['sector_id' => $sector->id], $unplant => []] as $route => $data) {
            $this->postJson($route, $data)->assertForbidden();
        }
        $admin->forceFill(['activo' => false])->save();
        $this->actingAs($admin, 'api');
        $this->postJson($multiple, $payload)->assertForbidden();
        $this->postJson($individual, ['sector_id' => $sector->id])->assertForbidden();
        $this->postJson($unplant)->assertForbidden();
        $this->assertDatabaseCount('cultivo_sector', 0);
    }

    /** @return array<int, Sector> */
    private function sectors(Parcela $plot, int $count): array
    {
        $sectors = [];
        for ($number = 1; $number <= $count; $number++) {
            $sectors[] = $plot->sectors()->create(['numero_sector' => $number]);
        }

        return $sectors;
    }
}
