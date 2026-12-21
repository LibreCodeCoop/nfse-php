<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Support;

use LibreCodeCoop\NfsePHP\Exception\NetworkException;
use LibreCodeCoop\NfsePHP\Exception\NfseErrorCode;

final class GzipBase64
{
    private const INFLATE_INPUT_CHUNK_BYTES = 4096;

    public static function decode(string $encoded, string $label = 'compressed payload', int $maxDecodedBytes = 0): string
    {
        $compressed = base64_decode($encoded, true);

        if ($compressed === false) {
            throw new NetworkException(
                'Invalid Base64 in ' . $label . '.',
                NfseErrorCode::InvalidResponse,
            );
        }

        $decoded = $maxDecodedBytes > 0
            ? self::boundedInflate($compressed, $maxDecodedBytes, $label)
            : @gzdecode($compressed);

        if ($decoded === false) {
            throw new NetworkException(
                'Invalid GZip data in ' . $label . '.',
                NfseErrorCode::InvalidResponse,
            );
        }

        return $decoded;
    }

    /**
     * gzdecode()'s max_length argument is not a hard limit (PHP returns more
     * than requested for highly compressible input), so inflate the stream in
     * small input chunks and stop as soon as the output exceeds the bound.
     */
    private static function boundedInflate(string $compressed, int $maxDecodedBytes, string $label): string|false
    {
        $context = @inflate_init(ZLIB_ENCODING_GZIP);
        if ($context === false) {
            return false;
        }

        $decoded = '';
        $length = strlen($compressed);
        for ($offset = 0; $offset < $length; $offset += self::INFLATE_INPUT_CHUNK_BYTES) {
            $last = $offset + self::INFLATE_INPUT_CHUNK_BYTES >= $length;
            $chunk = @inflate_add(
                $context,
                substr($compressed, $offset, self::INFLATE_INPUT_CHUNK_BYTES),
                $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH,
            );
            if ($chunk === false) {
                return false;
            }

            $decoded .= $chunk;
            if (strlen($decoded) > $maxDecodedBytes) {
                throw new NetworkException(
                    'Decoded ' . $label . ' exceeds ' . $maxDecodedBytes . ' bytes.',
                    NfseErrorCode::InvalidResponse,
                );
            }
        }

        if ($length === 0 || inflate_get_status($context) !== ZLIB_STREAM_END) {
            return false;
        }

        return $decoded;
    }
}
