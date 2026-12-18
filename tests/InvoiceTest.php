<?php

namespace PawPayments\Sdk\Tests;

use PHPUnit\Framework\TestCase;
use PawPayments\Sdk\Invoice;

class InvoiceTest extends TestCase
{
    public static function ttlSettings(): array
    {
        return [
            'empty' => ['', Invoice::TTL_DEFAULT],
            'zero' => ['0', Invoice::TTL_DEFAULT],
            'not a number' => ['an hour', Invoice::TTL_DEFAULT],
            'a fraction' => ['3600.5', Invoice::TTL_DEFAULT],
            'negative' => ['-600', Invoice::TTL_DEFAULT],
            'null' => [null, Invoice::TTL_DEFAULT],
            'in range' => ['7200', 7200],
            'spaces around it' => [' 7200 ', 7200],
            'an int' => [7200, 7200],
            'the minimum' => [(string) Invoice::TTL_MIN, Invoice::TTL_MIN],
            'below the minimum' => ['60', Invoice::TTL_MIN],
            'the maximum' => [(string) Invoice::TTL_MAX, Invoice::TTL_MAX],
            'above the maximum' => ['172800', Invoice::TTL_MAX],
            'far above' => ['999999999', Invoice::TTL_MAX],
        ];
    }

    /**
     * @dataProvider ttlSettings
     * @param mixed $setting
     */
    public function testTtl($setting, int $ttl): void
    {
        $this->assertSame($ttl, Invoice::ttl($setting));
    }

    public function testTheDefaultTtlIsInRange(): void
    {
        $this->assertGreaterThanOrEqual(Invoice::TTL_MIN, Invoice::TTL_DEFAULT);
        $this->assertLessThanOrEqual(Invoice::TTL_MAX, Invoice::TTL_DEFAULT);
    }

    public function testSupportsFiat(): void
    {
        $this->assertTrue(Invoice::supportsFiat('USD'));
        $this->assertTrue(Invoice::supportsFiat('eur'));
        $this->assertFalse(Invoice::supportsFiat('XYZ'));
        $this->assertFalse(Invoice::supportsFiat(''));
    }

    public function testSupportedFiatsAreDistinctUpperCaseCodes(): void
    {
        foreach (Invoice::SUPPORTED_FIATS as $code) {
            $this->assertMatchesRegularExpression('/\A[A-Z]{3}\z/', $code);
        }
        $this->assertSame(array_values(array_unique(Invoice::SUPPORTED_FIATS)), Invoice::SUPPORTED_FIATS);
    }

    /** src/autoload.php alone, in a PHP of its own (no Composer autoloader), loads every class of src/. */
    public function testTheAutoloaderLoadsEveryClass(): void
    {
        $src = dirname(__DIR__) . '/src';
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $relative = substr((string) $file, strlen($src) + 1, -4);
            if (substr((string) $file, -4) === '.php' && $relative !== 'autoload') {
                $classes[] = 'PawPayments\\Sdk\\' . str_replace('/', '\\', $relative);
            }
        }
        $this->assertNotEmpty($classes);

        $code = 'require ' . var_export($src . '/autoload.php', true) . ';'
            . 'foreach (' . var_export($classes, true) . ' as $c) {'
            . ' if (!class_exists($c)) { echo "not loaded: $c\n"; exit(1); } }'
            . 'echo "ok";';
        $process = proc_open([PHP_BINARY, '-n', '-r', $code], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $out);
        $this->assertSame('ok', $out);
    }
}
