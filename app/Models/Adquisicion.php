<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Una recepción conserva su cantidad y valor originales aunque cambien los saldos de sus partidas. */
class Adquisicion extends Model
{
    protected $table = 'adquisiciones';

    public $timestamps = false;

    protected $fillable = [
        'operacion_id',
        'lote_id',
        'proveedor_id',
        'cantidad',
        'precio_total',
        'moneda',
        'fecha_adquisicion',
        'observaciones',
    ];

    protected function casts(): array
    {
        return [
            'cantidad' => 'decimal:6',
            'precio_total' => 'decimal:2',
            'fecha_adquisicion' => 'immutable_date',
        ];
    }

    public function operacion(): BelongsTo
    {
        return $this->belongsTo(OperacionInventario::class, 'operacion_id');
    }

    public function lote(): BelongsTo
    {
        return $this->belongsTo(LoteInventario::class, 'lote_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function partidas(): HasMany
    {
        return $this->hasMany(PartidaInventario::class, 'adquisicion_id');
    }
}
