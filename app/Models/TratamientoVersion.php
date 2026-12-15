<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** La publicación fija el inicio de vigencia UTC y conserva el autor. */
class TratamientoVersion extends Model
{
    use HasFactory;

    protected $table = 'tratamiento_versiones';

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'tratamiento_id',
        'actor_id',
        'numero',
        'vigente_desde',
        'creada_en',
        'motivo',
    ];

    protected function casts(): array
    {
        return [
            'numero' => 'integer',
            'vigente_desde' => 'immutable_datetime',
            'creada_en' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Tratamiento, $this> */
    public function tratamiento(): BelongsTo
    {
        return $this->belongsTo(Tratamiento::class, 'tratamiento_id');
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return HasMany<TratamientoVersionProducto, $this> */
    public function productos(): HasMany
    {
        return $this->hasMany(TratamientoVersionProducto::class, 'version_id');
    }

    /** @return HasMany<AplicacionInventario, $this> */
    public function aplicaciones(): HasMany
    {
        return $this->hasMany(AplicacionInventario::class, 'version_id');
    }
}
