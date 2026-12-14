<?php

namespace App\Policies;

use App\Models\User;

class AplicacionPolicy
{
    /** Un operario se asigna a sí mismo. Un identificador inválido se resuelve en la validación. */
    public function create(User $actor, ?int $responsableId): bool
    {
        return $actor->role === 'admin'
            || $responsableId === null
            || (int) $actor->getKey() === $responsableId;
    }
}
