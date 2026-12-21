<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Tests\Unit\Support;

use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;
use LibreCodeCoop\NfsePHP\Support\AccessKey;
use LibreCodeCoop\NfsePHP\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @covers \LibreCodeCoop\NfsePHP\Support\AccessKey
 */
final class AccessKeyTest extends TestCase
{
    /** Synthetic layout 1.02 key with alphanumeric CNPJ and code segments. */
    public const ALPHANUMERIC_KEY = '35503081212ABC345DEF6780000000000001262612345A1B23';
    public const NUMERIC_KEY = '35503081206169966000133000000000023726079719343785';

    #[DataProvider('vendoredSchemas')]
    public function testPatternsMatchVendoredXsd(string $release, string $directory, string $file): void
    {
        $xsd = (string) file_get_contents(
            dirname(__DIR__, 3) . '/references/schemas/nfse/' . $directory . '/' . $file,
        );
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xsd, LIBXML_NONET));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('xs', 'http://www.w3.org/2001/XMLSchema');
        $pattern = $xpath->query('//xs:simpleType[@name="TSChaveNFSe"]//xs:pattern/@value')->item(0);

        self::assertNotNull($pattern);
        self::assertSame($pattern->nodeValue, AccessKey::patternFor($release));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function vendoredSchemas(): array
    {
        return [
            'production 1.01' => [
                EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209, '1.01', 'tiposSimples_v1.01.xsd',
            ],
            'restricted 1.01 (2026-10-20)' => [
                EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261020, '1.01-20261020', 'tiposSimples_v1.01.xsd',
            ],
            'restricted 1.02 (2026-12-08)' => [
                EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208, '1.02-20261208', 'tiposSimples_v1.02.xsd',
            ],
        ];
    }

    public function testNumericKeyIsValidInEveryLayout(): void
    {
        self::assertTrue(AccessKey::isValid(self::NUMERIC_KEY));
        foreach (self::vendoredSchemas() as [$release]) {
            self::assertTrue(AccessKey::isValid(self::NUMERIC_KEY, $release), $release);
        }
    }

    public function testAlphanumericKeyFollowsTheSelectedLayout(): void
    {
        self::assertTrue(AccessKey::isValid(self::ALPHANUMERIC_KEY));
        self::assertTrue(AccessKey::isValid(
            self::ALPHANUMERIC_KEY,
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208,
        ));
        self::assertFalse(AccessKey::isValid(
            self::ALPHANUMERIC_KEY,
            EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209,
        ));
    }

    #[DataProvider('malformedKeys')]
    public function testRejectsMalformedKeys(string $key): void
    {
        self::assertFalse(AccessKey::isValid($key));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exactly 50 characters');
        AccessKey::assertValid($key);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedKeys(): array
    {
        return [
            'empty' => [''],
            '49 characters' => [substr(self::NUMERIC_KEY, 0, 49)],
            '51 characters' => [self::NUMERIC_KEY . '1'],
            'lowercase' => [strtolower(self::ALPHANUMERIC_KEY)],
            'letters in municipality' => ['A' . substr(self::NUMERIC_KEY, 1)],
            'trailing newline' => [self::NUMERIC_KEY . "\n"],
            'NFS prefix' => ['NFS' . substr(self::NUMERIC_KEY, 3)],
            'path traversal' => ['../' . substr(self::NUMERIC_KEY, 3)],
        ];
    }

    public function testCheckDigitKeepsTheNumericRule(): void
    {
        self::assertSame(5, AccessKey::checkDigit(substr(self::NUMERIC_KEY, 0, 49)));
    }

    public function testCheckDigitWeighsLettersByAsciiMinus48(): void
    {
        // 'A' (ASCII 65) weighs 17 in the last position (weight 2): 34 % 11 = 1 -> 0.
        self::assertSame(0, AccessKey::checkDigit(str_repeat('0', 48) . 'A'));
        // 'B' weighs 18: 36 % 11 = 3 -> 8.
        self::assertSame(8, AccessKey::checkDigit(str_repeat('0', 48) . 'B'));
    }

    public function testCheckDigitRejectsInvalidBase(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AccessKey::checkDigit(str_repeat('a', 49));
    }

    public function testRejectsUnknownRelease(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        AccessKey::patternFor('19990101');
    }
}
