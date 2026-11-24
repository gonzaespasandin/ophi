<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Los ingredientes que un perfil evita y no están en la lista, escritos por la
 * persona ("sésamo", "eritritol"). Se buscan dentro del nombre de cada
 * ingrediente del envase, sin tildes ni mayúsculas: a propósito marca de más
 * antes que de menos.
 */
final class CustomTerms
{
    public const MAX = 20;
    public const MIN_LENGTH = 3;
    public const MAX_LENGTH = 40;

    public static function normalize(string $text): string
    {
        return Str::of($text)->ascii()->lower()->squish()->toString();
    }

    /**
     * Limpia lo que llega: sin espacios de más, sin repetidos (aunque cambien
     * tildes o mayúsculas), con el largo permitido y hasta MAX.
     *
     * @param  array<int, mixed>|null  $terms
     * @return array<int, string>
     */
    public static function clean(?array $terms): array
    {
        $seen = [];
        $clean = [];
        foreach ($terms ?? [] as $term) {
            $term = Str::of((string) $term)->squish()->toString();
            $key = self::normalize($term);
            if (mb_strlen($key) < self::MIN_LENGTH || mb_strlen($term) > self::MAX_LENGTH || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $clean[] = $term;
        }

        return array_slice($clean, 0, self::MAX);
    }

    /**
     * El primer término que aparece en el nombre del ingrediente, o null.
     *
     * @param  array<int, string>  $terms
     */
    public static function match(string $ingredientName, array $terms): ?string
    {
        $name = self::normalize($ingredientName);
        foreach ($terms as $term) {
            $needle = self::normalize($term);
            if ($needle !== '' && str_contains($name, $needle)) {
                return $term;
            }
        }

        return null;
    }
}
