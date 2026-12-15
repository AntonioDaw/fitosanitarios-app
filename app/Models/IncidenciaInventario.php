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

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'producto_id',
        'severidad',
        'nivel_maximo_notificado',
        'abierta_en',
        'resuelta_en',
        'stock_utilizable',
        'stock_proyectado',
        'stock_minimo',
        'evaluada_en',
    ];

    protected function casts(): array
    {
        return [
            'severidad' => SeveridadIncidencia::class,
            'nivel_maximo_notificado' => SeveridadIncidencia::class,
            'abierta_en' => 'immutable_datetime',
            'resuelta_en' => 'immutable_datetime',
            'stock_utilizable' => 'decimal:6',
            'stock_proyectado' => 'decimal:6',
            'stock_minimo' => 'decimal:6',
            'evaluada_en' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Producto, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    /** @return HasMany<EntregaIncidencia, $this> */
    public function entregas(): HasMany
    {
        return $this->hasMany(EntregaIncidencia::class, 'incidencia_id');
    }
}
