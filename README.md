# PawPayments — PHP SDK

Official PHP SDK for the [PawPayments](https://pawpayments.com) Native V2 API.
Pure cURL, no framework dependencies. Requires PHP **7.4+** and the `curl` + `json` extensions.

## Install

```bash
composer require pawpayments/sdk
```

Without Composer, copy `src/` into your project and require its autoloader once:

```php
require_once __DIR__ . '/vendor/pawpayments/sdk/src/autoload.php';
```

## Quickstart

```php
use PawPayments\Sdk\PawPaymentsClient;

$paw = new PawPaymentsClient(apiKey: $_ENV['PAW_API_KEY']);

$invoice = $paw->createInvoice([
    'amount'       => 25,
    'fiat_currency'=> 'USD',
    'billing_type' => 'STATIC',
    'asset'        => 'usdt_tron',
    'description'  => 'Pro plan, 1 month',
    'notify_url'   => 'https://example.com/paw/webhook',
]);

echo $invoice['payment_url'];
```

The client talks to `PawPaymentsClient::DEFAULT_BASE_URL` (`https://api.pawpayments.com`)
unless given another base URL; an empty one means the default too.

## Methods

| Method | Description |
|--------|-------------|
| `listAssets()` | List supported assets |
| `getRates(array $params = [])` | Current exchange rates (`base`, `assets`) |
| `getBalance()` | Merchant balance summary in USD |
| `listLedger(array $params = [])` | Unified income/payout/refund feed (paginated) |
| `createInvoice(array $params)` | Create a new invoice |
| `getInvoice(string $orderId)` | Get invoice by order ID |
| `listInvoices(array $params = [])` | List invoices (paginated) |
| `notifyInvoice(string $orderId)` | Resend the merchant webhook for an invoice |
| `quoteInvoice(array $params)` | Price an invoice without creating it |
| `refundInvoice(string $orderId, array $params = [])` | Refund a `high_risk` payment (optional `refund_address`) |
| `simulateInvoice(string $orderId, array $params)` | Sandbox key only: move a sandbox invoice into a status |
| `createPayout(array $params, ?string $uniqId = null)` | Create a single payout |
| `createPayoutBatch(array $items, ?string $uniqId = null)` | Create up to 200 payouts at once |
| `quotePayout(array $params)` | Price a payout without creating it |
| `getPayout(string $payoutId)` | Get payout by ID |
| `listPayouts(array $params = [])` | List payouts (paginated) |
| `listNotifications(array $params = [])` | List webhook delivery attempts (paginated) |
| `testNotification(?string $url = null)` | Send a test webhook |
| `createPermanentAddress(array $params)` | Get-or-create a permanent deposit address |
| `getPermanentAddress(string $addressId)` | Get permanent address by ID |
| `listPermanentAddresses(array $params = [])` | List permanent addresses |
| `deactivatePermanentAddress(string $addressId)` | Deactivate a permanent address |

`createPermanentAddress` accepts `user_id` (required) plus either `family` (an address family such as `evm`, `tron` or `bitcoin`; the API reference lists them) or `asset` (e.g. `usdt_tron`), and optional `notify_url` / `metadata`.

`Invoice::SUPPORTED_FIATS` lists the `fiat_currency` values an invoice can be
created in (`Invoice::supportsFiat($code)` checks one), and `Invoice::TTL_MIN`,
`Invoice::TTL_MAX` and `Invoice::TTL_DEFAULT` the bounds of its `ttl`, in seconds.
`Invoice::ttl($setting)` turns a lifetime setting into a `ttl` the API accepts:
the default for an empty or invalid one, else the setting within the bounds.

List methods (`listInvoices`, `listPayouts`, `listLedger`, `listNotifications`)
return `['items' => [...], 'pagination' => ['page', 'per_page', 'total', 'pages']]`.

## Payouts

`createPayout` and `createPayoutBatch` send `$uniqId` as the `x-uniq-id` header,
the payout's idempotency key; one is generated when you pass none. The same key
with the same request returns the first answer again instead of paying twice.
So generate the key yourself, keep it with the payout, and after a timeout or a
network error send the request again with the **same** key: a new key is a new
payout. The same key with a different request, or while the first one is still
running, is refused with 409 `DUPLICATE`; a refused payout (400 `PAYOUT_FAILED`)
frees the key. Re-sending a batch with its key never pays an item twice. How
long a key is kept: [Authentication](https://docs.pawpayments.com/authentication#payouts-and-ip-allowlists).

Each payout (and each batch item) accepts an optional `fee_bearer`, `merchant`
or `client`: who pays the network fee. When it is omitted the API's default
applies; see [Who pays: `fee_bearer`](https://docs.pawpayments.com/payouts#who-pays-fee_bearer).
`quotePayout()` shows what a payout would cost before you create it.

```php
$payout = $paw->createPayout([
    'address'       => 'T…',
    'amount'        => 50,
    'fiat_currency' => 'USD',
    'asset'         => 'usdt_tron',
    'fee_bearer'    => 'client',
], $payoutKey); // the key stored for this payout: retry with the same one

$batch = $paw->createPayoutBatch([
    ['address' => 'T…', 'amount' => 10, 'fiat_currency' => 'USD', 'asset' => 'usdt_tron'],
    ['address' => '0x…', 'amount' => 20, 'fiat_currency' => 'USD', 'asset' => 'usdt_eth', 'fee_bearer' => 'merchant'],
], $batchKey);
```

## Webhook verification

```php
use PawPayments\Sdk\Exception\WebhookVerificationException;
use PawPayments\Sdk\Webhook;

try {
    $payload = Webhook::verifyRequest(
        file_get_contents('php://input'),
        Webhook::requestSignature(), // the X-Paw-Signature header
        $_ENV['PAW_API_KEY']
    );
} catch (WebhookVerificationException $e) {
    http_response_code($e->getHttpStatus());
    exit($e->getMessage());
}

if (in_array($payload['status'] ?? '', Webhook::PAID_STATUSES, true)
    && Webhook::coversAmount($payload, $orderCurrency, $orderTotal)) {
    $paid = Webhook::settledAmount($payload);
    // …mark the order paid
} elseif (($kept = Webhook::keptPartialAmount($payload)) !== null) {
    // …the invoice expired after a partial payment of $kept, which you keep
}
```

`Webhook::SIGNATURE_HEADER` names the signature header (`X-Paw-Signature`);
`Webhook::requestSignature()` reads it from `$_SERVER` (or the array you pass).

`verifyRequest()` returns the payload of a request signed with your key whose
body is a JSON object, and otherwise throws a `WebhookVerificationException`
with the status to answer: 503 while the API key is empty (so the gateway
retries once it is set), 400 for an empty body or a signed one that is not a
JSON object, 401 for a missing or wrong signature. The lower-level
`Webhook::verifyRawBody($rawBody, $sig, $apiKey)` (alias
`Webhook::verify($rawBody, $sig, $payload, $apiKey)`) and
`Webhook::parsePayload($rawBody)` remain available.

`Webhook::verifyInvoiceRequest()` is `verifyRequest()` for an integration that
settles its own orders or invoices: it returns null instead of the payload for a
deposit to a permanent address (`Webhook::isPermanentAddressDeposit($payload)`),
which no order is for, so answer it 200 and do nothing; refusals throw as above.
`Webhook::hasSignatureFormat($sig)` is the format check verification starts
with, for an integration that must look a key up before it can verify.

Verification always fails for an empty API key or a header that is not exactly
64 hex characters, so an unconfigured integration never accepts a webhook.

`Webhook::PAID_STATUSES` are the statuses of an invoice paid in full, `success`
and `paid_over` (the gateway's own reports call `partially_paid` paid too, since
it is credited to you; it settles no order). Before settling an order on one,
check that it pays that order:
`Webhook::coversAmount($payload, $orderCurrency, $orderTotal)` requires the
order's currency and an invoice issued (`initial_fiat_amount`) for at least the
order total, give or take a cent. Whether enough arrived is the gateway's call —
it sends `success` only within the underpay tolerance you configured — so a
slightly short `fiat_amount` still settles the order, while a webhook for some
other, cheaper invoice whose `extra` names it never does.
`Webhook::settledAmount($payload)` is then the amount to book: the larger of
`initial_fiat_amount` and `fiat_amount` (what arrived, at the rate when it was
credited, net of commission), so a `success` a little short books the order in
full and a `paid_over` books what arrived.

`Webhook::keptPartialAmount($payload)` is the partial payment a `cancelled`
webhook leaves with you: the gateway cancels a STATIC invoice that expires after
a partial payment, and you keep what was paid (`fiat_amount`, in
`fiat_currency`). It is null for every other webhook, and for a `cancelled` one
that paid nothing.

Amounts are JSON numbers or plain decimal text (`'100.00'`), compared in whole
cents rounded half up from their decimal form (1.005 is 101 cents, never the
binary 1.00499…); hex, exponents, separators, negative amounts and amounts of
10^15 or more are refused. The Node and Python SDKs follow the same rule, pinned
by shared test vectors. `Webhook::fiatAmount($payload)` reads `fiat_amount`, what
arrived, by the same rule, and is null when it is not an amount: `'1e3'` is
never 1000, nor `'12,50'` 12.

## Errors

All API errors (HTTP 4xx/5xx, network, invalid JSON) throw `PawPaymentsApiException`:

```php
use PawPayments\Sdk\Exception\PawPaymentsApiException;

try {
    $paw->createInvoice([/* ... */]);
} catch (PawPaymentsApiException $e) {
    echo $e->getErrorCode();   // e.g. "INVALID_PARAMS"
    echo $e->getHttpStatus();  // e.g. 400
    echo $e->getMessage();
}
```

## Testing

```bash
composer install
vendor/bin/phpunit --colors=always
```

`tests/WebhookTest.php` also runs the webhook vectors the Node and Python SDKs
share (`tests/webhook-vectors.json`); `tests/TransportTest.php` starts PHP's
built-in web server on a free local port.

## License

MIT
