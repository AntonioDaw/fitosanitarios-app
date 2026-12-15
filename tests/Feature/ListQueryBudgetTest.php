<?php

namespace Tests\Feature;

use App\Models\Aplicacion;
use App\Models\Parcela;
use App\Models\Tratamiento;
use App\Models\UnidadProducto;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class ListQueryBudgetTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new LogicException('Estas pruebas requieren SQLite en memoria.');
        }
    }

    public function test_list_queries_do_not_grow_with_the_page_and_application_keeps_sparse_units(): void
    {
        $this->seed(DatabaseSeeder::class);
        $actor = User::factory()->create(['role' => 'user']);
        $this->actingAs($actor, 'api');
        $treatment = Tratamiento::query()->firstOrFail();
        $sector = Parcela::whereHas('sectors')->firstOrFail()->sectors()->firstOrFail();
        [$spent, $open] = UnidadProducto::query()->orderBy('id')->limit(2)->get()->all();
        $spent->update(['estado' => 2]);
        $open->update(['estado' => 1]);
        for ($i = 1; $i <= 5; $i++) {
            $application = Aplicacion::create(['user_id' => $actor->id, 'tratamiento_id' => $treatment->id, 'litros' => $i]);
            $application->sectores()->attach($sector, ['litros_aplicados' => $i]);
            $application->unidadesProducto()->attach([$spent->id, $open->id]);
        }

        foreach ([
            'cultivos' => 3, 'parcelas' => 3, 'sectores' => 3,
            'unidadproductos' => 4, 'tratamientos' => 9, 'aplicaciones' => 8,
        ] as $module => $budget) {
            foreach ([2, 5] as $perPage) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $response = $this->getJson("/api/{$module}?per_page={$perPage}");
                $queries = count(DB::getQueryLog());
                DB::disableQueryLog();

                $response->assertOk()->assertJsonCount($perPage, 'data')
                    ->assertJsonPath('pagination.per_page', $perPage);
                $this->assertLessThanOrEqual($budget, $queries, $module);
                if ($module === 'aplicaciones') {
                    $response->assertJsonMissingPath('data.0.unidades_producto.0')
                        ->assertJsonPath('data.0.unidades_producto.1.id', $open->id)
                        ->assertJsonPath('data.0.gasto_por_producto', null);
                }
            }
        }
    }
}
