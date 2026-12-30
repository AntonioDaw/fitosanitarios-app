<?php

namespace App\Enums;

enum UnidadBaseInventario: string
{
    case Litros = 'l';
    case Kilogramos = 'kg';

    public function admitePresentacion(?string $presentacion): bool
    {
        return match ($presentacion) {
            null => true,
            'liquido' => $this === self::Litros,
            'polvo', 'grano' => $this === self::Kilogramos,
            default => false,
        };
    }
}
