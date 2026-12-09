<?php

declare(strict_types=1);

namespace SugarCraft\WsRpc\Tests\Client;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Async\OperationCancelledException;
use SugarCraft\WsRpc\Client\BatchCall;
use SugarCraft\WsRpc\Client\BatchResults;
use SugarCraft\WsRpc\Client\CallResult;
use SugarCraft\WsRpc\Client\ClientOptions;
use SugarCraft\WsRpc\Client\RpcClient;
use SugarCraft\WsRpc\ConnectionClosedException;
use SugarCraft\WsRpc\Protocol\JsonRpc;
use SugarCraft\WsRpc\Protocol\ErrorCode;
use SugarCraft\WsRpc\Protocol\Request;
use SugarCraft\WsRpc\Protocol\RpcError;
use SugarCraft\WsRpc\RequestTimedOutException;
use SugarCraft\WsRpc\Tests\Support\FakeEventLoop;
use SugarCraft\WsRpc\Tests\Support\SelectiveWriteFailureTransport;
use SugarCraft\WsRpc\TransportException;
use SugarCraft\WsRpc\Transport\InMemoryTransport;
use Throwable;

/**
 * Hermetic end-to-end client tests: an InMemoryTransport stands in for the
 * wire, the FakeEventLoop stands in for time. No sockets are opened.
 */
final class RpcClientTest extends TestCase
{
    public function testRequestBeforeOpenIsRefusedLoudly(): void
    {
        $client = RpcClient::withTransport(new InMemoryTransport(), null, new FakeEventLoop());

        $failure = null;
        $client->request('nope')->then(null, static function (Throwable $e) use (&$failure): void {
            $failure = $e;
        });

        self::assertInstanceOf(\LogicException::class, $failure);
        self::assertStringContainsString('has not been opened', $failure->getMessage());
    }

    public function testRequestResolvesWithCorrelatedCallResult(): void
    {
        [$client, $transport, $loop] = $this->openClient();

        $call = null;
        $client->request('sum', ['a' => 2, 'b' => 3])
            ->then(static function (CallResult $result) use (&$call): void {
                $call = $result;
            });

        self::assertSame(1, $client->pending());

        $frame = JsonRpc::decode($transport->sentTexts()[0]);
        $request = $frame->requestList()[0];
        self::assertSame('sum', $request->method());
        self::assertSame(1, $request->id());
        self::assertSame(['a' => 2, 'b' => 3], $request->params());

        $transport->pushText(JsonRpc::encodeResult(1, 'ok'));

        self::assertInstanceOf(CallResult::class, $call);
        self::assertSame(1, $call->id());
        self::assertSame('ok', $call->payload());
        self::assertSame(0, $client->pending());
    }

    public function testErrorResponseRejectsWithTheWireRpcError(): void
    {
        [$client, $transport] = $this->openClient();

        $failure = null;
        $client->request('checked')->then(null, static function (Throwable $e) use (&$failure): void {
            $failure = $e;
        });

        $transport->pushText(JsonRpc::encodeError(1, RpcError::invalidRequest('bad form')));

        self::assertInstanceOf(RpcError::class, $failure);
        self::assertSame(ErrorCode::InvalidRequest->value, $failure->code());
        self::assertSame(0, $client->pending());
    }

    public function testOptInTimeoutTerminatesTheCallAndFreesTheSlot(): void
    {
        $log = [];
        $loop = new FakeEventLoop();
        [$client, $transport] = $this->openClient(
            ClientOptions::new()->withRequestTimeout(2.0)->withLogger(
                static function (string $level, string $message, array $context = []) use (&$log): void {
                    $log[] = [$level, $message];
                },
            ),
            $loop,
        );

        $failure = null;
        $client->request('slow')->then(null, static function (Throwable $e) use (&$failure): void {
            $failure = $e;
        });

        self::assertSame([2.0], $loop->pendingTimerIntervals());
        $loop->runDue(2.0);

        self::assertInstanceOf(RequestTimedOutException::class, $failure);
        self::assertSame(1, $failure->requestId);
        self::assertSame(2.0, $failure->timeoutSeconds);
        self::assertSame(0, $client->pending());

        // A reply that arrives after the deadline must be logged and ignored,
        // never resurrect the settled call.
        $transport->pushText(JsonRpc::encodeResult(1, 'too late'));
        self::assertSame(0, $client->pending());
        self::assertNotEmpty($this->firstMessageContaining($log, 'unknown or settled'));
    }

