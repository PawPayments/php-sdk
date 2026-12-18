<?php

namespace PawPayments\Sdk\Tests;

use PHPUnit\Framework\TestCase;
use PawPayments\Sdk\Exception\WebhookVerificationException;
use PawPayments\Sdk\Webhook;

class WebhookTest extends TestCase
{
    private string $apiKey = 'test_api_key_abc123';

    // ─── Shared vectors: the Node and Python SDKs run the same cases ────────

    /** ci/ in the monorepo, a copy next to this file in the GitHub mirror. */
    private static function vectors(): array
    {
        foreach ([__DIR__ . '/../../ci/webhook-vectors.json', __DIR__ . '/webhook-vectors.json'] as $path) {
            if (is_file($path)) {
                return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            }
        }
        throw new \RuntimeException('webhook-vectors.json not found');
    }

    private static function cases(string $section): array
    {
        $cases = [];
        foreach (self::vectors()[$section] as $case) {
            $cases[$case['name']] = [$case];
        }
        return $cases;
    }

    private static function body(array $case): string
    {
        return isset($case['body_base64']) ? (string) base64_decode($case['body_base64'], true) : $case['body'];
    }

    public static function signatureVectors(): array
    {
        return self::cases('signature');
    }

    public static function payloadVectors(): array
    {
        return self::cases('payload');
    }

    public static function coversAmountVectors(): array
    {
        return self::cases('covers_amount');
    }

    /** @dataProvider signatureVectors */
    public function testSignatureVector(array $case): void
    {
        $key = $case['key'] ?? self::vectors()['default_key'];

        $this->assertSame($case['valid'], Webhook::verifyRawBody(self::body($case), $case['signature'], $key));
    }

    /** @dataProvider payloadVectors */
    public function testPayloadVector(array $case): void
    {
        if (!$case['valid']) {
            $this->expectException(\InvalidArgumentException::class);
        }

        $this->assertIsArray(Webhook::parsePayload(self::body($case)));
    }

    /** @dataProvider coversAmountVectors */
    public function testCoversAmountVector(array $case): void
    {
        $this->assertSame($case['covers'], Webhook::coversAmount($case['payload'], $case['currency'], $case['total']));
    }

    /**
     * fiatAmount() takes for an amount exactly what coversAmount() does, for
     * every value the vectors hold (a total of 0 is covered by any amount).
     *
     * @dataProvider coversAmountVectors
     */
    public function testFiatAmountReadsTheVectorsAmountsAsCoversAmountDoes(array $case): void
    {
        $values = ['total' => $case['total']];
        if (array_key_exists('initial_fiat_amount', $case['payload'])) {
            $values['initial_fiat_amount'] = $case['payload']['initial_fiat_amount'];
        }
        foreach ($values as $value) {
            $isAmount = Webhook::coversAmount(['initial_fiat_amount' => $value, 'fiat_currency' => 'USD'], 'USD', 0);
            $this->assertSame($isAmount, Webhook::fiatAmount(['fiat_amount' => $value]) !== null, var_export($value, true));
        }
    }

    /** @dataProvider signatureVectors */
    public function testEveryValidSignatureVectorHasTheSignatureFormat(array $case): void
    {
        if (!$case['valid']) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->assertTrue(Webhook::hasSignatureFormat($case['signature']));
    }

    // ─── verifyRequest() ────────────────────────────────────────────────────

    public function testVerifyRequestReturnsTheSignedPayload(): void
    {
        $body = '{"order_id":"abc","status":"success"}';

        $this->assertSame(
            ['order_id' => 'abc', 'status' => 'success'],
            Webhook::verifyRequest($body, hash_hmac('sha256', $body, $this->apiKey), $this->apiKey)
        );
    }

    public static function refusedRequests(): array
    {
        $key = 'test_api_key_abc123';
        $body = '{"order_id":"abc","status":"success"}';

        return [
            // With an empty HMAC key anyone can compute the "right" signature.
            'no key' => ['', $body, hash_hmac('sha256', $body, ''), 503, 'Gateway not configured'],
            'empty body' => [$key, '', hash_hmac('sha256', '', $key), 400, 'Empty body'],
            'no signature' => [$key, $body, '', 401, 'Invalid signature'],
            'another key' => [$key, $body, hash_hmac('sha256', $body, 'another_key'), 401, 'Invalid signature'],
            'signed, not JSON' => [$key, 'nope', hash_hmac('sha256', 'nope', $key), 400, 'Invalid JSON'],
            'signed JSON array' => [$key, '[1]', hash_hmac('sha256', '[1]', $key), 400, 'Invalid JSON'],
        ];
    }

