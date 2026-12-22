<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Test\Unit\Model;

use BradSearch\Analytics\Model\VisitorCookie;
use PHPUnit\Framework\TestCase;

class VisitorCookieTest extends TestCase
{
    private const ID = '3f2b8c1e-9a4d-4e6f-8b7a-0c1d2e3f4a5b';

    /** @var VisitorCookie */
    private $cookie;

    protected function setUp(): void
    {
        $this->cookie = new VisitorCookie();
    }

    public function testAcceptsALowercaseUuidV4(): void
    {
        $this->assertTrue($this->cookie->isValidId(self::ID));
    }

    /**
     * @dataProvider invalidIds
     * @param mixed $value
     */
    public function testRejectsEverythingElse($value): void
    {
        $this->assertFalse($this->cookie->isValidId($value));
    }

    public static function invalidIds(): array
    {
        return [
            'empty' => [''],
            'null' => [null],
            'number' => [42],
            'array' => [[self::ID]],
            'uppercase' => [strtoupper(self::ID)],
            'uuid v1' => ['3f2b8c1e-9a4d-1e6f-8b7a-0c1d2e3f4a5b'],
            'wrong variant' => ['3f2b8c1e-9a4d-4e6f-cb7a-0c1d2e3f4a5b'],
            'no dashes' => [str_replace('-', '', self::ID)],
            'too long' => [self::ID . '0'],
            'trailing newline' => [self::ID . "\n"],
            'leading space' => [' ' . self::ID],
            'cookie attribute appended' => [self::ID . '; Domain=example.com'],
            'header break appended' => [self::ID . "\r\nX-Test: 1"],
        ];
    }

    public function testHeaderForAnHttpsShop(): void
    {
        $this->assertSame(
            'bradsearch_vid=' . self::ID . '; Path=/; Max-Age=34560000; SameSite=Lax; Secure',
            $this->cookie->header(self::ID, true)
        );
    }

    public function testHeaderForAnHttpShopHasNoSecure(): void
    {
        $this->assertSame(
            'bradsearch_vid=' . self::ID . '; Path=/; Max-Age=34560000; SameSite=Lax',
            $this->cookie->header(self::ID, false)
        );
    }

    public function testLifetimeIs400Days(): void
    {
        $this->assertSame(400 * 24 * 60 * 60, VisitorCookie::MAX_AGE);
    }
}
