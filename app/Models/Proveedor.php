<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Proveedor extends Model
{

    use HasFactory;

    protected $fillable = [
        'nombre',
        'nif',
        'direccion',
        'telefono',
        'email',
        'contacto',
        'estado',
    ];

    protected $casts = [
        'estado' => 'boolean',
    ];

    protected $attributes = [
        'estado' => true,
    ];

    /** @return HasMany<UnidadProducto, $this> */
    public function unidades(): HasMany
    {
        return $this->hasMany(UnidadProducto::class);
    }
}
