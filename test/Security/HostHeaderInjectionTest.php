<?php

declare(strict_types=1);

namespace LaminasTest\Diactoros\Security;

use Laminas\Diactoros\Exception\InvalidArgumentException;
use Laminas\Diactoros\Request;
use Laminas\Diactoros\Request\Serializer as RequestSerializer;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\Uri;
use Laminas\Diactoros\UriFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The Host header is synthesised from the composed URI by RequestTrait::withUri(),
 * RequestTrait::initialize() and Request::getHeader()/getHeaders(). None of those
 * paths go through HeaderSecurity, and Uri::withHost() performs no validation.
 */
final class HostHeaderInjectionTest extends TestCase
{
    private const CRLF_HOST = "example.com\r\nX-Injected: 1";

    /** @return iterable<string, array{string}> */
    public static function maliciousHosts(): iterable
    {
        yield 'CRLF' => [self::CRLF_HOST];
        yield 'bare LF' => ["example.com\nX-Injected: 1"];
        yield 'NUL' => ["example.com\0evil"];
    }

    #[DataProvider('maliciousHosts')]
    public function testWithUriDoesNotPlaceControlCharactersIntoHostHeader(string $host): void
    {
        $request = new Request('http://example.com/');

        try {
            $request = $request->withUri((new Uri('http://example.com/'))->withHost($host));
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
            return;
        }

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f]/', $request->getHeaderLine('Host'));
        $this->assertStringNotContainsString(
            "\r\nX-Injected",
            RequestSerializer::toString($request),
            'Serialised request must not contain an injected header line'
        );
    }

    #[DataProvider('maliciousHosts')]
    public function testConstructorDoesNotPlaceControlCharactersIntoHostHeader(string $host): void
    {
        try {
            $request = new Request((new Uri())->withHost($host));
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
            return;
        }

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f]/', $request->getHeaderLine('Host'));
        foreach ($request->getHeaders() as $values) {
            foreach ($values as $value) {
                $this->assertDoesNotMatchRegularExpression('/[\x00-\x1f\x7f]/', $value);
            }
        }
    }

    public function testServerRequestConstructorDoesNotPlaceControlCharactersIntoHostHeader(): void
    {
        try {
            $request = new ServerRequest([], [], (new Uri())->withHost(self::CRLF_HOST));
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
            return;
        }

        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $request->getHeaderLine('Host'));
    }

    /** Defence that exists today: explicit header setters validate. */
    public function testWithHeaderRejectsCrlfInHostValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Request())->withHeader('Host', self::CRLF_HOST);
    }

    /**
     * Defence that exists today: parse_url() replaces control characters in string URIs
     * with "_" (or rejects the URI), so only Uri::withHost() / custom UriInterface
     * implementations can carry CR/LF into the host.
     */
    public function testStringUriCannotCarryCrlfIntoHost(): void
    {
        try {
            $uri = (new UriFactory())->createUri("http://example.com\r\nX-Injected: 1/");
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
            return;
        }

        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $uri->getHost());
        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', (new Request($uri))->getHeaderLine('Host'));
    }
}
