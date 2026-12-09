<?php

declare(strict_types=1);

namespace SugarCraft\Metrics\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Metrics\Backend\PrometheusFileBackend;
use SugarCraft\Metrics\HttpExposition;

/**
 * P3-6 HttpExposition: the response wire shape over the backend's pure
 * exposition surface — one builder for file and scrape, honest HEAD
 * framing, 405 before any render, total-or-refused serve.
 */
final class HttpExpositionTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/p6-http-' . getmypid() . '-' . uniqid('t', true);
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $leftover) {
            @unlink($leftover);
        }
        @rmdir($this->dir);
    }

    private function backend(): PrometheusFileBackend
    {
        // path never flushed in most pins — exposition() is pure.
        return new PrometheusFileBackend($this->dir . '/never.prom');
    }

    public function testContentTypeIsTheTextFormatDeclaration(): void
    {
        $this->assertSame('text/plain; version=0.0.4; charset=utf-8', HttpExposition::CONTENT_TYPE);
    }

    public function testGetResponseCarriesStatusHeadersAndTheBodyByteIdentical(): void
    {
        $b = $this->backend();
        $b->counter('requests', 2.0, ['code' => '200']);
        $b->gauge('temp', 21.5);
        $http = HttpExposition::new($b);

        $response = $http->response('GET');
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $response);
        $this->assertStringContainsString('Content-Type: ' . HttpExposition::CONTENT_TYPE . "\r\n", $response);

        [$head, $body] = explode("\r\n\r\n", $response, 2);
        $this->assertSame($b->exposition(), $body, 'the scrape body is the same builder output the file would carry');
        $this->assertMatchesRegularExpression('/^Content-Length: ' . preg_quote((string) strlen($body), '/') . '\r$/m', $head);
        $this->assertStringContainsString('Connection: close', $head);
    }

    public function testHeadCarriesTheGetLengthWithoutABody(): void
    {
        $b = $this->backend();
        $b->counter('hits', 1.0);
        $http = HttpExposition::new($b);

        $get = $http->response('GET');
        $head = $http->response('HEAD');
        $this->assertStringEndsWith("\r\n\r\n", $head);
        $this->assertMatchesRegularExpression('/^Content-Length: \d+\r$/m', $head);
        $getLen = 0;
        if (preg_match('/^Content-Length: (\d+)\r$/m', $get, $m) === 1) {
            $getLen = (int) $m[1];
        }
        $this->assertGreaterThan(0, $getLen);
        $this->assertMatchesRegularExpression('/^Content-Length: ' . $getLen . '\r$/m', $head, 'HEAD promises what GET would send');
    }

    public function testUnknownMethodsAreRefusedBeforeAnyRender(): void
    {
        $http = HttpExposition::new($this->backend());
        foreach (['POST', 'put', 'delete', 'OPTIONS'] as $method) {
            $response = $http->response($method);
            $this->assertStringStartsWith("HTTP/1.1 405 Method Not Allowed\r\n", $response, $method);
            $this->assertStringContainsString("Allow: GET, HEAD\r\n", $response);
            $this->assertStringEndsWith("\r\n\r\n", $response);
        }
        // The method grammar is case-insensitive for the two allowed verbs.
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $http->response('get'));
    }

    public function testScrapesAreLiveNotSnapshots(): void
    {
        $b = $this->backend();
        $b->counter('x', 1.0);
        $http = HttpExposition::new($b);
        $this->assertStringContainsString('x 1', $http->content());
        $b->counter('x', 1.0);
        $this->assertStringContainsString('x 2', $http->content(), 'content() renders current state, never a cached response');
    }

    public function testEmptyBackendStillServesAValidZeroSampleScrape(): void
    {
        $response = HttpExposition::new($this->backend())->response();
        $this->assertStringStartsWith("HTTP/1.1 200 OK\r\n", $response);
        $this->assertStringContainsString("Content-Length: 0\r\n", $response);
        [, $body] = explode("\r\n\r\n", $response, 2);
        $this->assertSame('', $body);
    }

    public function testHeadersDescribeTheCurrentContent(): void
    {
        $b = $this->backend();
        $b->counter('h', 1.0);
        $http = HttpExposition::new($b);
        $headers = $http->headers();
        $this->assertSame(['Content-Type', 'Content-Length', 'Connection'], array_keys($headers));
        $this->assertSame((string) strlen($http->content()), $headers['Content-Length']);
    }

    public function testServeWritesTheWholeResponseAndReturnsItsLength(): void
    {
        $b = $this->backend();
        $b->gauge('g', 1.0);
        $http = HttpExposition::new($b);

        $client = fopen('php://memory', 'w+');
        $sent = $http->serve($client);
        rewind($client);
        $this->assertSame($http->response('GET'), (string) stream_get_contents($client));
        $this->assertSame(strlen($http->response('GET')), $sent);
        fclose($client);
    }

    public function testServeRefusesANonResourceDoorClosed(): void
    {
        $http = HttpExposition::new($this->backend());
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be a resource');
        $http->serve('not-a-stream');
    }

    public function testServeRefusesAWriteToAReadonlyStream(): void
    {
        $b = $this->backend();
        $b->counter('c', 1.0);
        $http = HttpExposition::new($b);
        $client = fopen('php://memory', 'r');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('write failed');
            $http->serve($client);
        } finally {
            fclose($client);
        }
    }

    public function testResponseAndBackendNeverDriftAcrossWrites(): void
    {
        // The keystone of P3-6's single-builder design: after a real
        // publish, the file bytes and the scrape bytes are identical.
        $path = $this->dir . '/shared.prom';
        $b = new PrometheusFileBackend($path);
        $b->counter('shared', 1.0, ['who' => 'both']);
        $b->histogram('lat', 0.5);
        $b->flush();
        $http = HttpExposition::new($b);
        $this->assertSame((string) file_get_contents($path), $http->content());
    }
}
