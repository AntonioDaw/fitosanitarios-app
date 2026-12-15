<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rectificaciones_caducidad', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lote_id')->constrained('lotes_inventario')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->date('caducidad_anterior')->nullable();
            $table->date('caducidad_nueva')->nullable();
            $table->text('motivo');
            $table->timestamp('ocurrida_en', 6)->useCurrent();
            $table->index(['lote_id', 'id']);
        });

        Schema::create('idempotencia_recepciones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->uuid('clave');
            $table->char('huella', 64);
            $table->foreignId('adquisicion_id')->nullable()->unique()->constrained('adquisiciones')->restrictOnDelete();
            $table->longText('respuesta')->nullable();
            $table->unique(['actor_id', 'clave']);
        });
        foreach (['UPDATE', 'DELETE'] as $evento) {
            $accion = DB::getDriverName() === 'mysql'
                ? "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Rectificacion inmutable'"
                : "BEGIN SELECT RAISE(ABORT, 'Rectificacion inmutable'); END";
            DB::unprepared("CREATE TRIGGER inv_rectificacion_$evento BEFORE $evento ON rectificaciones_caducidad FOR EACH ROW $accion");
        }
        foreach (['adquisiciones', 'partidas_inventario'] as $tabla) {
            $accion = DB::getDriverName() === 'mysql'
                ? "BEGIN IF HEX(NEW.moneda) <> '455552' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Moneda distinta de EUR'; END IF; END"
                : "WHEN HEX(NEW.moneda) <> '455552' BEGIN SELECT RAISE(ABORT, 'Moneda distinta de EUR'); END";
            DB::unprepared("CREATE TRIGGER inv_eur_$tabla BEFORE INSERT ON $tabla FOR EACH ROW $accion");
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS inv_rectificacion_UPDATE');
        DB::unprepared('DROP TRIGGER IF EXISTS inv_rectificacion_DELETE');
        DB::unprepared('DROP TRIGGER IF EXISTS inv_eur_partidas_inventario');
        DB::unprepared('DROP TRIGGER IF EXISTS inv_eur_adquisiciones');
        Schema::dropIfExists('idempotencia_recepciones');
        Schema::dropIfExists('rectificaciones_caducidad');
    }
};