    /** @dataProvider refusedRequests */
    public function testVerifyRequestRefusesWithTheStatusToAnswer(
        string $key,
        string $body,
        string $signature,
        int $status,
        string $message
    ): void {
        try {
            Webhook::verifyRequest($body, $signature, $key);
            $this->fail('verifyRequest() accepted the request');
        } catch (WebhookVerificationException $e) {
            $this->assertSame($status, $e->getHttpStatus());
            $this->assertSame($message, $e->getMessage());
            // Callers catching parsePayload()'s exception keep working.
            $this->assertInstanceOf(\InvalidArgumentException::class, $e);
        }
    }

    // ─── verifyInvoiceRequest() / isPermanentAddressDeposit() ───────────────

    public function testVerifyInvoiceRequestReturnsTheSignedPayloadOfAnInvoice(): void
    {
        $body = '{"order_id":"abc","status":"success"}';

        $this->assertSame(
            ['order_id' => 'abc', 'status' => 'success'],
            Webhook::verifyInvoiceRequest($body, hash_hmac('sha256', $body, $this->apiKey), $this->apiKey)
        );
    }

    public function testVerifyInvoiceRequestIsNullForAPermanentAddressDeposit(): void
    {
        $body = '{"order_id":"abc","status":"success","permanent_address_id":"pa1"}';

        $this->assertNull(Webhook::verifyInvoiceRequest($body, hash_hmac('sha256', $body, $this->apiKey), $this->apiKey));
    }

    public function testVerifyInvoiceRequestVerifiesAPermanentAddressDepositFirst(): void
    {
        $body = '{"order_id":"abc","status":"success","permanent_address_id":"pa1"}';

        $this->expectException(WebhookVerificationException::class);
        Webhook::verifyInvoiceRequest($body, hash_hmac('sha256', $body, 'another_key'), $this->apiKey);
    }

    /** @dataProvider refusedRequests */
    public function testVerifyInvoiceRequestRefusesAsVerifyRequestDoes(
        string $key,
        string $body,
        string $signature,
        int $status,
        string $message
    ): void {
        try {
            Webhook::verifyInvoiceRequest($body, $signature, $key);
            $this->fail('verifyInvoiceRequest() accepted the request');
        } catch (WebhookVerificationException $e) {
            $this->assertSame([$status, $message], [$e->getHttpStatus(), $e->getMessage()]);
        }
    }

    public function testPermanentAddressDeposit(): void
    {
        $this->assertTrue(Webhook::isPermanentAddressDeposit(['permanent_address_id' => 'pa1']));
        $this->assertFalse(Webhook::isPermanentAddressDeposit(['order_id' => 'abc']));
        $this->assertFalse(Webhook::isPermanentAddressDeposit(['permanent_address_id' => '']));
        $this->assertFalse(Webhook::isPermanentAddressDeposit(['permanent_address_id' => null]));
    }

    // ─── hasSignatureFormat() ───────────────────────────────────────────────

    public function testSignatureFormatIsSixtyFourHexCharacters(): void
    {
        $this->assertTrue(Webhook::hasSignatureFormat(str_repeat('a', 64)));
        $this->assertTrue(Webhook::hasSignatureFormat(str_repeat('F', 64)));
        $this->assertTrue(Webhook::hasSignatureFormat(hash_hmac('sha256', 'x', $this->apiKey)));
        $this->assertFalse(Webhook::hasSignatureFormat(''));
        $this->assertFalse(Webhook::hasSignatureFormat(str_repeat('a', 63)));
        $this->assertFalse(Webhook::hasSignatureFormat(str_repeat('a', 65)));
        $this->assertFalse(Webhook::hasSignatureFormat(str_repeat('g', 64)));
        $this->assertFalse(Webhook::hasSignatureFormat(str_repeat('a', 64) . "\n"));
        $this->assertFalse(Webhook::hasSignatureFormat(' ' . str_repeat('a', 64)));
        $this->assertFalse(Webhook::hasSignatureFormat('sha256=' . str_repeat('a', 64)));
    }

    // ─── fiatAmount() ───────────────────────────────────────────────────────

