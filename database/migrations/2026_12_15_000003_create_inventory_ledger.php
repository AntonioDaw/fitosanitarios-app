<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lotes_inventario', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->string('numero_fabricacion', 100);
            $table->date('caduca_el')->nullable();
            $table->unique(['producto_id', 'numero_fabricacion'], 'inv_lote_numero_uq');
            $table->unique(['id', 'producto_id'], 'inv_lote_prod_uq');
            $table->index(['producto_id', 'caduca_el', 'id'], 'inv_lote_caducidad_idx');
        });

        Schema::create('operaciones_inventario', function (Blueprint $table): void {
            $table->id();
            $table->enum('tipo', ['adquisicion', 'aprobacion', 'anulacion', 'ajuste', 'baja_lote', 'baja_producto']);
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('aplicacion_id')->nullable()->constrained('aplicaciones_inventario')->restrictOnDelete();
            $table->enum('modalidad', ['con_reintegro', 'sin_reintegro'])->nullable();
            $table->timestamp('ocurrida_en', 6)->useCurrent();
            $table->text('motivo');
            $table->unique(['aplicacion_id', 'tipo'], 'inv_op_app_tipo_uq');
            $table->unique(['id', 'aplicacion_id'], 'inv_op_app_ref_uq');
            $table->index(['ocurrida_en', 'id'], 'inv_op_fecha_idx');
        });

        Schema::create('adquisiciones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('operacion_id')->unique()->constrained('operaciones_inventario')->restrictOnDelete();
            $table->foreignId('lote_id')->constrained('lotes_inventario')->restrictOnDelete();
            $table->foreignId('proveedor_id')->constrained('proveedors')->restrictOnDelete();
            $table->decimal('cantidad', 18, 6);
            $table->decimal('precio_total', 20, 2);
            $table->char('moneda', 3);
            $table->date('fecha_adquisicion');
            $table->text('observaciones')->nullable();
            $table->unique(['id', 'lote_id', 'moneda'], 'inv_adq_lote_moneda_uq');
            $table->index(['lote_id', 'fecha_adquisicion', 'id'], 'inv_adq_fifo_idx');
        });

        Schema::create('partidas_inventario', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lote_id');
            $table->foreignId('producto_id');
            $table->foreignId('adquisicion_id')->nullable();
            $table->foreignId('operacion_origen_id')->constrained('operaciones_inventario')->restrictOnDelete();
            $table->date('fecha_fifo');
            $table->char('moneda', 3);
            $table->decimal('cantidad_disponible', 18, 6);
            $table->decimal('valor_disponible', 20, 2);
            $table->decimal('coste_unitario_indicado', 20, 6)->nullable();
            $table->foreign(['lote_id', 'producto_id'], 'inv_part_lote_fk')
                ->references(['id', 'producto_id'])->on('lotes_inventario')->restrictOnDelete();
            $table->foreign(['adquisicion_id', 'lote_id', 'moneda'], 'inv_part_adq_fk')
                ->references(['id', 'lote_id', 'moneda'])->on('adquisiciones')->restrictOnDelete();
            $table->unique(['id', 'producto_id'], 'inv_part_prod_uq');
            $table->unique(['operacion_origen_id', 'lote_id'], 'inv_part_origen_uq');
            $table->index(['producto_id', 'fecha_fifo', 'adquisicion_id', 'id'], 'inv_part_fifo_idx');
            $table->index(['lote_id', 'id'], 'inv_part_lote_idx');
        });

        Schema::create('movimientos_inventario', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('operacion_id')->constrained('operaciones_inventario')->restrictOnDelete();
            $table->foreignId('partida_id');
            $table->foreignId('producto_id');
            $table->foreignId('aplicacion_id')->nullable();
            $table->foreignId('consumo_id')->nullable();
            $table->foreignId('movimiento_revertido_id')->nullable();
            $table->decimal('cantidad_delta', 18, 6);
            $table->decimal('valor_delta', 20, 2);
            $table->foreign(['partida_id', 'producto_id'], 'inv_mov_part_fk')
                ->references(['id', 'producto_id'])->on('partidas_inventario')->restrictOnDelete();
            $table->foreign(['operacion_id', 'aplicacion_id'], 'inv_mov_op_app_fk')
                ->references(['id', 'aplicacion_id'])->on('operaciones_inventario')->restrictOnDelete();
            $table->foreign(['consumo_id', 'aplicacion_id', 'producto_id'], 'inv_mov_con_fk')
                ->references(['id', 'aplicacion_id', 'producto_id'])->on('aplicacion_inventario_consumos')->restrictOnDelete();
            $table->unique('movimiento_revertido_id', 'inv_mov_reintegro_uq');
            $table->unique(['id', 'partida_id', 'consumo_id'], 'inv_mov_reintegro_ref_uq');
            $table->foreign(['movimiento_revertido_id', 'partida_id', 'consumo_id'], 'inv_mov_reintegro_fk')
                ->references(['id', 'partida_id', 'consumo_id'])->on('movimientos_inventario')->restrictOnDelete();
            $table->index(['partida_id', 'id'], 'inv_mov_partida_idx');
            $table->index(['operacion_id', 'id'], 'inv_mov_operacion_idx');
            $table->index(['consumo_id', 'id'], 'inv_mov_consumo_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_inventario');
        Schema::dropIfExists('partidas_inventario');
        Schema::dropIfExists('adquisiciones');
        Schema::dropIfExists('operaciones_inventario');
        Schema::dropIfExists('lotes_inventario');
    }
};