    public function testCancellationSendsTheCancelNotificationAndFreesTheSlot(): void
    {
        [$client, $transport] = $this->openClient();
        $source = new CancellationSource();

        $failure = null;
        $client->request('long-running', [], $source->token())
            ->then(null, static function (Throwable $e) use (&$failure): void {
                $failure = $e;
            });

        $source->cancel();

        self::assertCount(2, $transport->sentTexts());
        $cancel = JsonRpc::decode($transport->sentTexts()[1]);
        $notification = $cancel->requestList()[0];
        self::assertTrue($notification->isNotification());
        self::assertSame('$/cancelRequest', $notification->method());
        self::assertSame(['id' => 1], $notification->params());

        self::assertInstanceOf(OperationCancelledException::class, $failure);
        self::assertSame(0, $client->pending());

        // A late reply after the cancel must not re-arm anything.
        $transport->pushText(JsonRpc::encodeResult(1, 'stale'));
        self::assertInstanceOf(OperationCancelledException::class, $failure);
    }

    public function testCancelMethodNullSuppressesTheWireNotification(): void
    {
        [$client, $transport] = $this->openClient(ClientOptions::new()->withCancelMethod(null));
        $source = new CancellationSource();

        $failure = null;
        $client->request('quiet-cancel', [], $source->token())
            ->then(null, static function (Throwable $e) use (&$failure): void {
                $failure = $e;
            });

        $source->cancel();

        self::assertCount(1, $transport->sentTexts());
        self::assertInstanceOf(OperationCancelledException::class, $failure);
    }

    public function testAlreadyCancelledTokenRejectsBeforeAnythingIsSent(): void
    {
        [$client, $transport] = $this->openClient();
        $source = new CancellationSource();
        $source->cancel();

        $failure = null;
        $client->request('doomed', [], $source->token())
            ->then(null, static function (Throwable $e) use (&$failure): void {
                $failure = $e;
            });

        self::assertInstanceOf(OperationCancelledException::class, $failure);
        self::assertStringContainsString('before it was sent', $failure->getMessage());
        self::assertSame([], $transport->sentTexts());
    }

    public function testBatchCorrelatesLegsByAssignedIdsAndKeepsServerErrorsAsEntries(): void
    {
        [$client, $transport] = $this->openClient();

        $results = null;
        $client->batch([BatchCall::of('one'), BatchCall::of('two')])
            ->then(static function (BatchResults $r) use (&$results): void {
                $results = $r;
            });

        $decoded = JsonRpc::decode($transport->sentTexts()[0]);
        self::assertTrue($decoded->batch);
        self::assertSame([1, 2], array_map(static fn (Request $r) => $r->id(), $decoded->requestList()));

        $transport->pushText('[{"jsonrpc":"2.0","result":"A","id":1},{"jsonrpc":"2.0","error":{"code":-32001,"message":"no"},"id":2}]');

        self::assertInstanceOf(BatchResults::class, $results);
        self::assertSame([1, 2], $results->ids());
        self::assertSame('A', $results->result(1));
        self::assertNull($results->errorFor(1));
        self::assertSame(-32001, $results->errorFor(2)?->code());
        self::assertSame('A', $results->resultAt(0));
        self::assertSame(2, $results->idAt(1));
        self::assertSame([], $results->missing());
        self::assertFalse($results->allOk());
        self::assertSame(0, $client->pending());
    }

