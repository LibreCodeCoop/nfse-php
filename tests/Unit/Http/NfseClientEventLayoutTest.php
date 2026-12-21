<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Tests\Unit\Http;

use LibreCodeCoop\NfsePHP\Config\CertConfig;
use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;
use LibreCodeCoop\NfsePHP\Contracts\XmlSignerInterface;
use LibreCodeCoop\NfsePHP\Dto\HttpResponseData;
use LibreCodeCoop\NfsePHP\Http\NfseClient;
use LibreCodeCoop\NfsePHP\SecretStore\NoOpSecretStore;
use LibreCodeCoop\NfsePHP\Tests\Support\FakeHttpTransport;
use LibreCodeCoop\NfsePHP\Tests\TestCase;
use LibreCodeCoop\NfsePHP\Tests\Unit\Support\AccessKeyTest;
use LibreCodeCoop\NfsePHP\Xml\EventSchemaValidator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Event-registration layout and response contract per SEFIN schema release.
 */
final class NfseClientEventLayoutTest extends TestCase
{
    /**
     * @return array<string, array{bool, ?string, string, string}>
     */
    public static function environments(): array
    {
        return [
            'production 1.01' => [false, null, '1.01', '1'],
            'restricted default 1.02' => [true, null, '1.02', '2'],
            'restricted pinned to 2026-10-20 bundle' => [
                true, EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261020, '1.01', '2',
            ],
        ];
    }

