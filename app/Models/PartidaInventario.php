<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Proyección bloqueable del historial. Los saldos decimales se leen como cadenas. */
class PartidaInventario extends Model
{
    /** La última salida consume todos los céntimos que quedan en la partida. */
    public static function costeSalida(BigDecimal $cantidad, BigDecimal $saldo, BigDecimal $valor): BigDecimal
    {
        return $cantidad->isEqualTo($saldo) ? $valor
            : $valor->multipliedBy($cantidad)->dividedBy($saldo, 2, RoundingMode::HALF_UP);
    }

    protected $table = 'partidas_inventario';

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d';

    protected $fillable = [
        'lote_id',
        'producto_id',
        'adquisicion_id',
        'operacion_origen_id',
        'fecha_fifo',
        'moneda',
        'cantidad_disponible',
        'valor_disponible',
        'coste_unitario_indicado',
    ];

    protected function casts(): array
    {
        return [
            'fecha_fifo' => 'immutable_date',
            'cantidad_disponible' => 'decimal:6',
            'valor_disponible' => 'decimal:2',
            'coste_unitario_indicado' => 'decimal:6',
        ];
    }

    /** @return BelongsTo<LoteInventario, $this> */
    public function lote(): BelongsTo
    {
        return $this->belongsTo(LoteInventario::class, 'lote_id');
    }

    /** @return BelongsTo<Producto, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    /** @return BelongsTo<Adquisicion, $this> */
    public function adquisicion(): BelongsTo
    {
        return $this->belongsTo(Adquisicion::class, 'adquisicion_id');
    }

    /** @return BelongsTo<OperacionInventario, $this> */
    public function operacionOrigen(): BelongsTo
    {
        return $this->belongsTo(OperacionInventario::class, 'operacion_origen_id');
    }

    /** @return HasMany<MovimientoInventario, $this> */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoInventario::class, 'partida_id');
    }
}
