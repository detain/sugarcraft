<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\MsTeams\Rest;
use CandyCode\Bundles\MsTeams\MsTeams\RestException;
use CandyCode\Bundles\MsTeams\MsTeams\TokenBroker;
use Psr\Http\Message\StreamInterface;
use React\Http\Message\Response;
use CandyCode\Bundles\MsTeams\Support\Log;
use CandyCode\Bundles\MsTeams\Support\TextSafety;
use CandyCode\Bundles\MsTeams\Tests\Fixture\FakeTeamsApi;
use CandyCode\Bundles\MsTeams\Tests\Fixture\LoopbackConnector;
use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\Loop;
use React\EventLoop\TimerInterface;
use React\Http\Browser;
use React\Socket\Connector;

/**
 * docs/SPEC.md §8.6 transport floors for the outbound leg: serviceUrl is activity data
 * and must pass the https door before a byte leaves; the media allowlist
 * names the P3.5 deferral out loud; 429 surfaces, 401 invalidates the
 * cached token — and no leg here loops or retries.
 */
final class RestGuardsTest extends TestCase
{
    private LoopInterface $loop;

    private FakeTeamsApi $api;

    protected function setUp(): void
    {
        $this->loop = Loop::get();
        $this->api = new FakeTeamsApi($this->loop);
        $this->api->listen();
    }

    protected function tearDown(): void
    {
        $this->api->stop();
    }

