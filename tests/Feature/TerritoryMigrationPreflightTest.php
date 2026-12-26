<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

class TerritoryMigrationPreflightTest extends TestCase
{
    public function test_new_insert_rule_preserves_old_unknown_snapshots(): void
    {
        if (! app()->environment('testing')) {
            throw new LogicException('La prueba histórica solo usa una base descartable.');
        }
        config(['database.connections.territory_history' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $original = DB::getDefaultConnection();
        try {
            DB::setDefaultConnection('territory_history');
            Schema::create('aplicacion_inventario_sectores', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('cultivo_id_registrado')->nullable();
                $table->string('cultivo_nombre_registrado')->nullable();
            });
            DB::table('aplicacion_inventario_sectores')->insert(['cultivo_id_registrado' => null,
                'cultivo_nombre_registrado' => null]);
            $migration = require database_path('migrations/2026_12_26_000001_require_new_application_variety.php');
            $migration->up();
            $this->assertDatabaseHas('aplicacion_inventario_sectores', [
                'id' => 1, 'cultivo_id_registrado' => null, 'cultivo_nombre_registrado' => null,
            ], 'territory_history');
            try {
                DB::table('aplicacion_inventario_sectores')->insert(['cultivo_id_registrado' => null,
                    'cultivo_nombre_registrado' => null]);
                $this->fail('La nueva inserción aceptó una variedad desconocida.');
            } catch (QueryException) {
                $this->assertDatabaseCount('aplicacion_inventario_sectores', 1, 'territory_history');
            }
        } finally {
            DB::setDefaultConnection($original);
            DB::disconnect('territory_history');
        }
    }

    public function test_duplicate_varieties_stop_migration_before_any_schema_change(): void
    {
        if (! app()->environment('testing')) {
            throw new LogicException('La prevalidación solo usa una base de pruebas descartable.');
        }

        config(['database.connections.territory_preflight' => [
            'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true,
        ]]);
        $original = DB::getDefaultConnection();
        try {
            DB::setDefaultConnection('territory_preflight');
            Schema::create('cultivo_sector', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('cultivo_id');
                $table->unsignedBigInteger('sector_id');
            });
            DB::table('cultivo_sector')->insert([
                ['cultivo_id' => 1, 'sector_id' => 7],
                ['cultivo_id' => 2, 'sector_id' => 7],
            ]);

            $migration = require database_path('migrations/2026_12_25_000001_add_territory_state_and_application_variety.php');
            try {
                $migration->up();
                $this->fail('La migración aceptó un sector con dos variedades.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('sector 7', $exception->getMessage());
            }
            $this->assertFalse(Schema::hasTable('parcelas'));
            $this->assertFalse(Schema::hasTable('cambios_estado_territorio'));
            $this->assertDatabaseCount('cultivo_sector', 2, 'territory_preflight');
        } finally {
            DB::setDefaultConnection($original);
            DB::disconnect('territory_preflight');
        }
    }
}
