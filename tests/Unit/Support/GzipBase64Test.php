<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Tests\Unit\Support;

use LibreCodeCoop\NfsePHP\Exception\NetworkException;
use LibreCodeCoop\NfsePHP\Support\GzipBase64;
use LibreCodeCoop\NfsePHP\Tests\TestCase;

/**
 * @covers \LibreCodeCoop\NfsePHP\Support\GzipBase64
 */
final class GzipBase64Test extends TestCase
{
    public function testDecodesWithinTheBound(): void
    {
        $payload = random_bytes(50_000) . str_repeat('<xml/>', 10_000);

        self::assertSame(
            $payload,
            GzipBase64::decode(base64_encode((string) gzencode($payload)), 'payload', strlen($payload)),
        );
    }

    public function testBoundStopsHighlyCompressibleInput(): void
    {
        // PHP's gzdecode() max_length lets this 2 MB + 1 output through.
        $encoded = base64_encode((string) gzencode(str_repeat('a', 2_000_001)));

        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('exceeds 2000000 bytes');
        GzipBase64::decode($encoded, 'payload', 2_000_000);
    }

    public function testRejectsTruncatedStream(): void
    {
        $encoded = base64_encode(substr((string) gzencode(str_repeat('abc', 1000)), 0, 20));

        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('Invalid GZip data');
        GzipBase64::decode($encoded, 'payload', 10_000);
    }

    public function testRejectsInvalidBase64(): void
    {
        $this->expectException(NetworkException::class);
        $this->expectExceptionMessage('Invalid Base64');
        GzipBase64::decode('%%%', 'payload');
    }

    public function testUnboundedDecodeKeepsWorking(): void
    {
        self::assertSame('hello', GzipBase64::decode(base64_encode((string) gzencode('hello'))));
    }
}
