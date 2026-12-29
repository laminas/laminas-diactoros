<?php

declare(strict_types=1);

namespace LaminasTest\Diactoros\Request;

use Laminas\Diactoros\Request\Serializer as RequestSerializer;
use PHPUnit\Framework\TestCase;

final class SerializerOriginFormTargetTest extends TestCase
{
    /**
     * Request-target "//evil.example/x" is origin-form (a path) per RFC 9112 3.2.1,
     * and must not be parsed as a network-path reference with an authority.
     */
    public function testSerializerTreatsDoubleSlashOriginFormTargetAsPath(): void
    {
        $request = RequestSerializer::fromString(
            "GET //evil.example/x HTTP/1.1\r\nHost: good.example\r\n\r\n"
        );

        $this->assertNotSame('evil.example', $request->getUri()->getHost());
    }
}
