<?php

namespace App\Support;

/**
 * ONT serial numbers are written in several ways: "ZTEGC8A1B2C3", "zteg c8a1b2c3", or the GPON form with the
 * vendor code in hex ("5A544547C8A1B2C3" = ZTEG + C8A1B2C3). key() turns them into one comparable form.
 */
final class OntSerial
{
    public static function key(?string $serial): ?string
    {
        $key = strtoupper((string) preg_replace('/[\s\-:.]+/', '', (string) $serial));
        if ($key === '') {
            return null;
        }

        // 16 hex digits whose first 8 spell four letters: the vendor code in hex (48575443 = HWTC).
        if (preg_match('/^([0-9A-F]{8})([0-9A-F]{8})$/', $key, $m)) {
            $vendor = (string) hex2bin($m[1]);
            if (preg_match('/^[A-Z]{4}$/', $vendor)) {
                return $vendor.$m[2];
            }
        }

        return mb_substr($key, 0, 100);
    }
}
