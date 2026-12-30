<?php
/**
 * Copyright © BradSearch. All rights reserved.
 */
declare(strict_types=1);

namespace BradSearch\Analytics\Test\Unit\Model\Resolver;

use BradSearch\Analytics\Model\Resolver\Visitor;
use BradSearch\Analytics\Model\VisitorCookie;
use Magento\Framework\App\Request\Http as HttpRequest;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\GraphQl\Config\Element\Field;
use Magento\Framework\GraphQl\Exception\GraphQlAuthorizationException;
use Magento\Framework\GraphQl\Exception\GraphQlInputException;
use Magento\Framework\GraphQl\Schema\Type\ResolveInfo;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class VisitorTest extends TestCase
{
    private const ID = '3f2b8c1e-9a4d-4e6f-8b7a-0c1d2e3f4a5b';

    /** @var HttpRequest&MockObject */
    private $request;

    /** @var HttpResponse&MockObject */
    private $response;

    /** @var Visitor */
    private $resolver;

    protected function setUp(): void
    {
        $this->request = $this->createMock(HttpRequest::class);
        // setHeader is the real one, so the tests read the headers the response would send
        $this->response = $this->getMockBuilder(HttpResponse::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['setNoCacheHeaders'])
            ->getMock();
        $this->resolver = new Visitor($this->request, $this->response, new VisitorCookie());
    }

    public function testSetsTheCookieFor400Days(): void
    {
        $this->request->method('isSecure')->willReturn(true);

        $this->assertTrue($this->resolve(['vid' => self::ID]));

        $cookies = $this->sentCookies();
        $this->assertCount(1, $cookies);
        $this->assertSame('bradsearch_vid=' . self::ID, $this->attributes($cookies[0])[0]);
        $this->assertEqualsCanonicalizing(
            ['bradsearch_vid=' . self::ID, 'Path=/', 'Max-Age=34560000', 'SameSite=Lax', 'Secure'],
            $this->attributes($cookies[0])
        );
    }

    public function testLeavesSecureOutOnHttp(): void
    {
        $this->request->method('isSecure')->willReturn(false);

        $this->resolve(['vid' => self::ID]);

        $this->assertEqualsCanonicalizing(
            ['bradsearch_vid=' . self::ID, 'Path=/', 'Max-Age=34560000', 'SameSite=Lax'],
            $this->attributes($this->sentCookies()[0])
        );
    }

    public function testKeepsOtherCookiesOfTheResponse(): void
    {
        $this->response->setHeader('Set-Cookie', 'other=1; Path=/');

        $this->resolve(['vid' => self::ID]);

        $cookies = $this->sentCookies();
        $this->assertCount(2, $cookies);
        $this->assertSame('other=1; Path=/', $cookies[0]);
        $this->assertStringStartsWith('bradsearch_vid=' . self::ID, $cookies[1]);
    }

    public function testMarksTheResponseAsNotCacheable(): void
    {
        $this->response->expects($this->once())->method('setNoCacheHeaders');

        $this->resolve(['vid' => self::ID]);
    }

    /**
     * @dataProvider invalidArguments
     */
    public function testRejectsAnInvalidIdWithoutACookie(?array $args): void
    {
        $this->response->expects($this->never())->method('setNoCacheHeaders');

        try {
            $this->resolve($args);
            $this->fail('Expected an input error.');
        } catch (GraphQlInputException $e) {
            $this->assertSame([], $this->sentCookies());
        }
    }

    public static function invalidArguments(): array
    {
        return [
            'no arguments' => [null],
            'missing' => [[]],
            'empty' => [['vid' => '']],
            'uppercase' => [['vid' => strtoupper(self::ID)]],
            'not a v4 uuid' => [['vid' => '3f2b8c1e-9a4d-1e6f-8b7a-0c1d2e3f4a5b']],
            'attribute appended' => [['vid' => self::ID . '; Domain=example.com']],
            'not a string' => [['vid' => 42]],
        ];
    }

    public function testRejectsACrossSiteCall(): void
    {
        $this->request->method('getHeader')->with('Sec-Fetch-Site')->willReturn('cross-site');

        try {
            $this->resolve(['vid' => self::ID]);
            $this->fail('Expected an authorization error.');
        } catch (GraphQlAuthorizationException $e) {
            $this->assertSame([], $this->sentCookies());
        }
    }

    /**
     * @dataProvider allowedSites
     * @param string|false $site
     */
    public function testAllowsCallsThatAreNotCrossSite($site): void
    {
        $this->request->method('getHeader')->with('Sec-Fetch-Site')->willReturn($site);

        $this->assertTrue($this->resolve(['vid' => self::ID]));
        $this->assertCount(1, $this->sentCookies());
    }

    public static function allowedSites(): array
    {
        return [
            'header absent' => [false],
            'same-origin' => ['same-origin'],
            'same-site' => ['same-site'],
            'none' => ['none'],
        ];
    }

    /**
     * @return mixed
     */
    private function resolve(?array $args)
    {
        return $this->resolver->resolve(
            $this->createMock(Field::class),
            null,
            $this->createMock(ResolveInfo::class),
            null,
            $args
        );
    }

    /**
     * @return string[]
     */
    private function sentCookies(): array
    {
        $cookies = [];
        foreach ($this->response->getHeaders() as $header) {
            if (strtolower($header->getFieldName()) === 'set-cookie') {
                $cookies[] = $header->getFieldValue();
            }
        }

        return $cookies;
    }

    /**
     * @return string[]
     */
    private function attributes(string $cookie): array
    {
        return explode('; ', $cookie);
    }
}
