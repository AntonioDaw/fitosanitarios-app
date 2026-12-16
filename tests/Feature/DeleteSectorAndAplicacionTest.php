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
