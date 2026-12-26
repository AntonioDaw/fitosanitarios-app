<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Identifica el sector tratado. La medición de agua pertenece a la parcela. */
class AplicacionInventarioSector extends Model
{
    protected $table = 'aplicacion_inventario_sectores';

    public $timestamps = false;

    protected $fillable = [
        'aplicacion_parcela_id',
        'parcela_id',
        'sector_id',
        'cultivo_id_registrado',
        'cultivo_nombre_registrado',
    ];

    /** @return BelongsTo<AplicacionInventarioParcela, $this> */
    public function aplicacionParcela(): BelongsTo
    {
        return $this->belongsTo(AplicacionInventarioParcela::class, 'aplicacion_parcela_id');
    }

    /** @return BelongsTo<Sector, $this> */
    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class, 'sector_id');
    }
}
