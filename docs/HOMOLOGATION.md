<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Homologation checklist

This connector was written from the public documentation without access to a
Mercado Pago account. The official PHP SDK (MIT) was read to confirm field names;
no code was copied from it or from any other project. Confirm each item before
production, with the test credentials of the application where they are enough.

| Area | Assumption in the code | How to check |
| --- | --- | --- |
| Account | `GET /users/me` gives the user id that owns the token (used by the official SDK, not in the reference) | any request with the test token |
| Pix | created as `action_required`, with `qr_code` | test token and payer first name `APRO`: Mercado Pago approves the order by itself |
| Pix paid | `processed`, `paid_amount`, `last_updated_date` as the approval time, `e2e_id` with a `PIX` prefix | same order, read some minutes later |
| Pix expiration | a duration such as `P7DT0H0M0S` is accepted | same request |
| Boleto | `N/A` accepted as street number; `P<n>D` gives the due date of the invoice; a due date on a weekend moves to the next business day | test order; tests do not simulate a paid boleto |
| Company payer | `CNPJ` identification with the company name split in first and last name | test order |
| Same idempotency key | the same order or a 409, never a second order | repeat a creation |
| Search | finds a new order by `external_reference` within seconds, and lists test orders | create, then search |
| Cancel | an open Pix and an open boleto can be cancelled | test orders |
| Webhook | the signed id is `data.id` from the query string, in lower case (documentation) or as received (official SDK); both are accepted | "Simulate notification" in the panel |
| Report without configuration | the `GET` of the configuration answers 404 or an empty object | an account that never used the report |
| Report file | the search lists the file when it is ready; the period of the request comes back unchanged | first statement read. Test accounts give empty reports |
| Report fees | gross amount plus fees gives the net amount | compare a real report line |
| Report scope | withdrawals, received transfers and yields are all there | compare a full day with the statement in the Mercado Pago app |

Real charges only with the explicit approval of the account owner, one symbolic
amount at a time.
