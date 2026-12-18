<?php

namespace PawPayments\Sdk\Tests;

use PHPUnit\Framework\TestCase;
use PawPayments\Sdk\Exception\PawPaymentsApiException;
use PawPayments\Sdk\PawPaymentsClient;

/**
 * What the client sends over the wire, against PHP's built-in web server
 * running tests/fixtures/echo-server.php: path ids stay in their segment, a
 * redirect is an error and is never followed.
 */
class TransportTest extends TestCase
{
    /** @var resource|null */
    private static $server;
    private static string $baseUrl = '';

    public static function setUpBeforeClass(): void
    {
        // A free port: bind one, release it, hand it to the server.
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            throw new \RuntimeException("no free port: {$errstr}");
        }
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        // cURL takes http_proxy from the environment (CI containers have one);
        // the test server is local.
        putenv('no_proxy=127.0.0.1');

        $null = ['file', '/dev/null', 'w'];
        self::$server = proc_open(
            [PHP_BINARY, '-S', $address, __DIR__ . '/fixtures/echo-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => $null, 2 => $null],
            $pipes
        );
        self::$baseUrl = 'http://' . $address;

        [$host, $port] = explode(':', $address);
        $deadline = microtime(true) + 10;
        while (!($socket = @fsockopen($host, (int) $port, $errno, $errstr, 0.2))) {
            if (microtime(true) > $deadline) {
                throw new \RuntimeException("test server on {$address} did not start: {$errstr}");
            }
            usleep(50000);
        }
        fclose($socket);
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    private function client(): PawPaymentsClient
    {
        return new PawPaymentsClient('sk_test_transport', self::$baseUrl);
    }

    public static function ids(): array
    {
        return [
            'plain' => ['order_123', '/api/v2/invoices/order_123'],
            'parent segments' => ['../../balance', '/api/v2/invoices/..%2F..%2Fbalance'],
            'a path inside' => ['order_123/../../payouts', '/api/v2/invoices/order_123%2F..%2F..%2Fpayouts'],
            'a query' => ['x?admin=1', '/api/v2/invoices/x%3Fadmin%3D1'],
            'a fragment' => ['a#b', '/api/v2/invoices/a%23b'],
            'a space is %20, a plus stays a plus' => ['a b+c', '/api/v2/invoices/a%20b%2Bc'],
        ];
    }

    /** @dataProvider ids */
    public function testAnIdStaysInItsSegment(string $id, string $path): void
    {
        $this->assertSame(['method' => 'GET', 'path' => $path], $this->client()->getInvoice($id));
    }

    public function testEveryIdRouteEncodes(): void
    {
        $client = $this->client();

        $this->assertSame(
            ['method' => 'POST', 'path' => '/api/v2/invoices/a%2Fb/notify', 'body' => '{}'],
            $client->notifyInvoice('a/b')
        );
        $this->assertSame(
            ['method' => 'POST', 'path' => '/api/v2/invoices/a%2Fb/refund', 'body' => '{}'],
            $client->refundInvoice('a/b')
        );
        $this->assertSame(
            ['method' => 'POST', 'path' => '/api/v2/invoices/a%2Fb/simulate', 'body' => '{"status":"success"}'],
            $client->simulateInvoice('a/b', ['status' => 'success'])
        );
        $this->assertSame(['method' => 'GET', 'path' => '/api/v2/payouts/a%2Fb'], $client->getPayout('a/b'));
        $this->assertSame(['method' => 'GET', 'path' => '/api/v2/permanent/a%2Fb'], $client->getPermanentAddress('a/b'));
        $this->assertSame(
            ['method' => 'DELETE', 'path' => '/api/v2/permanent/a%2Fb'],
            $client->deactivatePermanentAddress('a/b')
        );
    }

    public function testQuotesAreGetsWithTheirParametersInTheQuery(): void
    {
        $client = $this->client();

        $this->assertSame(
            ['method' => 'GET', 'path' => '/api/v2/invoices/quote?amount=50&fiat_currency=EUR&assets=usdt_tron%2Cbtc_btc'],
            $client->quoteInvoice(['amount' => 50, 'fiat_currency' => 'EUR', 'assets' => ['usdt_tron', 'btc_btc']])
        );
        $this->assertSame(
            ['method' => 'GET', 'path' => '/api/v2/payouts/quote?asset=usdt_tron&amount=10&fiat_currency=USD&fee_bearer=merchant'],
            $client->quotePayout(['asset' => 'usdt_tron', 'amount' => 10, 'fiat_currency' => 'USD', 'fee_bearer' => 'merchant'])
        );
    }

    public function testARefundToAnotherAddressSendsIt(): void
    {
        $this->assertSame(
            ['method' => 'POST', 'path' => '/api/v2/invoices/inv1/refund', 'body' => '{"refund_address":"TAddr"}'],
            $this->client()->refundInvoice('inv1', ['refund_address' => 'TAddr'])
        );
    }

    public function testARedirectIsAnErrorAndIsNotFollowed(): void
    {
        try {
            $result = $this->client()->getInvoice('redirect');
            $this->fail('redirect accepted: ' . json_encode($result));
        } catch (PawPaymentsApiException $e) {
            $this->assertSame('UNEXPECTED_REDIRECT', $e->getErrorCode());
            $this->assertSame(302, $e->getHttpStatus());
        }
    }
}
