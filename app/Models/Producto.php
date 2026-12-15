<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use App\Enums\UnidadBaseInventario;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** @property-read \Illuminate\Database\Eloquent\Relations\Pivot|null $pivot Datos añadidos al cargar un tratamiento. */
class Producto extends Model
{
    /** @use HasFactory<\Database\Factories\ProductoFactory> */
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

    // Los contratos legados que serializan el modelo completo conservan su forma.
    protected $hidden = ['unidad_base', 'stock_minimo'];

    protected $casts = [
        'estado' => 'boolean',
        'unidad_base' => UnidadBaseInventario::class,
        'stock_minimo' => 'decimal:6',
    ];

    protected $attributes = [
        'estado' => true,
    ];

    /** @return HasMany<UnidadProducto, $this> */
    public function unidad_productos(): HasMany
    {
        return $this->hasMany(UnidadProducto::class);
    }

    /** @return BelongsToMany<Tratamiento, $this> */
    public function tratamientos(): BelongsToMany
    {
        return $this->belongsToMany(Tratamiento::class)
            ->withPivot('cantidad_por_100_litros')
            ->withTimestamps();
    }

    /** @return HasMany<LoteInventario, $this> */
    public function lotesInventario(): HasMany
    {
        return $this->hasMany(LoteInventario::class, 'producto_id');
    }
}
