<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Parcela extends Model
{
    use HasFactory;

    protected $fillable = ['nombre', 'numero_parcela', 'area'];

    /** @return HasMany<Sector, $this> */
    public function sectors(): HasMany
    {
        return $this->hasMany(Sector::class);
    }

    /** @return HasOne<CambioEstadoTerritorio, $this> */
    public function ultimoCambio(): HasOne
    {
        return $this->hasOne(CambioEstadoTerritorio::class)->latestOfMany();
    }
}
