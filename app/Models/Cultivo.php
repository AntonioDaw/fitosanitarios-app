<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;


use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** @property-read bool|null $sectores_exists Indicador añadido por las consultas de catálogo. */
class Cultivo extends Model
{
    use HasFactory;

    protected $fillable = ['nombre', 'tipo_id'];
    /** @return BelongsTo<Tipo, $this> */
    public function tipo(): BelongsTo
    {
        return $this->belongsTo(Tipo::class);
    }

    /** @return BelongsToMany<Sector, $this> */
    public function sectores(): BelongsToMany
    {
        return $this->belongsToMany(Sector::class, 'cultivo_sector');
    }

    /** @return BelongsToMany<Tratamiento, $this> */
    public function tratamientos(): BelongsToMany
    {
        return $this->belongsToMany(Tratamiento::class);
    }
}