    public function testAPlainHttpRemoteServiceUrlRefusesWithoutAnyDial(): void
    {
        $rest = $this->rest();
        $error = null;
        $rest->sendActivity('http://not-allowed.example', 'conv-1', ['type' => 'message'])->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });
        self::runFor($this->loop, 50);

        self::assertInstanceOf(RestException::class, $error);
        self::assertStringContainsString('https required', (string) $error->getMessage());
        self::assertStringContainsString('not-allowed.example', (string) $error->getMessage());
        self::assertSame([], $this->api->calls, 'a refused serviceUrl must not even mint a token');
    }

    public function testLoopbackHttpPassesOnlyWithTheOptIn(): void
    {
        $url = 'http://127.0.0.1:' . $this->api->port;

        $strict = $this->rest();
        $error = null;
        $strict->sendActivity($url, 'c', ['type' => 'message'])->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });
        self::runFor($this->loop, 50);
        self::assertInstanceOf(RestException::class, $error);
        self::assertStringContainsString('insecureLoopbackProxy', (string) $error->getMessage());

        $opted = $this->rest(insecure: true);
        $sent = null;
        $opted->sendActivity($url, 'c', ['type' => 'message', 'text' => 'hi'])->then(static function (array $r) use (&$sent): void {
            $sent = $r;
        });
        self::runFor($this->loop, 800);
        self::assertSame('act_out_1', $sent['id'] ?? null, 'the opted-in loopback post must land');
        $call = $this->api->lastCallFor('/v3/conversations/c/activities', 'POST');
        self::assertIsArray($call);
        self::assertSame('Bearer bot-tok-1', $call['auth'], 'the bot token rides every activity post');
    }

    public function testA429IsRetriedHonouringRetryAfterAndThenLands(): void
    {
        $rest = $this->rest(insecure: true);
        $url = 'http://127.0.0.1:' . $this->api->port;
        $rest->sendActivity($url, 'c', ['type' => 'message', 'text' => 'warm'])->then(null, static function (): void {
        });
        self::runFor($this->loop, 800);
        $this->api->failActivityPosts(429, 1, '0');

        $sent = null;
        $rest->sendActivity($url, 'c', ['type' => 'message', 'text' => 'retried'])->then(static function (array $r) use (&$sent): void {
            $sent = $r;
        });
        self::runFor($this->loop, 500);

        self::assertIsArray($sent, 'the retry after the 429 must land');
        self::assertStringStartsWith('act_out_', (string) ($sent['id'] ?? ''));
        self::assertSame(3, $this->activityPosts(), 'warm-up, the throttled attempt, and the retry');
    }

    public function testA429RetriesStopAtTwoAndSurfacesOnce(): void
    {
        $rest = $this->rest(insecure: true);
        $url = 'http://127.0.0.1:' . $this->api->port;
        $rest->sendActivity($url, 'c', ['type' => 'message', 'text' => 'warm'])->then(null, static function (): void {
        });
        self::runFor($this->loop, 800);
        $this->api->failActivityPosts(429, 10, '0');

        $error = null;
        $rest->sendActivity($url, 'c', ['type' => 'message', 'text' => 'throttled'])->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });
        self::runFor($this->loop, 500);

        self::assertInstanceOf(RestException::class, $error);
        self::assertStringContainsString('429', (string) $error->getMessage());
        self::assertSame(4, $this->activityPosts(), 'warm-up plus the attempt and exactly two retries, then give up');
        // candy-msteams-010 era (STEP-10 retry leg): bounded growth. The
        // exhausted 429 chain — 1 + MAX_POST_RETRIES deep — leaves NO timer
        // behind, so a sustained outage cannot pile up roster entries.
        self::assertSame([], self::readRestProp($rest, 'retryTimers'), 'the exhausted retry chain leaves an empty timer roster');
    }

    public function testRetryAfterIsCappedAndDefaultsToOneSecond(): void
    {
        self::assertSame(30.0, Rest::retryAfterSeconds('3600'));
        self::assertSame(2.5, Rest::retryAfterSeconds('2.5'));
        self::assertSame(1.0, Rest::retryAfterSeconds(''));
        self::assertSame(0.0, Rest::retryAfterSeconds('-4'));
        self::assertSame(1.0, Rest::retryAfterSeconds('not a date'));
    }

    public function testAnHttpDateRetryAfterWaitsUntilThatInstant(): void
    {
        $now = \strtotime('Wed, 21 Oct 2026 07:28:00 GMT');
        self::assertSame(10.0, Rest::retryAfterSeconds('Wed, 21 Oct 2026 07:28:10 GMT', $now));
        self::assertSame(0.0, Rest::retryAfterSeconds('Wed, 21 Oct 2026 07:00:00 GMT', $now), 'a date already past means no wait');
        self::assertSame(30.0, Rest::retryAfterSeconds('Wed, 21 Oct 2026 09:00:00 GMT', $now), 'still capped');
    }

    public function testAServiceUnavailableIsRetriedHonouringRetryAfterAndThenLands(): void
    {
        $rest = $this->rest(insecure: true);
        $url = 'http://127.0.0.1:' . $this->api->port;
        $rest->sendActivity($url, 'c', ['type' => 'message', 'text' => 'warm'])->then(null, static function (): void {
        });
        self::runFor($this->loop, 800);
        $this->api->failActivityPosts(503, 1, '0');

        $sent = null;
        $rest->sendActivity($url, 'c', ['type' => 'message', 'text' => 'retried'])->then(static function (array $r) use (&$sent): void {
            $sent = $r;
        });
        self::runFor($this->loop, 500);

        self::assertIsArray($sent, 'a 503 turns the request away before it acted, so the retry lands');
        self::assertSame(3, $this->activityPosts(), 'warm-up, the refused attempt, and the retry');
    }

    public function testAServerErrorOnAPostIsNeverReplayed(): void
    {
        $rest = $this->rest(insecure: true);
        $url = 'http://127.0.0.1:' . $this->api->port;
        $rest->sendActivity($url, 'c', ['type' => 'message', 'text' => 'warm'])->then(null, static function (): void {
        });
        self::runFor($this->loop, 800);
        $this->api->failActivityPosts(500, 10, null);

        $error = null;
        $rest->sendActivity($url, 'c', ['type' => 'message', 'text' => 'maybe applied'])->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });
        self::runFor($this->loop, 500);

        self::assertInstanceOf(RestException::class, $error);
        self::assertSame(2, $this->activityPosts(), 'warm-up plus exactly one attempt: a POST that may have applied is not sent again');
    }

    public function testTheBearerRidesTheAllowlistedMediaHostAndNothingElse(): void
    {
        $http = new Browser(new LoopbackConnector(new Connector([], $this->loop), $this->api->port), $this->loop);
        $rest = $this->rest(http: $http);
        $bytes = null;
        $rest->fetchBinary('https://smba.trafficmanager.net/media/pic.png')->then(static function (string $b) use (&$bytes): void {
            $bytes = $b;
        });
        self::runFor($this->loop, 800);

        self::assertSame('FAKEPNGBYTES', $bytes, 'the allowlisted host is dialled through the loopback connector');
        $media = $this->api->lastCallFor('/media/', 'GET');
        self::assertIsArray($media);
        self::assertSame('Bearer bot-tok-1', $media['auth'], 'the bot bearer rides an allowlisted Bot Framework media host');

        $opted = $this->rest(insecure: true);
        $opted->fetchBinary('http://127.0.0.1:' . $this->api->port . '/media/loop.png')->then(static function (): void {
        });
        self::runFor($this->loop, 800);
        $loopback = $this->api->lastCallFor('/media/loop.png', 'GET');
        self::assertIsArray($loopback);
        self::assertSame('', $loopback['auth'], 'no other host, loopback included, receives the bearer');
    }

    public function testAServiceUrlOutsideTheBotFrameworkHostsGetsNoBearer(): void
    {
        $rest = $this->rest(insecure: true);
        $error = null;
        $rest->sendActivity('https://attacker.example', 'c', ['type' => 'message'])->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });
        self::runFor($this->loop, 50);

        self::assertInstanceOf(RestException::class, $error);
        self::assertStringContainsString('not a Bot Framework service host', (string) $error->getMessage());
        self::assertSame([], $this->api->calls, 'a stranger host must not mint a token or receive any request');
    }

    public function testAnErrorBodyIsRedactedBeforeItIsLogged(): void
    {
        $lines = [];
        $log = new Log(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $safety = (new TextSafety())->withSecrets(['app-pw-secret-99']);
        $rest = $this->rest(insecure: true, log: $log, safety: $safety);
        $this->api->failActivityPosts(400, 1, null, '{"error":"bad","echo":"app-pw-secret-99"}');

        $rest->sendActivity('http://127.0.0.1:' . $this->api->port, 'c', ['type' => 'message'])->then(null, static function (): void {
        });
        self::runFor($this->loop, 300);

        $joined = \implode("\n", $lines);
        self::assertStringContainsString('msteams_rest_error', $joined);
        self::assertStringNotContainsString('app-pw-secret-99', $joined, 'the app password must never reach a log line');
        self::assertStringContainsString('[redacted]', $joined);
    }

    public function testDrainLetsAnInFlightPostSettleBeforeItReturns(): void
    {
        $rest = $this->rest(insecure: true);
        $sent = null;
        $rest->sendActivity('http://127.0.0.1:' . $this->api->port, 'c', ['type' => 'message', 'text' => 'late'])->then(static function (array $r) use (&$sent): void {
            $sent = $r;
        });

        $rest->drain(5.0);

        self::assertIsArray($sent, 'the in-flight post must have settled by the time drain returned');
        self::assertSame(1, $this->activityPosts());
    }

    public function testAStaleTokenResponseInvalidatesTheCache(): void
    {
        $rest = $this->rest(insecure: true);
        $url = 'http://127.0.0.1:' . $this->api->port;
        $rest->sendActivity($url, 'c', ['type' => 'message', 'text' => 'first'])->then(null, static function (): void {
        });
        self::runFor($this->loop, 800);
        $this->api->failNextWith = 401;

        $rest->sendActivity($url, 'c', ['type' => 'message', 'text' => 'stale'])->then(null, static function (): void {
        });
        self::runFor($this->loop, 300);

        self::assertFalse($this->broker->hasFreshToken(), 'a 401 must drop the cached bot token');
    }

    public function testGraphHostedMediaRefusesWithTheDisclosedP35Prose(): void
    {
        $rest = $this->rest(insecure: true);
        $error = null;
        $rest->fetchBinary('https://tenant-my.sharepoint.com/personal/x/Documents/file.pdf')->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });

        self::assertInstanceOf(RestException::class, $error);
        self::assertStringContainsString('deferred to P3.5', (string) $error->getMessage());
        self::assertStringContainsString('tenant-my.sharepoint.com', (string) $error->getMessage());
    }

    public function testPlatformHostedAndLoopbackMediaFetch(): void
    {
        $rest = $this->rest(insecure: true);
        $bytes = null;
        $rest->fetchBinary('http://127.0.0.1:' . $this->api->port . '/media/pic.png')->then(static function (string $b) use (&$bytes): void {
            $bytes = $b;
        });
        self::runFor($this->loop, 800);
        self::assertSame('FAKEPNGBYTES', $bytes);

        // The signed-query law: a refusal names the PATH/host, never the query.
        $error = null;
        $rest->fetchBinary('https://botframework.com.somewhatbutno.example/pic?sig=bearerish')->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });
        self::assertInstanceOf(RestException::class, $error);
        self::assertStringNotContainsString('bearerish', $error->getMessage());
    }

    public function testAFailedMediaFetchNeverCarriesTheSignatureIntoItsReason(): void
    {
        // msteams-20 leg 028: the signed query of a media URL is bearer
        // material; a wire failure that embeds the full request target must
        // have its signature cut out before the text rides the exception
        // (and through it the log). The developer path keeps the verbatim
        // cause as the attached previous Throwable.
        $signed = 'http://127.0.0.1:9/media/pic.png?notBefore=2026&sig=SUPERSECRETBEARER&&se=2030';
        $rejecting = new class extends Browser {
            public function __construct()
            {
            }

            public function get($url, array $headers = array())
            {
                return \React\Promise\reject(new \RuntimeException('Connection to ' . $url . ' refused'));
            }
        };

        $error = null;
        $this->rest(true, null, null, $rejecting)->fetchBinary($signed)->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });

        self::assertInstanceOf(RestException::class, $error);
        self::assertStringNotContainsString('SUPERSECRETBEARER', $error->getMessage());
        self::assertStringContainsString('[signature-redacted]', $error->getMessage());
        self::assertStringContainsString('media/pic.png', $error->getMessage(), 'the path label survives — scrubbing must not amputate the diagnosis');
        self::assertStringContainsString('SUPERSECRETBEARER', $error->getPrevious()->getMessage(), 'the attached cause stays verbatim for the developer path');
    }

    private ?TokenBroker $broker = null;

    private function rest(bool $insecure = false, ?Log $log = null, ?TextSafety $safety = null, ?Browser $http = null): Rest
    {
        $this->broker = new TokenBroker(
            ['appId' => 'a', 'appPassword' => 'p', 'tenantId' => 't'],
            Log::silent(),
            'http://127.0.0.1:' . $this->api->port,
        );

        return new Rest($this->broker, $log ?? Log::silent(), $insecure, $this->loop, $safety, $http);
    }

    private function activityPosts(): int
    {
        return \count(\array_filter($this->api->calls, static fn (array $c): bool => $c['method'] === 'POST' && \str_contains($c['path'], '/activities')));
    }

    private static function runFor(LoopInterface $loop, int $ms): void
    {
        $timer = $loop->addTimer($ms / 1000.0, static function () use ($loop): void {
            $loop->stop();
        });
        $loop->run();
        $loop->cancelTimer($timer);
    }
    public function testADeclaredSizeOverTheBudgetRefusesBeforeAnyBodyByteIsRead(): void
    {
        // msteams-16 story one: trust-but-verify the Content-Length — an
        // over-budget declaration refuses at the header door, and the body
        // stream is never touched (the unreadable fake would throw).
        $stream = new UnreadableTrackStream();
        $http = new class ($stream) extends Browser {
            public function __construct(private readonly StreamInterface $bodyStream)
            {
            }

            public function get($url, array $headers = array())
            {
                return \React\Promise\resolve(new Response(200, ['Content-Length' => (string) (1024 * 1024)], $this->bodyStream));
            }
        };

        $error = null;
        $this->rest(true, null, null, $http)->fetchBinary('http://127.0.0.1:9/media/pic.png', 1024)->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });

        self::assertInstanceOf(RestException::class, $error);
        self::assertStringContainsString('declares 1048576 bytes against a 1024 byte budget', $error->getMessage());
        self::assertSame(0, $stream->reads, 'the declared-size door must refuse before a single body byte is read');
        self::assertTrue($stream->closed, 'the refused stream is closed, not left open on the wire');
        self::assertStringNotContainsString('127.0.0.1:9', $error->getMessage(), 'content-free: the error names the PATH, never the target');
    }

    public function testALyingContentLengthStillTripsTheDrainCapWithinOneChunk(): void
    {
        // msteams-16 story two: a small header with an endless stream must
        // die in the accumulator, at most one chunk past the cap — the old
        // shape buffered the whole lie first.
        $stream = new InfiniteZeroStream();
        $http = new class ($stream) extends Browser {
            public function __construct(private readonly StreamInterface $bodyStream)
            {
            }

            public function get($url, array $headers = array())
            {
                return \React\Promise\resolve(new Response(200, ['Content-Length' => '8'], $this->bodyStream));
            }
        };

        $error = null;
        $this->rest(true, null, null, $http)->fetchBinary('http://127.0.0.1:9/media/pic.png', 100_000)->then(null, static function (\Throwable $e) use (&$error): void {
            $error = $e;
        });

        self::assertInstanceOf(RestException::class, $error);
        self::assertStringContainsString('exceeds the 100000 byte budget', $error->getMessage());
        self::assertLessThanOrEqual(100_000 + Rest::MEDIA_CHUNK_BYTES, $stream->totalRead, 'the drain overshoot is bounded to one chunk');
        self::assertTrue($stream->closed);
    }

    public function testAStreamedBodyWithinTheBudgetArrivesWhole(): void
    {
        // The green flow: declared == actual within budget — the cap must
        // not shave a legal body (and an equality-edge declared size rides).
        $stream = new FiniteStream(str_repeat('x', 512));
        $http = new class ($stream) extends Browser {
            public function __construct(private readonly StreamInterface $bodyStream)
            {
            }

            public function get($url, array $headers = array())
            {
                return \React\Promise\resolve(new Response(200, ['Content-Length' => '512'], $this->bodyStream));
            }
        };

        $bytes = null;
        $this->rest(true, null, null, $http)->fetchBinary('http://127.0.0.1:9/media/pic.png', 512)->then(static function (string $b) use (&$bytes): void {
            $bytes = $b;
        });

        self::assertSame(str_repeat('x', 512), $bytes);
        self::assertTrue($stream->closed, 'candy-msteams-021: the resolved media body closes too, not just the refusals');
    }

    /**
     * candy-msteams-003: every wire arm rides the in-flight ledger, so a drain
     * that abandons its budget aborts an in-flight PUT too. Before the fix
     * updateActivity returned the raw request promise, so drain early-returned
     * (nothing registered) and the call survived dispose.
     */
    public function testDrainAbortsAnInFlightUpdateActivityArm(): void
    {
        $sink = new \stdClass();
        $sink->cancelled = false;
        $http = new class ($sink) extends Browser {
            public function __construct(private readonly \stdClass $sink)
            {
            }

            public function request($method, $url, array $headers = [], $body = null)
            {
                return new \React\Promise\Promise(
                    static function (): void {
                    },
                    function ($_resolve, $reject): void {
                        $this->sink->cancelled = true;
                        $reject(new \RuntimeException('msteams fake transport aborted'));
                    }
                );
            }
        };
        $rest = $this->rest(insecure: true, http: $http);
        // The token rides the broker's own transport, so warm it first: with a
        // settled token the PUT arm builds its transport promise synchronously,
        // exactly as the live dispatcher does before a dispose drain.
        $this->broker->token();
        self::runFor($this->loop, 300);
        $rest->updateActivity('http://127.0.0.1:' . $this->api->port, 'c', 'act_1', ['type' => 'message']);

        $rest->drain(0.2);
        self::runFor($this->loop, 120);

        self::assertTrue($sink->cancelled, 'the abandoned PUT arm reaches the transport canceller');
        self::assertSame([], self::readRestProp($rest, 'flights'), 'the ledger is empty after the abort settles');
        self::assertSame(0, self::readRestProp($rest, 'inFlight'), 'the abandoning arm decrements its ledger entry');
    }

    /**
     * candy-msteams-003: media fetches ride the ledger too, so an abandoned
     * drain cancels the in-flight GET instead of letting it orphan.
     */
    public function testDrainAbortsAnInFlightMediaFetch(): void
    {
        $sink = new \stdClass();
        $sink->cancelled = false;
        $http = new class ($sink) extends Browser {
            public function __construct(private readonly \stdClass $sink)
            {
            }

            public function get($url, array $headers = array())
            {
                return new \React\Promise\Promise(
                    static function (): void {
                    },
                    function ($_resolve, $reject): void {
                        $this->sink->cancelled = true;
                        $reject(new \RuntimeException('msteams fake transport aborted'));
                    }
                );
            }
        };
        $rest = $this->rest(insecure: true, http: $http);
        $rest->fetchBinary('http://127.0.0.1:9/media/pic.png');

        $rest->drain(0.2);
        self::runFor($this->loop, 120);

        self::assertTrue($sink->cancelled, 'the abandoned media arm reaches the transport canceller');
        self::assertSame([], self::readRestProp($rest, 'flights'), 'the ledger is empty after the abort settles');
        self::assertSame(0, self::readRestProp($rest, 'inFlight'), 'the abandoning arm decrements its ledger entry');
    }

    /**
     * candy-msteams-003 second half: the PUT arm now carries the same throttle
     * budget POSTs get, so a 429 is retried within MAX_POST_RETRIES instead of
     * surfacing on the first knock (retriesLeft defaulted to zero before).
     */
    public function testAnUpdateActivityRetriesOn429WithinBudget(): void
    {
        $sink = new \stdClass();
        $sink->puts = 0;
        $http = new class ($sink) extends Browser {
            public function __construct(private readonly \stdClass $sink)
            {
            }

            public function request($method, $url, array $headers = [], $body = null)
            {
                if (++$this->sink->puts === 1) {
                    return \React\Promise\resolve(new Response(429, ['Retry-After' => '0']));
                }

                return \React\Promise\resolve(new Response(200, [], '{"id":"upd_1"}'));
            }
        };
        $rest = $this->rest(insecure: true, http: $http);

        $settled = null;
        $error = null;
        $rest->updateActivity('http://127.0.0.1:' . $this->api->port, 'c', 'act_1', ['type' => 'message'])
            ->then(
                static function ($result) use (&$settled): void {
                    $settled = $result;
                },
                static function ($e) use (&$error): void {
                    $error = $e;
                }
            );
        self::runFor($this->loop, 800);

        self::assertSame(2, $sink->puts, 'the 429 earns a retry like every other POST arm');
        self::assertNull($error);
        self::assertIsArray($settled);
        self::assertSame('upd_1', $settled['id']);
    }

    /**
     * candy-msteams-004: a fired retry timer removes itself from the roster;
     * before the fix pause() appended a list entry no path ever trimmed, so a
     * chatty tenant accumulated completed handles for the session's lifetime.
     */
    public function testAFiredRetryTimerRemovesItselfFromTheRoster(): void
    {
        $sink = new \stdClass();
        $sink->puts = 0;
        $http = new class ($sink) extends Browser {
            public function __construct(private readonly \stdClass $sink)
            {
            }

            public function request($method, $url, array $headers = [], $body = null)
            {
                if (++$this->sink->puts === 1) {
                    return \React\Promise\resolve(new Response(429, ['Retry-After' => '0']));
                }

                return \React\Promise\resolve(new Response(200, [], '{"id":"upd_1"}'));
            }
        };
        $rest = $this->rest(insecure: true, http: $http);
        $rest->updateActivity('http://127.0.0.1:' . $this->api->port, 'c', 'act_1', ['type' => 'message'])
            ->then(null, static function ($e): void {
            });
        self::runFor($this->loop, 800);

        self::assertSame(2, $sink->puts, 'the retry fired, so its timer ran to completion');
        self::assertSame([], self::readRestProp($rest, 'retryTimers'), 'the fired handle removed itself from the roster');
    }

    /**
     * candy-msteams-004: the drain early-return path sweeps the roster too.
     * Before the fix it returned without clearing anything, so timers armed by
     * a retry that outlived the last flight kept firing after dispose.
     */
    public function testDrainEarlyReturnSweepsArmedRetryTimers(): void
    {
        $rest = $this->rest(insecure: true);
        $fired = false;
        $timer = $this->loop->addTimer(0.05, static function () use (&$fired): void {
            $fired = true;
        });
        $roster = self::readRestProp($rest, 'retryTimers');
        $roster[7] = $timer;
        self::writeRestProp($rest, 'retryTimers', $roster);

        $rest->drain(0.01); // inFlight is zero, so this takes the early-return leg
        self::runFor($this->loop, 120);

        self::assertFalse($fired, 'the early-return sweep cancelled the armed timer');
        self::assertSame([], self::readRestProp($rest, 'retryTimers'), 'the sweep leaves the roster empty');
    }

    /**
     * candy-msteams-021: an absent maxBytes is no longer an unbounded read; it
     * falls to the platform cap, refusing the oversized body before any byte
     * is drained from it.
     */
    public function testAnUncappedBinaryFetchFallsToThePlatformCap(): void
    {
        $oversized = 300 * 1024 * 1024;
        $stream = new UnreadableTrackStream();
        $http = new class ($stream, $oversized) extends Browser {
            public function __construct(private readonly StreamInterface $bodyStream, private readonly int $declaredSize)
            {
            }

            public function get($url, array $headers = array())
            {
                return \React\Promise\resolve(
                    new Response(200, ['Content-Length' => (string) $this->declaredSize], $this->bodyStream)
                );
            }
        };
        $rest = $this->rest(insecure: true, http: $http);

        $error = null;
        $rest->fetchBinary('http://127.0.0.1:9/media/pic.png')
            ->then(
                null,
                static function ($e) use (&$error): void {
                    $error = $e;
                }
            );

        self::assertInstanceOf(RestException::class, $error);
        self::assertStringContainsString('declares 314572800 bytes against a 104857600 byte budget', $error->getMessage());
        self::assertSame(0, $stream->reads, 'the capped body is refused before a single byte is drained');
        self::assertTrue($stream->closed, 'the refused stream is closed');
    }

    /**
     * candy-msteams-021 companion: the platform cap defaults small bodies
     * through whole — the hardening tightens the ceiling, it does not remove
     * the ability to fetch within it.
     */
    public function testAnUncappedSmallBodyStillArrivesWhole(): void
    {
        $body = str_repeat('x', 512);
        $stream = new FiniteStream($body);
        $http = new class ($stream) extends Browser {
            public function __construct(private readonly StreamInterface $bodyStream)
            {
            }

            public function get($url, array $headers = array())
            {
                return \React\Promise\resolve(
                    new Response(200, ['Content-Length' => (string) $this->bodyStream->getSize()], $this->bodyStream)
                );
            }
        };
        $rest = $this->rest(insecure: true, http: $http);

        $bytes = null;
        $error = null;
        $rest->fetchBinary('http://127.0.0.1:9/media/pic.png')
            ->then(
                static function ($result) use (&$bytes): void {
                    $bytes = $result;
                },
                static function ($e) use (&$error): void {
                    $error = $e;
                }
            );

        self::assertNull($error);
        self::assertSame($body, $bytes);
        self::assertTrue($stream->closed, 'candy-msteams-021: an uncapped small body that arrives whole also arrives closed');
    }

    /**
     * candy-msteams-021 (STEP-10 close leg): the ordinary request() arm read
     * `(string) $response->getBody()` and resolved every branch (401/429/4xx/
     * 204/decode) on a stream nobody closed — the fetchBinary refusals were
     * the only disciplined readers. The double below answers the activity
     * send with one trackable body; after the send resolves, the stream must
     * report closed. Retry growth stays count-bounded (E646 holds: bounded
     * by MAX_POST_RETRIES numbers, never by a new wall-clock).
     */
    public function testAnOrdinaryResponseClosesItsBodyAfterTheResolve(): void
    {
        $stream = new FiniteStream('{"id":"act_9"}');
        $sink = new \stdClass();
        $sink->posts = 0;
        $http = new class ($stream, $sink) extends Browser {
            public function __construct(private readonly StreamInterface $bodyStream, private readonly \stdClass $sink)
            {
            }

            public function request($method, $url, array $headers = [], $body = null)
            {
                ++$this->sink->posts;

                return \React\Promise\resolve(new Response(200, [], $this->bodyStream));
            }
        };
        $rest = $this->rest(insecure: true, http: $http);

        $settled = null;
        $error = null;
        $rest->sendActivity('http://127.0.0.1:' . $this->api->port, 'c', ['type' => 'message', 'text' => 'hi'])
            ->then(
                static function ($result) use (&$settled): void {
                    $settled = $result;
                },
                static function ($e) use (&$error): void {
                    $error = $e;
                }
            );
        self::runFor($this->loop, 300);

        self::assertNull($error);
        self::assertIsArray($settled);
        self::assertSame('act_9', $settled['id'] ?? null);
        self::assertSame(1, $sink->posts, 'the green arm resolves on the first response');
        self::assertTrue($stream->closed, 'candy-msteams-021: the ordinary POST response body closes right after the read');
    }

    /**
     * candy-msteams-007: a drain() call from inside a live driver of the same
     * loop must defer, not nest. The fake reports isRunning()===true, so the
     * settle pass rides a futureTick and the reactor is never entered.
     */
    public function testDrainDefersInsteadOfNestingARunningLoop(): void
    {
        $loop = new DrainSuspendLoop();
        [$rest, $sink] = $this->armedRestOn($loop);

        $rest->drain(0.2);

        self::assertSame(0, $loop->runCalls, 'drain must never enter run() on a loop that reports itself running');
        self::assertSame(0, $loop->periodicArmed, 'the deadline check belongs to the drive leg only');
        self::assertSame(1, $loop->tickRegistrations, 'the settle pass was re-armed exactly once');
        self::assertCount(1, $loop->futureTicks);
        self::assertTrue(self::readRestProp($rest, 'drainDeferred'), 'the one-shot bound is now armed');
        self::assertFalse($sink->cancelled, 'the open arm survives the deferral untouched');
        self::assertCount(1, self::readRestProp($rest, 'flights'), 'deferral keeps the ledger entry live for the re-armed pass');
    }

    /**
     * candy-msteams-007: the deferred pass is one-shot. If the loop is still
     * running when the tick lands, open arms are terminal-cancelled in place —
     * the same shape as an expired deadline, logged with a deferred flag so
     * the two causes stay distinguishable and the re-arm can never starve.
     */
    public function testAStillRunningDeferredDrainTerminalCancelsInOneShot(): void
    {
        $lines = [];
        $log = new Log(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $loop = new DrainSuspendLoop();
        [$rest, $sink] = $this->armedRestOn($loop, $log);

        $rest->drain(0.2);
        self::assertSame(1, $loop->tickRegistrations);

        $loop->fireTicks();

        self::assertSame(1, $loop->tickRegistrations, 'the deferred pass never re-arms a second tick');
        self::assertSame(0, $loop->runCalls, 'the terminal path cancels in place; it does not drive');
        self::assertTrue($sink->cancelled, 'the open arm reaches the transport canceller on the terminal path');
        $joined = implode("\n", $lines);
        self::assertStringContainsString('msteams_drain_cancelled', $joined);
        self::assertStringContainsString('"deferred":true', $joined, 'the abort is distinguishable from a deadline expiry');

        self::runFor($this->loop, 120);
        self::assertSame([], self::readRestProp($rest, 'flights'), 'the abort settles its ledger entry');
        self::assertSame(0, self::readRestProp($rest, 'inFlight'));
        self::assertFalse(self::readRestProp($rest, 'drainDeferred'), 'the one-shot bound disarms with the cancel');
    }

    /**
     * candy-msteams-007: once the loop is idle when the deferred pass lands,
     * drain resumes the ordinary drive leg — reactor entered exactly once,
     * deadline check armed, and an unmet window aborts with the legacy
     * expiry shape (no deferred flag), byte-identical to the old behaviour.
     */
    public function testADeferredDrainResumesTheOrdinaryDriveLegOnceTheLoopIsIdle(): void
    {
        $lines = [];
        $log = new Log(static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });
        $loop = new DrainSuspendLoop();
        [$rest, $sink] = $this->armedRestOn($loop, $log);

        $rest->drain(0.2);
        $loop->running = false;
        $loop->fireTicks();

        self::assertSame(1, $loop->runCalls, 'the re-armed pass enters the reactor exactly once');
        self::assertSame(1, $loop->periodicArmed, 'the deadline check rides the resumed drive leg');
        self::assertTrue($sink->cancelled, 'the fake reactor returns with the arm still open, so the drive leg aborts it');
        $joined = implode("\n", $lines);
        self::assertStringContainsString('msteams_drain_cancelled', $joined);
        self::assertStringNotContainsString('"deferred"', $joined, 'a resumed drive miss is the legacy expiry shape, not the deferred one');

        self::runFor($this->loop, 120);
        self::assertSame([], self::readRestProp($rest, 'flights'), 'the abort settles its ledger entry');
        self::assertSame(0, self::readRestProp($rest, 'inFlight'));
    }

    /**
     * Build a Rest over the fake loop with one in-flight updateActivity arm,
     * mirroring the candy-msteams-003 abort pins: the fake transport promise
     * stays pending until cancelled.
     *
     * @return array{0: Rest, 1: \stdClass}
     */
    private function armedRestOn(DrainSuspendLoop $loop, ?Log $log = null): array
    {
        $sink = new \stdClass();
        $sink->cancelled = false;
        $http = new class ($sink) extends Browser {
            public function __construct(private readonly \stdClass $sink)
            {
            }

            public function request($method, $url, array $headers = [], $body = null)
            {
                return new \React\Promise\Promise(static function (): void {
                }, function ($_resolve, $reject): void {
                    $this->sink->cancelled = true;
                    $reject(new \RuntimeException('msteams fake transport aborted'));
                });
            }
        };
        $this->broker = new TokenBroker(
            ['appId' => 'a', 'appPassword' => 'p', 'tenantId' => 't'],
            Log::silent(),
            'http://127.0.0.1:' . $this->api->port,
        );
        $rest = new Rest($this->broker, $log ?? Log::silent(), true, $loop, null, $http);

        // Warm the token on the REAL loop first: with a settled token the PUT
        // arm builds its transport promise synchronously, as the existing
        // candy-msteams-003 abort pins do before a dispose drain.
        $this->broker->token();
        self::runFor($this->loop, 300);
        $rest->updateActivity('http://127.0.0.1:' . $this->api->port, 'c', 'act_1', ['type' => 'message']);

        return [$rest, $sink];
    }

    private static function readRestProp(Rest $rest, string $property): mixed
    {
        $reflection = new \ReflectionProperty(Rest::class, $property);
        $reflection->setAccessible(true);

        return $reflection->getValue($rest);
    }

    private static function writeRestProp(Rest $rest, string $property, mixed $value): void
    {
        $reflection = new \ReflectionProperty(Rest::class, $property);
        $reflection->setAccessible(true);
        $reflection->setValue($rest, $value);
    }
}

