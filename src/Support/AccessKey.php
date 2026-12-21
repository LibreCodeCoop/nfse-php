<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Support;

use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;

/**
 * NFS-e access key (chave de acesso, XSD type TSChaveNFSe) validation.
 *
 * The key is always 50 characters long, but its alphabet depends on the
 * schema release: the February 2026 production layout 1.01 only accepts
 * digits, while the restricted October 2026 (1.01) and December 2026 (1.02)
 * bundles admit uppercase alphanumeric segments for the alphanumeric CNPJ.
 * Each pattern below is copied verbatim from the vendored tiposSimples XSD.
 */
final class AccessKey
{
    public const LENGTH = 50;

    /** references/schemas/nfse/1.01/tiposSimples_v1.01.xsd */
    public const PATTERN_PRODUCTION_20260209 = '[0-9]{50}';
    /** references/schemas/nfse/1.01-20261020/tiposSimples_v1.01.xsd */
    public const PATTERN_RESTRICTED_20261020 = '[0-9]{6}([0-9A-Z]{14})[0-9]{30}';
    /** references/schemas/nfse/1.02-20261208/tiposSimples_v1.02.xsd */
    public const PATTERN_RESTRICTED_20261208 = '[0-9]{9}[0-9A-Z]{14}[0-9]{22}[0-9A-Z]{4}[0-9]';

    private function __construct()
    {
    }

    /**
     * XSD pattern of TSChaveNFSe for one schema release.
     */
    public static function patternFor(string $schemaRelease): string
    {
        return match ($schemaRelease) {
            EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209 => self::PATTERN_PRODUCTION_20260209,
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261020 => self::PATTERN_RESTRICTED_20261020,
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208 => self::PATTERN_RESTRICTED_20261208,
            default => throw new \InvalidArgumentException('Unsupported NFS-e schema release.'),
        };
    }

    /**
     * Whether $key is a well-formed access key.
     *
     * Without a release the key is accepted when it matches any supported
     * layout, because stored keys (substituted, referenced or queried NFS-e)
     * may have been issued under a different layout than the current one.
     */
    public static function isValid(string $key, ?string $schemaRelease = null): bool
    {
        $patterns = $schemaRelease === null
            ? [
                self::PATTERN_PRODUCTION_20260209,
                self::PATTERN_RESTRICTED_20261020,
                self::PATTERN_RESTRICTED_20261208,
            ]
            : [self::patternFor($schemaRelease)];

        foreach ($patterns as $pattern) {
            if (preg_match('/^' . $pattern . '$/D', $key) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws \InvalidArgumentException when the key is malformed.
     */
    public static function assertValid(
        string $key,
        string $label = 'NFS-e access key',
        ?string $schemaRelease = null,
    ): string {
        if (!self::isValid($key, $schemaRelease)) {
            throw new \InvalidArgumentException(
                $label . ' must contain exactly 50 characters (digits and uppercase letters A-Z, '
                . 'as defined by the NFS-e layout).',
            );
        }

        return $key;
    }

    /**
     * Modulo-11 check digit over the first 49 characters of a key.
     *
     * Each character weighs its ASCII code minus 48, so digits keep their
     * numeric value (identical to the original all-numeric rule) and letters
     * follow the alphanumeric CNPJ convention (A=17 ... Z=42).
     */
    public static function checkDigit(string $base): int
    {
        if (preg_match('/^[0-9A-Z]{49}$/D', $base) !== 1) {
            throw new \InvalidArgumentException(
                'NFS-e access-key base must contain exactly 49 digits or uppercase letters.',
            );
        }

        $sum = 0;
        $weight = 2;
        for ($i = strlen($base) - 1; $i >= 0; --$i) {
            $sum += (ord($base[$i]) - 48) * $weight;
            $weight = $weight === 9 ? 2 : $weight + 1;
        }
        $remainder = $sum % 11;

        return $remainder <= 1 ? 0 : 11 - $remainder;
    }
}
