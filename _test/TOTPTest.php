<?php

namespace dokuwiki\plugin\twofactor\test;

use dokuwiki\plugin\twofactor\TOTP;
use DokuWikiTest;

/**
 * Tests for the TOTP implementation
 *
 * @group plugin_twofactor
 * @group plugins
 */
class TOTPTest extends DokuWikiTest
{
    /**
     * Base32 encoding of the RFC 6238 SHA1 test secret "12345678901234567890"
     */
    protected const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /**
     * RFC 6238 SHA1 test vectors, truncated to six digits
     *
     * @return array[] Unix time and expected code
     */
    public function provideRfcVectors()
    {
        return [
            [59, '287082'],
            [1111111109, '081804'],
            [1111111111, '050471'],
            [1234567890, '005924'],
            [2000000000, '279037'],
            [20000000000, '353130'],
        ];
    }

    /**
     * Check generated codes against the RFC 6238 test vectors
     *
     * @dataProvider provideRfcVectors
     * @param int $time
     * @param string $expected
     */
    public function testGetCode($time, $expected)
    {
        $ga = new TOTP();
        $this->assertSame($expected, $ga->getCode(self::RFC_SECRET, (int)floor($time / 30)));
    }

    /**
     * Check length and alphabet of new secrets
     */
    public function testCreateSecret()
    {
        $ga = new TOTP();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{16}$/', $ga->createSecret());
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $ga->createSecret(32));
        $this->assertNotSame($ga->createSecret(), $ga->createSecret());
    }

    /**
     * Check that a secret shorter than 16 characters is rejected
     */
    public function testCreateSecretBadLength()
    {
        $ga = new TOTP();
        $this->expectException(\Exception::class);
        $ga->createSecret(15);
    }

    /**
     * Check the accepted time window and the returned time slice
     */
    public function testVerifyCode()
    {
        // the time slice must not change during the test
        if (time() % 30 > 25) sleep(30 - time() % 30);

        $ga = new TOTP();
        $secret = $ga->createSecret();
        $now = (int)floor(time() / 30);

        $this->assertSame($now, $ga->verifyCode($secret, $ga->getCode($secret, $now), 1));
        $this->assertSame($now - 1, $ga->verifyCode($secret, $ga->getCode($secret, $now - 1), 1));
        $this->assertSame($now + 1, $ga->verifyCode($secret, $ga->getCode($secret, $now + 1), 1));
        $this->assertFalse($ga->verifyCode($secret, $ga->getCode($secret, $now + 3), 1));
        $this->assertFalse($ga->verifyCode($secret, $ga->getCode($secret, $now - 3), 1));
    }

    /**
     * Check that codes with a wrong number of digits are rejected
     */
    public function testVerifyCodeWrongLength()
    {
        $ga = new TOTP();
        $secret = $ga->createSecret();
        $code = $ga->getCode($secret);

        $this->assertFalse($ga->verifyCode($secret, substr($code, 1), 1));
        $this->assertFalse($ga->verifyCode($secret, $code . '0', 1));
        $this->assertFalse($ga->verifyCode($secret, '', 1));
    }

    /**
     * Check that codes from before the minimum time slice are rejected
     */
    public function testVerifyCodeMinTimeSlice()
    {
        $ga = new TOTP();
        $secret = $ga->createSecret();
        $now = (int)floor(time() / 30);
        $code = $ga->getCode($secret, $now);

        $this->assertSame($now, $ga->verifyCode($secret, $code, 1, $now));
        $this->assertFalse($ga->verifyCode($secret, $code, 1, $now + 1));
    }
}