    #[DataProvider('environments')]
    public function testCancellationEventFollowsTheEnvironmentLayoutAndValidates(
        bool $sandbox,
        ?string $release,
        string $expectedVersion,
        string $expectedTpAmb,
    ): void {
        $environment = new EnvironmentConfig(
            sandboxMode: $sandbox,
            baseUrl: 'https://stub.invalid/SefinNacional',
            dpsSchemaRelease: $release,
        );
        $key = $environment->dpsSchemaRelease === EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208
            ? AccessKeyTest::ALPHANUMERIC_KEY
            : AccessKeyTest::NUMERIC_KEY;
        $transport = new FakeHttpTransport($this->registeredEventResponse($key));

        self::assertTrue($this->client($environment, $transport)->cancelWithReason(
            $key,
            '1',
            'Erro de emissao confirmado & corrigido',
        ));

        $xml = $this->sentEventXml($transport);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml, LIBXML_NONET));
        self::assertSame($expectedVersion, $document->documentElement?->getAttribute('versao'));
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        self::assertSame($expectedTpAmb, $xpath->evaluate('string(//n:tpAmb)'));
        self::assertSame('nfse-php', $xpath->evaluate('string(//n:verAplic)'));
        self::assertSame('PRE' . $key . '101101', $xpath->evaluate('string(//n:infPedReg/@Id)'));
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}-0[23]:00$/',
            $xpath->evaluate('string(//n:dhEvento)'),
        );
        self::assertSame('Erro de emissao confirmado & corrigido', $xpath->evaluate('string(//n:xMotivo)'));

        $validator = new EventSchemaValidator(schemaRelease: $environment->dpsSchemaRelease);
        self::assertSame([], $validator->validate($xml));
    }

    public function testApplicationVersionIsConfigurable(): void
    {
        $transport = new FakeHttpTransport($this->registeredEventResponse(AccessKeyTest::NUMERIC_KEY));
        $client = $this->client(
            new EnvironmentConfig(sandboxMode: true, baseUrl: 'https://stub.invalid/SefinNacional'),
            $transport,
            'LibreFinance 2.1',
        );

        $client->cancel(AccessKeyTest::NUMERIC_KEY, 'Cancelamento a pedido do tomador');

        self::assertStringContainsString('<verAplic>LibreFinance 2.1</verAplic>', $this->sentEventXml($transport));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function applicationVersionsOutsideTsString(): array
    {
        return [
            'em dash' => ["app\u{2014}1"],
            'line feed' => ["app\n1"],
            'trailing space' => ['app 1 '],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('applicationVersionsOutsideTsString')]
    public function testRejectsApplicationVersionOutsideTheTsStringCharacters(string $version): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('verAplic');

        $this->client(new EnvironmentConfig(sandboxMode: true), new FakeHttpTransport(), $version);
    }

    public function testAcceptsLatin1ApplicationVersion(): void
    {
        $transport = new FakeHttpTransport($this->registeredEventResponse(AccessKeyTest::NUMERIC_KEY));
        $client = $this->client(
            new EnvironmentConfig(sandboxMode: true, baseUrl: 'https://stub.invalid/SefinNacional'),
            $transport,
            'Coop é1',
        );

        $client->cancel(AccessKeyTest::NUMERIC_KEY, 'Cancelamento a pedido do tomador');

        self::assertStringContainsString('<verAplic>Coop é1</verAplic>', $this->sentEventXml($transport));
    }

    public function testRejectsApplicationVersionOutsideTheXsdLength(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('verAplic');

        $this->client(
            new EnvironmentConfig(sandboxMode: true),
            new FakeHttpTransport(),
            str_repeat('v', 21),
        );
    }

    public function testRegistrationExposesTheEventXmlOfTheOfficial201Answer(): void
    {
        $key = AccessKeyTest::ALPHANUMERIC_KEY;
        $transport = new FakeHttpTransport($this->registeredEventResponse($key));
        $client = $this->client(
            new EnvironmentConfig(sandboxMode: true, baseUrl: 'https://stub.invalid/SefinNacional'),
            $transport,
        );

        $result = $client->registerEventXml($key, $this->minimalEventRequest($key));

        self::assertTrue($result->accepted);
        self::assertSame(201, $result->httpStatus);
        self::assertSame($this->registeredEventXml($key), $result->eventXml);
        self::assertSame('2', $result->tipoAmbiente);
        self::assertSame('SefinNac_Pre_1.8.0', $result->versaoAplicativo);
        self::assertSame('2026-12-21T10:00:00-03:00', $result->dataHoraProcessamento);
        self::assertSame(
            'https://stub.invalid/SefinNacional/nfse/' . $key . '/eventos',
            $transport->requests[0]->url,
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function undecodableEventXml(): array
    {
        return [
            'not base64' => ['%%%'],
            'not gzip' => [base64_encode('plain text')],
            'decompresses beyond the bound' => [base64_encode((string) gzencode(str_repeat('a', 2_000_001)))],
        ];
    }

    #[DataProvider('undecodableEventXml')]
    public function testUndecodableEventXmlDoesNotTurnAnAcceptedEventIntoAFailure(string $encoded): void
    {
        $key = AccessKeyTest::NUMERIC_KEY;
        $transport = new FakeHttpTransport(new HttpResponseData(201, json_encode([
            'tipoAmbiente' => 2,
            'eventoXmlGZipB64' => $encoded,
        ], JSON_THROW_ON_ERROR)));

        $result = $this->client(
            new EnvironmentConfig(sandboxMode: true, baseUrl: 'https://stub.invalid/SefinNacional'),
            $transport,
        )->registerEventXml($key, $this->minimalEventRequest($key));

        self::assertTrue($result->accepted);
        self::assertNull($result->eventXml);
    }

    public function testExplicitUnsuccessfulAnswerIsNotAccepted(): void
    {
        $key = AccessKeyTest::NUMERIC_KEY;
        $transport = new FakeHttpTransport(new HttpResponseData(200, '{"sucesso":false}'));

        $result = $this->client(
            new EnvironmentConfig(sandboxMode: true, baseUrl: 'https://stub.invalid/SefinNacional'),
            $transport,
        )->registerEventXml($key, $this->minimalEventRequest($key));

        self::assertFalse($result->accepted);
        self::assertNull($result->eventXml);
    }

    private function client(
        EnvironmentConfig $environment,
        FakeHttpTransport $transport,
        ?string $applicationVersion = null,
    ): NfseClient {
        $signer = new class () implements XmlSignerInterface {
            public function sign(string $xml, string $cnpj): string
            {
                return $xml;
            }
        };
        $arguments = [
            'environment' => $environment,
            'cert' => new CertConfig(
                cnpj: '11222333000181',
                pfxPath: '/not-used.pfx',
                vaultPath: 'secret/test',
            ),
            'secretStore' => new NoOpSecretStore(),
            'signer' => $signer,
            'transport' => $transport,
        ];
        if ($applicationVersion !== null) {
            $arguments['versaoAplicativo'] = $applicationVersion;
        }

        return new NfseClient(...$arguments);
    }

    private function sentEventXml(FakeHttpTransport $transport): string
    {
        self::assertCount(1, $transport->requests);
        $payload = json_decode((string) $transport->requests[0]->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $compressed = base64_decode((string) $payload['pedidoRegistroEventoXmlGZipB64'], true);
        self::assertIsString($compressed);
        $xml = gzdecode($compressed);
        self::assertIsString($xml);

        return $xml;
    }

    private function registeredEventResponse(string $key): HttpResponseData
    {
        // Shape of the SEFIN production-restricted 1.8.0 answer: no "sucesso".
        return new HttpResponseData(201, json_encode([
            'tipoAmbiente' => 2,
            'versaoAplicativo' => 'SefinNac_Pre_1.8.0',
            'dataHoraProcessamento' => '2026-12-21T10:00:00-03:00',
            'eventoXmlGZipB64' => base64_encode((string) gzencode($this->registeredEventXml($key))),
        ], JSON_THROW_ON_ERROR));
    }

    private function registeredEventXml(string $key): string
    {
        return '<evento xmlns="http://www.sped.fazenda.gov.br/nfse" versao="1.02">'
            . '<infEvento Id="EVT' . $key . '1011010001"><nSeqEvento>1</nSeqEvento>'
            . '<pedRegEvento versao="1.02"><infPedReg><chNFSe>' . $key . '</chNFSe>'
            . '<e101101><xDesc>Cancelamento de NFS-e</xDesc></e101101>'
            . '</infPedReg></pedRegEvento></infEvento></evento>';
    }

    private function minimalEventRequest(string $key): string
    {
        return '<pedRegEvento><infPedReg><chNFSe>' . $key . '</chNFSe>'
            . '<e101101><xDesc>Cancelamento de NFS-e</xDesc></e101101></infPedReg></pedRegEvento>';
    }
}