    public function testUnencodableBatchParamsRejectsWholeBatchAndFreesEverySlot(): void
    {
        [$client, $transport] = $this->openClient();

        $failure = null;
        $client->batch([BatchCall::of('ok'), BatchCall::of('bad', ['x' => NAN])])
            ->then(null, static function (Throwable $e) use (&$failure): void {
                $failure = $e;
            });

        self::assertInstanceOf(Throwable::class, $failure);
        self::assertSame([], $transport->sentTexts());
        self::assertSame(0, $client->pending());
    }

    public function testHandledServerRequestAnswersWithTheHandlerResult(): void
    {
        [$client, $transport] = $this->openClient();

        $client->handle('ping', static fn (Request $request): array => ['pong' => $request->params() === []]);
        $transport->pushText(JsonRpc::encodeRequest('ping', [], 'srv-1'));

        $decoded = JsonRpc::decode($transport->sentTexts()[0]);
        $response = $decoded->responseList()[0];
        self::assertSame('srv-1', $response->id());
        self::assertSame(['pong' => true], $response->result());
    }

    public function testSecondHandlerForTheSameMethodIsRefused(): void
    {
        [$client] = $this->openClient();
        $client->handle('dupe', static fn (): array => []);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('already registered');
        $client->handle('dupe', static fn (): array => []);
    }

    public function testUnknownServerRequestAnswersMethodNotFound(): void
    {
        [$client, $transport] = $this->openClient();
        $transport->pushText(JsonRpc::encodeRequest('mystery', [], 5));

        $decoded = JsonRpc::decode($transport->sentTexts()[0]);
        self::assertTrue($decoded->isResponses());
        self::assertSame(-32601, $decoded->responseList()[0]->error()->code());
        self::assertSame(5, $decoded->responseList()[0]->id());
    }

    public function testHandlerRpcErrorBecomesTheWireErrorReply(): void
    {
        [$client, $transport] = $this->openClient();
        $client->handle('fussy', static fn (): array => throw RpcError::invalidParams('nope'));
        $transport->pushText(JsonRpc::encodeRequest('fussy', [], 1));

        $decoded = JsonRpc::decode($transport->sentTexts()[0]);
        self::assertTrue($decoded->isResponses());
        self::assertSame(-32602, $decoded->responseList()[0]->error()->code());
    }

    public function testHandlerCrashBecomesInternalErrorAndIsLogged(): void
    {
        $log = [];
        [$client, $transport] = $this->openClient($this->capturingOptions($log));

        $client->handle('explode', static fn (): array => throw new \RuntimeException('kaboom'));
        $transport->pushText(JsonRpc::encodeRequest('explode', [], 2));

        $decoded = JsonRpc::decode($transport->sentTexts()[0]);
        self::assertTrue($decoded->isResponses());
        self::assertSame(-32603, $decoded->responseList()[0]->error()->code());
        self::assertNotEmpty($this->firstMessageContaining($log, 'kaboom'));
    }

    public function testHandlerPromiseSettlesTheReplyLater(): void
    {
        [$client, $transport] = $this->openClient();

        $deferred = new Deferred();
        $client->handle('slow', static fn (): PromiseInterface => $deferred->promise());
        $transport->pushText(JsonRpc::encodeRequest('slow', [], 3));
        self::assertSame([], $transport->sentTexts());

        $deferred->resolve('arrived');

        $decoded = JsonRpc::decode($transport->sentTexts()[0]);
        self::assertSame('arrived', $decoded->responseList()[0]->result());
    }

    public function testNotificationsFirePerMethodBeforeGlobal(): void
    {
        [$client, $transport] = $this->openClient();
        $order = [];

        $client->onNotificationFor('evt', static function (array $params) use (&$order): void {
            $order[] = 'per';
        });
        $client->onNotification(static function (string $method) use (&$order): void {
            $order[] = 'global:' . $method;
        });

        $transport->pushText(JsonRpc::encodeNotification('evt', ['n' => 1]));
        $transport->pushText(JsonRpc::encodeNotification('other'));

        self::assertSame(['per', 'global:evt', 'global:other'], $order);
    }

