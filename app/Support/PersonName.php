<?php

namespace App\Support;

/**
 * Customer names are written differently in the NMS and in Ticketing: "EkoPrasetyoGandarum" vs
 * "Eko Prasetyo Gandarum", sometimes behind a "1/1/5:13 " port prefix. key() keeps only the letters and digits of the
 * name, lower case, so both compare equal; a key shorter than five characters is too vague to match on (null).
 */
final class PersonName
{
    public static function key(?string $name): ?string
    {
        $name = (string) preg_replace('#^\s*\d+/\d+/\d+\s*:\s*\d+\s*#', '', (string) $name);
        $key = (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($name));

        return strlen($key) >= 5 ? $key : null;
    }
}
