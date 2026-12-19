<!--
SPDX-FileCopyrightText: 2026 LibreCode coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Production-restricted DPS XSD snapshot (2026-12-08, layout 1.02)

Original unmodified official XML schemas extracted from the 2026-12-08
production-restricted bundle of Sistema Nacional NFS-e, layout version 1.02
(NT009). Production-restricted SEFIN rejects `versao="1.01"` with E1235 since
this layout went live there. The original governmental XSD files retain their
CC-BY-ND-3.0 attribution. Live production stays on the February 2026 1.01 snapshot.

- Source: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita/esquemas-xsd-producao-restrita-20261208.zip
- Official ZIP not committed (sha256 1674752917cda3f7d7ba318c4550e2dd9a1c5af93009680f24f42616db4529e3); extracted XSD bytes are unchanged.
- Validation: DpsSchemaValidator with schemaRelease=20261208.

## Git blob integrity manifest

| File | Git blob SHA-1 |
| --- | --- |
| CNC_v1.00.xsd | 9d5dd60a23a8d7df082df9ac027e5fcfe0e9f806 |
| DPS_v1.02.xsd | 06ad350807c430c656c80cace412197e191158c0 |
| evento_v1.02.xsd | ea11565e21575bfc09660e692921c9f18d0003da |
| NFSe_v1.02.xsd | 1e73d3293e6dc79718cf7c6fc270a6362885f60c |
| pedRegEvento_v1.02.xsd | 40ca5f40caccaece5474e1db21bcb956ca3fee33 |
| tiposCnc_v1.02.xsd | 8b775bcbeaed4a05ee476cb124dded034a495d58 |
| tiposComplexos_v1.02.xsd | b2a41f763707610237dde5d2e6562c18e812ded8 |
| tiposEventos_v1.02.xsd | 2de5b335824d5c5a4bfe837d8e56b2f3d5a368a2 |
| tiposSimples_v1.02.xsd | 7ef18b88278af78d2c79733e65a98a923ac961de |
| xmldsig-core-schema.xsd | c4e034bf7de2a1a325b1b901bbf8bbfb2adc63df |
