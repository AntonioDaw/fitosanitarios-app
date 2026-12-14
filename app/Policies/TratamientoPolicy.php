<?php

namespace App\Policies;

use App\Models\Tratamiento;
use App\Models\User;

class TratamientoPolicy
{
    public function update(User $actor, Tratamiento $tratamiento): bool
    {
        return $tratamiento->estado === 0;
    }

    public function delete(User $actor, Tratamiento $tratamiento): bool
    {
        return $tratamiento->estado != 1;
    }
}
