<?php

namespace App\Support;

/**
 * El RNPA aparece escrito de muchas formas ("027-00-025336", "2700025336",
 * "RNPA N° 027-00-025336"). La clave para cruzarlos son los dígitos sin los
 * ceros de adelante. Solo se cruzan claves iguales: nunca por parecido.
 */
class Rnpa
{
    public static function key(?string $value): ?string
    {
        $digits = ltrim(preg_replace('/\D/', '', (string) $value) ?? '', '0');

        // Menos de 6 dígitos no identifica un producto; más de 20 son varios números juntos.
        return strlen($digits) >= 6 && strlen($digits) <= 20 ? $digits : null;
    }
}
