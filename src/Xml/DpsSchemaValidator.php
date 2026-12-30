<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Xml;

use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;

/**
 * Validates DPS XML against the vendored official Sistema Nacional NFS-e schema.
 *
 * Validation is explicit and is not performed automatically during emission so
 * production callers can choose the desired performance/diagnostic trade-off.
 */
final class DpsSchemaValidator
{
    public const SCHEMA_VERSION = '1.01';
    public const SCHEMA_VERSION_1_02 = '1.02';

    /** @var list<string> */
    public const SUPPORTED_SCHEMA_VERSIONS = [
        self::SCHEMA_VERSION,
        self::SCHEMA_VERSION_1_02,
    ];

    private readonly string $effectiveVersion;

    public function __construct(
        private readonly ?string $schemaPath = null,
        private readonly string $schemaVersion = self::SCHEMA_VERSION,
        private readonly string $schemaRelease = EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209,
    ) {
        if (!in_array($this->schemaRelease, [
            EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209,
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261020,
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208,
        ], true)) {
            throw new \InvalidArgumentException('Unsupported NFS-e schema release.');
        }
        if (!in_array($this->schemaVersion, self::SUPPORTED_SCHEMA_VERSIONS, true)) {
            throw new \InvalidArgumentException(
                'Unsupported NFS-e schema version: ' . $this->schemaVersion
                . '. Supported versions: ' . implode(', ', self::SUPPORTED_SCHEMA_VERSIONS),
            );
        }
        // Each release ships exactly one DPS layout version.
        $expected = $this->schemaRelease === EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208
            ? self::SCHEMA_VERSION_1_02
            : self::SCHEMA_VERSION;
        if ($this->schemaVersion !== self::SCHEMA_VERSION && $this->schemaVersion !== $expected) {
            throw new \InvalidArgumentException('NFS-e schema version does not match the selected release.');
        }
        $this->effectiveVersion = $expected;
    }

    /**
     * @return list<string> Validation errors. An empty list means valid XML.
     */
    public function validate(string $xml): array
    {
        if ($xml === '') {
            return ['XML is empty.'];
        }

        $previousUseErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new \DOMDocument();

            if (!$document->loadXML($xml, LIBXML_NONET)) {
                return $this->collectActionableErrors();
            }

            $isValid = $document->schemaValidate($this->resolvedSchemaPath());

            if ($isValid) {
                return [];
            }

            return $this->collectActionableErrors();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousUseErrors);
        }
    }

    public function isValid(string $xml): bool
    {
        return $this->validate($xml) === [];
    }

    private function resolvedSchemaPath(): string
    {
        $suffix = match ($this->schemaRelease) {
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261020 => '-20261020',
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208 => '-20261208',
            default => '',
        };

        return $this->schemaPath
            ?? dirname(__DIR__, 2)
                . '/references/schemas/nfse/'
                . $this->effectiveVersion
                . $suffix
                . '/DPS_v'
                . $this->effectiveVersion
                . '.xsd';
    }

    /**
     * @return list<string>
     */
    private function collectActionableErrors(): array
    {
        $errors = [];

        foreach (libxml_get_errors() as $error) {
            $message = trim($error->message);

            if ($this->isKnownUpstreamSchemaIssue($message)) {
                continue;
            }

            if ($error->line > 0) {
                $message .= ' (line ' . $error->line . ')';
            }

            $errors[] = $message;
        }

        return $errors;
    }

    /**
     * The official 2026-02-09 v1.01 package uses ^ and $ in TSSerieDPS.
     * XML Schema regular expressions do not define those characters as
     * anchors, so libxml interprets them literally and rejects every normal
     * DPS series. Keep the vendored schema byte-for-byte intact and ignore
     * only this exact upstream defect while retaining all other validation.
     */
    private function isKnownUpstreamSchemaIssue(string $message): bool
    {
        return str_contains($message, "Element '{http://www.sped.fazenda.gov.br/nfse}serie'")
            && str_contains($message, "not accepted by the pattern '^0{0,4}");
    }
}
