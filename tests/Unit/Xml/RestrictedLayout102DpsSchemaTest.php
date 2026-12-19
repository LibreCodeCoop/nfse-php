<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Tests\Unit\Xml;

use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;
use LibreCodeCoop\NfsePHP\Dto\DpsData;
use LibreCodeCoop\NfsePHP\Tests\TestCase;
use LibreCodeCoop\NfsePHP\Xml\DpsSchemaValidator;
use LibreCodeCoop\NfsePHP\Xml\XmlBuilder;

/**
 * Production-restricted SEFIN answers E1235 (TVerNFSe) for versao="1.01"
 * since the NT009 DPS 1.02 layout went live there (bundle 2026-12-08).
 */
final class RestrictedLayout102DpsSchemaTest extends TestCase
{
    private const RELEASE = EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208;
    private const NS = 'http://www.sped.fazenda.gov.br/nfse';

    public function testRegularIssuanceMatchesOfficialDecemberXsd(): void
    {
        $xml = (new XmlBuilder())->buildDps($this->syntheticDps(), self::RELEASE);
        self::assertSame([], (new DpsSchemaValidator(schemaRelease: self::RELEASE))->validate($xml));

        $xpath = $this->xpath($xml);
        self::assertSame('1.02', $xpath->evaluate('string(/nfse:DPS/@versao)'));
        self::assertSame('0', $xpath->evaluate('string(/nfse:DPS/nfse:infDPS/nfse:indDest)'));
        self::assertSame(0, $xpath->query('/nfse:DPS/nfse:infDPS/nfse:IBSCBS/nfse:indDest')?->length);
        self::assertSame('0', $xpath->evaluate('string(/nfse:DPS/nfse:infDPS/nfse:finNFSe)'));
        // indDest precedes the service group.
        self::assertSame('serv', $xpath->evaluate('local-name(/nfse:DPS/nfse:infDPS/nfse:indDest/following-sibling::*[1])'));
    }

    public function testOctoberLayoutIsRejectedByDecemberXsd(): void
    {
        $xml = (new XmlBuilder())->buildDps(
            $this->syntheticDps(),
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261020,
        );
        self::assertNotSame([], (new DpsSchemaValidator(schemaRelease: self::RELEASE))->validate($xml));
    }

    public function testLayout102RequiresIndDest(): void
    {
        $dps = new DpsData(...array_replace(get_object_vars($this->syntheticDps()), ['ibsCbsIndDest' => null]));
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires indDest');
        (new XmlBuilder())->buildDps($dps, self::RELEASE);
    }

    public function testValidatorRefusesMismatchedVersionForRelease(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DpsSchemaValidator(schemaVersion: '1.02', schemaRelease: EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261020);
    }

    public function testProductionRemainsOnLayout101(): void
    {
        $xml = (new XmlBuilder())->buildDps($this->syntheticDps());
        self::assertSame('1.01', $this->xpath($xml)->evaluate('string(/nfse:DPS/@versao)'));
        self::assertSame([], (new DpsSchemaValidator())->validate($xml));
    }

    public function testEmissionTimeLeavesMarginForGatewayClock(): void
    {
        $before = time();
        $xml = (new XmlBuilder())->buildDps($this->syntheticDps(), self::RELEASE);
        $emitted = strtotime($this->xpath($xml)->evaluate('string(/nfse:DPS/nfse:infDPS/nfse:dhEmi)'));
        self::assertIsInt($emitted);
        // E0008: dhEmi must not be later than SEFIN's processing time.
        self::assertLessThanOrEqual($before - 55, $emitted);
        self::assertGreaterThanOrEqual($before - 65, $emitted);
        self::assertSame('-03:00', substr($this->xpath($xml)->evaluate('string(/nfse:DPS/nfse:infDPS/nfse:dhEmi)'), -6));
    }

    private function xpath(string $xml): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml, LIBXML_NONET));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('nfse', self::NS);

        return $xpath;
    }

    private function syntheticDps(): DpsData
    {
        return new DpsData(
            // Synthetic approximate-tax disclosure for isolated XML contract tests.
            totalTributosPercentualFederal: '0.00',
            totalTributosPercentualEstadual: '0.00',
            totalTributosPercentualMunicipal: '0.00',
            cnpjPrestador: '11222333000181',
            municipioIbge: '3303302',
            itemListaServico: '0101',
            valorServico: '1500.00',
            aliquota: '2.00',
            discriminacao: 'Consultoria ficticia',
            dataCompetencia: '2026-12-18',
            codigoTributacaoNacional: '010101',
            codigoTributacaoMunicipal: '001',
            codigoNbs: '115011000',
            ibsCbsFinalidade: 0,
            ibsCbsIndFinal: 0,
            ibsCbsCodigoIndicadorOperacao: '100301',
            ibsCbsIndDest: 0,
            ibsCbsCst: '000',
            ibsCbsClassificacaoTributaria: '000001',
            federalPiscofinsSituacaoTributaria: '1',
            federalPiscofinsTipoRetencao: '4',
            federalValorIrrf: '22.50',
            federalValorCsll: '54.75',
        );
    }
}