/**
 * candy-msteams-007 fake: a loop wrapper that reports itself running and
 * COUNTS reactor entries without ever executing them. Timer and stream calls
 * forward to a private StreamSelectLoop that is never run (handles stay real
 * for cancelTimer()); futureTick() registrations are captured for the test to
 * fire by hand, and run() only tallies. isRunning() is a wrapper protocol that
 * stock React loops never publish — exactly why Rest::drain() probes it with
 * method_exists(), and why the guard binds here but stays inert in production.
 */
final class DrainSuspendLoop implements LoopInterface
{
    public bool $running = true;
    public int $runCalls = 0;
    public int $periodicArmed = 0;
    public int $tickRegistrations = 0;

    /** @var list<callable> */
    public array $futureTicks = [];

    private LoopInterface $inner;

    public function __construct()
    {
        $this->inner = new \React\EventLoop\StreamSelectLoop();
    }

    public function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * Drain-and-fire in snapshot form: a guard that wrongly re-armed a second
     * tick fails LOUD via tickRegistrations instead of hanging the test.
     */
    public function fireTicks(): void
    {
        $pending = $this->futureTicks;
        $this->futureTicks = [];
        foreach ($pending as $tick) {
            $tick();
        }
    }

    public function addReadStream($stream, $listener)
    {
        $this->inner->addReadStream($stream, $listener);
    }

