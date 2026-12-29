<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Contributor guidance

This app is a LibreFinance bank connector built on the core kit
(`lib/Domain/Banking/Connector`, guide in the core's `docs/BANK-CONNECTORS.md`).
The core owns connections, staging, deduplication, checkpoints, charges and
reconciliation; this app only talks to Mercado Pago.

- One capability per class in `lib/Provider`; `MercadoPagoProvider::connector()` is the only place that assembles them.
- HTTP lives in `lib/Client/MercadoPagoClient.php`; mapping rules are pure static classes (`OrdersMapper`, `ReleaseReport`) with unit tests.
- Always get the client through `MercadoPagoProvider::client()`: it checks that the token belongs to the bound account.
- Fail with the core's closed codes only; never pass bank text, paths or payloads in exception messages.
- Credentials are files per connection (see README); never in app settings, logs, fixtures or CI.
- Tests use synthetic data and scripted answers (`FakeMercadoPago`); they never create a real charge.
- Webhook bodies are never read; Mercado Pago is always asked again.
- Signed DCO commits; preserve SPDX notices. Update `docs/CAPABILITIES.md` when a capability changes, and list unconfirmed behaviour in `docs/HOMOLOGATION.md`.
