<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $invalida = "NEW.estado_flujo <> OLD.estado_flujo AND NOT (
            (OLD.estado_flujo = 'pendiente' AND NEW.estado_flujo = 'rechazada'
                AND NEW.rechazada_por IS NOT NULL AND NEW.rechazada_en IS NOT NULL)
            OR (OLD.estado_flujo = 'pendiente' AND NEW.estado_flujo = 'aprobada' AND EXISTS (
                SELECT 1 FROM operaciones_inventario WHERE aplicacion_id = OLD.id AND tipo = 'aprobacion'
            ))
            OR (OLD.estado_flujo = 'aprobada' AND NEW.estado_flujo = 'anulada' AND EXISTS (
                SELECT 1 FROM operaciones_inventario WHERE aplicacion_id = OLD.id AND tipo = 'anulacion'
            ))
        )";
        $accion = DB::getDriverName() === 'mysql'
            ? "BEGIN IF ($invalida) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Transicion de inventario invalida'; END IF; END"
            : "WHEN ($invalida) BEGIN SELECT RAISE(ABORT, 'Transicion de inventario invalida'); END";

        DB::unprepared("CREATE TRIGGER inv_app_transicion BEFORE UPDATE ON aplicaciones_inventario FOR EACH ROW $accion");
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS inv_app_transicion');
    }
};
