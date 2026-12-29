<!--
SPDX-FileCopyrightText: 2026 LibreCode Coop and contributors
SPDX-License-Identifier: AGPL-3.0-or-later
-->

# Capability matrix

Matrix version 1, app 0.1.0, documentation read on 2026-12-29.
"Tested" means with synthetic records only; nothing was homologated yet.

| Mercado Pago product | What it offers | This app | Prerequisites | Evidence |
| --- | --- | --- | --- | --- |
| Orders API, Pix | QR code, payment link, status | supported, tested | Access Token, registered Pix key | [Pix](https://www.mercadopago.com.br/developers/en/docs/checkout-api-orders/payment-integration/websites/pix) |
| Orders API, boleto | typeable line, status | supported, tested | Access Token, payer's address | [Boleto](https://www.mercadopago.com.br/developers/en/docs/checkout-api-orders/payment-integration/websites/boleto) |
| Orders API, search, read and cancel | lookup by external reference, cancel of an open order | supported, tested | Access Token | [Search](https://www.mercadopago.com.br/developers/en/reference/online-payments/checkout-api/search-order/get), [Cancel](https://www.mercadopago.com.br/developers/en/reference/online-payments/checkout-api/cancel-order/post) |
| Releases report | movements of the available balance, up to 60 days per report | supported, tested | Access Token, report columns | [Report](https://www.mercadopago.com.br/developers/en/reference/releases-report/create-report/post), [Fields](https://www.mercadopago.com.br/developers/en/docs/checkout-api-orders/resources/reports/released-money/report-fields) |
| Webhooks, `order` event | signed notification | supported, tested | secret signature | [Notifications](https://www.mercadopago.com.br/developers/en/docs/checkout-api-orders/notifications) |
| Refunds | total or partial, up to 180 days | not supported | | [Refunds](https://www.mercadopago.com.br/developers/en/docs/checkout-api-orders/payment-management/refunds-cancellations) |
| Received Pix list | none in the BACEN format | unavailable | | no such endpoint in the [API reference](https://www.mercadopago.com.br/developers/en/reference/llms.txt) |
| Account balance | none | unavailable | | the report documentation says its balance is not proof of the account's |
| Payouts | Pix and bank transfers | not supported | signed requests in production | [Payouts](https://www.mercadopago.com.br/developers/pt/docs/payouts/landing) |
| Cards, Checkout Pro, subscriptions, Point, QR in store | other ways to charge | not supported | | the core charges by Pix and boleto only |

## Why some are left out

- **Refunds:** the core refunds a received Pix by its end-to-end id, and Mercado
  Pago refunds an order by the order id. It needs a new core contract. Refund at
  Mercado Pago meanwhile; the refund arrives in the statement.
- **Payouts:** it moves money out and the request signature is not fully
  specified in the public documentation. It needs its own slice, with
  homologation.
- **Balance:** compare the ledger with the balance shown at Mercado Pago.

## Limits that follow from the API

- Statements reach yesterday. Asking for today would give a partial report.
- An order has no payment date. The app uses the date of its last update, which
  is the approval while nothing else happens to the order.
- A paid order that suffered a chargeback is never settled by itself: the charge
  stays open and its reading fails until a person looks at it.
- An order refunded in full before LibreFinance saw it paid reads as cancelled.
