<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tratamientos', fn (Blueprint $table) => $table->dateTime('inventario_finalizado_en', 6)->nullable());
        Schema::table('tratamiento_versiones', fn (Blueprint $table) => $table->text('motivo')->nullable());
        $mysql = DB::getDriverName() === 'mysql';
        $reglas = [
            'inv_app_obs_inmutables' => ['aplicaciones_inventario', 'UPDATE', $mysql
                ? 'NOT (NEW.observaciones <=> OLD.observaciones)' : 'NEW.observaciones IS NOT OLD.observaciones'],
            'inv_reintegro_exacto' => ['movimientos_inventario', 'INSERT', "NEW.movimiento_revertido_id IS NOT NULL AND NOT EXISTS (
                SELECT 1 FROM movimientos_inventario m JOIN operaciones_inventario o ON o.id = m.operacion_id
                WHERE m.id = NEW.movimiento_revertido_id AND o.tipo = 'aprobacion'
                    AND m.aplicacion_id = NEW.aplicacion_id AND m.partida_id = NEW.partida_id AND m.consumo_id = NEW.consumo_id
                    AND m.cantidad_delta = -NEW.cantidad_delta AND m.valor_delta = -NEW.valor_delta
            )"],
        ];
        foreach (['parcelas', 'sectores', 'productos', 'consumos'] as $detalle) {
            $aplicacion = $detalle === 'sectores'
                ? '(SELECT aplicacion_id FROM aplicacion_inventario_parcelas WHERE id = NEW.aplicacion_parcela_id)'
                : 'NEW.aplicacion_id';
            $reglas["inv_app_cerrada_$detalle"] = ["aplicacion_inventario_$detalle", 'INSERT',
                "EXISTS (SELECT 1 FROM aplicaciones_inventario WHERE id = $aplicacion AND estado_flujo <> 'pendiente')"];
        }
        foreach ($reglas as $nombre => [$tabla, $evento, $invalida]) {
            $sql = $mysql
                ? "BEGIN IF ($invalida) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Historial de inventario invalido'; END IF; END"
                : "WHEN ($invalida) BEGIN SELECT RAISE(ABORT, 'Historial de inventario invalido'); END";
            DB::unprepared("CREATE TRIGGER $nombre BEFORE $evento ON $tabla FOR EACH ROW $sql");
        }
    }

    public function down(): void
    {
        foreach (['app_obs_inmutables', 'reintegro_exacto',
            'app_cerrada_parcelas', 'app_cerrada_sectores', 'app_cerrada_productos', 'app_cerrada_consumos'] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS inv_$trigger");
        }
        Schema::table('tratamiento_versiones', fn (Blueprint $table) => $table->dropColumn('motivo'));
        Schema::table('tratamientos', fn (Blueprint $table) => $table->dropColumn('inventario_finalizado_en'));
    }
};
