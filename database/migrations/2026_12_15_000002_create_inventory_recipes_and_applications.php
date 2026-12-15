<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tratamiento_versiones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tratamiento_id')->constrained('tratamientos')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('numero');
            $table->dateTime('vigente_desde', 6);
            $table->timestamp('creada_en', 6)->useCurrent();
            $table->unique(['id', 'tratamiento_id'], 'inv_version_trat_uq');
            $table->unique(['tratamiento_id', 'numero'], 'inv_version_num_uq');
            $table->unique(['tratamiento_id', 'vigente_desde'], 'inv_version_fecha_uq');
        });

        Schema::create('tratamiento_version_productos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('version_id')->constrained('tratamiento_versiones')->restrictOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->string('nombre_producto');
            $table->enum('unidad_base', ['l', 'kg']);
            $table->decimal('dosis_por_litro', 18, 6);
            $table->unique(['version_id', 'producto_id'], 'inv_receta_producto_uq');
        });

        Schema::create('aplicaciones_inventario', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tratamiento_id');
            $table->foreignId('version_id');
            $table->foreignId('autor_id')->constrained('users')->restrictOnDelete();
            $table->date('fecha_realizacion');
            $table->dateTime('realizada_en', 6)->nullable();
            $table->timestamp('registrada_en', 6)->useCurrent();
            $table->enum('estado_flujo', ['pendiente', 'aprobada', 'rechazada', 'anulada'])->default('pendiente');
            $table->foreign(['version_id', 'tratamiento_id'], 'inv_app_version_fk')
                ->references(['id', 'tratamiento_id'])->on('tratamiento_versiones')->restrictOnDelete();
            $table->unique(['id', 'version_id'], 'inv_app_version_uq');
            $table->index(['estado_flujo', 'id'], 'inv_app_estado_idx');
            $table->index(['tratamiento_id', 'fecha_realizacion', 'id'], 'inv_app_trat_fecha_idx');
        });

        Schema::create('aplicacion_inventario_parcelas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('aplicacion_id')->constrained('aplicaciones_inventario')->restrictOnDelete();
            $table->foreignId('parcela_id')->constrained('parcelas')->restrictOnDelete();
            $table->enum('cobertura', ['completa', 'parcial']);
            $table->decimal('litros_agua', 18, 6);
            $table->unique(['aplicacion_id', 'parcela_id'], 'inv_app_parcela_uq');
            $table->unique(['id', 'aplicacion_id'], 'inv_ap_id_app_uq');
            $table->unique(['id', 'parcela_id'], 'inv_ap_id_parc_uq');
        });

        Schema::create('aplicacion_inventario_sectores', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('aplicacion_parcela_id');
            $table->foreignId('parcela_id');
            $table->foreignId('sector_id');
            $table->foreign(['aplicacion_parcela_id', 'parcela_id'], 'inv_as_ap_fk')
                ->references(['id', 'parcela_id'])->on('aplicacion_inventario_parcelas')->restrictOnDelete();
            $table->foreign(['sector_id', 'parcela_id'], 'inv_as_sector_fk')
                ->references(['id', 'parcela_id'])->on('sectors')->restrictOnDelete();
            $table->unique(['aplicacion_parcela_id', 'sector_id'], 'inv_as_ap_sector_uq');
        });

        Schema::create('aplicacion_inventario_productos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('aplicacion_id');
            $table->foreignId('version_id');
            $table->foreignId('producto_id');
            $table->string('nombre_producto');
            $table->enum('unidad_base', ['l', 'kg']);
            $table->decimal('dosis_por_litro', 18, 6);
            $table->foreign(['aplicacion_id', 'version_id'], 'inv_al_app_fk')
                ->references(['id', 'version_id'])->on('aplicaciones_inventario')->restrictOnDelete();
            $table->foreign(['version_id', 'producto_id'], 'inv_al_receta_fk')
                ->references(['version_id', 'producto_id'])->on('tratamiento_version_productos')->restrictOnDelete();
            $table->unique(['aplicacion_id', 'producto_id'], 'inv_al_producto_uq');
            $table->unique(['id', 'aplicacion_id', 'producto_id'], 'inv_al_ref_uq');
        });

        Schema::create('aplicacion_inventario_consumos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('aplicacion_id');
            $table->foreignId('aplicacion_parcela_id');
            $table->foreignId('aplicacion_producto_id');
            $table->foreignId('producto_id');
            $table->decimal('cantidad', 18, 6);
            $table->foreign(['aplicacion_parcela_id', 'aplicacion_id'], 'inv_con_parcela_fk')
                ->references(['id', 'aplicacion_id'])->on('aplicacion_inventario_parcelas')->restrictOnDelete();
            $table->foreign(['aplicacion_producto_id', 'aplicacion_id', 'producto_id'], 'inv_con_linea_fk')
                ->references(['id', 'aplicacion_id', 'producto_id'])->on('aplicacion_inventario_productos')->restrictOnDelete();
            $table->unique(['aplicacion_parcela_id', 'aplicacion_producto_id'], 'inv_con_parc_linea_uq');
            $table->unique(['id', 'aplicacion_id', 'producto_id'], 'inv_con_ref_uq');
            $table->index(['producto_id', 'aplicacion_id'], 'inv_con_pendiente_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aplicacion_inventario_consumos');
        Schema::dropIfExists('aplicacion_inventario_productos');
        Schema::dropIfExists('aplicacion_inventario_sectores');
        Schema::dropIfExists('aplicacion_inventario_parcelas');
        Schema::dropIfExists('aplicaciones_inventario');
        Schema::dropIfExists('tratamiento_version_productos');
        Schema::dropIfExists('tratamiento_versiones');
    }
};
