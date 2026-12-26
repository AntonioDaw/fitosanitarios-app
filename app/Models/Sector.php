<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** @property-read bool|null $cultivos_exists Indicador añadido por las consultas de catálogo. */
class Sector extends Model
{
    use HasFactory;

    protected $fillable = ['parcela_id', 'numero_sector'];

    /** @return BelongsToMany<Cultivo, $this> */
    public function cultivos(): BelongsToMany
    {
        return $this->belongsToMany(Cultivo::class, 'cultivo_sector');
    }

    /** @return BelongsTo<Parcela, $this> */
    public function parcela(): BelongsTo
    {
        return $this->belongsTo(Parcela::class);
    }

    /** @return HasOne<CambioEstadoTerritorio, $this> */
    public function ultimoCambio(): HasOne
    {
        return $this->hasOne(CambioEstadoTerritorio::class)->latestOfMany();
    }

    /** Carga la parcela y calcula la presencia de cultivos sin traer sus filas. */
    public function scopeParaRecurso(Builder $query): Builder
    {
        return $query->with(['parcela:id,numero_parcela,nombre,activo', 'cultivos:id,nombre', 'ultimoCambio.actor:id,name'])
            ->withExists('cultivos');
    }
}