    public function testFiatAmountIsWhatArrived(): void
    {
        $this->assertSame(25.5, Webhook::fiatAmount(['fiat_amount' => 25.5, 'initial_fiat_amount' => 30, 'amount' => 0.1]));
        $this->assertSame(12.5, Webhook::fiatAmount(['fiat_amount' => '12.50']));
        $this->assertSame(100.0, Webhook::fiatAmount(['fiat_amount' => 100]));
        $this->assertSame(1.005, Webhook::fiatAmount(['fiat_amount' => ' 1.005 ']));
        $this->assertSame(0.0, Webhook::fiatAmount(['fiat_amount' => 0]));
    }

    /** @dataProvider notFiatAmounts */
    public function testFiatAmountIsNullWhenItIsNoAmount(array $payload): void
    {
        $this->assertNull(Webhook::fiatAmount($payload));
    }

    public static function notFiatAmounts(): array
    {
        return [
            // (float) read these as 1000, 12, 16 and 1.
            'exponent' => [['fiat_amount' => '1e3']],
            'decimal comma' => [['fiat_amount' => '12,50']],
            'hex' => [['fiat_amount' => '0x10']],
            'boolean' => [['fiat_amount' => true]],
            'negative' => [['fiat_amount' => -5]],
            'letters' => [['fiat_amount' => '25abc']],
            'too large' => [['fiat_amount' => '1000000000000000']],
            'absent, crypto amount only' => [['amount' => 0.001]],
            'null' => [['fiat_amount' => null]],
        ];
    }

    // ─── settledAmount() / PAID_STATUSES ────────────────────────────────────

    public function testSettledAmountIsTheIssuedAmountWhenALittleLessArrived(): void
    {
        // Credited at the live rate, net of commission: a hair under the invoice.
        $this->assertSame(100.0, Webhook::settledAmount(['fiat_amount' => 99.2, 'initial_fiat_amount' => 100.0]));
        // Short within the merchant's tolerance, still `success`.
        $this->assertSame(100.0, Webhook::settledAmount(['fiat_amount' => '80', 'initial_fiat_amount' => '100.00']));
    }

    public function testSettledAmountIsWhatArrivedWhenMoreDid(): void
    {
        $this->assertSame(130.5, Webhook::settledAmount(['fiat_amount' => 130.5, 'initial_fiat_amount' => 100]));
    }

    public function testSettledAmountReadsAmountsAsCoversAmountDoes(): void
    {
        $this->assertSame(100.0, Webhook::settledAmount(['fiat_amount' => 100]));
        $this->assertSame(1.005, Webhook::settledAmount(['initial_fiat_amount' => ' 1.005 ']));
        $this->assertSame(0.0, Webhook::settledAmount(['fiat_amount' => '1e2', 'initial_fiat_amount' => '0x10']));
        $this->assertSame(0.0, Webhook::settledAmount(['fiat_amount' => -5, 'initial_fiat_amount' => null]));
        $this->assertSame(0.0, Webhook::settledAmount([]));
    }

    public function testPaidStatuses(): void
    {
        $this->assertSame(['success', 'paid_over'], Webhook::PAID_STATUSES);
    }

    // ─── keptPartialAmount() ───────────────────────────────────────────────

    public function testKeptPartialAmountIsWhatAnExpiredInvoiceLeft(): void
    {
        $this->assertSame(40.0, Webhook::keptPartialAmount(['status' => 'cancelled', 'fiat_amount' => 40]));
        $this->assertSame(12.5, Webhook::keptPartialAmount(['status' => 'cancelled', 'fiat_amount' => '12.50']));
        $this->assertSame(0.01, Webhook::keptPartialAmount(['status' => 'cancelled', 'fiat_amount' => 0.01]));
    }

    public static function nothingKept(): array
    {
        return [
            'nothing paid' => [['status' => 'cancelled', 'fiat_amount' => 0]],
            'no amount' => [['status' => 'cancelled']],
            'null amount' => [['status' => 'cancelled', 'fiat_amount' => null]],
            'not an amount' => [['status' => 'cancelled', 'fiat_amount' => '1e2']],
            'negative' => [['status' => 'cancelled', 'fiat_amount' => -5]],
            'a paid invoice' => [['status' => 'success', 'fiat_amount' => 40]],
            'an open partial' => [['status' => 'partially_paid', 'fiat_amount' => 40]],
            'failed' => [['status' => 'failed', 'fiat_amount' => 40]],
            'no status' => [['fiat_amount' => 40]],
        ];
    }

