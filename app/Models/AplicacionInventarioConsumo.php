<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Cantidad decimal calculada para un producto en una parcela. Los costes proceden de sus asignaciones. */
class AplicacionInventarioConsumo extends Model
{
    protected $table = 'aplicacion_inventario_consumos';

    public $timestamps = false;

    protected $fillable = [
        'aplicacion_id',
        'aplicacion_parcela_id',
        'aplicacion_producto_id',
        'producto_id',
        'cantidad',
    ];

    protected function casts(): array
    {
        return [
            'cantidad' => 'decimal:6',
        ];
    }

    /** @return BelongsTo<AplicacionInventario, $this> */
    public function aplicacion(): BelongsTo
    {
        return $this->belongsTo(AplicacionInventario::class, 'aplicacion_id');
    }

    /** @return BelongsTo<AplicacionInventarioParcela, $this> */
    public function aplicacionParcela(): BelongsTo
    {
        return $this->belongsTo(AplicacionInventarioParcela::class, 'aplicacion_parcela_id');
    }

    /** @return BelongsTo<AplicacionInventarioProducto, $this> */
    public function lineaProducto(): BelongsTo
    {
        return $this->belongsTo(AplicacionInventarioProducto::class, 'aplicacion_producto_id');
    }

    /** @return BelongsTo<Producto, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    /** @return HasMany<MovimientoInventario, $this> */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoInventario::class, 'consumo_id');
    }
}
