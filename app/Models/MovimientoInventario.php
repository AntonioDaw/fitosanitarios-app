<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Salida, entrada o reintegro inmutable. El importe conserva el signo de su cantidad. */
class MovimientoInventario extends Model
{
    protected $table = 'movimientos_inventario';

    public $timestamps = false;

    protected $fillable = [
        'operacion_id',
        'partida_id',
        'producto_id',
        'aplicacion_id',
        'consumo_id',
        'movimiento_revertido_id',
        'cantidad_delta',
        'valor_delta',
    ];

    protected function casts(): array
    {
        return [
            'cantidad_delta' => 'decimal:6',
            'valor_delta' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<OperacionInventario, $this> */
    public function operacion(): BelongsTo
    {
        return $this->belongsTo(OperacionInventario::class, 'operacion_id');
    }

    /** @return BelongsTo<PartidaInventario, $this> */
    public function partida(): BelongsTo
    {
        return $this->belongsTo(PartidaInventario::class, 'partida_id');
    }

    /** @return BelongsTo<AplicacionInventarioConsumo, $this> */
    public function consumo(): BelongsTo
    {
        return $this->belongsTo(AplicacionInventarioConsumo::class, 'consumo_id');
    }

    /** @return BelongsTo<MovimientoInventario, $this> */
    public function movimientoRevertido(): BelongsTo
    {
        return $this->belongsTo(MovimientoInventario::class, 'movimiento_revertido_id');
    }
}
