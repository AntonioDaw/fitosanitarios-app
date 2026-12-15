<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Complementa la regla integer de Laravel para rechazar booleanos y valores JSON de tipo float. */
class IntegerInput implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_int($value) && ! is_string($value)) {
            $fail('validation.integer')->translate();
        }
    }
}
