<?php

namespace App\Models;

use App\Enums\EstadoEntregaIncidencia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EntregaIncidencia extends Model
{
    protected $table = 'entregas_incidencia';

    public $timestamps = false;

    protected $fillable = [
        'incidencia_id',
        'destinatario_id',
        'evento',
        'canal',
        'estado',
        'intentos',
        'reclamada_en',
        'proximo_intento_en',
        'enviada_en',
    ];

    protected function casts(): array
    {
        return [
            'estado' => EstadoEntregaIncidencia::class,
            'intentos' => 'integer',
            'creada_en' => 'immutable_datetime',
            'reclamada_en' => 'immutable_datetime',
            'proximo_intento_en' => 'immutable_datetime',
            'enviada_en' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<IncidenciaInventario, $this> */
    public function incidencia(): BelongsTo
    {
        return $this->belongsTo(IncidenciaInventario::class, 'incidencia_id');
    }

    /** @return BelongsTo<User, $this> */
    public function destinatario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'destinatario_id');
    }
}
