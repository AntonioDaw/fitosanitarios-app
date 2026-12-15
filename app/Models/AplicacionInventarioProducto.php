<?php

namespace App\Models;

use App\Enums\UnidadBaseInventario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AplicacionInventarioProducto extends Model
{
    protected $table = 'aplicacion_inventario_productos';

    public $timestamps = false;

    protected $fillable = [
        'aplicacion_id',
        'version_id',
        'producto_id',
        'nombre_producto',
        'unidad_base',
        'dosis_por_litro',
    ];

    protected function casts(): array
    {
        return [
            'unidad_base' => UnidadBaseInventario::class,
            'dosis_por_litro' => 'decimal:6',
        ];
    }

    /** @return BelongsTo<AplicacionInventario, $this> */
    public function aplicacion(): BelongsTo
    {
        return $this->belongsTo(AplicacionInventario::class, 'aplicacion_id');
    }

    /** @return BelongsTo<Producto, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    /** @return HasMany<AplicacionInventarioConsumo, $this> */
    public function consumos(): HasMany
    {
        return $this->hasMany(AplicacionInventarioConsumo::class, 'aplicacion_producto_id');
    }
}
