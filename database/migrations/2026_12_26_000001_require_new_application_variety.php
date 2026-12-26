<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Existing NULL/NULL snapshots remain untouched; only future inserts need both values. */
    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new LogicException('La protección de variedades requiere MySQL o SQLite verificado.');
        }

        $invalid = 'NEW.cultivo_id_registrado IS NULL OR NEW.cultivo_nombre_registrado IS NULL
            OR NEW.cultivo_id_registrado <= 0 OR TRIM(NEW.cultivo_nombre_registrado) = \'\'';
        $sql = $driver === 'mysql'
            ? "BEGIN IF ({$invalid}) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Variedad obligatoria'; END IF; END"
            : "WHEN ({$invalid}) BEGIN SELECT RAISE(ABORT, 'Variedad obligatoria'); END";
        DB::unprepared("CREATE TRIGGER territorio_variedad_obligatoria_insert BEFORE INSERT ON aplicacion_inventario_sectores FOR EACH ROW {$sql}");
    }

    public function down(): void
    {
        throw new LogicException('No desactivar la obligatoriedad de la copia histórica mediante rollback.');
    }
};
