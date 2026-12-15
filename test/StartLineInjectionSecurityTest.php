<?php

declare(strict_types=1);

namespace LaminasTest\Diactoros;

use Laminas\Diactoros\Exception\DeserializationException;
use Laminas\Diactoros\Exception\InvalidArgumentException;
use Laminas\Diactoros\Exception\UnrecognizedProtocolVersionException;
use Laminas\Diactoros\Request;
use Laminas\Diactoros\Request\Serializer as RequestSerializer;
use Laminas\Diactoros\Response;
use Laminas\Diactoros\Response\ArraySerializer as ResponseArraySerializer;
use Laminas\Diactoros\Response\Serializer as ResponseSerializer;
use Laminas\Diactoros\ResponseFactory;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\ServerRequestFactory;
use PHPUnit\Framework\Attributes\DataProvider as DataProviderAttribute;
use PHPUnit\Framework\TestCase;

/**
 * Prevent CRLF/control-character injection into HTTP start-line fields
 * (reason phrase, method, protocol version).
 *
 * These assert the SECURE behaviour: start-line fields must reject anything
 * outside the RFC 9112 grammar, and legitimate values must keep working.
 */
final class StartLineInjectionSecurityTest extends TestCase
{
    /** @return non-empty-array<non-empty-string, array{non-empty-string}> */
    public static function invalidReasonPhrases(): array
    {
        return [
            'crlf-response-split' => ["OK\r\nSet-Cookie: injected=1\r\n\r\n<html>split</html>"],
            'bare-cr'             => ["OK\rInjected"],
            'bare-lf'             => ["OK\nInjected"],
            'obs-fold'            => ["OK\r\n folded"],
            'nul-byte'            => ["OK\0truncated"],
            'del-char'            => ["OK\x7F"],
            'bell-ctl'            => ["OK\x07"],
            'leading-lf'          => ["\nInjected"],
            'leading-cr'          => ["\rInjected"],
            'bare-nul'            => ["\0"],
            'escape-ctl'          => ["OK\x1B"],
            'form-feed'           => ["OK\x0C"],
            'vertical-tab'        => ["OK\x0B"],
            'double-lf'           => ["OK\n\n"],
        ];
    }

