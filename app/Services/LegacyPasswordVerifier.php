<?php

namespace App\Services;

use Illuminate\Support\Facades\Hash;

class LegacyPasswordVerifier
{
    /**
     * Verify a password against either a modern Laravel hash or a v1 PBKDF2-SHA256 hash.
     */
    public function verify(string $plainPassword, string $storedHash): bool
    {
        if ($storedHash === '') {
            return false;
        }

        if (! str_starts_with($storedHash, 'pbkdf2$')) {
            if (Hash::check($plainPassword, $storedHash)) {
                return true;
            }

            // v1 server.js also accepted legacy plaintext if a row wasn't pbkdf2$-prefixed
            if (! str_starts_with($storedHash, '$')) {
                return hash_equals($storedHash, $plainPassword);
            }

            return false;
        }

        $parts = explode('$', $storedHash);
        if (count($parts) !== 4) {
            return false;
        }

        [, $iterationsRaw, $saltB64, $expectedB64] = $parts;
        if (! ctype_digit($iterationsRaw)) {
            return false;
        }

        $iterations = (int) $iterationsRaw;
        $salt = base64_decode($saltB64, true);
        $expected = base64_decode($expectedB64, true);

        if ($iterations <= 0 || $salt === false || $expected === false || $expected === '') {
            return false;
        }

        $actual = hash_pbkdf2('sha256', $plainPassword, $salt, $iterations, strlen($expected), true);

        return hash_equals($expected, $actual);
    }

    public function needsRehash(string $storedHash): bool
    {
        return str_starts_with($storedHash, 'pbkdf2$') || Hash::needsRehash($storedHash);
    }
}
