<?php

namespace App\Models;

use App\Enums\EstadoAplicacionInventario;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** El registro UTC lo genera la base. El día de realización es civil y su instante UTC puede quedar sin especificar. */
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

    /** La fecha civil se persiste sin hora ni conversión de zona. */
    protected function fechaRealizacion(): Attribute
    {
        return Attribute::make(set: fn ($value) => $this->asDateTime($value)->format('Y-m-d'));
    }

    public function tratamiento(): BelongsTo
    {
        return $this->belongsTo(Tratamiento::class, 'tratamiento_id');
    }

    public function version(): BelongsTo
    {
        return $this->belongsTo(TratamientoVersion::class, 'version_id');
    }

    public function autor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autor_id');
    }

    public function parcelas(): HasMany
    {
        return $this->hasMany(AplicacionInventarioParcela::class, 'aplicacion_id');
    }

    public function productos(): HasMany
    {
        return $this->hasMany(AplicacionInventarioProducto::class, 'aplicacion_id');
    }

    public function consumos(): HasMany
    {
        return $this->hasMany(AplicacionInventarioConsumo::class, 'aplicacion_id');
    }

    public function operaciones(): HasMany
    {
        return $this->hasMany(OperacionInventario::class, 'aplicacion_id');
    }
}
