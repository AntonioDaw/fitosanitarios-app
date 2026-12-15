<?php

namespace App\Models;

use App\Enums\SeveridadIncidencia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IncidenciaInventario extends Model
{
    protected $table = 'incidencias_inventario';

    public $timestamps = false;

    protected $fillable = [
        'producto_id',
        'severidad',
        'nivel_maximo_notificado',
        'resuelta_en',
    ];

    protected function casts(): array
    {
        return [
            'severidad' => SeveridadIncidencia::class,
            'nivel_maximo_notificado' => SeveridadIncidencia::class,
            'abierta_en' => 'immutable_datetime',
            'resuelta_en' => 'immutable_datetime',
        ];
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    public function entregas(): HasMany
    {
        return $this->hasMany(EntregaIncidencia::class, 'incidencia_id');
    }
}
