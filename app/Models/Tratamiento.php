<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Tratamiento extends Model
{
    /** @use HasFactory<\Database\Factories\TratamientoFactory> */
    use HasFactory;
    protected $fillable = [
        'tipo_id',
        'descripcion',
        'estado',
    ];

    protected function inventarioFinalizadoEn(): Attribute
    {
        return Attribute::get(fn (?string $value) => $value === null ? null : CarbonImmutable::parse($value, 'UTC'));
    }

    public function cultivos()
    {
        return $this->belongsToMany(Cultivo::class);
    }
    public function productos()
    {
        return $this->belongsToMany(Producto::class)
            ->withPivot('cantidad_por_100_litros')
            ->withTimestamps();
    }

    public function tipo()
    {
        return $this->belongsTo(Tipo::class, 'tipo_id');
    }

    public function versionesInventario(): HasMany
    {
        return $this->hasMany(TratamientoVersion::class, 'tratamiento_id');
    }

    public function recetaVigente(): HasOne
    {
        return $this->hasOne(TratamientoVersion::class, 'tratamiento_id')->ofMany('numero', 'max');
    }
}
