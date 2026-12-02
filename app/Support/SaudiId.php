<?php

namespace App\Support;

/** Saudi national ID / iqama number: 10 digits, 1 = citizen, 2 = resident, last digit is a Luhn-style check digit. */
class SaudiId
{
    public const CHECKED_TYPES = ['هوية وطنية', 'إقامة'];

    public static function checksumOk(string $id): bool
    {
        if (! preg_match('/^[12]\d{9}$/', $id)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $d = (int) $id[$i];
            if ($i % 2 === 0) {
                $d *= 2;
                $d = $d > 9 ? $d - 9 : $d;
            }
            $sum += $d;
        }

        return (10 - $sum % 10) % 10 === (int) $id[9];
    }

    /** True when this id type carries a check digit and the number fails it. */
    public static function invalidFor(string $idType, string $id): bool
    {
        return in_array($idType, self::CHECKED_TYPES, true) && ! self::checksumOk($id);
    }
}
