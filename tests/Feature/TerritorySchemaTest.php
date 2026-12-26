<?php

namespace Tests\Feature;

use App\Models\Cultivo;
use App\Models\Parcela;
use App\Models\Sector;
use App\Models\User;
use Database\Seeders\InventarioDemoSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class TerritorySchemaTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $connection = DB::connection();
        $sqlite = $connection->getDriverName() === 'sqlite' && $connection->getDatabaseName() === ':memory:';
        $mysql = $connection->getDriverName() === 'mysql' && $connection->getConfig('host') === 'fitosanitarios-43-db'
            && $connection->getDatabaseName() === 'fitosanitarios_43_test';
        if (! app()->environment('testing') || (! $sqlite && ! $mysql)) {
            throw new LogicException('La suite territorial requiere una base descartable.');
        }
    }

    public function test_new_demo_applications_have_snapshots_and_operational_rows_start_active(): void
    {
        $this->seed(InventarioDemoSeeder::class);

        $this->assertSame(0, DB::table('parcelas')->where('activo', false)->count());
        $this->assertSame(0, DB::table('sectors')->where('activo', false)->count());
        $this->assertSame(0, DB::table('cambios_estado_territorio')->count());
        $this->assertSame(0, DB::table('aplicacion_inventario_sectores')
            ->whereNull('cultivo_id_registrado')->orWhereNull('cultivo_nombre_registrado')->count());
        $this->assertGreaterThan(0, DB::table('aplicacion_inventario_sectores')->count());
        $this->assertDatabaseCount('movimientos_inventario', 15);
    }

    public function test_one_variety_per_sector_is_enforced_by_sql(): void
    {
        $sector = Sector::factory()->create();
        $first = Cultivo::factory()->create();
        $second = Cultivo::factory()->create();
        $sector->cultivos()->attach($first->id);

        $this->rejected(fn () => $sector->cultivos()->attach($second->id));
        $this->assertDatabaseCount('cultivo_sector', 1);
    }

    public function test_operational_flags_accept_only_boolean_values(): void
    {
        $plot = Parcela::factory()->create();
        $sector = Sector::factory()->create(['parcela_id' => $plot->id]);

        $this->rejected(fn () => DB::table('parcelas')->where('id', $plot->id)->update(['activo' => 2]));
        $this->rejected(fn () => DB::table('sectors')->where('id', $sector->id)->update(['activo' => 2]));
        $this->assertDatabaseHas('parcelas', ['id' => $plot->id, 'activo' => true]);
        $this->assertDatabaseHas('sectors', ['id' => $sector->id, 'activo' => true]);
    }

    public function test_snapshot_pair_and_immutability_survive_catalog_deletion(): void
    {
        $this->seed(InventarioDemoSeeder::class);
        $plot = DB::table('aplicacion_inventario_parcelas as p')
            ->join('aplicaciones_inventario as a', 'a.id', '=', 'p.aplicacion_id')
            ->where('a.estado_flujo', 'pendiente')->select('p.*')->first();
        $sector = Sector::factory()->create(['parcela_id' => $plot->parcela_id]);
        $crop = Cultivo::factory()->create(['nombre' => 'Variedad de prueba']);
        $sector->cultivos()->attach($crop->id);
        $row = [
            'aplicacion_parcela_id' => $plot->id,
            'parcela_id' => $plot->parcela_id,
            'sector_id' => $sector->id,
        ];

        $this->rejected(fn () => DB::table('aplicacion_inventario_sectores')->insert($row + [
            'cultivo_id_registrado' => $crop->id,
        ]));
        $this->rejected(fn () => DB::table('aplicacion_inventario_sectores')->insert($row + [
            'cultivo_nombre_registrado' => $crop->nombre,
        ]));
        $this->rejected(fn () => DB::table('aplicacion_inventario_sectores')->insert($row));
        $id = DB::table('aplicacion_inventario_sectores')->insertGetId($row + [
            'cultivo_id_registrado' => $crop->id,
            'cultivo_nombre_registrado' => $crop->nombre,
        ]);
        $this->rejected(fn () => DB::table('aplicacion_inventario_sectores')->where('id', $id)
            ->update(['cultivo_nombre_registrado' => 'Otro nombre']));
        $this->rejected(fn () => DB::table('aplicacion_inventario_sectores')->where('id', $id)->delete());

        $crop->update(['nombre' => 'Nombre posterior']);
        $sector->cultivos()->detach($crop->id);
        $crop->delete();
        $this->assertDatabaseHas('aplicacion_inventario_sectores', [
            'id' => $id,
            'cultivo_id_registrado' => $crop->id,
            'cultivo_nombre_registrado' => 'Variedad de prueba',
        ]);
    }

    public function test_audit_requires_one_entity_and_valid_transition_and_cannot_be_rewritten(): void
    {
        $actor = User::factory()->create();
        $plot = Parcela::factory()->create();
        $sector = Sector::factory()->create(['parcela_id' => $plot->id]);
        $event = [
            'parcela_id' => $plot->id,
            'sector_id' => null,
            'accion' => 'desactivacion',
            'motivo' => 'Motivo de prueba',
            'actor_id' => $actor->id,
            'ocurrido_en' => '2026-12-25 10:00:00',
        ];

        $this->rejected(fn () => DB::table('cambios_estado_territorio')->insert(array_replace($event, ['sector_id' => $sector->id])));
        $this->rejected(fn () => DB::table('cambios_estado_territorio')->insert(array_replace($event, ['parcela_id' => null])));
        $this->rejected(fn () => DB::table('cambios_estado_territorio')->insert(array_replace($event, ['motivo' => ' '])));
        $this->rejected(fn () => DB::table('cambios_estado_territorio')->insert(array_replace($event, ['accion' => 'borrado'])));
        $id = DB::table('cambios_estado_territorio')->insertGetId($event);
        $this->rejected(fn () => DB::table('cambios_estado_territorio')->where('id', $id)->update(['motivo' => 'Otro']));
        $this->rejected(fn () => DB::table('cambios_estado_territorio')->where('id', $id)->delete());
        $this->rejected(fn () => $actor->delete());
        $this->rejected(fn () => $plot->delete());
        DB::table('cambios_estado_territorio')->insert(array_replace($event, [
            'parcela_id' => null, 'sector_id' => $sector->id, 'accion' => 'reactivacion', 'motivo' => null,
        ]));
        $this->rejected(fn () => $sector->delete());
        $this->assertDatabaseHas('cambios_estado_territorio', ['id' => $id, 'motivo' => 'Motivo de prueba']);
    }

    private function rejected(callable $write): void
    {
        try {
            DB::transaction($write);
        } catch (QueryException $exception) {
            $this->assertNotNull($exception->errorInfo);

            return;
        }

        $this->fail('La base aceptó una escritura que debía rechazar.');
    }
}
