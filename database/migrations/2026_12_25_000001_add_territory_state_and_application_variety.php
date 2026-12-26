<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new LogicException('El esquema territorial requiere MySQL o SQLite verificado.');
        }

        // MySQL no revierte DDL: detectar la anomalía antes del primer ALTER TABLE.
        $duplicado = DB::table('cultivo_sector')->select('sector_id')
            ->groupBy('sector_id')->havingRaw('COUNT(*) > 1')->first();
        if ($duplicado !== null) {
            throw new LogicException("El sector {$duplicado->sector_id} tiene varias variedades; revisar antes de migrar.");
        }

        Schema::table('parcelas', function (Blueprint $table): void {
            $table->boolean('activo')->default(true);
        });
        Schema::table('sectors', function (Blueprint $table): void {
            $table->boolean('activo')->default(true);
        });
        Schema::table('cultivo_sector', function (Blueprint $table): void {
            $table->unique('sector_id', 'territorio_sector_cultivo_unico');
        });

        Schema::create('cambios_estado_territorio', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('parcela_id')->nullable()->constrained('parcelas')->restrictOnDelete();
            $table->foreignId('sector_id')->nullable()->constrained('sectors')->restrictOnDelete();
            $table->string('accion', 20);
            $table->text('motivo')->nullable();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('ocurrido_en', 6);
            $table->index(['parcela_id', 'ocurrido_en', 'id'], 'territorio_parcela_fecha_idx');
            $table->index(['sector_id', 'ocurrido_en', 'id'], 'territorio_sector_fecha_idx');
        });

        Schema::table('aplicacion_inventario_sectores', function (Blueprint $table): void {
            // Escalares sin FK: una baja posterior del catálogo no borra la copia.
            $table->unsignedBigInteger('cultivo_id_registrado')->nullable();
            $table->string('cultivo_nombre_registrado')->nullable();
        });

        foreach (['parcelas', 'sectors'] as $table) {
            foreach (['INSERT', 'UPDATE'] as $event) {
                $this->createTrigger("territorio_{$table}_".strtolower($event), $event, $table,
                    'NEW.activo IS NULL OR NEW.activo NOT IN (0, 1)');
            }
        }

        $this->createTrigger('territorio_cambio_insert', 'INSERT', 'cambios_estado_territorio',
            '(NEW.parcela_id IS NULL) = (NEW.sector_id IS NULL)
                OR NEW.accion NOT IN (\'desactivacion\', \'reactivacion\')
                OR NEW.accion IS NULL
                OR (NEW.accion = \'desactivacion\' AND (NEW.motivo IS NULL OR TRIM(NEW.motivo) = \'\'))
                OR (NEW.motivo IS NOT NULL AND '.($driver === 'mysql' ? 'CHAR_LENGTH' : 'LENGTH').'(NEW.motivo) > 4000)');
        $this->createTrigger('territorio_cambio_update', 'UPDATE', 'cambios_estado_territorio', '1 = 1');
        $this->createTrigger('territorio_cambio_delete', 'DELETE', 'cambios_estado_territorio', '1 = 1');
        $this->createTrigger('territorio_variedad_insert', 'INSERT', 'aplicacion_inventario_sectores',
            '(NEW.cultivo_id_registrado IS NULL) <> (NEW.cultivo_nombre_registrado IS NULL)
                OR (NEW.cultivo_id_registrado IS NOT NULL AND NEW.cultivo_id_registrado <= 0)
                OR (NEW.cultivo_nombre_registrado IS NOT NULL AND TRIM(NEW.cultivo_nombre_registrado) = \'\')');
    }

    /** El rollback borraría estados o copias históricas y requiere una restauración planificada. */
    public function down(): void
    {
        throw new LogicException('No revertir el esquema territorial sin una restauración y conciliación autorizadas.');
    }

    private function createTrigger(string $name, string $event, string $table, string $invalid): void
    {
        $sql = DB::getDriverName() === 'mysql'
            ? "BEGIN IF ({$invalid}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Integridad territorial'; END IF; END"
            : "WHEN ({$invalid}) BEGIN SELECT RAISE(ABORT, 'Integridad territorial'); END";
        DB::unprepared("CREATE TRIGGER {$name} BEFORE {$event} ON {$table} FOR EACH ROW {$sql}");
    }
};
