<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Str;

/**
 * El código para vincular cuentas en la familia, "AA 000 AAA": corto para
 * dictarlo o escribirlo. Vincular siempre pide el permiso de la otra cuenta,
 * así que adivinar un código no da nada. No sirve como código de referidos.
 */
class LinkCodeService
{
    public const CODE_PATTERN = '/^[A-Z]{2}[0-9]{3}[A-Z]{3}$/';
    // Sin I ni O, que se confunden con 1 y 0.
    private const LETTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    /** El código de la cuenta (se guarda sin espacios); se crea la primera vez que se pide. */
    public function codeFor(User $user): string
    {
        if ($user->link_code && preg_match(self::CODE_PATTERN, $user->link_code)) {
            return $user->link_code;
        }

        do {
            $code = $this->letters(2).str_pad((string) random_int(0, 999), 3, '0', STR_PAD_LEFT).$this->letters(3);
        } while (User::where('link_code', $code)->exists());

        $user->forceFill(['link_code' => $code])->save();

        return $code;
    }

    /** "AA000AAA" → "AA 000 AAA". */
    public static function display(string $code): string
    {
        return substr($code, 0, 2).' '.substr($code, 2, 3).' '.substr($code, 5);
    }

    /** Lo que escribió la persona, sin espacios ni guiones y en mayúsculas; null si no tiene la forma. */
    public static function normalize(string $input): ?string
    {
        $code = Str::upper(preg_replace('/[\s\-]+/', '', $input) ?? '');

        return preg_match(self::CODE_PATTERN, $code) ? $code : null;
    }

    public function userFor(string $input): ?User
    {
        $code = self::normalize($input);

        return $code ? User::where('link_code', $code)->first() : null;
    }

    private function letters(int $count): string
    {
        return collect(range(1, $count))->map(fn () => self::LETTERS[random_int(0, strlen(self::LETTERS) - 1)])->implode('');
    }
}
