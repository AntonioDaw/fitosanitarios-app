<?php

namespace App\Models;

use App\Enums\UnidadBaseInventario;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Dosis en mL/L para litros de producto y g/L para kilogramos de producto. */
class TratamientoVersionProducto extends Model
{
    protected $table = 'tratamiento_version_productos';

    public $timestamps = false;

    protected $fillable = [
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

    /** @return BelongsTo<TratamientoVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(TratamientoVersion::class, 'version_id');
    }

    /** @return BelongsTo<Producto, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }
}
