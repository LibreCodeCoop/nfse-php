<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Xml;

use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;

/**
 * Builds unsigned SEFIN event-registration requests (pedRegEvento).
 *
 * The pedRegEvento "versao" follows the schema release of the environment,
 * exactly like the DPS layout: production (20260209) and the October 2026
 * restricted bundle use 1.01, the December 2026 restricted bundle uses 1.02.
 * Production-restricted SEFIN rejects a 1.01 event with E1235 since 1.02 went
 * live there.
 */
final class EventXmlBuilder
{
    public const DEFAULT_APPLICATION_VERSION = 'nfse-php';

    private const XSD_NAMESPACE = 'http://www.sped.fazenda.gov.br/nfse';

    /**
     * SEFIN refuses timestamps later than its own processing time; stamp the
     * event slightly in the past, as done for the DPS dhEmi.
     */
    private const EVENT_CLOCK_SKEW_SECONDS = 60;

    private readonly string $layoutVersion;

    public function __construct(
        private readonly string $schemaRelease = EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209,
        private readonly string $versaoAplicativo = self::DEFAULT_APPLICATION_VERSION,
    ) {
        $this->layoutVersion = EventSchemaValidator::versionForRelease($schemaRelease);
        self::assertApplicationVersion($versaoAplicativo);
    }

    public function layoutVersion(): string
    {
        return $this->layoutVersion;
    }

    /**
     * Event e101101 (cancelamento de NFS-e).
     *
     * @param int $tipoAmbiente 1 = produção, 2 = produção restrita/homologação.
     */
    public function buildCancellation(
        string $chaveAcesso,
        string $cnpjAutor,
        string $codigoMotivo,
        string $motivo,
        int $tipoAmbiente,
        ?\DateTimeImmutable $dhEvento = null,
    ): string {
        if ($tipoAmbiente !== 1 && $tipoAmbiente !== 2) {
            throw new \InvalidArgumentException('Event tpAmb must be 1 (production) or 2 (restricted).');
        }

        $doc = new \DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;

        $root = $doc->createElementNS(self::XSD_NAMESPACE, 'pedRegEvento');
        $root->setAttribute('versao', $this->layoutVersion);
        $doc->appendChild($root);

        $infPedReg = $doc->createElement('infPedReg');
        $infPedReg->setAttribute('Id', 'PRE' . $chaveAcesso . '101101');
        $root->appendChild($infPedReg);

        $this->append($doc, $infPedReg, 'tpAmb', (string) $tipoAmbiente);
        $this->append($doc, $infPedReg, 'verAplic', $this->versaoAplicativo);
        $this->append($doc, $infPedReg, 'dhEvento', $this->formatEventDateTime($dhEvento));
        $this->append($doc, $infPedReg, 'CNPJAutor', $cnpjAutor);
        $this->append($doc, $infPedReg, 'chNFSe', $chaveAcesso);

        $e101101 = $doc->createElement('e101101');
        $this->append($doc, $e101101, 'xDesc', 'Cancelamento de NFS-e');
        $this->append($doc, $e101101, 'cMotivo', $codigoMotivo);
        $this->append($doc, $e101101, 'xMotivo', $motivo);
        $infPedReg->appendChild($e101101);

        return $doc->saveXML($doc->documentElement) ?: '';
    }

    /**
     * TSVerAplic: TSString (U+0021-U+00FF at both ends, U+0020-U+00FF inside)
     * with 1 to 20 characters.
     */
    public static function assertApplicationVersion(string $versaoAplicativo): void
    {
        $length = preg_match_all('/./us', $versaoAplicativo);
        $tsString = preg_match('/^(?:[\x{21}-\x{FF}][\x{20}-\x{FF}]*[\x{21}-\x{FF}]|[\x{21}-\x{FF}])$/Du', $versaoAplicativo);
        if ($length === false || $length < 1 || $length > 20 || $tsString !== 1) {
            throw new \InvalidArgumentException(
                'Application version (verAplic) must contain between 1 and 20 characters (U+0020-U+00FF, '
                . 'no surrounding spaces).',
            );
        }
    }

    private function formatEventDateTime(?\DateTimeImmutable $dhEvento): string
    {
        $timezone = new \DateTimeZone('America/Sao_Paulo');
        $moment = $dhEvento?->setTimezone($timezone)
            ?? (new \DateTimeImmutable('now', $timezone))
                ->modify('-' . self::EVENT_CLOCK_SKEW_SECONDS . ' seconds');

        return $moment->format('Y-m-d\\TH:i:sP');
    }

    private function append(\DOMDocument $doc, \DOMElement $parent, string $name, string $value): void
    {
        $node = $doc->createElement($name);
        $node->appendChild($doc->createTextNode($value));
        $parent->appendChild($node);
    }
}
