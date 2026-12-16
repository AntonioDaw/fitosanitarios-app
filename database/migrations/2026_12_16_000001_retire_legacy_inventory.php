<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'aplicacion_unidad_producto',
        'aplicacion_sector',
        'aplicacions',
        'producto_tratamiento',
        'unidad_productos',
    ];

    /**
     * Rechaza datos legados inesperados antes de la primera operación irreversible.
     * MySQL confirma cada DDL por separado; la recuperación requiere la copia verificada.
     */
    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || DB::table($table)->exists()) {
                throw new LogicException("La tabla legada {$table} falta o contiene datos; detenga la retirada y revise el respaldo.");
            }
        }

        foreach (self::TABLES as $table) {
            Schema::drop($table);
        }
    }

    /** La estructura y sus datos se recuperan restaurando el respaldo previo al corte. */
    public function down(): void
    {
        throw new LogicException('Restaure el respaldo anterior al corte; esta migración no reconstruye datos eliminados.');
    }
};
