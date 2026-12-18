# Changelog

The section of each version is the text of its GitHub Release.

## 2.2.0 — 2026-12-18

### Behaviour changes

- `Webhook::coversAmount()` compares amounts in whole cents taken from their decimal form, rounded half up: 1.005 is 101 cents (it was 100, from the binary float). Amounts must be plain decimals such as `'100'` or `'100.50'`: exponent text (`'1e2'` counted as 100), `INF` / `NAN`, negative amounts and amounts of 10^15 or more are refused now, so the check returns false. `fiat_currency` must be a string. The Node and Python SDKs follow the same rule.
- `Webhook::parsePayload()` accepts a JSON object only: a JSON array now throws `InvalidArgumentException`, like any other body that is not a webhook.
- Ids passed to `getInvoice()`, `notifyInvoice()`, `getPayout()`, `getPermanentAddress()` and `deactivatePermanentAddress()` are encoded as one path segment with `rawurlencode()` (a space is `%20`, no longer `+`). An empty id, `.` or `..` throws `InvalidArgumentException` before any request; `getInvoice('..')` used to request `GET /api/v2/`.
- An HTTP 3xx answer throws `PawPaymentsApiException` with the error code `UNEXPECTED_REDIRECT`. Redirects were never followed; the answer used to be read as a response.
- An empty base URL means the default API URL; it used to fail every request.
- A POST with an empty parameter array sends `{}`; it sent `[]`, which is no JSON object.

### New

- `Webhook::verifyRequest($rawBody, $signature, $apiKey)` returns the payload of a webhook signed with your key whose body is a JSON object. Anything else throws `WebhookVerificationException` (extends `InvalidArgumentException`); its `getHttpStatus()` is the status to answer with: 503 while the API key is empty, so the gateway retries once it is set; 400 for an empty body or a signed body that is not a JSON object; 401 for a missing or wrong signature.
- `Webhook::verifyInvoiceRequest()`: `verifyRequest()` that returns null for a deposit to a permanent address (`Webhook::isPermanentAddressDeposit($payload)`), which no order or invoice is for. `Webhook::hasSignatureFormat($signature)`: the format check of a signature header (64 hex characters). `Webhook::fiatAmount($payload)`: the webhook's `fiat_amount` read by the amount rule of `coversAmount()`, or null when it is not an amount.
- `Webhook::PAID_STATUSES` (`success`, `paid_over`) and `Webhook::settledAmount($payload)`, the amount a paid webhook settles: the larger of `initial_fiat_amount` and `fiat_amount`.
- `PawPaymentsClient::DEFAULT_BASE_URL` (`https://api.pawpayments.com`).
- `quoteInvoice()`, `refundInvoice()`, `simulateInvoice()` and `quotePayout()`: the invoice and payout quotes, the refund of a `high_risk` payment and the sandbox simulation.
- `Invoice::SUPPORTED_FIATS`, `Invoice::supportsFiat()`, the invoice `ttl` bounds `Invoice::TTL_MIN` / `TTL_MAX` / `TTL_DEFAULT`, and `Invoice::ttl($setting)`, a lifetime setting as a `ttl` the API accepts.
- `Webhook::SIGNATURE_HEADER` (`X-Paw-Signature`) and `Webhook::requestSignature()`, which reads it from `$_SERVER`.
- `Webhook::keptPartialAmount($payload)`: the partial payment a `cancelled` webhook leaves with the merchant, or null.
- `src/autoload.php` loads the SDK without Composer.

### Documentation

- `fee_bearer` of a payout: when omitted, the API's default applies, which is `client`; 2.0.1 to 2.1.1 said `merchant`.
- `x-uniq-id`: the same key with the same request returns the first answer, so retry a payout with the same key; the docs said a repeated key was refused and told to send a new one, which pays twice.

## 2.1.1 — 2026-10-11

- `Webhook::coversAmount()` compares in whole cents, so an invoice issued one cent short of the total is accepted for every amount; floating-point rounding refused it for some.

## 2.1.0 — 2026-10-10

- New `Webhook::coversAmount($payload, $currency, $total)`: whether a paid webhook settles an amount, such as an order total. It needs the same currency and an invoice issued (`initial_fiat_amount`) for at least the total, give or take a cent; a payload without `initial_fiat_amount` is refused. Whether enough arrived is the gateway's call: it sends `success` only within the underpay tolerance you configured.
- Webhook verification fails for an empty API key and for a signature header that is not exactly 64 hex characters.

## 2.0.1 — 2026-06-02

- The whole API: `getRates()`, `getBalance()`, `listLedger()`, `listInvoices()`, `notifyInvoice()`, `createPayout()`, `createPayoutBatch()`, `getPayout()`, `listPayouts()`, `listNotifications()` and `testNotification()`.
- `createPayout()` and `createPayoutBatch()` send an idempotency key (`x-uniq-id`), generated when you pass none. Payouts accept `fee_bearer` (`merchant` or `client`).
- List methods return `items` and `pagination`; array filters such as `order_ids` are sent comma-separated.

## 2.0.0-p1 — 2026-05-21

- New `listAssets()`.
- `Webhook::verify($rawBody, $signature, $payload, $apiKey)`, an alias of `Webhook::verifyRawBody()`.
- Requests send a `User-Agent` with the SDK version (`Version::SDK_VERSION`).

## 2.0.0 — 2026-05-18

- First release for the PawPayments Native V2 API: invoices, permanent deposit addresses, webhook signature verification (`Webhook::verifyRawBody()`, `Webhook::parsePayload()`), API errors as `PawPaymentsApiException`.
