<?php

namespace App\Actions;

use App\Enums\SeveridadIncidencia;
use App\Models\IncidenciaInventario;
use App\Models\Producto;
use App\Models\User;
use App\Notifications\IncidenciaStock;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class ActualizarIncidenciasInventario
{
    /** Comparte la transacción y el orden de bloqueo por producto de las escrituras del inventario. */
    public function __invoke(array $productoIds): void
    {
        $productos = Producto::whereKey($productoIds)->whereNotNull('unidad_base')->orderBy('id')->lockForUpdate()
            ->get(['id', 'nombre', 'stock_minimo']);
        if ($productos->isEmpty()) {
            return;
        }
        $ids = $productos->modelKeys();
        $ahora = now('UTC');
        $hoy = $ahora->copy()->setTimezone('Europe/Madrid')->toDateString();
        $mysql = DB::getDriverName() === 'mysql';
        $stock = DB::table('partidas_inventario as p')->join('lotes_inventario as l', 'l.id', '=', 'p.lote_id')
            ->whereIn('p.producto_id', $ids)->where('p.cantidad_disponible', '>', 0)
            ->where(fn ($query) => $query->whereNull('l.caduca_el')->orWhere('l.caduca_el', '>=', $hoy))
            ->lock($mysql ? 'for share of p' : true)->get(['p.producto_id', 'p.cantidad_disponible'])->groupBy('producto_id');
        // La aplicación puede estar bloqueada por otra petición que espera este producto. Solo se bloquean sus líneas.
        $pendientes = DB::table('aplicacion_inventario_consumos as c')->join('aplicaciones_inventario as a', 'a.id', '=', 'c.aplicacion_id')
            ->whereIn('c.producto_id', $ids)->where('a.estado_flujo', 'pendiente')
            ->lock($mysql ? 'for share of c' : true)->get(['c.producto_id', 'c.cantidad'])->groupBy('producto_id');
        $abiertas = IncidenciaInventario::whereIn('producto_abierto_id', $ids)->lockForUpdate()->get()->keyBy('producto_id');
        $admins = null;
        foreach ($productos as $producto) {
            $utilizable = BigDecimal::sum('0.000000', ...$stock->get($producto->id, collect())->pluck('cantidad_disponible')->all());
            $demanda = BigDecimal::sum('0.000000', ...$pendientes->get($producto->id, collect())->pluck('cantidad')->all());
            $proyectado = $utilizable->minus($demanda);
            $nivel = match (true) {
                $proyectado->isNegative() => SeveridadIncidencia::Prioritaria,
                $producto->stock_minimo !== null && $proyectado->compareTo($producto->stock_minimo) < 0 => SeveridadIncidencia::Aviso,
                default => null,
            };
            $incidencia = $abiertas->get($producto->id);
            if ($incidencia === null && $nivel === null) {
                continue;
            }
            $datos = [
                'stock_utilizable' => (string) $utilizable->toScale(6),
                'stock_proyectado' => (string) $proyectado->toScale(6),
                'stock_minimo' => $producto->stock_minimo, 'evaluada_en' => $ahora,
            ];
            $evento = null;
            if ($incidencia === null) {
                $evento = 'apertura';
                $incidencia = IncidenciaInventario::create($datos + [
                    'producto_id' => $producto->id, 'severidad' => $nivel, 'nivel_maximo_notificado' => $nivel, 'abierta_en' => $ahora,
                ]);
            } elseif ($nivel === null) {
                $incidencia->update($datos + ['resuelta_en' => $ahora]);
            } else {
                if ($nivel === SeveridadIncidencia::Prioritaria && $incidencia->nivel_maximo_notificado !== $nivel) {
                    $evento = 'escalada';
                    $datos['nivel_maximo_notificado'] = $nivel;
                }
                $incidencia->update($datos + ['severidad' => $nivel]);
            }
            if ($evento !== null) {
                $admins ??= User::where('role', 'admin')->where('activo', true)->get(['id']);
                $this->notificar($incidencia, $producto, $nivel, $evento, $admins, $ahora);
            }
        }
    }

    private function notificar(IncidenciaInventario $incidencia, Producto $producto, SeveridadIncidencia $nivel, string $evento, $admins, $ahora): void
    {
        if ($admins->isEmpty()) {
            return;
        }
        Notification::sendNow($admins, new IncidenciaStock([
            'incidencia_id' => $incidencia->id, 'producto_id' => $producto->id, 'producto' => $producto->nombre,
            'severidad' => $nivel->value, 'evento' => $evento,
        ]), ['database']);
        $entregas = [];
        foreach ($admins as $admin) {
            $base = [
                'incidencia_id' => $incidencia->id, 'destinatario_id' => $admin->id,
                'severidad' => $nivel->value, 'evento' => $evento,
            ];
            $entregas[] = $base + ['canal' => 'database', 'estado' => 'enviada', 'enviada_en' => $ahora, 'intentos' => 1];
            $entregas[] = $base + ['canal' => 'mail', 'estado' => 'pendiente', 'enviada_en' => null, 'intentos' => 0];
        }
        DB::table('entregas_incidencia')->insert($entregas);
    }
}
