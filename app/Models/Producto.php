<?php

namespace App\Models;

use App\Enums\UnidadBaseInventario;
use Database\Factories\ProductoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Producto extends Model
{
    /** @use HasFactory<ProductoFactory> */
    use HasFactory;

    protected $fillable = [
        'nombre',
        'sustancia_activa',
        'presentacion',
        'uso',
        'precio',
        'estado',
        'unidad_base',
        'stock_minimo',
    ];

    protected $casts = [
        'estado' => 'boolean',
        'unidad_base' => UnidadBaseInventario::class,
        'stock_minimo' => 'decimal:6',
    ];

    protected $attributes = [
        'estado' => true,
    ];

    /** @return HasMany<LoteInventario, $this> */
    public function lotesInventario(): HasMany
    {
        return $this->hasMany(LoteInventario::class, 'producto_id');
    }
}
