<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CambioEstadoTerritorio extends Model
{
    protected $table = 'cambios_estado_territorio';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['ocurrido_en' => 'immutable_datetime'];

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
