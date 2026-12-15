<?php

namespace App\Models;

use App\Enums\EstadoAplicacionInventario;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * El registro UTC lo genera la base. El día de realización es civil.
 *
 * @property-read CarbonImmutable $fecha_realizacion
 * @property-write string $fecha_realizacion
 * @property-read CarbonImmutable|null $rechazada_en
 * @property-read int|null $rechazada_por
 * @property-read string|null $motivo_rechazo
 * @property-read string|null $observaciones
 */
class AplicacionInventario extends Model
{
    use HasFactory;

    protected $table = 'aplicaciones_inventario';

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'tratamiento_id',
        'version_id',
        'autor_id',
        'fecha_realizacion',
        'realizada_en',
        'estado_flujo',
        'observaciones',
        'rechazada_por',
        'rechazada_en',
        'motivo_rechazo',
    ];

    protected function casts(): array
    {
        return [
            'fecha_realizacion' => 'immutable_date',
            'realizada_en' => 'immutable_datetime',
            'registrada_en' => 'immutable_datetime',
            'estado_flujo' => EstadoAplicacionInventario::class,
            'rechazada_en' => 'immutable_datetime',
        ];
    }

    /**
     * La fecha civil se persiste sin hora ni conversión de zona.
     *
     * @return Attribute<never, string>
     */
    protected function fechaRealizacion(): Attribute
    {
        return Attribute::make(set: fn ($value) => $this->asDateTime($value)->format('Y-m-d'));
    }

    /** @return BelongsTo<Tratamiento, $this> */
    public function tratamiento(): BelongsTo
    {
        return $this->belongsTo(Tratamiento::class, 'tratamiento_id');
    }

    /** @return BelongsTo<TratamientoVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(TratamientoVersion::class, 'version_id');
    }

    /** @return BelongsTo<User, $this> */
    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autor_id');
    }

    /** @return HasMany<AplicacionInventarioParcela, $this> */
    public function parcelas(): HasMany
    {
        return $this->hasMany(AplicacionInventarioParcela::class, 'aplicacion_id');
    }

    /** @return HasMany<AplicacionInventarioProducto, $this> */
    public function productos(): HasMany
    {
        return $this->hasMany(AplicacionInventarioProducto::class, 'aplicacion_id');
    }

    /** @return HasMany<AplicacionInventarioConsumo, $this> */
    public function consumos(): HasMany
    {
        return $this->hasMany(AplicacionInventarioConsumo::class, 'aplicacion_id');
    }

    /** @return HasMany<OperacionInventario, $this> */
    public function operaciones(): HasMany
    {
        return $this->hasMany(OperacionInventario::class, 'aplicacion_id');
    }
}
