# Caravel Pay for Blesta

- Docs: <https://caravelpay.app/docs/integrations#blesta>
- Download and checksums: <https://caravelpay.app/plugins/#blesta>
- Status: beta. It passes our tests against a stand-in of the platform and has not yet run on a production install. Tell us if anything looks off.
- Questions: [hello@caravelpay.app](mailto:hello@caravelpay.app)

A non-merchant gateway for Blesta 5: clients pay invoices by card, Apple Pay or Google Pay on the
hosted Caravel Pay checkout, and you get paid in USDC on Polygon (or in the token the buyer paid
with), minus the 2% Caravel fee. No account, dashboard or API key: paste your payout wallet and save.

| | |
|---|---|
| Blesta | 5.0 or later (non-merchant gateway, `config.json` format) |
| PHP | 7.4 or later, with `curl` and `json` |
| Currency | USD, and EUR, GBP, CAD, AUD, NZD, SEK, NOK, DKK, CHF, PLN, CZK, HUF, RON, HKD, SGD, MXN, BRL, ZAR, ILS, INR, THB, MYR, PHP, TRY, JPY and KRW (tick them under the gateway's accepted currencies; converted to US dollars at checkout) |
| Payout | Your own Polygon wallet. USDC for card payments; USDC.e or POL when the buyer paid in those. Never swapped. |

## Install

1. Unzip `caravel-pay-blesta.zip` in the Blesta root. It creates
   `components/gateways/nonmerchant/caravel_pay/`.
2. In Blesta go to **Settings › Company › Payment Gateways › Available**, find **Caravel Pay** and
   click **Install**.
3. Paste your **Payout wallet** (a Polygon address you control, starting with `0x`) and click
   **Update Settings**. Saving connects Blesta to Caravel Pay; the **Connection** line shows
   **Connected** with your merchant id.
4. Pay a small test invoice from a client account.

## Settings

| Setting | What it does |
|---|---|
| Payout wallet | Every payout goes here. Saving a new wallet connects again: new payments go to it, checkouts already started finish on the old one (the old credentials stay valid 7 days for their webhooks). |
| Reconnect on save | Gets new credentials for the same wallet once. |
| Who pays the fees | *Seller pays everything* (default): your client pays the invoice total and both fees come off what you receive. *Split: buyer pays the card fee*: the card provider adds its fee to your client's total and you pay the 2% Caravel fee. *Buyer pays everything*: the 2% Caravel fee is added to your client's total as well, so you receive the full invoice total. Clients see a line about it on the invoice and the full amount on the checkout before they pay. Card surcharges are restricted in some countries (for example on consumer cards in the EU and the UK): check your local rules first. |

The merchant id, secret and connection status are kept in the gateway's settings; Blesta stores the
secret encrypted. Staging only: set `CARAVELPAY_API_BASE` (an `https://` origin, or
`http://127.0.0.1:…`) as an environment variable or PHP constant.

## How invoices update

The payment page shows **Pay with card, Apple Pay or Google Pay**, a link to the hosted checkout for
exactly those invoices and that amount (reloading the page reuses the same checkout). Caravel Pay then
sends a signed webhook to `https://<your Blesta>/callback/gw/<company>/caravel_pay/`; the gateway
verifies it, re-reads the checkout with the signed API (`GET /v1/checkouts/{id}`) and records a
transaction (transaction id = checkout id, reference id = payout transaction hash):

| Checkout status | Blesta transaction |
|---|---|
| `paid` | **Approved**, applied to the invoices that were paid (any extra goes to the client's credit) |
| `underpaid`, `review`, `confirming` | **Pending**, not applied. The same transaction becomes Approved if the checkout is paid later. |
| `expired` | none; the invoice simply stays unpaid and the client can pay again |

When the client returns from the checkout, Blesta's "payment received" page shows Approved or Pending
from the same signed lookup. Refunds aren't available through the gateway: send them from your wallet.

Each checkout's `order_id` names the client and the invoice amounts, for example
`bl7c101x2000.102x1000-3000-1` (client 7, invoice 101 $20.00, invoice 102 $10.00, total $30.00,
attempt 1); after an expired checkout the next one ends in `-2`.

## Invoices that aren't in US dollars

Tick the currencies you invoice in under the gateway's accepted currencies. Invoices go to Caravel Pay in
their own currency; anything but US dollars is converted once, when the client opens the payment page,
and that amount is fixed for the checkout. Your client is charged in US dollars and you are paid in USDC.

- The payment page says it next to the button ("You'll be charged in US dollars: about $48.60"), and the
  checkout shows both prices before your client pays.
- The transaction is recorded in the invoice's own currency, for the invoice amounts, from the checkout's
  status. Amounts in different currencies are never compared.
- When no confirmed exchange rate is available, no button is shown and the client is asked to try again
  shortly.

## Test mode

From version 1.2.3: turn on **Test mode** to create test checkouts with no real payment. The payment page shows a test panel instead of payment options (pay in full, pay part, pay after expiry, let it expire), and the same signed webhooks arrive, marked as test. A test checkout never marks an order or invoice paid: it is noted "TEST — not paid". While test mode is on, only staff logged in to this Blesta in the same browser can pay with Caravel Pay; clients see a note. Turn it off before taking real payments. See https://caravelpay.app/docs/test-mode

## Switching from PayGate

PayGate offers no Blesta gateway, so there is nothing to migrate: install Caravel Pay and enable it.
If you used PayGate payment links for Blesta invoices, stop sending new links once Caravel Pay works;
links already sent keep working on PayGate's side.

## Troubleshooting

- **Saving shows "Connecting to Caravel Pay failed"**: the message names the reason (wallet refused,
  server can't reach `api.caravelpay.app`, too many attempts). Nothing was saved; fix it and save again.
- **Invoices stay unpaid after paying**: the webhook isn't reaching Blesta; check **Tools › Logs ›
  Gateway** for `caravel_pay` entries and that `/callback/gw/` accepts POST requests from outside.
  Webhooks are retried for 24 hours.

Support: hello@caravelpay.app with your Blesta URL and the invoice number.

## Download

- [Latest release](https://github.com/caravelpay/caravel-pay-blesta/releases/latest): `caravel-pay-blesta.zip`, with `SHA256SUMS`.
- The same file is at <https://caravelpay.app/plugins/#blesta>, and its checksum is in <https://caravelpay.app/download/SHA256SUMS>.

## Docs and support

- Guide: <https://caravelpay.app/docs/integrations#blesta>
- API reference: <https://caravelpay.app/docs/>
- Questions and bug reports: [hello@caravelpay.app](mailto:hello@caravelpay.app), or open an issue here.

## Licence

MIT. See `LICENSE`.
