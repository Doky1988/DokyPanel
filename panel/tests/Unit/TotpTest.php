<?php

namespace Tests\Unit;

use App\Support\Totp;
use PHPUnit\Framework\TestCase;

class TotpTest extends TestCase
{
    public function test_rfc6238_test_vector(): void
    {
        // RFC 6238 Appendix B: secret "12345678901234567890", T = 59 -> 287082 (6 digits)
        $secret = Totp::base32Encode('12345678901234567890');

        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        $this->assertSame('287082', Totp::code($secret, 1));
    }

    public function test_current_code_verifies_and_invalid_code_is_rejected(): void
    {
        $secret = Totp::generateSecret();

        $this->assertTrue(Totp::verify($secret, Totp::code($secret)));
        $this->assertTrue(Totp::verify($secret, Totp::code($secret, intdiv(time(), 30) - 1)));
        $this->assertFalse(Totp::verify($secret, 'abcdef'));
        $this->assertFalse(Totp::verify($secret, '12345'));
        $this->assertFalse(Totp::verify('', '123456'));
        $this->assertFalse(Totp::verify('GEZDGNBVGY3TQOJQ', Totp::code(Totp::generateSecret())));
    }

    public function test_base32_roundtrip(): void
    {
        $this->assertSame('12345678901234567890', Totp::base32Decode(Totp::base32Encode('12345678901234567890')));
    }

    public function test_recovery_codes_format(): void
    {
        $codes = Totp::recoveryCodes();

        $this->assertCount(8, $codes);
        $this->assertCount(8, array_unique($codes));
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code);
        }
    }

    public function test_otpauth_uri(): void
    {
        $uri = Totp::otpauthUri('ABCDEF', 'admin@example.com', 'DokyPanel');

        $this->assertStringStartsWith('otpauth://totp/DokyPanel:admin%40example.com?', $uri);
        $this->assertStringContainsString('secret=ABCDEF', $uri);
        $this->assertStringContainsString('issuer=DokyPanel', $uri);
    }
}
