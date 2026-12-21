<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Tests\Unit\Xml;

use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;
use LibreCodeCoop\NfsePHP\Tests\TestCase;
use LibreCodeCoop\NfsePHP\Tests\Unit\Support\AccessKeyTest;
use LibreCodeCoop\NfsePHP\Xml\EventSchemaValidator;
use LibreCodeCoop\NfsePHP\Xml\EventXmlBuilder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Contract tests against the official Sistema Nacional NFS-e event XSDs.
 *
 * @covers \LibreCodeCoop\NfsePHP\Xml\EventSchemaValidator
 * @covers \LibreCodeCoop\NfsePHP\Xml\EventXmlBuilder
 */
final class OfficialEventSchemaValidationTest extends TestCase
{
    private EventSchemaValidator $validator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->validator = new EventSchemaValidator();
    }

    public function testCancellationRequestMatchesOfficialSchema(): void
    {
        self::assertSame([], $this->validator->validate($this->cancellationXml()));
    }

    #[DataProvider('releases')]
    public function testBuiltCancellationMatchesEachReleaseSchema(string $release, string $version, string $key): void
    {
        $builder = new EventXmlBuilder($release, 'nfse-php-test');
        $xml = $builder->buildCancellation(
            $key,
            '11222333000181',
            '1',
            'Erro de emissao confirmado pelo prestador',
            2,
            new \DateTimeImmutable('2026-12-21T12:00:00-03:00'),
        );

        self::assertSame($version, $builder->layoutVersion());
        self::assertStringContainsString('versao="' . $version . '"', $xml);
        self::assertStringContainsString('<dhEvento>2026-12-21T12:00:00-03:00</dhEvento>', $xml);
        self::assertSame([], (new EventSchemaValidator(schemaRelease: $release))->validate($xml));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function releases(): array
    {
        return [
            'production 1.01' => [
                EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209, '1.01', AccessKeyTest::NUMERIC_KEY,
            ],
            'restricted 2026-10-20 1.01' => [
                EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261020, '1.01', AccessKeyTest::NUMERIC_KEY,
            ],
            'restricted 2026-12-08 1.02 numeric key' => [
                EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208, '1.02', AccessKeyTest::NUMERIC_KEY,
            ],
            'restricted 2026-12-08 1.02 alphanumeric key' => [
                EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208, '1.02', AccessKeyTest::ALPHANUMERIC_KEY,
            ],
        ];
    }

    public function testLayout102SchemaRejectsVersion101Request(): void
    {
        $validator = new EventSchemaValidator(
            schemaRelease: EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208,
        );

        self::assertNotSame([], $validator->validate($this->cancellationXml()));
        self::assertSame([], $validator->validate(
            str_replace('versao="1.01"', 'versao="1.02"', $this->cancellationXml()),
        ));
    }

    public function testProductionSchemaRejectsAlphanumericAccessKey(): void
    {
        $xml = str_replace(str_repeat('1', 50), AccessKeyTest::ALPHANUMERIC_KEY, $this->cancellationXml());

        self::assertNotSame([], $this->validator->validate($xml));
    }

    public function testValidatorRejectsVersionThatDoesNotMatchRelease(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not match the selected release');

        new EventSchemaValidator(schemaVersion: '1.02');
    }

    public function testBuilderRejectsUnknownEnvironment(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new EventXmlBuilder())->buildCancellation(AccessKeyTest::NUMERIC_KEY, '11222333000181', '1', 'Motivo suficiente aqui', 3);
    }

    public function testValidatorRejectsUnsupportedSchemaVersionExplicitly(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported NFS-e event schema version: 9.99');

        new EventSchemaValidator(schemaVersion: '9.99');
    }

    public function testValidatorRejectsUnknownEventElement(): void
    {
        $invalidXml = str_replace('e101101', 'e999999', $this->cancellationXml());

        self::assertNotSame([], $this->validator->validate($invalidXml));
    }

    /**
     * @dataProvider cancellationReasonLengthCases
     */
    public function testCancellationReasonLengthMatchesOfficialSchema(int $length, bool $valid): void
    {
        $xml = str_replace(
            'Erro de emissao confirmado pelo prestador',
            str_repeat('a', $length),
            $this->cancellationXml(),
        );

        $errors = $this->validator->validate($xml);

        $valid ? self::assertSame([], $errors) : self::assertNotSame([], $errors);
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function cancellationReasonLengthCases(): array
    {
        return [
            '14 rejected' => [14, false],
            '15 accepted' => [15, true],
            '255 accepted' => [255, true],
            '256 rejected' => [256, false],
        ];
    }

    public function testValidatorRejectsWrongEventElementOrder(): void
    {
        $invalidXml = str_replace(
            '<cMotivo>1</cMotivo><xMotivo>Erro de emissao confirmado pelo prestador</xMotivo>',
            '<xMotivo>Erro de emissao confirmado pelo prestador</xMotivo><cMotivo>1</cMotivo>',
            $this->cancellationXml(),
        );

        self::assertNotSame([], $this->validator->validate($invalidXml));
    }

    public function testMalformedXmlDoesNotResolveExternalNetworkResources(): void
    {
        $xml = '<?xml version="1.0"?><!DOCTYPE pedRegEvento SYSTEM "https://example.invalid/event.dtd"><pedRegEvento/>';

        self::assertNotSame([], $this->validator->validate($xml));
    }

    private function cancellationXml(): string
    {
        $accessKey = str_repeat('1', 50);

        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<pedRegEvento xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.01">'
            . '<infPedReg Id="PRE' . $accessKey . '101101">'
            . '<tpAmb>2</tpAmb>'
            . '<verAplic>nfse-php-test</verAplic>'
            . '<dhEvento>2026-10-04T12:00:00-03:00</dhEvento>'
            . '<CNPJAutor>11222333000181</CNPJAutor>'
            . '<chNFSe>' . $accessKey . '</chNFSe>'
            . '<e101101>'
            . '<xDesc>Cancelamento de NFS-e</xDesc>'
            . '<cMotivo>1</cMotivo>'
            . '<xMotivo>Erro de emissao confirmado pelo prestador</xMotivo>'
            . '</e101101>'
            . '</infPedReg>'
            . '</pedRegEvento>';
    }
}