    /** @param non-empty-string $reasonPhrase */
    #[DataProviderAttribute('invalidReasonPhrases')]
    public function testResponseWithStatusRejectsInvalidReasonPhrase(string $reasonPhrase): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Response())->withStatus(200, $reasonPhrase);
    }

    /** @param non-empty-string $reasonPhrase */
    #[DataProviderAttribute('invalidReasonPhrases')]
    public function testResponseFactoryRejectsInvalidReasonPhrase(string $reasonPhrase): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ResponseFactory())->createResponse(200, $reasonPhrase);
    }

    public function testInvalidReasonPhraseExceptionMessageIsStaticAndDoesNotEchoAttackerBytes(): void
    {
        try {
            (new Response())->withStatus(200, "OK\r\nSet-Cookie: injected=1");
            self::fail('An InvalidArgumentException was expected');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Invalid reason phrase; must contain only horizontal tab, space, '
                . 'visible ASCII, or obs-text characters',
                $exception->getMessage()
            );
            self::assertStringNotContainsString('Set-Cookie', $exception->getMessage());
        }
    }

    public function testResponseArraySerializerRejectsCrlfInReasonPhrase(): void
    {
        // ArraySerializer::fromArray() wraps any Throwable raised while building
        // the response in a DeserializationException.
        $this->expectException(DeserializationException::class);

        ResponseArraySerializer::fromArray([
            'status_code'      => 200,
            'reason_phrase'    => "OK\r\nX-Injected: 1",
            'protocol_version' => '1.1',
            'headers'          => [],
            'body'             => '',
        ]);
    }

    /** @return non-empty-array<non-empty-string, array{non-empty-string}> */
    public static function validReasonPhraseByteBoundaries(): array
    {
        return [
            'horizontal-tab'  => ["\x09"],
            'visible-ascii'   => ['Custom Reason Phrase'],
            'obs-text-low'    => ["OK\x80"],
            'obs-text-high'   => ["OK\xFE"],
            'obs-text-0xff'   => ["OK\xFF"],
            'utf-8-multibyte' => ["OK \xC3\xA9"],
        ];
    }

    /**
     * RFC 9112 reason-phrase = 1*( HTAB / SP / VCHAR / obs-text ); obs-text is
     * %x80-FF, so 0xFF must remain legal (HeaderSecurity's 0x80-FE differs).
     *
     * @param non-empty-string $reasonPhrase
     */
    #[DataProviderAttribute('validReasonPhraseByteBoundaries')]
    public function testResponseAcceptsValidReasonPhraseBytes(string $reasonPhrase): void
    {
        $response = (new Response())->withStatus(200, $reasonPhrase);

        self::assertSame($reasonPhrase, $response->getReasonPhrase());
        self::assertSame(
            'HTTP/1.1 200 ' . $reasonPhrase . "\r\n\r\n",
            ResponseSerializer::toString($response)
        );
    }

    public function testLegitimateCustomReasonPhraseIsAcceptedAndSerialized(): void
    {
        $response = (new Response())->withStatus(200, 'Custom Reason Phrase');

        self::assertSame('Custom Reason Phrase', $response->getReasonPhrase());
        self::assertSame("HTTP/1.1 200 Custom Reason Phrase\r\n\r\n", ResponseSerializer::toString($response));
    }

    /** Guard: validation happens before the trusted phrases map is substituted. */
    public function testDefaultReasonPhraseIsAppliedAfterValidation(): void
    {
        $response = (new Response())->withStatus(200);

        self::assertSame('OK', $response->getReasonPhrase());
        self::assertSame("HTTP/1.1 200 OK\r\n\r\n", ResponseSerializer::toString($response));

        $factoryResponse = (new ResponseFactory())->createResponse(200, '');

        self::assertSame('OK', $factoryResponse->getReasonPhrase());
        self::assertSame("HTTP/1.1 200 OK\r\n\r\n", ResponseSerializer::toString($factoryResponse));
    }

    public function testEmptyReasonPhraseRemainsLegal(): void
    {
        $response = (new Response())->withStatus(555);

        self::assertSame('', $response->getReasonPhrase());
        self::assertSame("HTTP/1.1 555\r\n\r\n", ResponseSerializer::toString($response));
    }

    /** Documents that fromStream() now surfaces an InvalidArgumentException on a hostile phrase. */
    public function testResponseSerializerFromStringRejectsControlCharacterInReasonPhrase(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ResponseSerializer::fromString("HTTP/1.1 200 OK\x07\r\n\r\n");
    }

    public function testResponseArraySerializerRoundTripPreservesObsText(): void
    {
        $response = (new Response())->withStatus(200, "OK\xFF");

        $restored = ResponseArraySerializer::fromArray(ResponseArraySerializer::toArray($response));

        self::assertSame("OK\xFF", $restored->getReasonPhrase());
        self::assertSame("HTTP/1.1 200 OK\xFF\r\n\r\n", ResponseSerializer::toString($restored));
    }

    /** @return non-empty-array<non-empty-string, array{non-empty-string}> */
    public static function methodsWithTrailingNewline(): array
    {
        return [
            'trailing-lf'       => ["GET\n"],
            'trailing-lf-token' => ["X-CUSTOM\n"],
            // Guard: a trailing CRLF must stay rejected now that the 'D'
            // modifier is present on the method token regex.
            'trailing-crlf'        => ["POST\r\n"],
            'embedded-header-crlf' => ["GET\r\nX-Injected: 1"],
            'leading-lf'           => ["\nGET"],
            'embedded-cr'          => ["GE\rT"],
            'double-lf'            => ["GET\n\n"],
            'embedded-header-lf'   => ["GET\nX: 1"],
        ];
    }

    /** @param non-empty-string $method */
    #[DataProviderAttribute('methodsWithTrailingNewline')]
    public function testRequestRejectsMethodWithTrailingNewline(string $method): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Request())->withMethod($method);
    }

    public function testRequestConstructorRejectsMethodWithTrailingNewline(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Request(null, "GET\n");
    }

    /** @return non-empty-array<non-empty-string, array{non-empty-string}> */
    public static function validMethodTokens(): array
    {
        return [
            'lowercase' => ['head'],
            'token-set' => ['#!ALPHA-1234&%'],
        ];
    }

    /** @param non-empty-string $method */
    #[DataProviderAttribute('validMethodTokens')]
    public function testRequestAcceptsValidMethodTokens(string $method): void
    {
        $request = (new Request())->withMethod($method);

        self::assertSame($method, $request->getMethod());
        self::assertSame($method . ' / HTTP/1.1', RequestSerializer::toString($request));
    }

    public function testNormalMethodIsStillAcceptedAndSerialized(): void
    {
        $request = (new Request())->withMethod('PATCH');

        self::assertSame('PATCH', $request->getMethod());
        self::assertSame('PATCH / HTTP/1.1', RequestSerializer::toString($request));
    }

    /** @return non-empty-array<non-empty-string, array{non-empty-string}> */
    public static function invalidServerRequestProtocols(): array
    {
        return [
            'crlf-injection' => ["1.1\r\nX-Injected: 1"],
            'trailing-lf'    => ["1.1\n"],
            'trailing-crlf'  => ["1.1\r\n"],
            'bare-cr'        => ["1.1\r"],
            'space'          => ['1.1 evil'],
            'non-numeric'    => ['invalid'],
            'zero-major'     => ['0.9'],
            'leading-zero'   => ['01.1'],
            'three-parts'    => ['1.1.1'],
            'http-prefixed'  => ['HTTP/1.1'],
            'leading-lf'     => ["\n1.1"],
            'nul-byte'       => ["1.1\x00"],
        ];
    }

    /** @param non-empty-string $protocol */
    #[DataProviderAttribute('invalidServerRequestProtocols')]
    public function testServerRequestConstructorRejectsInvalidProtocolVersion(string $protocol): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ServerRequest([], [], null, 'GET', 'php://memory', [], [], [], null, $protocol);
    }

    public function testServerRequestConstructorRejectsEmptyProtocolVersion(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ServerRequest([], [], null, 'GET', 'php://memory', [], [], [], null, '');
    }

    /** @return non-empty-array<non-empty-string, array{non-empty-string}> */
    public static function validServerRequestProtocols(): array
    {
        return [
            'http-1.1' => ['1.1'],
            'http-1.2' => ['1.2'],
            'http-2'   => ['2'],
            'http-2.0' => ['2.0'],
            'http-3.0' => ['3.0'],
        ];
    }

    /**
     * The constructor guard must be an open grammar, not MessageTrait's allow-list.
     *
     * @param non-empty-string $protocol
     */
    #[DataProviderAttribute('validServerRequestProtocols')]
    public function testServerRequestConstructorAcceptsValidProtocolVersions(string $protocol): void
    {
        $request = new ServerRequest([], [], null, 'GET', 'php://memory', [], [], [], null, $protocol);

        self::assertSame($protocol, $request->getProtocolVersion());
        self::assertSame('GET / HTTP/' . $protocol, RequestSerializer::toString($request));
    }

    public function testNormalServerRequestProtocolIsStillAcceptedAndSerialized(): void
    {
        $request = new ServerRequest([], [], null, 'GET', 'php://memory', [], [], [], null, '1.1');

        self::assertSame('1.1', $request->getProtocolVersion());
        self::assertSame('GET / HTTP/1.1', RequestSerializer::toString($request));
    }

    /** The SAPI marshaller may emit a major-only version such as '2' for HTTP/2. */
    public function testServerRequestFactoryMarshalsHttp2ProtocolVersion(): void
    {
        $request = ServerRequestFactory::fromGlobals(['SERVER_PROTOCOL' => 'HTTP/2']);

        self::assertSame('2', $request->getProtocolVersion());
        self::assertSame('GET / HTTP/2', RequestSerializer::toString($request));
    }

    public function testServerRequestFactoryRejectsProtocolWithTrailingNewline(): void
    {
        $this->expectException(UnrecognizedProtocolVersionException::class);

        ServerRequestFactory::fromGlobals(['SERVER_PROTOCOL' => "HTTP/1.1\n"]);
    }

    /** @return non-empty-array<non-empty-string, array{non-empty-string}> */
    public static function invalidProtocolVersionsForWithProtocolVersion(): array
    {
        return [
            'trailing-lf' => ["1.1\n"],
            // Guards: these were rejected even before the fix; they must stay rejected.
            'trailing-crlf'     => ["2\r\n"],
            'crlf-and-header'   => ["1.1\r\nX-Injected: 1"],
            'trailing-lf-two'   => ["2\n"],
            'trailing-lf-one-o' => ["1.0\n"],
            'trailing-crlf-one' => ["1.1\r\n"],
        ];
    }

    /**
     * MessageTrait::validateProtocolVersion() previously used
     * '#^(1\.[01]|2(\.0)?)$#' without the PCRE 'D' modifier, so a trailing LF
     * was accepted and emitted verbatim in the request line.
     *
     * @param non-empty-string $version
     */
    #[DataProviderAttribute('invalidProtocolVersionsForWithProtocolVersion')]
    public function testWithProtocolVersionRejectsTrailingNewline(string $version): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Request())->withProtocolVersion($version);
    }

    /** @param non-empty-string $version */
    #[DataProviderAttribute('invalidProtocolVersionsForWithProtocolVersion')]
    public function testResponseWithProtocolVersionRejectsTrailingNewline(string $version): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Response())->withProtocolVersion($version);
    }

    /** @param non-empty-string $version */
    #[DataProviderAttribute('invalidProtocolVersionsForWithProtocolVersion')]
    public function testServerRequestWithProtocolVersionRejectsTrailingNewline(string $version): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new ServerRequest())->withProtocolVersion($version);
    }

    /** @return non-empty-array<non-empty-string, array{non-empty-string}> */
    public static function validProtocolVersionsForWithProtocolVersion(): array
    {
        return [
            'http-1.0' => ['1.0'],
            'http-1.1' => ['1.1'],
            'http-2'   => ['2'],
            'http-2.0' => ['2.0'],
        ];
    }

    /** @param non-empty-string $version */
    #[DataProviderAttribute('validProtocolVersionsForWithProtocolVersion')]
    public function testWithProtocolVersionAcceptsSupportedVersions(string $version): void
    {
        $request = (new Request())->withProtocolVersion($version);

        self::assertSame($version, $request->getProtocolVersion());
        self::assertSame('GET / HTTP/' . $version, RequestSerializer::toString($request));
    }

    public function testNormalWithProtocolVersionIsStillAcceptedAndSerialized(): void
    {
        $request = (new Request())->withProtocolVersion('1.0');

        self::assertSame('1.0', $request->getProtocolVersion());
        self::assertSame('GET / HTTP/1.0', RequestSerializer::toString($request));
    }
}
