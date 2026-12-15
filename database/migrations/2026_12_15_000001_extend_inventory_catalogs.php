<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table): void {
            $table->enum('unidad_base', ['l', 'kg'])->nullable();
            $table->decimal('stock_minimo', 18, 6)->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('activo')->default(true);
        });

        Schema::table('sectors', function (Blueprint $table): void {
            $table->unique(['id', 'parcela_id'], 'inv_sector_parcela_uq');
        });
    }

    public function down(): void
    {
        Schema::table('sectors', fn (Blueprint $table) => $table->dropUnique('inv_sector_parcela_uq'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('activo'));
        Schema::table('productos', fn (Blueprint $table) => $table->dropColumn(['unidad_base', 'stock_minimo']));
    }
};