    public function addWriteStream($stream, $listener)
    {
        $this->inner->addWriteStream($stream, $listener);
    }

    public function removeReadStream($stream)
    {
        $this->inner->removeReadStream($stream);
    }

    public function removeWriteStream($stream)
    {
        $this->inner->removeWriteStream($stream);
    }

    public function addTimer($interval, $callback)
    {
        return $this->inner->addTimer($interval, $callback);
    }

    public function addPeriodicTimer($interval, $callback)
    {
        ++$this->periodicArmed;

        return $this->inner->addPeriodicTimer($interval, $callback);
    }

    public function cancelTimer(TimerInterface $timer)
    {
        $this->inner->cancelTimer($timer);
    }

    public function futureTick($listener)
    {
        ++$this->tickRegistrations;
        $this->futureTicks[] = $listener;
    }

    public function addSignal($signal, $listener)
    {
        $this->inner->addSignal($signal, $listener);
    }

    public function removeSignal($signal, $listener)
    {
        $this->inner->removeSignal($signal, $listener);
    }

    public function run()
    {
        ++$this->runCalls;
    }

    public function stop()
    {
    }
}

/**
 * PSR-7 fake for msteams-16 story one: any read is a LAW BREACH (the
 * declared-size refusal must happen before the body is touched).
 */
