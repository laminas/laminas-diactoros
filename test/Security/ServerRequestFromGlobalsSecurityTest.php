<?php

declare(strict_types=1);

namespace LaminasTest\Diactoros\Security;

use Laminas\Diactoros\ServerRequestFactory;
use Laminas\Diactoros\ServerRequestFilter\DoNotFilter;
use Laminas\Diactoros\ServerRequestFilter\FilterServerRequestInterface;
use Laminas\Diactoros\ServerRequestFilter\FilterUsingXForwardedHeaders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

use function array_merge;
use function parse_url;

use const PHP_URL_HOST;

final class ServerRequestFromGlobalsSecurityTest extends TestCase
{
    /** @param array<string, string> $server */
    private static function fromGlobals(
        array $server,
        ?FilterServerRequestInterface $filter = null
    ): ServerRequestInterface {
        return ServerRequestFactory::fromGlobals(
            array_merge(['REQUEST_URI' => '/path', 'REQUEST_METHOD' => 'GET'], $server),
            [],
            [],
            [],
            [],
            $filter
        );
    }

    /** @return iterable<string, array{string}> */
    public static function hostHeadersWithGenDelims(): iterable
    {
        yield 'fragment' => ['evil.example#good.example'];
        yield 'userinfo' => ['good.example@evil.example'];
        yield 'path' => ['evil.example/.good.example'];
        yield 'query' => ['evil.example?.good.example'];
        yield 'unbalanced IPv6 bracket' => ['[::1'];
        yield 'double port' => ['evil.example:80:81'];
    }

    /**
     * An invalid Host header (RFC 9110 7.2 / RFC 3986 3.2.2) is accepted verbatim,
     * so getHost() differs from the host in (string) getUri().
     */
    #[DataProvider('hostHeadersWithGenDelims')]
    public function testInvalidHostHeaderDoesNotProduceAmbiguousUri(string $host): void
    {
        $uri = self::fromGlobals(['HTTP_HOST' => $host, 'REMOTE_ADDR' => '203.0.113.1'], new DoNotFilter())
            ->getUri();

        $this->assertSame(
            $uri->getHost(),
            (string) parse_url((string) $uri, PHP_URL_HOST),
            'getHost() = ' . $uri->getHost() . '; string form = ' . (string) $uri
        );
    }

    /** @return iterable<string, array{string}> */
    public static function hostHeadersWithInvalidPorts(): iterable
    {
        yield 'port too large' => ['example.com:99999'];
        yield 'port zero' => ['example.com:0'];
    }