    /** @dataProvider nothingKept */
    public function testKeptPartialAmountIsNullWhenNothingWasKept(array $payload): void
    {
        $this->assertNull(Webhook::keptPartialAmount($payload));
    }

    // ─── SIGNATURE_HEADER / requestSignature() ─────────────────────────────

    public function testSignatureHeaderIsTheOneTheVectorsName(): void
    {
        $this->assertSame(self::vectors()['signature_header'], Webhook::SIGNATURE_HEADER);
    }

    public function testRequestSignatureReadsTheHeaderAsTheServerFilesIt(): void
    {
        $this->assertSame('abc', Webhook::requestSignature(['HTTP_X_PAW_SIGNATURE' => 'abc']));
        $this->assertSame('', Webhook::requestSignature([]));
        $this->assertSame('', Webhook::requestSignature(['HTTP_X_PAW_SIGNATURE' => ['abc']]));
    }

    public function testRequestSignatureDefaultsToThisRequest(): void
    {
        $saved = $_SERVER;
        try {
            $_SERVER['HTTP_X_PAW_SIGNATURE'] = 'from-server';
            $this->assertSame('from-server', Webhook::requestSignature());
        } finally {
            $_SERVER = $saved;
        }
    }

    public function testVerifyRawBodyValid(): void
    {
        $body = '{"order_id":"abc","status":"success"}';
        $sig = hash_hmac('sha256', $body, $this->apiKey);

        $this->assertTrue(Webhook::verifyRawBody($body, $sig, $this->apiKey));
    }

    public function testVerifyAliasValid(): void
    {
        $body = '{"order_id":"abc","status":"success"}';
        $sig = hash_hmac('sha256', $body, $this->apiKey);

        $this->assertTrue(Webhook::verify($body, $sig, ['order_id' => 'abc'], $this->apiKey));
    }

    public function testVerifyRawBodyInvalid(): void
    {
        $body = '{"order_id":"abc","status":"success"}';

        $this->assertFalse(Webhook::verifyRawBody($body, 'badsignature', $this->apiKey));
    }

    public function testVerifyRawBodyTampered(): void
    {
        $body = '{"order_id":"abc","status":"success"}';
        $sig = hash_hmac('sha256', $body, $this->apiKey);
        $tampered = '{"order_id":"abc","status":"cancelled"}';

        $this->assertFalse(Webhook::verifyRawBody($tampered, $sig, $this->apiKey));
    }

    public function testVerifyRawBodyEmptyKeyRejected(): void
    {
        $body = '{"order_id":"abc","status":"success"}';
        $sig = hash_hmac('sha256', $body, '');

        $this->assertFalse(Webhook::verifyRawBody($body, $sig, ''));
    }

    public function testVerifyRawBodyUppercaseHexAccepted(): void
    {
        $body = '{"order_id":"abc","status":"success"}';
        $sig = strtoupper(hash_hmac('sha256', $body, $this->apiKey));

        $this->assertTrue(Webhook::verifyRawBody($body, $sig, $this->apiKey));
    }

    public function testVerifyRawBodyMalformedHeaderRejected(): void
    {
        $body = '{"order_id":"abc","status":"success"}';
        $sig = hash_hmac('sha256', $body, $this->apiKey);

        $this->assertFalse(Webhook::verifyRawBody($body, '', $this->apiKey));
        $this->assertFalse(Webhook::verifyRawBody($body, substr($sig, 0, 63), $this->apiKey));
        $this->assertFalse(Webhook::verifyRawBody($body, $sig . '0', $this->apiKey));
        $this->assertFalse(Webhook::verifyRawBody($body, $sig . "\n", $this->apiKey));
        $this->assertFalse(Webhook::verifyRawBody($body, str_repeat('g', 64), $this->apiKey));
    }

    public function testParsePayload(): void
    {
        $body = '{"order_id":"abc","status":"success","amount":100.5}';
        $payload = Webhook::parsePayload($body);

        $this->assertSame('abc', $payload['order_id']);
        $this->assertSame('success', $payload['status']);
        $this->assertSame(100.5, $payload['amount']);
    }

    public function testParsePayloadInvalidJson(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Webhook::parsePayload('not json');
    }

    public function testCoversAmountWhenTheInvoiceWasIssuedForTheTotal(): void
    {
        $payload = ['initial_fiat_amount' => 100.0, 'fiat_amount' => 100.0, 'fiat_currency' => 'USD'];

        $this->assertTrue(Webhook::coversAmount($payload, 'USD', 100));
        $this->assertTrue(Webhook::coversAmount($payload, 'usd', '100.00'));
        $this->assertTrue(Webhook::coversAmount(['fiat_currency' => 'usd'] + $payload, 'USD', 100));
    }

