<?php

namespace Tests\Config;

use CodeIgniter\Test\CIUnitTestCase;
use Config\Cookie;

/**
 * @internal
 */
final class CookieTest extends CIUnitTestCase
{
    private ?string $forceHttps;
    private ?string $https;

    protected function setUp(): void
    {
        parent::setUp();
        $this->forceHttps = $_ENV['FORCE_HTTPS'] ?? null;
        $this->https      = $_SERVER['HTTPS'] ?? null;
        unset($_ENV['FORCE_HTTPS'], $_SERVER['HTTPS']);
    }

    protected function tearDown(): void
    {
        unset($_ENV['FORCE_HTTPS'], $_SERVER['HTTPS']);
        if ($this->forceHttps !== null) {
            $_ENV['FORCE_HTTPS'] = $this->forceHttps;
        }
        if ($this->https !== null) {
            $_SERVER['HTTPS'] = $this->https;
        }
        parent::tearDown();
    }

    public function testConstruct_AcceptsPlainHttpBehindForcedHttpsProxy(): void
    {
        // CloudPOS shops: FORCE_HTTPS, but PHP sees plain HTTP from the proxy. CodeIgniter would
        // refuse to send a Secure cookie there and fail the response.
        $_ENV['FORCE_HTTPS'] = 'true';
        $this->assertFalse((new Cookie())->secure);
    }

    public function testConstruct_AcceptsHttpsOff(): void
    {
        $_SERVER['HTTPS'] = 'off';
        $this->assertFalse((new Cookie())->secure);
    }

    public function testConstruct_RequiresHttpsForCookiesOnHttpsRequests(): void
    {
        $_SERVER['HTTPS'] = 'on';
        $this->assertTrue((new Cookie())->secure);
    }

    public function testConstruct_AcceptsPlainHttpWithoutHttps(): void
    {
        $this->assertFalse((new Cookie())->secure);
    }
}
