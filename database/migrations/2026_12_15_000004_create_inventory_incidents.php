<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('incidencias_inventario', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $table->enum('severidad', ['aviso', 'prioritaria']);
            $table->enum('nivel_maximo_notificado', ['aviso', 'prioritaria'])->nullable();
            $table->timestamp('abierta_en', 6)->useCurrent();
            $table->dateTime('resuelta_en', 6)->nullable();
            $table->unsignedBigInteger('producto_abierto_id')
                ->virtualAs('CASE WHEN resuelta_en IS NULL THEN producto_id ELSE NULL END')
                ->unique('inv_incidencia_abierta_uq');
            $table->index(['producto_id', 'abierta_en', 'id'], 'inv_incidencia_historial_idx');
        });

        Schema::create('entregas_incidencia', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('incidencia_id')->constrained('incidencias_inventario')->restrictOnDelete();
            $table->foreignId('destinatario_id')->constrained('users')->restrictOnDelete();
            $table->enum('evento', ['apertura', 'escalada']);
            $table->enum('canal', ['database', 'mail']);
            $table->enum('estado', ['pendiente', 'procesando', 'enviada', 'fallida', 'incierta'])->default('pendiente');
            $table->unsignedInteger('intentos')->default(0);
            $table->timestamp('creada_en', 6)->useCurrent();
            $table->dateTime('reclamada_en', 6)->nullable();
            $table->dateTime('proximo_intento_en', 6)->nullable();
            $table->dateTime('enviada_en', 6)->nullable();
            $table->unique(['incidencia_id', 'evento', 'canal', 'destinatario_id'], 'inv_entrega_dedup_uq');
            $table->index(['estado', 'proximo_intento_en', 'id'], 'inv_entrega_pendiente_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entregas_incidencia');
        Schema::dropIfExists('incidencias_inventario');
    }
};
