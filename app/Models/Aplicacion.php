<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Model;

class Aplicacion extends Model
{
    protected $casts = [
        'gasto_por_producto' => 'array',
    ];

    protected $fillable = [
        'user_id',
        'tratamiento_id',
        'litros',
    ];

    /** @return BelongsTo<Tratamiento, $this> */
    public function tratamiento(): BelongsTo
    {
        return $this->belongsTo(Tratamiento::class);
    }

    /** @return BelongsToMany<Sector, $this> */
    public function sectores(): BelongsToMany
    {
        return $this->belongsToMany(Sector::class)
            ->withPivot('litros_aplicados');
    }


    /** @return BelongsToMany<UnidadProducto, $this> */
    public function unidadesProducto(): BelongsToMany
    {
        return $this->belongsToMany(
            UnidadProducto::class,
            'aplicacion_unidad_producto'
        );
    }

    /**
     * Calcula, para cada producto aplicado, la cantidad usada
     * con base en los litros de esta aplicación y en la “cantidad_por_100_litros”
     * que tiene el producto dentro del tratamiento.
     *
     * @return array<int, array{nombre: string, cantidad_total: float}>
     */
    public function calcularGastoPorProducto(): array
    {
        $resultados = [];
        $litros = $this->litros;
        $productos = $this->tratamiento->productos;

        foreach ($productos as $producto) {
            $cantidadPor100 = $producto->pivot?->getAttribute('cantidad_por_100_litros');

            // Cálculo: (litros / 100) * cantidadPor100
            $cantidadUsada = ($litros / 100) * $cantidadPor100;

            // Acumulamos por cada producto
            if (!isset($resultados[$producto->id])) {
                $resultados[$producto->id] = [
                    'nombre' => $producto->nombre,
                    'cantidad_total' => 0,
                ];
            }

            $resultados[$producto->id]['cantidad_total'] += $cantidadUsada;
        }

        return $resultados;
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

}

