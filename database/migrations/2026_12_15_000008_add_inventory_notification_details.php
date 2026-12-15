<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('incidencias_inventario', function (Blueprint $table): void {
            $table->decimal('stock_utilizable', 24, 6)->nullable();
            $table->decimal('stock_proyectado', 24, 6)->nullable();
            $table->decimal('stock_minimo', 18, 6)->nullable();
            $table->dateTime('evaluada_en', 6)->nullable();
        });
        Schema::table('entregas_incidencia', fn (Blueprint $table) => $table->enum('severidad', ['aviso', 'prioritaria'])->nullable());
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['notifiable_type', 'notifiable_id', 'type', 'read_at'], 'inv_notif_no_leidas_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::table('entregas_incidencia', fn (Blueprint $table) => $table->dropColumn('severidad'));
        Schema::table('incidencias_inventario', fn (Blueprint $table) => $table->dropColumn([
            'stock_utilizable', 'stock_proyectado', 'stock_minimo', 'evaluada_en',
        ]));
    }
};
