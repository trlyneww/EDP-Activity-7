<?php

namespace Tests\Unit;

use App\Services\LegacyPasswordVerifier;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class LegacyPasswordVerifierTest extends TestCase
{
    public function test_verifies_v1_pbkdf2_sha256_hash(): void
    {
        $salt = random_bytes(16);
        $iterations = 100000;
        $hash = hash_pbkdf2('sha256', 'SecretPlant123!', $salt, $iterations, 32, true);
        $stored = sprintf('pbkdf2$%d$%s$%s', $iterations, base64_encode($salt), base64_encode($hash));

        $verifier = new LegacyPasswordVerifier;

        $this->assertTrue($verifier->verify('SecretPlant123!', $stored));
        $this->assertFalse($verifier->verify('WrongPassword', $stored));
        $this->assertTrue($verifier->needsRehash($stored));
    }

    public function test_verifies_modern_laravel_hash(): void
    {
        $stored = Hash::make('ModernSecret99!');
        $verifier = new LegacyPasswordVerifier;

        $this->assertTrue($verifier->verify('ModernSecret99!', $stored));
        $this->assertFalse($verifier->verify('WrongPassword', $stored));
        $this->assertFalse($verifier->needsRehash($stored));
    }
}
