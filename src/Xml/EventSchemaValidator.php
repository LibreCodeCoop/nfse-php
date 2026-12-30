<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Xml;

use LibreCodeCoop\NfsePHP\Config\EnvironmentConfig;

/**
 * Validates SEFIN event-registration XML against the vendored NFS-e schema.
 */
final class EventSchemaValidator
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
        if (!in_array($this->schemaVersion, self::SUPPORTED_SCHEMA_VERSIONS, true)) {
            throw new \InvalidArgumentException(
                'Unsupported NFS-e event schema version: ' . $this->schemaVersion
                . '. Supported versions: ' . implode(', ', self::SUPPORTED_SCHEMA_VERSIONS),
            );
        }
        // Each release ships exactly one event layout version; the default
        // 1.01 argument means "the version of the selected release".
        $expected = self::versionForRelease($this->schemaRelease);
        if ($this->schemaVersion !== self::SCHEMA_VERSION && $this->schemaVersion !== $expected) {
            throw new \InvalidArgumentException('NFS-e event schema version does not match the selected release.');
        }
        $this->effectiveVersion = $expected;
    }

    /**
     * pedRegEvento layout version shipped by a SEFIN schema release.
     */
    public static function versionForRelease(string $schemaRelease): string
    {
        return match ($schemaRelease) {
            EnvironmentConfig::SCHEMA_RELEASE_PRODUCTION_20260209,
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261020 => self::SCHEMA_VERSION,
            EnvironmentConfig::SCHEMA_RELEASE_RESTRICTED_20261208 => self::SCHEMA_VERSION_1_02,
            default => throw new \InvalidArgumentException('Unsupported NFS-e schema release.'),
        };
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
                return $this->collectErrors();
            }

            if ($document->schemaValidate($this->resolvedSchemaPath())) {
                return [];
            }

            return $this->collectErrors();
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
                . '/pedRegEvento_v'
                . $this->effectiveVersion
                . '.xsd';
    }

    /**
     * @return list<string>
     */
    private function collectErrors(): array
    {
        $errors = [];

        foreach (libxml_get_errors() as $error) {
            $message = trim($error->message);

            if ($error->line > 0) {
                $message .= ' (line ' . $error->line . ')';
            }

            $errors[] = $message;
        }

        return $errors;
    }
}