    public function testMalformedInboundIsLoggedAndAnsweredByDefault(): void
    {
        $log = [];
        [$client, $transport] = $this->openClient($this->capturingOptions($log));

        $transport->pushText('{oops');

        self::assertNotEmpty($this->firstMessageContaining($log, 'Malformed inbound'));
        // The reply frame carries "id":null, which this codec's response-id
        // rule refuses as -32600 on decode; the raw wire is the honest oracle.
        self::assertStringContainsString('"code":-32700', $transport->sentTexts()[0]);
    }

    public function testMalformedInboundStaysSilentWhenRepliesAreDisabled(): void
    {
        $silence = [];
        [$client, $transport] = $this->openClient(
            $this->capturingOptions($silence)->withReplyToMalformed(false),
        );
        $transport->pushText('42');

        self::assertSame([], $transport->sentTexts());
    }

    public function testCongestedTransportQueuesTheOutboxAndFlushesFifo(): void
    {
        [$client, $transport] = $this->openClient();
        $transport->setCongested(true);

        $client->request('first');
        $client->request('second');
        self::assertSame([], $transport->sentTexts());
        self::assertSame(2, $client->pending());

        $transport->releaseCongestion();

        $ids = array_map(
            static fn (string $text): int => (int) JsonRpc::decode($text)->requestList()[0]->id(),
            $transport->sentTexts(),
        );
        self::assertSame([1, 2], $ids);
    }

    public function testOutboxOverflowDropsNewestAndShouts(): void
    {
        $log = [];
        [$client, $transport] = $this->openClient(
            $this->capturingOptions($log)->withMaxOutboxBytes(16),
        );
        $transport->setCongested(true);

        $client->request('first');
        $client->request('second');

        self::assertSame([], $transport->sentTexts());
        // Both frames exceed the 16-byte cap: both are dropped loud (error
        // log), and both slots stay pending until close()/timeout — the drop
        // never silently resolves anything.
        self::assertSame(2, $client->pending());
        self::assertNotEmpty($this->firstMessageContaining($log, 'Outbox is full'));
    }

    public function testNotifyFlushesStraightThroughWhenIdle(): void
    {
        [$client, $transport] = $this->openClient();

        self::assertTrue($client->notify('progress', ['pct' => 100]));
        self::assertSame(JsonRpc::encodeNotification('progress', ['pct' => 100]), $transport->sentTexts()[0]);
    }

    public function testCloseFailsInFlightCallsAndSilencesTheClient(): void
    {
        $log = [];
        [$client, $transport] = $this->openClient($this->capturingOptions($log));

        $failure = null;
        $client->request('forever')->then(null, static function (Throwable $e) use (&$failure): void {
            $failure = $e;
        });

        $client->close(1000, 'bye');

        self::assertInstanceOf(ConnectionClosedException::class, $failure);
        self::assertSame(1000, $failure->closeCode);
        self::assertSame('bye', $failure->closeReason);
        self::assertTrue($failure->wasClean);
        self::assertFalse($client->isOpen());
        self::assertSame(0, $client->pending());
        self::assertFalse($client->notify('after-close'));
        self::assertNotEmpty($this->firstMessageContaining($log, 'Dropped notification'));
    }

    public function testTypedObjectParamsAreCarriedOnTheWire(): void
    {
        [$client, $transport] = $this->openClient();

        $typed = new \stdClass();
        $typed->{"typed"} = true;
        $client->request('withObject', ['shape' => $typed]);

        self::assertStringContainsString('"typed":true', $transport->sentTexts()[0]);
    }

