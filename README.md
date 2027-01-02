<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# LibreFinance Mercado Pago connector

Optional Nextcloud app that connects a Mercado Pago account to LibreFinance. It
registers one provider, `mercadopago`:

| LibreFinance capability | Mercado Pago API | Notes |
| --- | --- | --- |
| Pix charge | Orders API | valid from 30 minutes to 30 days |
| Boleto charge | Orders API | due 1 to 30 days after today; needs the payer's CPF/CNPJ, e-mail and address |
| Statement lines | Releases report | up to yesterday; the fee of each payment is its own line |
| Webhook | signed notification | only makes LibreFinance read the open charges again |

It never sends money. What Mercado Pago offers and this app does not do, and
why, is in [docs/CAPABILITIES.md](docs/CAPABILITIES.md).

LibreFinance works without this app, and disabling it stops every request to
Mercado Pago while keeping the imported records.

Development preview: built from the public documentation and tested with
synthetic data only. Before production, go through
[docs/HOMOLOGATION.md](docs/HOMOLOGATION.md).

## Setup

You need LibreFinance 0.18.78 or later (the version it was tested with) and a Mercado Pago application
([Your integrations](https://www.mercadopago.com.br/developers/panel/app)). To
charge by Pix, the account must have a registered Pix key.

1. Choose a directory for the credentials, outside the web root, and name it in
   the `LIBREFINANCE_MERCADOPAGO_SECRETS_DIR` environment variable of both the
   web server and the background jobs.
2. In LibreFinance, create the bank connection with provider `mercadopago`. The
   provider account reference is the Mercado Pago user id (numbers only). A token
   of any other user is refused.
3. Write the credentials in `<that directory>/mercadopago/space-<S>/account-<A>/`,
   where `<S>` is the space id and `<A>` the bank account id. Files must belong
   to the web server user with mode `0600`; others are ignored.

   | File | Content |
   | --- | --- |
   | `access-token` | Access Token of the application |
   | `webhook-secret` | secret signature of the application's webhook (optional) |

   The token decides the environment: a test token never moves real money.
4. For statements, prepare the account's Releases report once:

   ```
   occ librefinance-mercadopago:report <space> <connection>              # check
   occ librefinance-mercadopago:report <space> <connection> --configure  # add the missing columns
   ```

   This changes the report configuration of the whole Mercado Pago account. It
   adds columns, removes the header translation and keeps the other choices.
5. For the webhook, open the application's webhook configuration at Mercado
   Pago, choose the **Order** event and set the URL
   `https://<your cloud>/index.php/apps/librefinance_mercadopago/webhook/<space>/<connection>`.
   Then save the secret signature it shows in `webhook-secret`. Without the
   webhook, LibreFinance still reads the charges on its own schedule.

An outbound proxy can be set with `LIBREFINANCE_MERCADOPAGO_PROXY` (`http://host:port`).

## Changing or removing the credential

Replace the content of `access-token`; the next request uses it. To disconnect,
deactivate the connection in LibreFinance, delete the files and revoke the token
at Mercado Pago.

## When something fails

| What LibreFinance shows | What to do |
| --- | --- |
| `*_access_rejected` | the token expired or was revoked: write a new one |
| `*_binding_mismatch` | the token is from another Mercado Pago user than the connection |
| `*_provider_unavailable` | wait, it is tried again. For statements this is also the normal answer while Mercado Pago generates the report, for some minutes |
| `sync_review_required` | run the `report` command with `--configure`. If it says `configured`, the report has a kind of row this version does not know |
| `charge_payer_invalid` | complete the contact: e-mail and, for boleto, CPF/CNPJ and address |
| `charge_rejected` | the due date is outside Mercado Pago's limits, or it refused the charge |
| `charge_unconfirmed` | the answer was lost: LibreFinance looks for the charge and never makes a second one |

## Statements and fees

The Releases report shows the net amount of each payment. When gross amount and
fees add up to it, the payment becomes two lines, for example `+269.00` and
`-43.04`: the first matches the paid invoice and the second is an expense to
classify. Otherwise the net amount is imported as one line.

A payment shows up on the day its money becomes available, which can be later
than the day the customer paid.

## Development

```
composer install
LIBREFINANCE_CORE_DIR=/path/to/librefinance composer run test:unit
```

The integration test runs in a disposable Nextcloud and needs Docker:

```
LIBREFINANCE_CORE_DIR=/path/to/librefinance LF_NEXTCLOUD_SOURCE=/path/to/nextcloud-server tests/ci/integration.sh
```
