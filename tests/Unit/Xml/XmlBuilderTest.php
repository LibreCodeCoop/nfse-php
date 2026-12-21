<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Tests\Unit\Xml;

use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;
use LibreCodeCoop\NfsePHP\Dto\DeductionDocumentData;
use LibreCodeCoop\NfsePHP\Dto\DeductionDocumentReferenceData;
use LibreCodeCoop\NfsePHP\Dto\DeductionReductionData;
use LibreCodeCoop\NfsePHP\Dto\DeductionSupplierData;
use LibreCodeCoop\NfsePHP\Dto\DpsData;
use LibreCodeCoop\NfsePHP\Dto\MunicipalBenefitData;
use LibreCodeCoop\NfsePHP\Dto\SubstitutionData;
use LibreCodeCoop\NfsePHP\Tests\TestCase;
use LibreCodeCoop\NfsePHP\Tests\Unit\Support\AccessKeyTest;
use LibreCodeCoop\NfsePHP\Xml\XmlBuilder;

/**
 * @covers \LibreCodeCoop\NfsePHP\Xml\XmlBuilder
 */
class XmlBuilderTest extends TestCase
{
    private XmlBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new XmlBuilder();
    }

    public function testOptionalProviderMunicipalRegistrationUsesOfficialPrestSequence(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(prestadorInscricaoMunicipal: '12345678'));

        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml));

        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        self::assertSame('12345678', trim((string) $xpath->evaluate('string(//n:prest/n:IM)')));
        self::assertStringContainsString('<IM>12345678</IM>', $xml);
        self::assertLessThan(strpos($xml, '<fone>') ?: strlen($xml), strpos($xml, '<IM>'));
    }

    public function testProviderMunicipalRegistrationRejectsOversizedValueBeforeXmlIsEmitted(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->builder->buildDps($this->makeDps(prestadorInscricaoMunicipal: str_repeat('1', 16)));
    }

    public function testExtendedDtoKeepsLegacyPositionalConstructorOrder(): void
    {
        $parameters = (new \ReflectionMethod(DpsData::class, '__construct'))->getParameters();
        $names = array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $parameters);

        self::assertSame('regimeApuracaoSimplesNacional', $names[count($names) - 1]);
        self::assertLessThan(
            array_search('regimeApuracaoSimplesNacional', $names, true),
            array_search('regimeEspecialTributacao', $names, true),
        );
    }

    public function testMeEppWithoutApurationIsRejectedBeforeXmlGeneration(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('E0166');

        $this->builder->buildDps($this->makeDps(opcaoSimplesNacional: 3));
    }

    public function testMeEppApurationSerializesAllOfficialCodesInTheCorrectXsdOrder(): void
    {
        foreach ([1, 2, 3] as $apuration) {
            $xml = $this->builder->buildDps($this->makeDps(
                opcaoSimplesNacional: 3,
                regimeApuracaoSimplesNacional: $apuration,
                regimeEspecialTributacao: 0,
                totalTributosPercentualFederal: '0.00',
                totalTributosPercentualEstadual: '0.00',
                totalTributosPercentualMunicipal: '0.00',
            ));

            self::assertStringContainsString('<opSimpNac>3</opSimpNac>', $xml);
            self::assertStringContainsString('<regApTribSN>' . $apuration . '</regApTribSN>', $xml);
            self::assertStringContainsString('<regEspTrib>0</regEspTrib>', $xml);
            self::assertLessThan(
                strpos($xml, '<regApTribSN>'),
                strpos($xml, '<opSimpNac>'),
            );
            self::assertLessThan(
                strpos($xml, '<regEspTrib>'),
                strpos($xml, '<regApTribSN>'),
            );
        }
    }

    public function testE0175RejectsSpecialRegimeWhenMeEppApurationIsFullySimple(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('E0175');

        $this->builder->buildDps($this->makeDps(
            opcaoSimplesNacional: 3,
            regimeApuracaoSimplesNacional: 1,
            regimeEspecialTributacao: 6,
        ));
    }

    public function testE0162RejectsApurationForMeiAndNonOptant(): void
    {
        foreach ([1, 2] as $status) {
            try {
                $this->builder->buildDps($this->makeDps(
                    opcaoSimplesNacional: $status,
                    regimeApuracaoSimplesNacional: 1,
                ));
                self::fail('Non-ME/EPP must not serialize regApTribSN.');
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('E0162', $e->getMessage());
            }
        }
    }

    public function testDefaultNonMeEppDpsStillOmitsOptionalApurationTag(): void
    {
        $xml = $this->builder->buildDps($this->makeDps());
        self::assertStringContainsString('<regEspTrib>0</regEspTrib>', $xml);
        self::assertStringNotContainsString('<regApTribSN>', $xml);
    }

    public function testBuildDpsReturnsWellFormedXml(): void
    {
        $dps = $this->makeDps();
        $xml = $this->builder->buildDps($dps);

        self::assertNotEmpty($xml);

        $doc = new \DOMDocument();
        self::assertTrue($doc->loadXML($xml), 'Generated XML must be valid XML');
    }

    public function testBuildDpsSetsSchemaVersionAttribute(): void
    {
        $xml = $this->builder->buildDps($this->makeDps());

        $doc = new \DOMDocument();
        $doc->loadXML($xml);

        self::assertSame('1.01', $doc->documentElement?->getAttribute('versao'));
    }

    public function testBuildDpsReferencesProductionV101Schema(): void
    {
        $xml = $this->builder->buildDps($this->makeDps());

        $doc = new \DOMDocument();
        $doc->loadXML($xml);

        self::assertSame(
            'http://www.sped.fazenda.gov.br/nfse DPS_v1.01.xsd',
            $doc->documentElement?->getAttributeNS(
                'http://www.w3.org/2001/XMLSchema-instance',
                'schemaLocation',
            ),
        );
    }

    public function testBuildDpsUsesOfficialIdentifierShape(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(cnpjPrestador: '11222333000181', municipioIbge: '3303302', serie: '12', numeroDps: '345'));

        $doc = new \DOMDocument();
        $doc->loadXML($xml);

        self::assertSame(
            'DPS330330221122233300018100012000000000000345',
            $doc->getElementsByTagName('infDPS')->item(0)?->attributes?->getNamedItem('Id')?->nodeValue,
        );
    }

    public function testBuildDpsContainsCnpjPrestador(): void
    {
        $dps = $this->makeDps(cnpjPrestador: '11222333000181');
        $xml = $this->builder->buildDps($dps);

        self::assertStringContainsString('11222333000181', $xml);
    }

    public function testBuildDpsPublishesOptionalProviderContact(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            prestadorTelefone: '00900000000',
            prestadorEmail: 'issuer@example.org',
        ));

        $normalized = str_replace(["\n", '  '], '', $xml);

        self::assertStringContainsString(
            '<prest><CNPJ>11222333000181</CNPJ><fone>00900000000</fone><email>issuer@example.org</email><regTrib>',
            $normalized,
        );
    }

    public function testBuildDpsContainsMunicipioIbge(): void
    {
        $dps = $this->makeDps(municipioIbge: '3303302');
        $xml = $this->builder->buildDps($dps);

        self::assertStringContainsString('3303302', $xml);
        self::assertStringContainsString('<cLocEmi>3303302</cLocEmi>', $xml);
        self::assertStringContainsString('<cLocPrestacao>3303302</cLocPrestacao>', $xml);
    }

    public function testBuildDpsStartsInfDpsWithTpAmbBeforeMunicipalityFields(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(municipioIbge: '3303302'));

        $doc = new \DOMDocument();
        $doc->loadXML($xml);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');

        $infDps = $xpath->query('//n:infDPS')->item(0);
        self::assertNotNull($infDps);

        $headerElements = [];

        foreach ($infDps?->childNodes ?? [] as $childNode) {
            if ($childNode instanceof \DOMElement) {
                $headerElements[] = $childNode->localName;
            }
        }

        self::assertSame(
            ['tpAmb', 'dhEmi', 'verAplic', 'serie', 'nDPS', 'dCompet', 'tpEmit', 'cLocEmi'],
            array_slice($headerElements, 0, 8),
        );
        self::assertSame('2', $xpath->query('//n:infDPS/n:tpAmb')->item(0)?->textContent);
        self::assertSame(0, $xpath->query('//n:infDPS/n:cMun')->length);
    }

    public function testBuildDpsEmitsOfficialSubstitutionGroupBeforeProvider(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            substituicao: new SubstitutionData(
                chaveNfseSubstituida: str_repeat('1', 50),
                codigoMotivo: '99',
                descricaoMotivo: 'Correcao dos dados fiscais da nota original.',
            ),
        ));

        $normalized = str_replace(["\n", '  '], '', $xml);

        self::assertStringContainsString(
            '<cLocEmi>3303302</cLocEmi><subst><chSubstda>'
            . str_repeat('1', 50)
            . '</chSubstda><cMotivo>99</cMotivo><xMotivo>Correcao dos dados fiscais da nota original.</xMotivo></subst><prest>',
            $normalized,
        );
    }

    public function testBuildDpsRefusesAnAlphanumericSubstitutedKeyForTheProductionRelease(): void
    {
        $dps = $this->makeDps(
            substituicao: new SubstitutionData(
                chaveNfseSubstituida: AccessKeyTest::ALPHANUMERIC_KEY,
                codigoMotivo: '99',
                descricaoMotivo: 'Correcao dos dados fiscais da nota original.',
            ),
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('chSubstda');

        $this->builder->buildDps($dps, EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209);
    }

    public function testBuildDpsOmitsSubstitutionGroupForOrdinaryIssuance(): void
    {
        $xml = $this->builder->buildDps($this->makeDps());

        self::assertStringNotContainsString('<subst>', $xml);
        self::assertStringNotContainsString('<chSubstda>', $xml);
    }

    public function testBuildDpsUsesNationalTaxCodeInCtribnac(): void
    {
        $dps = $this->makeDps(itemListaServico: '0107', codigoTributacaoNacional: '101011');
        $xml = $this->builder->buildDps($dps);

        self::assertStringContainsString(
            '<cServ><cTribNac>101011</cTribNac><cTribMun>0107</cTribMun><xDescServ>Consultoria em TI</xDescServ></cServ>',
            str_replace(["\n", '  '], '', $xml),
        );
    }

    public function testBuildDpsCanEmitExplicitMunicipalTaxCode(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            itemListaServico: '0107',
            codigoTributacaoNacional: '010701',
            codigoTributacaoMunicipal: '007',
        ));

        self::assertStringContainsString(
            '<cTribNac>010701</cTribNac><cTribMun>007</cTribMun>',
            str_replace(["\n", '  '], '', $xml),
        );
    }

    public function testBuildDpsCanExplicitlyOmitMunicipalTaxCode(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            itemListaServico: '0107',
            codigoTributacaoNacional: '010701',
            codigoTributacaoMunicipal: '',
        ));

        self::assertStringContainsString('<cTribNac>010701</cTribNac>', $xml);
        self::assertStringNotContainsString('<cTribMun>', $xml);
    }

    public function testBuildDpsKeepsLegacyMunicipalTaxCodeFallbackWhenFieldIsNull(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            itemListaServico: '0107',
            codigoTributacaoMunicipal: null,
        ));

        self::assertStringContainsString('<cTribMun>0107</cTribMun>', $xml);
    }

    public function testBuildDpsContainsValorServico(): void
    {
        $dps = $this->makeDps(valorServico: '1500.00');
        $xml = $this->builder->buildDps($dps);

        self::assertStringContainsString('1500.00', $xml);
        self::assertStringContainsString('<vServPrest><vServ>1500.00</vServ></vServPrest>', str_replace(["\n", '  '], '', $xml));
    }

    public function testDiscriminacaoIsXmlEscaped(): void
    {
        $dps = $this->makeDps(discriminacao: 'Serviço de <consultoria> & TI');
        $xml = $this->builder->buildDps($dps);

        // The raw characters must NOT appear unescaped
        self::assertStringNotContainsString('<consultoria>', $xml);
        self::assertStringContainsString('&lt;consultoria&gt;', $xml);
    }

    public function testIssRetentionDoesNotChangeIssqnTaxationCode(): void
    {
        $dpsRetido  = $this->makeDps(tributacaoIssqn: 1, issRetido: true, tipoRetencaoIss: 2);
        $dpsProprio = $this->makeDps(tributacaoIssqn: 1, issRetido: false, tipoRetencaoIss: 1);

        $xmlRetido  = $this->builder->buildDps($dpsRetido);
        $xmlProprio = $this->builder->buildDps($dpsProprio);

        self::assertStringContainsString('<tribISSQN>1</tribISSQN>', $xmlRetido);
        self::assertStringContainsString('<tribISSQN>1</tribISSQN>', $xmlProprio);
        self::assertStringContainsString('<tpRetISSQN>2</tpRetISSQN>', $xmlRetido);
        self::assertStringContainsString('<tpRetISSQN>1</tpRetISSQN>', $xmlProprio);
    }

    public function testIssqnTaxationCodeIsIndependentFromRetention(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            tributacaoIssqn: 3,
            tipoRetencaoIss: 1,
        ));

        self::assertStringContainsString('<tribISSQN>3</tribISSQN>', $xml);
        self::assertStringContainsString('<tpRetISSQN>1</tpRetISSQN>', $xml);
    }

    // -------------------------------------------------------------------------

    public function testTomadorCnpjBlockIsIncludedWhenDocumentHas14Digits(): void
    {
        $dps = $this->makeDps(documentoTomador: '12345678000195', nomeTomador: 'Empresa Tomadora S.A.');
        $xml = $this->builder->buildDps($dps);

        $doc   = new \DOMDocument();
        $doc->loadXML($xml);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');

        $nodes = $xpath->query('//n:toma/n:CNPJ');
        self::assertSame(1, $nodes->length, '<toma><CNPJ> block expected');
        self::assertSame('12345678000195', $nodes->item(0)->textContent);

        $nameNodes = $xpath->query('//n:toma/n:xNome');
        self::assertSame(1, $nameNodes->length, '<toma><xNome> block expected');
        self::assertSame('Empresa Tomadora S.A.', $nameNodes->item(0)->textContent);
    }

    public function testTomadorCnpjBlockAcceptsAlphanumericCnpj(): void
    {
        $dps = $this->makeDps(documentoTomador: '00000000E08G12', nomeTomador: 'Empresa Alfa S.A.');
        $xml = $this->builder->buildDps($dps);

        $doc   = new \DOMDocument();
        $doc->loadXML($xml);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');

        $nodes = $xpath->query('//n:toma/n:CNPJ');
        self::assertSame(1, $nodes->length);
        self::assertSame('00000000E08G12', $nodes->item(0)->textContent);
    }

    public function testBuildDpsIdentifierAcceptsAlphanumericProviderCnpj(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            cnpjPrestador: '00000000E08G12',
            municipioIbge: '3303302',
            serie: '12',
            numeroDps: '345',
        ));

        $doc = new \DOMDocument();
        $doc->loadXML($xml);

        self::assertSame(
            'DPS3303302200000000E08G1200012000000000000345',
            $doc->getElementsByTagName('infDPS')->item(0)?->attributes?->getNamedItem('Id')?->nodeValue,
        );
        self::assertStringContainsString('<CNPJ>00000000E08G12</CNPJ>', $xml);
    }

    public function testDpsIdentifierUsesCnpjRegistrationTypeInProduction(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            tipoAmbiente: 1,
            cnpjPrestador: '11222333000181',
            municipioIbge: '3303302',
            serie: '12',
            numeroDps: '345',
        ));

        $doc = new \DOMDocument();
        $doc->loadXML($xml);

        self::assertSame(
            'DPS330330221122233300018100012000000000000345',
            $doc->getElementsByTagName('infDPS')->item(0)?->attributes?->getNamedItem('Id')?->nodeValue,
        );
        self::assertSame('1', $doc->getElementsByTagName('tpAmb')->item(0)?->textContent);
    }

    public function testTomadorCpfBlockIsIncludedWhenDocumentHas11Digits(): void
    {
        $dps = $this->makeDps(documentoTomador: '12345678901', nomeTomador: 'Pessoa Física Tomadora');
        $xml = $this->builder->buildDps($dps);

        $doc   = new \DOMDocument();
        $doc->loadXML($xml);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');

        $nodes = $xpath->query('//n:toma/n:CPF');
        self::assertSame(1, $nodes->length, '<toma><CPF> block expected for 11-digit doc');
        self::assertSame('12345678901', $nodes->item(0)->textContent);
    }

    public function testTomadorAddressPhoneAndEmailAreIncludedWhenProvided(): void
    {
        $dps = $this->makeDps(
            documentoTomador: '12345678000195',
            nomeTomador: 'Empresa Tomadora S.A.',
            tomadorCodigoMunicipio: '3303302',
            tomadorCep: '24020077',
            tomadorLogradouro: 'Avenida Rio Branco',
            tomadorNumero: '100',
            tomadorBairro: 'Centro',
            tomadorTelefone: '21988887777',
            tomadorEmail: 'financeiro@example.test',
        );

        $xml = $this->builder->buildDps($dps);

        self::assertStringContainsString('<toma>', $xml);
        self::assertStringContainsString('<end><endNac><cMun>3303302</cMun><CEP>24020077</CEP></endNac><xLgr>Avenida Rio Branco</xLgr><nro>100</nro><xBairro>Centro</xBairro></end>', str_replace(["\n", '  '], '', $xml));
        self::assertStringContainsString('<fone>21988887777</fone>', $xml);
        self::assertStringContainsString('<email>financeiro@example.test</email>', $xml);
    }

    public function testTomadorBlockIsAbsentWhenDocumentoTomadorIsEmpty(): void
    {
        $dps = $this->makeDps(documentoTomador: '');
        $xml = $this->builder->buildDps($dps);

        $doc   = new \DOMDocument();
        $doc->loadXML($xml);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');

        $nodes = $xpath->query('//n:toma');
        self::assertSame(0, $nodes->length, '<toma> block must be absent when no buyer document');
    }

    public function testRegimeEspecialTributacaoIsIncludedWhenSet(): void
    {
        $dps = $this->makeDps(regimeEspecialTributacao: 1);
        $xml = $this->builder->buildDps($dps);

        $doc   = new \DOMDocument();
        $doc->loadXML($xml);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');

        $nodes = $xpath->query('//n:prest/n:regTrib/n:regEspTrib');
        self::assertSame(1, $nodes->length, '<prest><regTrib><regEspTrib> expected when regimeEspecialTributacao is set');
        self::assertSame('1', $nodes->item(0)->textContent);
    }

    public function testBuildDpsAlwaysIncludesProviderTaxRegime(): void
    {
        $dps = $this->makeDps(regimeEspecialTributacao: 0);
        $xml = $this->builder->buildDps($dps);

        $doc   = new \DOMDocument();
        $doc->loadXML($xml);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');

        $nodes = $xpath->query('//n:prest/n:regTrib/n:regEspTrib');
        self::assertSame(1, $nodes->length, '<prest><regTrib><regEspTrib> must always be present');
        self::assertSame('0', $nodes->item(0)->textContent);

        $simplesNodes = $xpath->query('//n:prest/n:regTrib/n:opSimpNac');
        self::assertSame(1, $simplesNodes->length, '<prest><regTrib><opSimpNac> must always be present');
        self::assertSame('1', $simplesNodes->item(0)->textContent);
    }

    public function testBuildDpsIncludesFederalTaxationBlockWhenConfigured(): void
    {
        $dps = $this->makeDps(
            federalPiscofinsSituacaoTributaria: '1',
            federalPiscofinsTipoRetencao: '3',
            federalPiscofinsBaseCalculo: '1000.00',
            federalPiscofinsAliquotaPis: '1.65',
            federalPiscofinsValorPis: '16.50',
            federalPiscofinsAliquotaCofins: '7.60',
            federalPiscofinsValorCofins: '76.00',
            federalValorIrrf: '15.00',
            federalValorCsll: '10.00',
            federalValorCp: '5.00',
        );

        $xml = $this->builder->buildDps($dps);

        self::assertStringContainsString('<tribFed>', $xml);
        self::assertStringContainsString('<piscofins>', $xml);
        self::assertStringContainsString('<CST>01</CST>', $xml);
        self::assertStringContainsString('<tpRetPisCofins>3</tpRetPisCofins>', $xml);
        self::assertStringContainsString('<vBCPisCofins>1000.00</vBCPisCofins>', $xml);
        self::assertStringContainsString('<pAliqPis>1.65</pAliqPis>', $xml);
        self::assertStringContainsString('<vPis>16.50</vPis>', $xml);
        self::assertStringContainsString('<pAliqCofins>7.60</pAliqCofins>', $xml);
        self::assertStringContainsString('<vCofins>76.00</vCofins>', $xml);
        self::assertStringContainsString('<vRetIRRF>15.00</vRetIRRF>', $xml);
        self::assertStringContainsString('<vRetCSLL>10.00</vRetCSLL>', $xml);
        self::assertStringContainsString('<vRetCP>5.00</vRetCP>', $xml);
    }

    public function testBuildDpsWritesFederalRetentionsInXsdSequence(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            federalValorIrrf: '15.00',
            federalValorCsll: '10.00',
            federalValorCp: '5.00',
        ));

        self::assertMatchesRegularExpression(
            '#<tribFed>\\s*<vRetCP>5\\.00</vRetCP>\\s*<vRetIRRF>15\\.00</vRetIRRF>\\s*<vRetCSLL>10\\.00</vRetCSLL>\\s*</tribFed>#',
            $xml,
        );
    }

    public function testBuildDpsKeepsConsolidatedPisCofinsRetentionsWhenCsllItselfIsNotRetained(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            federalPiscofinsSituacaoTributaria: '1',
            federalPiscofinsTipoRetencao: '4',
            federalPiscofinsBaseCalculo: '31500.00',
            federalValorIrrf: '472.50',
            federalValorCsll: '1149.75',
        ));

        self::assertStringContainsString('<tpRetPisCofins>4</tpRetPisCofins>', $xml);
        self::assertStringContainsString('<vRetCSLL>1149.75</vRetCSLL>', $xml);
        self::assertStringContainsString('<vRetIRRF>472.50</vRetIRRF>', $xml);
        self::assertStringNotContainsString('<vPis>', $xml);
        self::assertStringNotContainsString('<vCofins>', $xml);
    }

    public function testBuildDpsOmitsZeroValuedOptionalFederalRetentions(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            federalPiscofinsSituacaoTributaria: '1',
            federalPiscofinsTipoRetencao: '4',
            federalPiscofinsBaseCalculo: '14227.50',
            federalPiscofinsAliquotaPis: '0.65',
            federalPiscofinsValorPis: '92.48',
            federalPiscofinsAliquotaCofins: '3.00',
            federalPiscofinsValorCofins: '426.83',
            federalValorIrrf: '472.50',
            federalValorCsll: '0.00',
            federalValorCp: '0.00',
        ));

        self::assertStringContainsString('<vRetIRRF>472.50</vRetIRRF>', $xml);
        self::assertStringNotContainsString('<vRetCSLL>', $xml);
        self::assertStringNotContainsString('<vRetCP>', $xml);
    }

    // -------------------------------------------------------------------------

    public function testNonSimplesWithoutApproximateTaxEvidenceFailsBeforeInvalidE0713Xml(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('E0713');

        $this->builder->buildDps($this->makeDps(
            opcaoSimplesNacional: 1,
            totalTributosPercentualFederal: '',
            totalTributosPercentualEstadual: '',
            totalTributosPercentualMunicipal: '',
        ));
    }

    public function testNonSimplesWithDocumentedPercentagesUsesAllowedTotTribChoice(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            opcaoSimplesNacional: 1,
            indicadorTributacao: 2,
            totalTributosPercentualFederal: '12.34',
            totalTributosPercentualEstadual: '0.00',
            totalTributosPercentualMunicipal: '2.00',
        ));

        self::assertStringContainsString('<opSimpNac>1</opSimpNac>', $xml);
        self::assertStringNotContainsString('<pAliq>', $xml);
        self::assertStringNotContainsString('<indTotTrib>', $xml);
        self::assertStringNotContainsString('<pTotTribSN>', $xml);
        self::assertStringContainsString('<pTotTribFed>12.34</pTotTribFed>', $xml);
        self::assertStringContainsString('<pTotTribMun>2.00</pTotTribMun>', $xml);
    }

    public function testMeEppWithoutApproximateTaxEvidenceFailsBeforeInvalidE0712Xml(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('E0712');

        $this->builder->buildDps($this->makeDps(
            opcaoSimplesNacional: 3,
            regimeApuracaoSimplesNacional: 1,
            totalTributosPercentualFederal: '',
            totalTributosPercentualEstadual: '',
            totalTributosPercentualMunicipal: '',
        ));
    }

    public function testMeEppWithDocumentedPercentagesOmitsForbiddenIndicator(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            opcaoSimplesNacional: 3,
            regimeApuracaoSimplesNacional: 1,
            totalTributosPercentualFederal: '1.23',
            totalTributosPercentualEstadual: '0.00',
            totalTributosPercentualMunicipal: '2.00',
        ));

        self::assertStringNotContainsString('<indTotTrib>', $xml);
        self::assertStringContainsString('<pTotTribFed>1.23</pTotTribFed>', $xml);
    }

    public function testOptiontSimplesnacionalIncludesIndtottribAndPaliq(): void
    {
        // opSimpNac=2 = optante de Simples Nacional (inverse naming)
        $dpsOptante = $this->makeDps(
            cnpjPrestador: '11222333000181',
            municipioIbge: '3303302',
            itemListaServico: '0107',
            valorServico: '1000.00',
            aliquota: '5.00',
            opcaoSimplesNacional: 2, // MEI: indTotTrib allowed
            totalTributosPercentualFederal: '',
            totalTributosPercentualEstadual: '',
            totalTributosPercentualMunicipal: '',
        );
        $xml = $this->builder->buildDps($dpsOptante);

        // For "optante" (opSimpNac = 2), pAliq MUST be present.
        self::assertStringContainsString('<pAliq>', $xml);
        self::assertStringContainsString('<tribFed/>', str_replace(["\n", '  '], '', $xml));
        self::assertStringContainsString('<totTrib><indTotTrib>0</indTotTrib></totTrib>', str_replace(["\n", '  '], '', $xml));
        self::assertStringNotContainsString('<pTotTrib>', $xml);
    }

    public function testUnknownPercentagesUseIndicatorInsteadOfInventingZeros(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            indicadorTributacao: 0,
            aliquota: '2.00',
            opcaoSimplesNacional: 2,
            totalTributosPercentualFederal: '',
            totalTributosPercentualEstadual: '',
            totalTributosPercentualMunicipal: '',
        ));

        self::assertStringContainsString('<indTotTrib>0</indTotTrib>', $xml);
        self::assertStringNotContainsString('<pTotTribMun>0.00</pTotTribMun>', $xml);
    }

    public function testExplicitZeroPercentagesAreRetainedAsDeclared(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            indicadorTributacao: 2,
            totalTributosPercentualFederal: '0.00',
            totalTributosPercentualEstadual: '0.00',
            totalTributosPercentualMunicipal: '0.00',
        ));

        self::assertStringContainsString('<pTotTribFed>0.00</pTotTribFed>', $xml);
        self::assertStringContainsString('<pTotTribMun>0.00</pTotTribMun>', $xml);
        self::assertStringNotContainsString('<indTotTrib>0</indTotTrib>', $xml);
    }

    public function testPartialPercentagesFailBeforeAnyXmlCouldBeSent(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Missing is not a confirmed zero.');

        $this->builder->buildDps($this->makeDps(
            indicadorTributacao: 2,
            totalTributosPercentualFederal: '6.50',
            totalTributosPercentualEstadual: '',
            totalTributosPercentualMunicipal: '2.00',
        ));
    }

    public function testBuildDpsIncludesTotalTributosPercentuaisWhenConfigured(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            indicadorTributacao: 2,
            totalTributosPercentualFederal: '3.65',
            totalTributosPercentualEstadual: '0.00',
            totalTributosPercentualMunicipal: '2.00',
        ));

        self::assertStringContainsString('<pTotTrib><pTotTribFed>3.65</pTotTribFed><pTotTribEst>0.00</pTotTribEst><pTotTribMun>2.00</pTotTribMun></pTotTrib>', str_replace(["\n", '  '], '', $xml));
    }

    public function testBuildDpsEmitsNbsInOfficialServiceOrder(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(codigoNbs: '115011000'));
        $normalized = preg_replace('/\\s+/', '', $xml) ?: '';

        self::assertStringContainsString('</xDescServ><cNBS>115011000</cNBS></cServ>', $normalized);
    }

    public function testBuildDpsRejectsInvalidNbsCode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid cNBS');

        $this->builder->buildDps($this->makeDps(codigoNbs: '123456789'));
    }

    public function testBuildDpsRejectsIbsCbsWithoutNbsBeforeTransport(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('E0322: cNBS is required');

        $this->builder->buildDps($this->makeDps(
            ibsCbsFinalidade: 0,
            ibsCbsCodigoIndicadorOperacao: '100301',
            ibsCbsIndDest: 0,
            ibsCbsCst: '000',
            ibsCbsClassificacaoTributaria: '000001',
        ));
    }

    public function testBuildDpsOmitsIbsCbsWhenNotConfigured(): void
    {
        $xml = $this->builder->buildDps($this->makeDps());

        self::assertStringNotContainsString('<IBSCBS>', $xml);
    }

    public function testBuildDpsIncludesMinimalIbsCbsGroupInSchemaOrder(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            codigoNbs: '115011000',
            ibsCbsFinalidade: 0,
            ibsCbsIndFinal: 0,
            ibsCbsCodigoIndicadorOperacao: '010101',
            ibsCbsIndDest: 0,
            ibsCbsCst: '000',
            ibsCbsClassificacaoTributaria: '000001',
        ));

        $normalized = str_replace(["\n", '  '], '', $xml);

        self::assertStringContainsString(
            '<IBSCBS><finNFSe>0</finNFSe><indFinal>0</indFinal><cIndOp>010101</cIndOp><indDest>0</indDest><valores><trib><gIBSCBS><CST>000</CST><cClassTrib>000001</cClassTrib></gIBSCBS></trib></valores></IBSCBS>',
            $normalized,
        );

        self::assertLessThan(
            strpos($normalized, '<IBSCBS>'),
            strpos($normalized, '</valores>'),
            'IBSCBS must be emitted after the legacy valores group.',
        );
    }

    public function testBuildDpsRejectsPartialIbsCbsConfiguration(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('missing finNFSe, indDest, CST, cClassTrib');

        $this->builder->buildDps($this->makeDps(
            ibsCbsCodigoIndicadorOperacao: '010101',
        ));
    }

    public function testForeignServiceTakerWithNifAndAddressIsEmittedInOfficialOrder(): void
    {
        $xml = $this->builder->buildDps(new DpsData(
            cnpjPrestador: '11222333000181',
            municipioIbge: '3303302',
            itemListaServico: '001',
            valorServico: '1000.00',
            aliquota: '5.00',
            discriminacao: 'Consultoria internacional',
            totalTributosPercentualFederal: '0.00',
            totalTributosPercentualEstadual: '0.00',
            totalTributosPercentualMunicipal: '0.00',
            tomadorNif: 'US-TAX-12345',
            nomeTomador: 'Foreign Customer LLC',
            tomadorPaisCodigo: 'us',
            tomadorCodigoPostalExterior: '10001',
            tomadorCidadeExterior: 'New York',
            tomadorEstadoExterior: 'NY',
            tomadorLogradouro: '5th Avenue',
            tomadorNumero: '100',
            tomadorComplemento: 'Suite 10',
            tomadorBairro: 'Manhattan',
        ));

        self::assertStringContainsString('<NIF>US-TAX-12345</NIF>', $xml);
        self::assertStringContainsString('<cPais>US</cPais>', $xml);
        self::assertStringContainsString('<cEndPost>10001</cEndPost>', $xml);
        self::assertStringContainsString('<xCidade>New York</xCidade>', $xml);
        self::assertStringContainsString('<xEstProvReg>NY</xEstProvReg>', $xml);

        $normalized = str_replace(["\n", '  '], '', $xml);
        self::assertMatchesRegularExpression(
            '/<end><endExt>.*<\/endExt><xLgr>5th Avenue<\/xLgr><nro>100<\/nro><xCpl>Suite 10<\/xCpl><xBairro>Manhattan<\/xBairro><\/end>/',
            $normalized,
        );
    }

    public function testForeignServiceTakerCanUseReasonForMissingNif(): void
    {
        $xml = $this->builder->buildDps(new DpsData(
            cnpjPrestador: '11222333000181',
            municipioIbge: '3303302',
            itemListaServico: '001',
            valorServico: '1000.00',
            aliquota: '5.00',
            discriminacao: 'Consultoria internacional',
            totalTributosPercentualFederal: '0.00',
            totalTributosPercentualEstadual: '0.00',
            totalTributosPercentualMunicipal: '0.00',
            tomadorCodigoNaoNif: 2,
            nomeTomador: 'Foreign Customer Without NIF',
        ));

        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml));

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');

        self::assertSame('2', $xpath->evaluate('string(//n:toma/n:cNaoNIF)'));
        self::assertSame(0, $xpath->query('//n:toma/n:CNPJ')?->length);
        self::assertSame(0, $xpath->query('//n:toma/n:CPF')?->length);
        self::assertSame(0, $xpath->query('//n:toma/n:NIF')?->length);
    }

    public function testForeignAddressRejectsPartialConfiguration(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Incomplete foreign service taker address');

        $this->builder->buildDps(new DpsData(
            cnpjPrestador: '11222333000181',
            municipioIbge: '3303302',
            itemListaServico: '001',
            valorServico: '1000.00',
            aliquota: '5.00',
            discriminacao: 'Consultoria internacional',
            tomadorNif: 'NIF-123',
            nomeTomador: 'Foreign Customer',
            tomadorPaisCodigo: 'US',
            tomadorCidadeExterior: 'New York',
        ));
    }

    public function testForeignServiceTakerRejectsInvalidNoNifReason(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cNaoNIF must be 0, 1 or 2');

        $this->builder->buildDps(new DpsData(
            cnpjPrestador: '11222333000181',
            municipioIbge: '3303302',
            itemListaServico: '001',
            valorServico: '1000.00',
            aliquota: '5.00',
            discriminacao: 'Consultoria internacional',
            tomadorCodigoNaoNif: 3,
            nomeTomador: 'Foreign Customer',
        ));
    }

    public function testIdentifiedServiceTakerRequiresName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Service taker name is required');

        $this->builder->buildDps(new DpsData(
            cnpjPrestador: '11222333000181',
            municipioIbge: '3303302',
            itemListaServico: '001',
            valorServico: '1000.00',
            aliquota: '5.00',
            discriminacao: 'Consultoria',
            documentoTomador: '12345678000195',
        ));
    }

    public function testIssqnExportCanEmitForeignResultCountry(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            tributacaoIssqn: 3,
            issqnPaisResultado: 'us',
        ));

        self::assertStringContainsString('<tribISSQN>3</tribISSQN>', $xml);
        self::assertStringContainsString('<cPaisResult>US</cPaisResult>', $xml);
    }

    public function testIssqnResultCountryIsRejectedOutsideExport(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only be informed for service export');

        $this->builder->buildDps($this->makeDps(
            tributacaoIssqn: 1,
            issqnPaisResultado: 'US',
        ));
    }

    public function testIssqnImmunityRequiresAndEmitsImmunityType(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            tributacaoIssqn: 2,
            issqnTipoImunidade: 3,
        ));

        self::assertStringContainsString('<tribISSQN>2</tribISSQN>', $xml);
        self::assertStringContainsString('<tpImunidade>3</tpImunidade>', $xml);
    }

    public function testIssqnImmunityWithoutTypeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('immunity type is required');

        $this->builder->buildDps($this->makeDps(tributacaoIssqn: 2));
    }

    public function testIssqnSuspendedEnforceabilityEmitsOfficialGroup(): void
    {
        $process = str_repeat('1', 30);
        $xml = $this->builder->buildDps($this->makeDps(
            tributacaoIssqn: 1,
            issqnTipoSuspensao: 1,
            issqnNumeroProcessoSuspensao: $process,
        ));

        self::assertStringContainsString(
            '<exigSusp><tpSusp>1</tpSusp><nProcesso>' . $process . '</nProcesso></exigSusp>',
            str_replace(["\n", '  '], '', $xml),
        );
    }

    public function testIssqnSuspensionIsRejectedForNonTaxableOperation(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only allowed for taxable operations');

        $this->builder->buildDps($this->makeDps(
            tributacaoIssqn: 3,
            issqnTipoSuspensao: 1,
            issqnNumeroProcessoSuspensao: str_repeat('1', 30),
        ));
    }

    public function testIssqnSuspensionRequiresThirtyDigitProceedingNumber(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exactly 30 digits');

        $this->builder->buildDps($this->makeDps(
            issqnTipoSuspensao: 2,
            issqnNumeroProcessoSuspensao: '123',
        ));
    }

    // -------------------------------------------------------------------------

    public function testBuildDpsEmitsPercentageDeductionBeforeTaxGroup(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            deducaoReducao: new DeductionReductionData(percentual: '12.50'),
        ));

        $compactXml = preg_replace('/>\s+</', '><', $xml) ?? $xml;

        self::assertMatchesRegularExpression(
            '/<vServPrest>.*<\/vServPrest><vDedRed><pDR>12\.50<\/pDR><\/vDedRed><trib>/s',
            $compactXml,
        );
    }

    public function testBuildDpsEmitsValueDeductionBeforeTaxGroup(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            deducaoReducao: new DeductionReductionData(valor: '125.00'),
        ));

        $compactXml = preg_replace('/>\s+</', '><', $xml) ?? $xml;

        self::assertStringContainsString('<vDedRed><vDR>125.00</vDR></vDedRed>', $compactXml);
    }

    public function testBuildDpsRejectsAmbiguousStandardDeduction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exactly one');

        $this->builder->buildDps($this->makeDps(
            deducaoReducao: new DeductionReductionData(percentual: '10.00', valor: '100.00'),
        ));
    }

    public function testBuildDpsEmitsMunicipalBenefitBeforeRetention(): void
    {
        $xml = $this->builder->buildDps($this->makeDps(
            beneficioMunicipal: new MunicipalBenefitData(
                identificador: '33033020400001',
                percentualReducaoBaseCalculo: '20.00',
            ),
        ));

        $compactXml = preg_replace('/>\s+</', '><', $xml) ?? $xml;

        self::assertMatchesRegularExpression(
            '/<BM><nBM>33033020400001<\/nBM><pRedBCBM>20\.00<\/pRedBCBM><\/BM><tpRetISSQN>/',
            $compactXml,
        );
    }

    public function testBuildDpsRejectsAmbiguousMunicipalBenefitReduction(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('not both');

        $this->builder->buildDps($this->makeDps(
            beneficioMunicipal: new MunicipalBenefitData(
                identificador: '33033020400001',
                valorReducaoBaseCalculo: '100.00',
                percentualReducaoBaseCalculo: '20.00',
            ),
        ));
    }

    public function testBuildDpsRejectsInvalidMunicipalBenefitIdentifier(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('14 digits');

        $this->builder->buildDps($this->makeDps(
            beneficioMunicipal: new MunicipalBenefitData(identificador: '3303302'),
        ));
    }

    public function testBuildDpsEmitsDocumentBackedDeductionWithSupplier(): void
    {
        $document = new DeductionDocumentData(
            reference: DeductionDocumentReferenceData::document('DOC-2026-001'),
            type: 99,
            issuedAt: '2026-09-30',
            deductibleValue: '500.00',
            deductionValue: '125.00',
            otherDescription: 'Despesa comprovada',
            supplier: new DeductionSupplierData(
                identityType: 'cnpj',
                identity: '11222333000181',
                name: 'Fornecedor Exemplo',
            ),
        );

        $xml = $this->builder->buildDps($this->makeDps(
            deducaoReducao: new DeductionReductionData(documentos: [$document]),
        ));
        $compactXml = preg_replace('/>\s+</', '><', $xml) ?? $xml;

        self::assertStringContainsString(
            '<documentos><docDedRed><nDoc>DOC-2026-001</nDoc><tpDedRed>99</tpDedRed>'
            . '<xDescOutDed>Despesa comprovada</xDescOutDed><dtEmiDoc>2026-09-30</dtEmiDoc>'
            . '<vDedutivelRedutivel>500.00</vDedutivelRedutivel>'
            . '<vDeducaoReducao>125.00</vDeducaoReducao><fornec>'
            . '<CNPJ>11222333000181</CNPJ><xNome>Fornecedor Exemplo</xNome></fornec>'
            . '</docDedRed></documentos>',
            $compactXml,
        );
    }

    public function testBuildDpsRejectsAppliedDeductionAboveDocumentValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot exceed');

        $this->builder->buildDps($this->makeDps(
            deducaoReducao: new DeductionReductionData(documentos: [
                new DeductionDocumentData(
                    reference: DeductionDocumentReferenceData::fiscalDocument('NF-123'),
                    type: 2,
                    issuedAt: '2026-09-30',
                    deductibleValue: '100.00',
                    deductionValue: '101.00',
                ),
            ]),
        ));
    }

    public function testBuildDpsRejectsOtherDeductionWithoutDescription(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires a description');

        $this->builder->buildDps($this->makeDps(
            deducaoReducao: new DeductionReductionData(documentos: [
                new DeductionDocumentData(
                    reference: DeductionDocumentReferenceData::document('DOC-1'),
                    type: 99,
                    issuedAt: '2026-09-30',
                    deductibleValue: '100.00',
                    deductionValue: '50.00',
                ),
            ]),
        ));
    }

    private function makeDps(
        string $cnpjPrestador = '11222333000181',
        string $municipioIbge = '3303302',
        string $itemListaServico = '0107',
        string $codigoTributacaoNacional = '000000',
        string $valorServico = '1000.00',
        string $aliquota = '5.00',
        string $discriminacao = 'Consultoria em TI',
        string $prestadorTelefone = '',
        string $prestadorEmail = '',
        string $prestadorInscricaoMunicipal = '',
        string $serie = '00001',
        string $numeroDps = '1',
        bool $issRetido = false,
        string $documentoTomador = '',
        string $nomeTomador = '',
        string $tomadorCodigoMunicipio = '',
        string $tomadorCep = '',
        string $tomadorLogradouro = '',
        string $tomadorNumero = '',
        string $tomadorComplemento = '',
        string $tomadorBairro = '',
        string $tomadorInscricaoMunicipal = '',
        string $tomadorTelefone = '',
        string $tomadorEmail = '',
        int $regimeEspecialTributacao = 0,
        int $tributacaoIssqn = 1,
        string $issqnPaisResultado = '',
        ?int $issqnTipoImunidade = null,
        ?int $issqnTipoSuspensao = null,
        string $issqnNumeroProcessoSuspensao = '',
        int $tipoRetencaoIss = 1,
        int $opcaoSimplesNacional = 1,
        ?int $regimeApuracaoSimplesNacional = null,
        int $tipoAmbiente = 2,
        int $indicadorTributacao = 0,
        string $totalTributosPercentualFederal = '0.00',
        string $totalTributosPercentualEstadual = '0.00',
        string $totalTributosPercentualMunicipal = '0.00',
        string $federalPiscofinsSituacaoTributaria = '',
        string $federalPiscofinsTipoRetencao = '',
        string $federalPiscofinsBaseCalculo = '',
        string $federalPiscofinsAliquotaPis = '',
        string $federalPiscofinsValorPis = '',
        string $federalPiscofinsAliquotaCofins = '',
        string $federalPiscofinsValorCofins = '',
        string $federalValorIrrf = '',
        string $federalValorCsll = '',
        string $federalValorCp = '',
        ?int $ibsCbsFinalidade = null,
        ?int $ibsCbsIndFinal = null,
        string $ibsCbsCodigoIndicadorOperacao = '',
        ?int $ibsCbsIndDest = null,
        string $ibsCbsCst = '',
        string $ibsCbsClassificacaoTributaria = '',
        ?string $codigoTributacaoMunicipal = null,
        string $codigoNbs = '',
        ?SubstitutionData $substituicao = null,
        ?DeductionReductionData $deducaoReducao = null,
        ?MunicipalBenefitData $beneficioMunicipal = null,
    ): DpsData {
        return new DpsData(
            cnpjPrestador:            $cnpjPrestador,
            municipioIbge:            $municipioIbge,
            itemListaServico:         $itemListaServico,
            valorServico:             $valorServico,
            aliquota:                 $aliquota,
            discriminacao:            $discriminacao,
            prestadorTelefone:         $prestadorTelefone,
            prestadorEmail:            $prestadorEmail,
            prestadorInscricaoMunicipal: $prestadorInscricaoMunicipal,
            serie:                    $serie,
            numeroDps:                $numeroDps,
            codigoTributacaoNacional: $codigoTributacaoNacional,
            documentoTomador:         $documentoTomador,
            nomeTomador:              $nomeTomador,
            tomadorCodigoMunicipio:   $tomadorCodigoMunicipio,
            tomadorCep:               $tomadorCep,
            tomadorLogradouro:        $tomadorLogradouro,
            tomadorNumero:            $tomadorNumero,
            tomadorComplemento:       $tomadorComplemento,
            tomadorBairro:            $tomadorBairro,
            tomadorInscricaoMunicipal: $tomadorInscricaoMunicipal,
            tomadorTelefone:          $tomadorTelefone,
            tomadorEmail:             $tomadorEmail,
            regimeEspecialTributacao: $regimeEspecialTributacao,
            tributacaoIssqn:          $tributacaoIssqn,
            issqnPaisResultado:        $issqnPaisResultado,
            issqnTipoImunidade:        $issqnTipoImunidade,
            issqnTipoSuspensao:        $issqnTipoSuspensao,
            issqnNumeroProcessoSuspensao: $issqnNumeroProcessoSuspensao,
            tipoRetencaoIss:          $tipoRetencaoIss,
            issRetido:                $issRetido,
            opcaoSimplesNacional:     $opcaoSimplesNacional,
            regimeApuracaoSimplesNacional: $regimeApuracaoSimplesNacional,
            tipoAmbiente:              $tipoAmbiente,
            indicadorTributacao:      $indicadorTributacao,
            totalTributosPercentualFederal: $totalTributosPercentualFederal,
            totalTributosPercentualEstadual: $totalTributosPercentualEstadual,
            totalTributosPercentualMunicipal: $totalTributosPercentualMunicipal,
            federalPiscofinsSituacaoTributaria: $federalPiscofinsSituacaoTributaria,
            federalPiscofinsTipoRetencao: $federalPiscofinsTipoRetencao,
            federalPiscofinsBaseCalculo: $federalPiscofinsBaseCalculo,
            federalPiscofinsAliquotaPis: $federalPiscofinsAliquotaPis,
            federalPiscofinsValorPis: $federalPiscofinsValorPis,
            federalPiscofinsAliquotaCofins: $federalPiscofinsAliquotaCofins,
            federalPiscofinsValorCofins: $federalPiscofinsValorCofins,
            federalValorIrrf: $federalValorIrrf,
            federalValorCsll: $federalValorCsll,
            federalValorCp: $federalValorCp,
            ibsCbsFinalidade: $ibsCbsFinalidade,
            ibsCbsIndFinal: $ibsCbsIndFinal,
            ibsCbsCodigoIndicadorOperacao: $ibsCbsCodigoIndicadorOperacao,
            ibsCbsIndDest: $ibsCbsIndDest,
            ibsCbsCst: $ibsCbsCst,
            ibsCbsClassificacaoTributaria: $ibsCbsClassificacaoTributaria,
            codigoTributacaoMunicipal: $codigoTributacaoMunicipal,
            codigoNbs: $codigoNbs,
            substituicao: $substituicao,
            deducaoReducao: $deducaoReducao,
            beneficioMunicipal: $beneficioMunicipal,
        );
    }
}
