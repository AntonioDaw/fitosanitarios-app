<?php

namespace App\Models;

use App\Enums\CoberturaParcela;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AplicacionInventarioParcela extends Model
{
    protected $table = 'aplicacion_inventario_parcelas';

    public $timestamps = false;

    protected $fillable = [
        'aplicacion_id',
        'parcela_id',
        'cobertura',
        'litros_agua',
    ];

    protected function casts(): array
    {
        return [
            'cobertura' => CoberturaParcela::class,
            'litros_agua' => 'decimal:6',
        ];
    }

    /** @return BelongsTo<AplicacionInventario, $this> */
    public function aplicacion(): BelongsTo
    {
        return $this->belongsTo(AplicacionInventario::class, 'aplicacion_id');
    }

    /** @return BelongsTo<Parcela, $this> */
    public function parcela(): BelongsTo
    {
        return $this->belongsTo(Parcela::class, 'parcela_id');
    }

    /** @return HasMany<AplicacionInventarioSector, $this> */
    public function sectores(): HasMany
    {
        return $this->hasMany(AplicacionInventarioSector::class, 'aplicacion_parcela_id');
    }

    /** @return HasMany<AplicacionInventarioConsumo, $this> */
    public function consumos(): HasMany
    {
        return $this->hasMany(AplicacionInventarioConsumo::class, 'aplicacion_parcela_id');
    }
}
