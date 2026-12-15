<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Sector extends Model
{
    use HasFactory;

    protected $fillable = ['parcela_id', 'numero_sector'];
    public function cultivos()
    {
        return $this->belongsToMany(Cultivo::class, 'cultivo_sector');
    }

    public function parcela()
    {
        return $this->belongsTo(Parcela::class);
    }

    /** Carga la parcela y calcula la presencia de cultivos sin traer sus filas. */
    public function scopeParaRecurso(Builder $query): Builder
    {
        return $query->with('parcela:id,numero_parcela,nombre')->withExists('cultivos');
    }

    public function aplicaciones()
    {
        return $this->belongsToMany(Aplicacion::class, 'aplicacion_sector')
            ->withPivot('litros_aplicados')
            ->withTimestamps();
    }

}