    public function testCoversAmountTrustsTheGatewaysOwnTolerance(): void
    {
        // A merchant may accept 20% short; the gateway then sends `success` with
        // 80 received, and the receiver must not second-guess it.
        $payload = ['initial_fiat_amount' => '100', 'fiat_amount' => '80', 'fiat_currency' => 'EUR'];

        $this->assertTrue(Webhook::coversAmount($payload, 'EUR', 100));
    }

    public function testCoversAmountRefusesAWebhookForACheaperInvoice(): void
    {
        // A genuinely signed webhook for a 1.00 invoice whose `extra` names a
        // 500.00 order: paid in full, for the wrong amount.
        $payload = ['initial_fiat_amount' => 1.0, 'fiat_amount' => 1.0, 'fiat_currency' => 'USD'];

        $this->assertFalse(Webhook::coversAmount($payload, 'USD', 500));
    }

    public function testCoversAmountAllowsOnlyACentOfRounding(): void
    {
        $this->assertTrue(Webhook::coversAmount(['initial_fiat_amount' => 99.99, 'fiat_currency' => 'USD'], 'USD', 100));
        $this->assertFalse(Webhook::coversAmount(['initial_fiat_amount' => 99.98, 'fiat_currency' => 'USD'], 'USD', 100));
        $this->assertTrue(Webhook::coversAmount(['initial_fiat_amount' => 120, 'fiat_currency' => 'USD'], 'USD', 100));
    }

    public function testCoversAmountCountsTheCentExactlyForEveryAmount(): void
    {
        // 2.02 - 0.01 is a hair above 2.01 in binary floating point; the rule
        // must still accept an invoice issued exactly one cent short, for every
        // amount up to 1000.00, and refuse two cents short.
        $this->assertTrue(Webhook::coversAmount(['initial_fiat_amount' => 2.01, 'fiat_currency' => 'USD'], 'USD', 2.02));
        for ($cents = 2; $cents <= 100000; $cents++) {
            $total = $cents / 100;
            $oneShort = ['initial_fiat_amount' => ($cents - 1) / 100, 'fiat_currency' => 'USD'];
            $twoShort = ['initial_fiat_amount' => ($cents - 2) / 100, 'fiat_currency' => 'USD'];
            if (!Webhook::coversAmount($oneShort, 'USD', $total) || Webhook::coversAmount($twoShort, 'USD', $total)) {
                $this->fail("wrong at total {$total}");
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testCoversAmountRefusesAnotherCurrency(): void
    {
        $payload = ['initial_fiat_amount' => '100000', 'fiat_amount' => '100000', 'fiat_currency' => 'IDR'];

        $this->assertFalse(Webhook::coversAmount($payload, 'USD', 100));
        $this->assertFalse(Webhook::coversAmount(['initial_fiat_amount' => '100'], 'USD', 100));
        $this->assertFalse(Webhook::coversAmount(['initial_fiat_amount' => '100', 'fiat_currency' => 'USD'], '', 100));
        // Unknown on both sides is not a match.
        $this->assertFalse(Webhook::coversAmount(['initial_fiat_amount' => '100'], '', 100));
    }

    public function testCoversAmountRefusesAPayloadWithoutTheIssuedAmount(): void
    {
        // Every paid webhook carries it; without it nothing proves the amount.
        $this->assertFalse(Webhook::coversAmount(['fiat_amount' => 100, 'fiat_currency' => 'USD'], 'USD', 100));
        $this->assertFalse(Webhook::coversAmount(['initial_fiat_amount' => 'x', 'fiat_currency' => 'USD'], 'USD', 100));
        $this->assertFalse(Webhook::coversAmount(['initial_fiat_amount' => null, 'fiat_currency' => 'USD'], 'USD', 100));
    }

    public function testCoversAmountRefusesATotalThatIsNotANumber(): void
    {
        $payload = ['initial_fiat_amount' => 100, 'fiat_currency' => 'USD'];

        $this->assertFalse(Webhook::coversAmount($payload, 'USD', null));
        $this->assertFalse(Webhook::coversAmount($payload, 'USD', ''));
        $this->assertFalse(Webhook::coversAmount($payload, 'USD', 'abc'));
    }
}