final class UnreadableTrackStream implements StreamInterface
{
    public int $reads = 0;

    public bool $closed = false;

    public function __toString(): string
    {
        return '';
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function tell(): int
    {
        return 0;
    }

    public function seek($offset, $whence = SEEK_SET): void
    {
    }

    public function rewind(): void
    {
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write($string): int
    {
        throw new \LogicException('not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read($length): string
    {
        $this->reads++;

        throw new \LogicException('the declared-size door must refuse before any body byte is read');
    }

    public function getContents(): string
    {
        $this->reads++;

        throw new \LogicException('getContents bypasses the streaming cap');
    }

    public function getMetadata($key = null)
    {
        return null;
    }

    public function eof(): bool
    {
        return false;
    }
}

/** PSR-7 fake for msteams-16 story two: endless zero bytes, counted. */
final class InfiniteZeroStream implements StreamInterface
{
    public int $totalRead = 0;

    public bool $closed = false;

    public function __toString(): string
    {
        return '';
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return null;
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function tell(): int
    {
        return 0;
    }

    public function seek($offset, $whence = SEEK_SET): void
    {
    }

    public function rewind(): void
    {
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write($string): int
    {
        throw new \LogicException('not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read($length): string
    {
        $this->totalRead += $length;

        return \str_repeat("\0", $length);
    }

    public function getContents(): string
    {
        throw new \LogicException('getContents bypasses the streaming cap');
    }

    public function getMetadata($key = null)
    {
        return null;
    }

    public function eof(): bool
    {
        return false;
    }
}

/** PSR-7 fake: a finite body read in caller-sized chunks. */
final class FiniteStream implements StreamInterface
{
    private int $at = 0;

    public bool $closed = false;

    public function __construct(private readonly string $bytes)
    {
    }

    public function __toString(): string
    {
        return $this->bytes;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function detach()
    {
        return null;
    }

    public function getSize(): ?int
    {
        return \strlen($this->bytes);
    }

    public function isSeekable(): bool
    {
        return false;
    }

    public function tell(): int
    {
        return $this->at;
    }

    public function seek($offset, $whence = SEEK_SET): void
    {
    }

    public function rewind(): void
    {
        $this->at = 0;
    }

    public function isWritable(): bool
    {
        return false;
    }

    public function write($string): int
    {
        throw new \LogicException('not writable');
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function read($length): string
    {
        $chunk = \substr($this->bytes, $this->at, $length);
        $this->at += \strlen($chunk);

        return $chunk;
    }

    public function getContents(): string
    {
        $rest = \substr($this->bytes, $this->at);
        $this->at = \strlen($this->bytes);

        return $rest;
    }

    public function getMetadata($key = null)
    {
        return null;
    }

    public function eof(): bool
    {
        return $this->at >= \strlen($this->bytes);
    }
}
