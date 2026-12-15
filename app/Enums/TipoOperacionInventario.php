<?php

namespace App\Enums;

enum TipoOperacionInventario: string
{
    case Adquisicion = 'adquisicion';
    case Aprobacion = 'aprobacion';
    case Anulacion = 'anulacion';
    case Ajuste = 'ajuste';
    case BajaLote = 'baja_lote';
    case BajaProducto = 'baja_producto';
}
