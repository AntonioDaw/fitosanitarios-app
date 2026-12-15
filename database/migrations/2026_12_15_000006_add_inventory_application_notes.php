<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tratamiento_inventario_cambios', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tratamiento_id')->constrained('tratamientos')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('ocurrido_en', 6)->useCurrent();
            $table->text('descripcion_anterior')->nullable();
            $table->text('descripcion_nueva');
        });
        $this->alterarAplicaciones(function (Blueprint $table): void {
            $table->text('observaciones')->nullable();
            $table->foreignId('rechazada_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('rechazada_en', 6)->nullable();
            $table->text('motivo_rechazo')->nullable();
        });
        $cerrada = 'EXISTS (SELECT 1 FROM aplicaciones_inventario WHERE version_id = NEW.version_id)
            OR EXISTS (SELECT 1 FROM tratamiento_versiones v JOIN tratamiento_versiones posterior
                ON posterior.tratamiento_id = v.tratamiento_id AND posterior.numero > v.numero
                WHERE v.id = NEW.version_id)';
        $sql = DB::getDriverName() === 'mysql'
            ? "BEGIN IF ({$cerrada}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Receta historica inmutable'; END IF; END"
            : "WHEN ({$cerrada}) BEGIN SELECT RAISE(ABORT, 'Receta historica inmutable'); END";
        DB::unprepared("CREATE TRIGGER inv_receta_cerrada_insert BEFORE INSERT ON tratamiento_version_productos FOR EACH ROW {$sql}");
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS inv_receta_cerrada_insert');
        $this->alterarAplicaciones(function (Blueprint $table): void {
            $table->dropConstrainedForeignId('rechazada_por');
            $table->dropColumn(['observaciones', 'rechazada_en', 'motivo_rechazo']);
        });
        Schema::dropIfExists('tratamiento_inventario_cambios');
    }

    /** SQLite reconstruye la tabla para cambiar la clave foránea y no conserva sus triggers. */
    private function alterarAplicaciones(Closure $cambio): void
    {
        $triggers = DB::getDriverName() === 'sqlite'
            ? DB::table('sqlite_master')->where('type', 'trigger')->where('tbl_name', 'aplicaciones_inventario')->get(['name', 'sql'])
            : collect();
        Schema::table('aplicaciones_inventario', $cambio);
        foreach ($triggers as $trigger) {
            if (! DB::table('sqlite_master')->where('type', 'trigger')->where('name', $trigger->name)->exists()) {
                DB::unprepared($trigger->sql);
            }
        }
    }
};
