<!--
SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# SEFIN event endpoint contract

The contributor manual currently documents these event endpoints:

| Operation | Endpoint | nfse-php status |
| --- | --- | --- |
| Register signed event | `POST /nfse/{chaveAcesso}/eventos` | Supported by `EventRegistrationInterface::registerEventXml()`; cancellation uses this primitive. |
| List all events | `GET /nfse/{chaveAcesso}/eventos` | Not enabled by default. |
| List events by type | `GET /nfse/{chaveAcesso}/eventos/{tipoEvento}` | Not enabled by default. |
| Query one event | `GET /nfse/{chaveAcesso}/eventos/{tipoEvento}/{numSeqEvento}` | Supported by `EventLookupInterface::queryEvent()`. |

Source: Sistema Nacional NFS-e, current production contributor API manual.

The production/restricted Swagger snapshot reviewed during implementation exposed the POST
operation and the fully-qualified GET query, but did not expose the base or type-only GET
operations. Because mutating or querying a fiscal API from an undocumented executable
contract is an interoperability risk, nfse-php intentionally does not guess those two routes.

When an authoritative executable contract exposes them, they can be added without changing
the existing SEFIN/ADN separation.

## Event XML

Event registration uses the official `pedRegEvento` and `tiposEventos` schemas of the
schema release selected by `EnvironmentConfig::$dpsSchemaRelease`, the same setting that
selects the DPS layout:

| Schema release | `pedRegEvento@versao` | Vendored XSD |
| --- | --- | --- |
| `20260209` (production default) | `1.01` | `references/schemas/nfse/1.01/` |
| `20261020` (restricted, pinned) | `1.01` | `references/schemas/nfse/1.01-20261020/` |
| `20261208` (restricted default) | `1.02` | `references/schemas/nfse/1.02-20261208/` |

Production-restricted SEFIN rejects a `1.01` event with E1235 once `1.02` is active there.
`EventXmlBuilder` produces the cancellation (e101101) request and `EventSchemaValidator`
(with `schemaRelease`) validates it locally; schema validation never downloads external
resources.

`verAplic` of event requests comes from the `versaoAplicativo` argument of `NfseClient`
(default `nfse-php`, 1-20 characters, XSD `TSVerAplic`). The DPS keeps its own
`DpsData::$versaoAplicativo`.

Access keys (`TSChaveNFSe`) are 50 characters; layout `1.02` admits uppercase letters in the
CNPJ and code segments. `Support\AccessKey` holds the per-release patterns and accepts any
supported layout when no release is given.

## Registration response

SEFIN answers a registered event with HTTP 201 and a JSON body with `tipoAmbiente`,
`versaoAplicativo`, `dataHoraProcessamento` and `eventoXmlGZipB64` (GZip + Base64 of the
registered `evento` XML); there is no `sucesso` field. `EventRegistrationData` exposes those
fields and the decoded `eventXml` (bounded to 2 MB). A missing or undecodable copy leaves
`eventXml` null without turning the accepted registration into a failure; recover the
event with `queryEvent()` if it is needed.
