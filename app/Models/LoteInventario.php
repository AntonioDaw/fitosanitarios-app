<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LoteInventario extends Model
{
    use HasFactory;

    protected $table = 'lotes_inventario';

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d';

    protected $fillable = [
        'producto_id',
        'numero_fabricacion',
        'caduca_el',
    ];

    protected function casts(): array
    {
        return [
            'caduca_el' => 'immutable_date',
        ];
    }

    /** @return BelongsTo<Producto, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'producto_id');
    }

    /** @return HasMany<Adquisicion, $this> */
    public function adquisiciones(): HasMany
    {
        return $this->hasMany(Adquisicion::class, 'lote_id');
    }

    /** @return HasMany<PartidaInventario, $this> */
    public function partidas(): HasMany
    {
        return $this->hasMany(PartidaInventario::class, 'lote_id');
    }
}
