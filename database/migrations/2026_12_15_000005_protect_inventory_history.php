<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const IMMUTABLE = [
        'tratamiento_versiones', 'tratamiento_version_productos', 'aplicacion_inventario_parcelas',
        'aplicacion_inventario_sectores', 'aplicacion_inventario_productos', 'aplicacion_inventario_consumos',
        'operaciones_inventario', 'adquisiciones', 'movimientos_inventario',
    ];

    /**
     * Reglas escalares y de origen que deben proteger también escrituras por SQL.
     * SQLite no permite añadir un CHECK de tabla después de crearla.
     */
    private function invalidRows(): array
    {
        return [
            'productos' => 'NEW.stock_minimo IS NOT NULL AND NEW.stock_minimo < 0',
            'tratamiento_versiones' => 'NEW.numero <= 0',
            'tratamiento_version_productos' => 'NEW.dosis_por_litro <= 0 OR NOT EXISTS (
                SELECT 1 FROM productos WHERE id = NEW.producto_id AND unidad_base = NEW.unidad_base
            )',
            'aplicaciones_inventario' => 'NEW.realizada_en > NEW.registrada_en',
            'aplicacion_inventario_parcelas' => 'NEW.litros_agua <= 0',
            'aplicacion_inventario_productos' => 'NEW.dosis_por_litro <= 0 OR NOT EXISTS (
                SELECT 1 FROM tratamiento_version_productos
                WHERE version_id = NEW.version_id AND producto_id = NEW.producto_id
                    AND unidad_base = NEW.unidad_base AND dosis_por_litro = NEW.dosis_por_litro
            )',
            'aplicacion_inventario_consumos' => 'NEW.cantidad <= 0',
            'lotes_inventario' => "TRIM(NEW.numero_fabricacion) = ''",
            'operaciones_inventario' => "TRIM(NEW.motivo) = '' OR
                (NEW.tipo IN ('aprobacion', 'anulacion')) <> (NEW.aplicacion_id IS NOT NULL) OR
                (NEW.tipo = 'anulacion') <> (NEW.modalidad IS NOT NULL)",
            'adquisiciones' => "NEW.cantidad <= 0 OR NEW.precio_total < 0 OR NOT EXISTS (
                SELECT 1 FROM operaciones_inventario WHERE id = NEW.operacion_id AND tipo = 'adquisicion'
            )",
            'partidas_inventario' => 'NEW.cantidad_disponible < 0 OR NEW.valor_disponible < 0
                OR (NEW.cantidad_disponible = 0 AND NEW.valor_disponible <> 0)
                OR (NEW.adquisicion_id IS NULL) <> (NEW.coste_unitario_indicado IS NOT NULL)
                OR NEW.coste_unitario_indicado < 0
                OR NOT EXISTS (SELECT 1 FROM productos WHERE id = NEW.producto_id AND unidad_base IS NOT NULL)',
            'movimientos_inventario' => "NEW.cantidad_delta = 0
                OR (NEW.cantidad_delta > 0 AND NEW.valor_delta < 0)
                OR (NEW.cantidad_delta < 0 AND NEW.valor_delta > 0)
                OR (NEW.consumo_id IS NULL) <> (NEW.aplicacion_id IS NULL)
                OR (NEW.movimiento_revertido_id IS NOT NULL AND NEW.consumo_id IS NULL)
                OR NOT EXISTS (
                    SELECT 1 FROM operaciones_inventario AS origen WHERE origen.id = NEW.operacion_id AND (
                        (origen.aplicacion_id IS NULL AND NEW.aplicacion_id IS NULL
                            AND (origen.tipo = 'ajuste'
                                OR (origen.tipo = 'adquisicion' AND NEW.cantidad_delta > 0)
                                OR (origen.tipo IN ('baja_lote', 'baja_producto') AND NEW.cantidad_delta < 0)))
                        OR (origen.aplicacion_id = NEW.aplicacion_id AND (
                            (origen.tipo = 'aprobacion' AND NEW.movimiento_revertido_id IS NULL AND NEW.cantidad_delta < 0)
                            OR (origen.tipo = 'anulacion' AND origen.modalidad = 'con_reintegro'
                                AND NEW.movimiento_revertido_id IS NOT NULL AND NEW.cantidad_delta > 0)
                        ))
                    )
                )",
            'incidencias_inventario' => 'NEW.resuelta_en < NEW.abierta_en',
            'entregas_incidencia' => 'NEW.intentos < 0',
        ];
    }

    private function triggerRules(): array
    {
        $rules = [];
        foreach ($this->invalidRows() as $table => $invalid) {
            $rules[$table] = ['INSERT' => $invalid, 'UPDATE' => $invalid];
        }

        if (DB::getDriverName() === 'sqlite') {
            foreach ([
                'productos' => ['stock_minimo'],
                'tratamiento_version_productos' => ['dosis_por_litro'],
                'aplicacion_inventario_parcelas' => ['litros_agua'],
                'aplicacion_inventario_productos' => ['dosis_por_litro'],
                'aplicacion_inventario_consumos' => ['cantidad'],
                'adquisiciones' => ['cantidad', 'precio_total'],
                'partidas_inventario' => ['cantidad_disponible', 'valor_disponible', 'coste_unitario_indicado'],
                'movimientos_inventario' => ['cantidad_delta', 'valor_delta'],
            ] as $table => $columns) {
                foreach ($columns as $column) {
                    $invalid = " OR (NEW.{$column} IS NOT NULL AND typeof(NEW.{$column}) NOT IN ('integer', 'real'))";
                    $rules[$table]['INSERT'] .= $invalid;
                    $rules[$table]['UPDATE'] .= $invalid;
                }
            }
        }

        foreach (self::IMMUTABLE as $table) {
            $rules[$table]['UPDATE'] = '1 = 1';
            $rules[$table]['DELETE'] = '1 = 1';
        }

        $rules['aplicaciones_inventario']['DELETE'] = '1 = 1';
        $rules['aplicaciones_inventario']['UPDATE'] .= ' OR '.$this->changed([
            'tratamiento_id', 'version_id', 'autor_id', 'fecha_realizacion', 'realizada_en', 'registrada_en',
        ]);
        $rules['partidas_inventario']['UPDATE'] .= ' OR '.$this->changed([
            'lote_id', 'producto_id', 'adquisicion_id', 'operacion_origen_id',
            'fecha_fifo', 'moneda', 'coste_unitario_indicado',
        ]);
        $rules['productos']['UPDATE'] .= " OR (({$this->changed(['unidad_base'])}) AND (
            EXISTS (SELECT 1 FROM tratamiento_version_productos WHERE producto_id = OLD.id)
            OR EXISTS (SELECT 1 FROM partidas_inventario WHERE producto_id = OLD.id)
        ))";

        return $rules;
    }

    private function changed(array $columns): string
    {
        $mysql = DB::getDriverName() === 'mysql';

        return implode(' OR ', array_map(
            fn (string $column): string => $mysql
                ? "NOT (NEW.{$column} <=> OLD.{$column})"
                : "NEW.{$column} IS NOT OLD.{$column}",
            $columns,
        ));
    }

    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new LogicException('El inventario requiere un motor de base de datos verificado.');
        }

        foreach ($this->triggerRules() as $table => $rules) {
            foreach ($rules as $event => $invalid) {
                $trigger = $this->name($table, $event);
                $sql = $driver === 'mysql'
                    ? "BEGIN IF ({$invalid}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Integridad del inventario'; END IF; END"
                    : "WHEN ({$invalid}) BEGIN SELECT RAISE(ABORT, 'Integridad del inventario'); END";
                DB::unprepared("CREATE TRIGGER {$trigger} BEFORE {$event} ON {$table} FOR EACH ROW {$sql}");
            }
        }
    }

    public function down(): void
    {
        foreach ($this->triggerRules() as $table => $rules) {
            foreach (array_keys($rules) as $event) {
                DB::unprepared('DROP TRIGGER IF EXISTS '.$this->name($table, $event));
            }
        }
    }

    private function name(string $table, string $event): string
    {
        return 'inv_'.$table.'_'.strtolower($event);
    }
};