    /** A malformed client-controlled Host header makes fromGlobals() throw (uncaught 500). */
    #[DataProvider('hostHeadersWithInvalidPorts')]
    public function testOutOfRangePortInHostHeaderDoesNotThrow(string $host): void
    {
        try {
            $request = self::fromGlobals(['HTTP_HOST' => $host, 'REMOTE_ADDR' => '203.0.113.1']);
        } catch (Throwable $e) {
            $this->fail('fromGlobals() threw ' . $e::class . ': ' . $e->getMessage());
        }

        $this->assertNull($request->getUri()->getPort());
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidForwardedPorts(): iterable
    {
        yield 'X-Forwarded-Port non-numeric' => ['HTTP_X_FORWARDED_PORT', 'abc'];
        yield 'X-Forwarded-Port too large' => ['HTTP_X_FORWARDED_PORT', '70000'];
        yield 'X-Forwarded-Host port too large' => ['HTTP_X_FORWARDED_HOST', 'example.com:99999'];
    }

    #[DataProvider('invalidForwardedPorts')]
    public function testInvalidForwardedPortFromTrustedProxyDoesNotThrow(string $key, string $value): void
    {
        try {
            $request = self::fromGlobals(['HTTP_HOST' => 'example.com', 'REMOTE_ADDR' => '10.0.0.1', $key => $value]);
        } catch (Throwable $e) {
            $this->fail('fromGlobals() threw ' . $e::class . ': ' . $e->getMessage());
        }

        $this->assertSame('example.com', $request->getUri()->getHost());
    }

    /** Host header with whitespace is ignored by UriFactory, but X-Forwarded-Host is not. */
    public function testForwardedHostWithWhitespaceIsIgnoredLikeHostHeader(): void
    {
        $uri = self::fromGlobals([
            'HTTP_HOST'             => 'good.example',
            'REMOTE_ADDR'           => '10.0.0.1',
            'HTTP_X_FORWARDED_HOST' => 'evil.example foo',
        ])->getUri();

        $this->assertSame('good.example', $uri->getHost());
    }

    /** Defences that exist today (regression coverage for the changes above). */
    public function testHostHeaderWithWhitespaceOrCommaIsIgnored(): void
    {
        $uri = self::fromGlobals([
            'HTTP_HOST'   => 'evil.example, good.example',
            'SERVER_NAME' => 'good.example',
            'REMOTE_ADDR' => '203.0.113.1',
        ])->getUri();
        $this->assertSame('good.example', $uri->getHost());
    }

    public function testForwardedHeadersIgnoredFromPublicAddressByDefault(): void
    {
        $uri = self::fromGlobals([
            'HTTP_HOST'              => 'good.example',
            'REMOTE_ADDR'            => '203.0.113.1',
            'HTTP_X_FORWARDED_HOST'  => 'evil.example',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT'  => '8443',
        ])->getUri();
        $this->assertSame('http://good.example/path', (string) $uri);
    }

    public function testForwardedHeadersIgnoredWhenRemoteAddrMissing(): void
    {
        $uri = self::fromGlobals([
            'HTTP_HOST'             => 'good.example',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ])->getUri();
        $this->assertSame('good.example', $uri->getHost());
    }

    /** @return iterable<string, array{string}> */
    public static function untrustedRemoteAddresses(): iterable
    {
        yield 'IPv4-mapped IPv6 of private address' => ['::ffff:10.0.0.1'];
        yield 'public IPv6' => ['2001:db8::1'];
        yield 'garbage' => ['not-an-ip'];
        yield 'IPv4 with port' => ['10.0.0.1:1234'];
    }

    #[DataProvider('untrustedRemoteAddresses')]
    public function testForwardedHeadersIgnoredForUnusualRemoteAddr(string $remoteAddr): void
    {
        $uri = self::fromGlobals([
            'HTTP_HOST'             => 'good.example',
            'REMOTE_ADDR'           => $remoteAddr,
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ])->getUri();
        $this->assertSame('good.example', $uri->getHost());
    }

    public function testForwardedHostWithMultipleValuesIsIgnored(): void
    {
        $uri = self::fromGlobals([
            'HTTP_HOST'             => 'good.example',
            'REMOTE_ADDR'           => '10.0.0.1',
            'HTTP_X_FORWARDED_HOST' => 'evil.example, good.example',
        ])->getUri();
        $this->assertSame('good.example', $uri->getHost());
    }

    public function testForwardedProtoOnlyAcceptsHttpOrHttps(): void
    {
        $uri = self::fromGlobals([
            'HTTP_HOST'              => 'good.example',
            'REMOTE_ADDR'            => '10.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'javascript',
        ])->getUri();
        $this->assertSame('http', $uri->getScheme());
    }

    public function testTrustProxiesWithEmptyListTrustsNothing(): void
    {
        $uri = self::fromGlobals([
            'HTTP_HOST'             => 'good.example',
            'REMOTE_ADDR'           => '10.0.0.1',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
        ], FilterUsingXForwardedHeaders::trustProxies([]))->getUri();
        $this->assertSame('good.example', $uri->getHost());
    }

    public function testHeaderValuesFromServerAreValidated(): void
    {
        $this->expectException(Throwable::class);
        self::fromGlobals(['HTTP_X_FOO' => "a\r\nX-Injected: 1"]);
    }

    public function testInvalidMethodFromServerIsRejected(): void
    {
        $this->expectException(Throwable::class);
        self::fromGlobals(['REQUEST_METHOD' => "GET /x HTTP/1.1\r\n"]);
    }
}