    public function testWriteFailureOnOneCallOnlyRejectsThatCall(): void
    {
        $log = [];
        $fake = new SelectiveWriteFailureTransport('chat.v1');
        $fake->poisonMethod('method-b');
        $client = RpcClient::withTransport($fake, $this->capturingOptions($log), new FakeEventLoop());
        $client->open();
        $fake->openConnection();

        $aValue = null;
        $aFailure = null;
        $client->request('method-a')->then(
            static function (CallResult $result) use (&$aValue): void {
                $aValue = $result->payload();
            },
            static function (Throwable $e) use (&$aFailure): void {
                $aFailure = $e;
            },
        );

        $bValue = null;
        $bFailure = null;
        $client->request('method-b')->then(
            static function (CallResult $result) use (&$bValue): void {
                $bValue = $result->result;
            },
            static function (Throwable $e) use (&$bFailure): void {
                $bFailure = $e;
            },
        );

        // B's write failed — only B's promise rejects. A keeps its slot, the
        // connection stays OPEN, and the refused frame never reached the wire.
        self::assertInstanceOf(TransportException::class, $bFailure);
        self::assertNull($bValue);
        self::assertNull($aFailure);
        self::assertSame(1, $client->pending());
        self::assertTrue($client->isOpen());
        self::assertCount(1, $fake->sentTexts());

        // A's answer still arrives on the surviving read side.
        $fake->pushText(JsonRpc::encodeResult(1, 'alive'));
        self::assertSame('alive', $aValue);
        self::assertNull($bValue);
        self::assertSame(0, $client->pending());
        self::assertTrue($client->isOpen());
        self::assertNotEmpty($this->firstMessageContaining($log, 'Write failed'));
    }

    public function testWriteFailureDuringOutboxFlushOnlyRejectsTheFlushedFrame(): void
    {
        $log = [];
        $fake = new SelectiveWriteFailureTransport('chat.v1');
        $fake->poisonMethod('method-b');
        $client = RpcClient::withTransport($fake, $this->capturingOptions($log), new FakeEventLoop());
        $client->open();
        $fake->openConnection();

        $aFailure = null;
        $aValue = null;
        $fake->setCongested(true);
        $client->request('method-a')->then(
            static function (CallResult $result) use (&$aValue): void {
                $aValue = $result->payload();
            },
            static function (Throwable $e) use (&$aFailure): void {
                $aFailure = $e;
            },
        );

        $bFailure = null;
        $client->request('method-b')->then(null, static function (Throwable $e) use (&$bFailure): void {
            $bFailure = $e;
        });

        self::assertSame(2, $client->pending());

        // The drain flush sends A (accepted), hits B's poisoned write, fails
        // ONLY B, and keeps walking. The queue empties; the wire stays up.
        $fake->releaseCongestion();

        self::assertInstanceOf(TransportException::class, $bFailure);
        self::assertNull($aFailure);
        self::assertSame(1, $client->pending());
        self::assertTrue($client->isOpen());
        self::assertCount(1, $fake->sentTexts());

        $fake->pushText(JsonRpc::encodeResult(1, 'late-but-fine'));
        self::assertSame('late-but-fine', $aValue);
        self::assertSame(0, $client->pending());
        self::assertNotEmpty($this->firstMessageContaining($log, 'Outbox flush failed'));
    }

    /**
     * @return array{RpcClient, InMemoryTransport, FakeEventLoop}
     */
    private function openClient(?ClientOptions $options = null, ?FakeEventLoop $loop = null): array
    {
        $loop ??= new FakeEventLoop();
        $transport = new InMemoryTransport('chat.v1');
        $client = RpcClient::withTransport($transport, $options, $loop);
        $client->open();
        $transport->openConnection();

        return [$client, $transport, $loop];
    }

    /**
     * @param list<array{0:string,1:string}> $log
     */
    private function capturingOptions(array &$log): ClientOptions
    {
        return ClientOptions::new()->withLogger(
            static function (string $level, string $message, array $context = []) use (&$log): void {
                $log[] = [$level, $message];
            },
        );
    }

    /**
     * @param list<array{0:string,1:string}> $log
     */
    private function firstMessageContaining(array $log, string $needle): ?string
    {
        foreach ($log as [$level, $message]) {
            if (is_string($message) && str_contains($message, $needle)) {
                return $message;
            }
        }

        return null;
    }
}
