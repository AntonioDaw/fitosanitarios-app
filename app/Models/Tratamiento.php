<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\TratamientoFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** @property-read CarbonImmutable|null $inventario_finalizado_en */
class Tratamiento extends Model
{
    /** @use HasFactory<TratamientoFactory> */
    use HasFactory;

    protected $fillable = [
        'tipo_id',
        'descripcion',
        'estado',
    ];

    /** @return Attribute<CarbonImmutable|null, never> */
    protected function inventarioFinalizadoEn(): Attribute
    {
        return Attribute::get(fn (?string $value) => $value === null ? null : CarbonImmutable::parse($value, 'UTC'));
    }

    /** @return BelongsToMany<Cultivo, $this> */
    public function cultivos(): BelongsToMany
    {
        return $this->belongsToMany(Cultivo::class);
    }

    /** @return BelongsToMany<Producto, $this> */
    public function productos(): BelongsToMany
    {
        return $this->belongsToMany(Producto::class)
            ->withPivot('cantidad_por_100_litros')
            ->withTimestamps();
    }

    /** @return BelongsTo<Tipo, $this> */
    public function tipo(): BelongsTo
    {
        return $this->belongsTo(Tipo::class, 'tipo_id');
    }

    /** @return HasMany<TratamientoVersion, $this> */
    public function versionesInventario(): HasMany
    {
        return $this->hasMany(TratamientoVersion::class, 'tratamiento_id');
    }

    /** @return HasOne<TratamientoVersion, $this> */
    public function recetaVigente(): HasOne
    {
        return $this->hasOne(TratamientoVersion::class, 'tratamiento_id')->ofMany('numero', 'max');
    }
}
