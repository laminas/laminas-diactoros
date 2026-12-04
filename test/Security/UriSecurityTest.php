<?php

declare(strict_types=1);

namespace LaminasTest\Diactoros\Security;

use Laminas\Diactoros\Exception\InvalidArgumentException;
use Laminas\Diactoros\ServerRequestFactory;
use Laminas\Diactoros\ServerRequestFilter\DoNotFilter;
use Laminas\Diactoros\Uri;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function parse_url;

use const PHP_URL_HOST;

final class UriSecurityTest extends TestCase
{
    /**
     * PSR-7 UriInterface::__toString(): "If the path is starting with more than one "/"
     * and no authority is present, the starting slashes MUST be reduced to one."
     * Otherwise the path is re-interpreted as an authority (scheme-relative URL).
     */
    public function testStringFormOfUriWithoutAuthorityCollapsesLeadingSlashes(): void
    {
        $uri = (new Uri())->withPath('//evil.example/x');

        $this->assertSame('/evil.example/x', $uri->getPath(), 'getPath() already collapses');
        $this->assertSame('/evil.example/x', (string) $uri);
    }

    public function testRemovingAuthorityDoesNotTurnPathIntoAuthority(): void
    {
        // A common pattern for building a "local" redirect target.
        $uri = (new Uri('https://good.example//evil.example/x'))
            ->withScheme('')
            ->withHost('');

        $this->assertNull(parse_url((string) $uri, PHP_URL_HOST), (string) $uri);
    }

    public function testFromGlobalsWithoutHostDoesNotTreatDoubleSlashPathAsAuthority(): void
    {
        $request = ServerRequestFactory::fromGlobals(
            ['REQUEST_URI' => '//evil.example/x', 'REMOTE_ADDR' => '203.0.113.1'],
            [],
            [],
            [],
            [],
            new DoNotFilter()
        );

        $this->assertSame('', $request->getUri()->getHost());
        $this->assertNull(parse_url((string) $request->getUri(), PHP_URL_HOST), (string) $request->getUri());
    }

    /** Defence that exists today: with an authority, a double-slash path is harmless. */
    public function testDoubleSlashPathWithAuthorityStaysPath(): void
    {
        $uri = new Uri('http://good.example//evil.example/x');
        $this->assertSame('good.example', parse_url((string) $uri, PHP_URL_HOST));
    }

    /** @return iterable<string, array{string}> */
    public static function hostsWithDelimiters(): iterable
    {
        yield 'fragment delimiter' => ['evil.example#good.example'];
        yield 'userinfo delimiter' => ['good.example@evil.example'];
        yield 'path delimiter' => ['evil.example/.good.example'];
        yield 'query delimiter' => ['evil.example?.good.example'];
    }

    /**
     * withHost() accepts gen-delims, so getHost() and the host a browser/parser
     * derives from (string) $uri disagree.
     */
    #[DataProvider('hostsWithDelimiters')]
    public function testWithHostRejectsOrEncodesGenDelims(string $host): void
    {
        try {
            $uri = (new Uri('http://placeholder/'))->withHost($host);
        } catch (InvalidArgumentException $e) {
            $this->assertNotSame('', $e->getMessage());
            return;
        }

        $this->assertSame(
            $uri->getHost(),
            parse_url((string) $uri, PHP_URL_HOST),
            'Host reported by getHost() must match host in string form'
        );
    }
}
