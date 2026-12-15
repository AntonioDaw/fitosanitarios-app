<?php

namespace App\Enums;

enum EstadoAplicacionInventario: string
{
    case Pendiente = 'pendiente';
    case Aprobada = 'aprobada';
    case Rechazada = 'rechazada';
    case Anulada = 'anulada';
}
