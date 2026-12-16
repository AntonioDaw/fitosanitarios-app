<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\InventarioDemoSeeder;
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

    public function test_v2_application_page_does_not_add_queries_per_row(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        $this->actingAs(User::where('role', 'admin')->firstOrFail(), 'api');

        $counts = [];
        foreach ([1, 3] as $pageSize) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->getJson("/api/v2/aplicaciones?per_page={$pageSize}");
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
            $response->assertOk()->assertJsonCount($pageSize, 'data');
        }

        $this->assertLessThanOrEqual($counts[0] + 2, $counts[1]);
    }
}
