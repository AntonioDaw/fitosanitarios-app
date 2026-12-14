<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UnidadProducto extends Model
{
    /** @use HasFactory<\Database\Factories\UnidadProductoFactory> */
    use HasFactory;

    protected $fillable = [
        'producto_id',
        'proveedor_id',
        'codigo_interno',
        'fecha_ingreso',
        'estado',
    ];

    public function producto()
    {
        return $this->belongsTo(Producto::class);
    }

    public function proveedor()
    {
        return $this->belongsTo(Proveedor::class);
    }

    /** Los seeders y fixtures pueden crear unidades secuencialmente. Las altas HTTP asignan el código bajo bloqueo. */
    protected static function booted(): void
    {
        static::creating(function (UnidadProducto $unidad): void {
            if ($unidad->codigo_interno === null) {
                $prefijo = self::prefijoCodigo((int) $unidad->producto_id, (int) $unidad->proveedor_id);
                $unidad->codigo_interno = $prefijo.str_pad(self::siguienteCorrelativo($prefijo), 3, '0', STR_PAD_LEFT);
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

    public function aplicaciones()
    {
        return $this->belongsToMany(Aplicacion::class);
    }

}
