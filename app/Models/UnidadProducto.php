<?php

namespace App\Models;

use Database\Factories\UnidadProductoFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class UnidadProducto extends Model
{
    /** @use HasFactory<UnidadProductoFactory> */
    use HasFactory;

    protected $fillable = [
        'producto_id',
        'proveedor_id',
        'codigo_interno',
        'fecha_ingreso',
        'estado',
    ];

    /** @return BelongsTo<Producto, $this> */
    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    /** @return BelongsTo<Proveedor, $this> */
    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class);
    }

    /** Los seeders y fixtures pueden crear unidades secuencialmente. Las altas HTTP asignan el código bajo bloqueo. */
    protected static function booted(): void
    {
        static::creating(function (UnidadProducto $unidad): void {
            if ($unidad->getAttribute('codigo_interno') === null) {
                $prefijo = self::prefijoCodigo((int) $unidad->producto_id, (int) $unidad->proveedor_id);
                $unidad->codigo_interno = $prefijo.str_pad((string) self::siguienteCorrelativo($prefijo), 3, '0', STR_PAD_LEFT);
            }
        });
    }

    public static function prefijoCodigo(int $productoId, int $proveedorId): string
    {
        return "UP-{$proveedorId}-{$productoId}-".now()->format('Ymd').'-';
    }

    /** El máximo de los códigos existentes evita colisiones cuando se elimina una unidad intermedia. */
    public static function siguienteCorrelativo(string $prefijo): int
    {
        $ultimo = self::where('codigo_interno', 'like', $prefijo.'%')
            ->orderByRaw('LENGTH(codigo_interno) DESC')
            ->orderByDesc('codigo_interno')
            ->value('codigo_interno');

        return $ultimo === null ? 1 : (int) substr($ultimo, strlen($prefijo)) + 1;
    }

    /** @return BelongsToMany<Aplicacion, $this> */
    public function aplicaciones(): BelongsToMany
    {
        return $this->belongsToMany(Aplicacion::class);
    }
}
