<?php

namespace App\Models;

use App\Enums\TipoOperacionInventario;
use App\Enums\ModalidadAnulacion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Una aprobación o anulación conserva aquí su actor y su fecha independientes del registro. */
class OperacionInventario extends Model
{
    protected $table = 'operaciones_inventario';

    public $timestamps = false;

    protected $fillable = [
        'tipo',
        'actor_id',
        'aplicacion_id',
        'modalidad',
        'ocurrida_en',
        'motivo',
    ];

    protected function casts(): array
    {
        return [
            'tipo' => TipoOperacionInventario::class,
            'modalidad' => ModalidadAnulacion::class,
            'ocurrida_en' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return BelongsTo<AplicacionInventario, $this> */
    public function aplicacion(): BelongsTo
    {
        return $this->belongsTo(AplicacionInventario::class, 'aplicacion_id');
    }

    /** @return HasMany<MovimientoInventario, $this> */
    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoInventario::class, 'operacion_id');
    }
}
