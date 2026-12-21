<?php

// SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace LibreCodeCoop\NfsePHP\Dto;

final readonly class EventRegistrationData
{
    /**
     * @param array<string, mixed> $response Decoded SEFIN JSON body.
     * @param string|null $eventXml Registered event XML (root "evento"), decoded
     *     from the eventoXmlGZipB64 field of the HTTP 201 answer; null when the
     *     gateway did not return it or it could not be decoded within bounds.
     */
    public function __construct(
        public bool $accepted,
        public int $httpStatus,
        public array $response,
        public ?string $eventXml = null,
        public ?string $tipoAmbiente = null,
        public ?string $versaoAplicativo = null,
        public ?string $dataHoraProcessamento = null,
    ) {
    }
}
