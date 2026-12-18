<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Sessions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Background\BackgroundPermissionRelay;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionRunner;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\BackgroundSupervisor;
use SugarCraft\Code\Background\HandshakeMajorUnknown;
use SugarCraft\Code\Background\SessionNotificationInterface;
use SugarCraft\Code\Tests\Support\HostProc;

final class BackgroundSupervisorTest extends TestCase
{
    private function makeAgent(): Agent
    {
        return new Agent(
            name: 'test-agent',
            description: 'Test agent',
            prompt: '',
            model: 'test-model',
            provider: 'test',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: true
        );
    }

    private function makeSession(string $id, BackgroundSessionStatus $status): BackgroundSession
    {
        $session = new BackgroundSession(
            id: $id,
            name: "Session $id",
            agent: $this->makeAgent(),
            task: 'test task',
            workingDirectory: '/tmp',
        );
        return $session->withStatus($status);
    }

    public function testHasActiveSessionsReturnsFalseWhenEmpty(): void
    {
        $supervisor = new BackgroundSupervisor();
        $this->assertFalse($supervisor->hasActiveSessions());
    }

    public function testHasActiveSessionsReturnsTrueWhenActiveSessionExists(): void
    {
        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        $supervisor->addSession($session);
        $this->assertTrue($supervisor->hasActiveSessions());
    }

    public function testGetActiveSessionsFiltersOnlyActive(): void
    {
        $supervisor = new BackgroundSupervisor();
        $active = $this->makeSession('s1', BackgroundSessionStatus::Running);
        $completed = $this->makeSession('s2', BackgroundSessionStatus::Completed);
        $supervisor->addSession($active);
        $supervisor->addSession($completed);

        $result = $supervisor->getActiveSessions();
        $this->assertCount(1, $result);
        $this->assertArrayHasKey('s1', $result);
        $this->assertArrayNotHasKey('s2', $result);
    }

    public function testTickMarksStalledSession(): void
    {
        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        // Force lastHeartbeat to 20 seconds ago via reflection
        $refl = new \ReflectionClass($session);
        $prop = $refl->getProperty('lastHeartbeat');
        $prop->setAccessible(true);
        $prop->setValue($session, time() - 20);
        $supervisor->addSession($session);

        $supervisor->tick();

        $this->assertSame(BackgroundSessionStatus::Stalled, $supervisor->getSession('s1')->status);
    }

    public function testTickUnmarksResumedSession(): void
    {
        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Stalled);
        // Heartbeat is now recent
        $session->recordHeartbeat();
        $supervisor->addSession($session);

        $supervisor->tick();

        $this->assertSame(BackgroundSessionStatus::Running, $supervisor->getSession('s1')->status);
    }

    public function testRemoveSession(): void
    {
        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        $supervisor->addSession($session);
        $supervisor->removeSession('s1');
        $this->assertNull($supervisor->getSession('s1'));
    }

    public function testASettledSessionLeavesMemoryOnceHandedOverAndPastTheRetention(): void
    {
        $supervisor = new BackgroundSupervisor();
        foreach (['done' => BackgroundSessionStatus::Completed, 'timed' => BackgroundSessionStatus::TimedOut, 'held' => BackgroundSessionStatus::Failed, 'run' => BackgroundSessionStatus::Running] as $id => $status) {
            $supervisor->addSession($this->makeSession($id, $status));
        }
        $supervisor->tick(1000);
        $supervisor->markAnnounced('done', 'timed', 'run');

        $supervisor->tick(1000 + BackgroundSupervisor::SETTLED_RETENTION_SECONDS - 1);
        foreach (['done', 'timed', 'held', 'run'] as $id) {
            $this->assertNotNull($supervisor->session($id), "{$id} is kept inside the retention");
        }

        $supervisor->tick(1000 + BackgroundSupervisor::SETTLED_RETENTION_SECONDS);
        $this->assertNull($supervisor->session('done'), 'a handed-over result leaves past the retention');
        $this->assertNull($supervisor->session('timed'), 'and so does a timed-out session, which no longer counts as active for good');
        $this->assertNotNull($supervisor->session('held'), 'a result still waiting to be handed over stays');
        $this->assertNotNull($supervisor->session('run'), 'a working session is never pruned');
        $this->assertArrayNotHasKey('timed', $supervisor->activeSessions());
    }

    public function testTheRetentionCountsFromTheHandOverNotFromTheFirstTickThatSawTheEnd(): void
    {
        $supervisor = new BackgroundSupervisor();
        $supervisor->addSession($this->makeSession('late', BackgroundSessionStatus::Completed));
        $supervisor->tick(1000);
        $supervisor->tick(7200);
        $this->assertNotNull($supervisor->session('late'), 'a result nobody handed over yet is not aged out');

        $supervisor->markAnnounced('late');
        $supervisor->tick(7200);
        $this->assertNotNull($supervisor->session('late'), 'the hand-over owns the full retention from the clock it was made on');

        $supervisor->tick(7200 + BackgroundSupervisor::SETTLED_RETENTION_SECONDS);
        $this->assertNull($supervisor->session('late'), 'it leaves a retention after the hand-over, not after the first tick that saw it settled');
    }

    public function testTheOldestHandedOverSessionsGoPastTheCap(): void
    {
        $supervisor = new BackgroundSupervisor();
        $count = BackgroundSupervisor::SETTLED_KEPT_MAX + 2;
        for ($i = 0; $i < $count; $i++) {
            $supervisor->addSession($this->makeSession("s{$i}", BackgroundSessionStatus::Completed));
            $supervisor->markAnnounced("s{$i}");
            $supervisor->tick(1000 + $i);
        }

        $this->assertNull($supervisor->session('s0'));
        $this->assertNull($supervisor->session('s1'));
        $this->assertNotNull($supervisor->session('s2'), 'the newest ones are kept up to the cap');
        $this->assertNotNull($supervisor->session('s' . ($count - 1)));
    }

    public function testAHeldSessionOutlivesTheCapAndTheRetentionUntilReleased(): void
    {
        $supervisor = new BackgroundSupervisor();
        $holder = new \stdClass();
        $supervisor->addSession($this->makeSession('held', BackgroundSessionStatus::Completed));
        $supervisor->markAnnounced('held');
        $supervisor->holdListed($holder, ['held']);
        $supervisor->tick(1000);
        for ($i = 0; $i < BackgroundSupervisor::SETTLED_KEPT_MAX + 1; $i++) {
            $supervisor->addSession($this->makeSession("s{$i}", BackgroundSessionStatus::Completed));
            $supervisor->markAnnounced("s{$i}");
        }
        $supervisor->tick(1000 + BackgroundSupervisor::SETTLED_RETENTION_SECONDS - 1);
        $this->assertNotNull($supervisor->session('held'), 'a listed row is not counted against the cap');

        $supervisor->tick(1000 + BackgroundSupervisor::SETTLED_RETENTION_SECONDS + 5);
        $this->assertNotNull($supervisor->session('held'), 'nor aged out while it is listed');

        $supervisor->holdListed($holder, []);
        $supervisor->tick(1000 + BackgroundSupervisor::SETTLED_RETENTION_SECONDS + 6);
        $this->assertNull($supervisor->session('held'), 'released, it goes');
    }

    public function testAnEndedSessionsElapsedTimeStopsWhenItSettled(): void
    {
        $session = new BackgroundSession(
            id: 'ended',
            name: 'Session ended',
            agent: $this->makeAgent(),
            task: 'test task',
            workingDirectory: '/tmp',
            createdAt: new \DateTimeImmutable('@1000'),
        );
        $session = $session->withStatus(BackgroundSessionStatus::TimedOut);
        $session->completedAt = new \DateTimeImmutable('@1030');

        $this->assertSame(30, $session->elapsedSeconds(), 'an ended row says how long it ran, not how long ago it started');
        $this->assertSame('30s', $session->elapsedDisplay());
    }

    public function testTheRetentionOutlastsTheLongestAgentListLinger(): void
    {
        $this->assertGreaterThanOrEqual(\SugarCraft\Code\Agents\Live\AgentLinger::MAX_SECONDS, BackgroundSupervisor::SETTLED_RETENTION_SECONDS);
    }

    public function testWithListenerReturnsClone(): void
    {
        $supervisor = new BackgroundSupervisor();
        $listener = new class implements SessionNotificationInterface {
            public bool $completedCalled = false;
            public function onSessionCompleted(BackgroundSession $session): void { $this->completedCalled = true; }
            public function onSessionFailed(BackgroundSession $session): void {}
            public function onSessionStalled(BackgroundSession $session): void {}
            public function onSessionResumed(BackgroundSession $session): void {}
            public function onSessionStreaming(BackgroundSession $session, string $chunk): void {}
        };
        $clone = $supervisor->withListener($listener);
        $this->assertNotSame($supervisor, $clone);
    }

    public function testReconnectReturnsEmptyWhenAlreadyReconnected(): void
    {
        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        $supervisor->addSession($session);

        // First reconnect returns the session
        $result1 = $supervisor->reconnect();
        $this->assertCount(1, $result1);

        // Second reconnect (already reconnected) returns empty
        $result2 = $supervisor->reconnect();
        $this->assertCount(0, $result2);
    }

    // =========================================================================
    // Daemon spawn plumbing (section 5 E3)
    // =========================================================================

    public function testParseHandshakeExtractsTheAuthenticatedCredentialTriple(): void
    {
        $token = bin2hex(random_bytes(16));
        // A7: the unversioned four-part line keeps parsing — it is a FULL
        // handshake, just one spoken before the version field existed — but
        // the parse now records which major it heard: an absent version field
        // is read as legacy major 1, never as silence about the protocol.
        $this->assertSame(
            ['sessionId' => 'sess_x', 'pid' => 4321, 'token' => $token, 'version' => 1],
            BackgroundSupervisor::parseHandshake("HELLO:sess_x:4321:{$token}\n"),
        );
    }

    public function testParseHandshakeRefusesTheLegacyUnauthenticatedForm(): void
    {
        // Audit M5: the pre-fix handshake was HELLO:<sessionId>:<pid> — first
        // connection trusted. It must parse to NULL (a refusal), never to a
        // lesser trust: an unauthenticated pid off the wire is exactly the
        // spoof the token field exists to defeat. A7 gave the line a version
        // field; it did not re-open this door.
        $this->assertNull(BackgroundSupervisor::parseHandshake("HELLO:sess_x:4321\n"));
    }

    public function testParseHandshakeRejectsMalformedCredentials(): void
    {
        // The pre-W3 daemon handshake was the bare session id — it carries no
        // pid, so it must fall back rather than be misread as one.
        $this->assertNull(BackgroundSupervisor::parseHandshake("sess_x\n"));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:sess_x:not-a-pid:abcd'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:sess_x:0:abcd'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:sess_x:4321:'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:sess_x:4321:zzzz'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:sess_x:4321:abcd:extra'));
        $this->assertNull(BackgroundSupervisor::parseHandshake(''));
    }

    public function testParseHandshakeAcceptsTheVersionedMajorTwoForm(): void
    {
        // A7: the greeting the daemon emits today carries its major version
        // right after HELLO:, so the gate can tell this protocol from the
        // pre-version one — and from one that does not exist yet.
        $token = bin2hex(random_bytes(16));
        $this->assertSame(
            ['sessionId' => 'sess_x', 'pid' => 4321, 'token' => $token, 'version' => 2],
            BackgroundSupervisor::parseHandshake("HELLO:v2:sess_x:4321:{$token}\n"),
        );
    }

    public function testParseHandshakeRefusesUnknownMajorsLoudly(): void
    {
        // A7: an unknown major is protocol skew, not garbage. The M5 rationale
        // (BackgroundSessionRunner) refuses silent fallbacks on the trust
        // channel, and laundering "a daemon newer than me" into the ordinary
        // malformed-line pile is exactly such a fallback — it must raise,
        // naming the major it heard. v1 is in the refusal list because the
        // legacy era never spoke a versioned wire at all: a peer claiming
        // "v1" is inventing a protocol, not describing an old one.
        foreach (['v0', 'v1', 'v3', 'v9999'] as $major) {
            $threw = null;
            try {
                BackgroundSupervisor::parseHandshake("HELLO:{$major}:sess_x:4321:abcdef0123456789\n");
            } catch (HandshakeMajorUnknown $error) {
                $threw = $error;
            }
            $this->assertNotNull($threw, "unknown major {$major} was accepted or silently refused");
            $this->assertSame($major, $threw->major);
        }
    }

    public function testParseHandshakeAppliesTheCredentialRulesToTheVersionedFormToo(): void
    {
        // The version field labels the protocol; it does not loosen a single
        // credential rule. Every shape that fails the legacy field rules must
        // fail the versioned one identically — a null refusal, never a throw
        // (these are malformed lines, not a recognizable newer protocol).
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:v2:sess_x:not-a-pid:abcdef0123456789'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:v2:sess_x:0:abcdef0123456789'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:v2:sess_x:4321:'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:v2:sess_x:4321:zzzz'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:v2:sess_x:4321:abcdef0123456789:extra'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:v2:sess_x:4321'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:v2:'));
    }

    public function testParseHandshakeTreatsNonVersionShapedFieldsAsLegacyIds(): void
    {
        // 'v'-prefixed identifiers that are NOT a major shape (double letter,
        // more than four digits) must keep walking the legacy path — a session
        // id may legally start with 'v', and stealing it as a version claim
        // would misparse a genuine greeting. Over-long digit runs also cannot
        // launder an unknown-major throw past the count rule: with five
        // payload fields the legacy arity check refuses before any trust.
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:vv2:sess_x:4321:abcdef0123456789'));
        $this->assertNull(BackgroundSupervisor::parseHandshake('HELLO:v99999:sess_x:4321:abcdef0123456789'));
        $this->assertSame(
            ['sessionId' => 'v99999', 'pid' => 4321, 'token' => 'abcdef0123456789', 'version' => 1],
            BackgroundSupervisor::parseHandshake("HELLO:v99999:4321:abcdef0123456789\n"),
        );
    }

    /**
     * The sidecar record for a handshake claiming a major this code cannot
     * speak (A7). Byte-pinned: the record is operator forensics, so its
     * shape is the contract — and it carries only the parse-validated
     * 'v'-plus-digits token, never free bytes off the wire.
     */
    public function testSpawnHandshakeRefusalRecordNamesTheUnknownMajor(): void
    {
        $this->assertSame(
            "[session:auth:refused] spawn-handshake unknown-major v3\n",
            BackgroundSupervisor::spawnHandshakeRefusalRecord('v3'),
        );
    }

    public function testSpawnAuthFailureMessageKeepsLegacyBytesAndNamesTheSkew(): void
    {
        // The pre-A7 timeout message survives byte-identical when no unknown
        // major was seen: whatever pins or greps the old failure keeps
        // working. When skew WAS seen, the user-facing failure says so —
        // naming the peer's claim and our own major from one definition.
        $this->assertSame(
            'Session process failed to authenticate on the IPC channel within timeout',
            BackgroundSupervisor::spawnAuthFailureMessage(null),
        );
        $this->assertSame(
            'Session process failed to authenticate on the IPC channel within timeout'
                . ' — a peer offered handshake major v3; this supervisor speaks ' . BackgroundSessionRunner::HANDSHAKE_MAJOR,
            BackgroundSupervisor::spawnAuthFailureMessage('v3'),
        );
    }

    public function testAutoloadPathResolvesToARealComposerAutoloader(): void
    {
        $path = BackgroundSupervisor::autoloadPath();
        $this->assertIsString($path);
        $this->assertFileExists($path);
    }

    public function testDaemonCodeBootstrapsTheRunnerWithTheSpawnedTask(): void
    {
        $code = (new BackgroundSupervisor())->buildSessionDaemonCode(
            socketPath: '/tmp/s.sock',
            bufferPath: '/tmp/s.buffer',
            tokenPath: '/tmp/s.token',
            sessionId: 'sess_x',
            task: 'summarize the audit',
            workingDirectory: '/tmp',
            provider: 'anthropic',
            model: 'claude-sonnet-4-6',
            timeoutSeconds: 60,
        );

        // The pre-W3 daemon never ran the task at all: it looped on
        // HEARTBEAT/RESUME/STOP and exited. These assertions fail against it.
        $this->assertStringContainsString('BackgroundSessionRunner::main', $code);
        $this->assertStringContainsString('summarize the audit', $code);
        $this->assertStringContainsString('require $autoload;', $code);
        $this->assertStringContainsString('pcntl_fork', $code);

        // Audit M5: the config carries the token PATH (world-readable argv must
        // never hold the secret bytes), and the daemon umask is owner-only —
        // the pre-fix `umask(0)` made every file the daemon touched public.
        $this->assertStringContainsString('tokenPath', $code);
        // The config rides json_encode, which escapes slashes — pin the
        // unescaped leaf of the path, not the full string.
        $this->assertStringContainsString('s.token', $code);
        $this->assertStringContainsString('umask(0o077)', $code);
        $this->assertStringNotContainsString('umask(0);', $code);
    }

    // ── ISS-004: the spawn's session mode rides the config ─────────────

    public function testDaemonCodeNamesTheSpawnModeOnlyWhenOneIsGiven(): void
    {
        $with = (new BackgroundSupervisor())->buildSessionDaemonCode(
            socketPath: '/tmp/s.sock',
            bufferPath: '/tmp/s.buffer',
            tokenPath: '/tmp/s.token',
            sessionId: 'sess_x',
            task: 't',
            workingDirectory: '/tmp',
            provider: 'anthropic',
            model: 'm',
            timeoutSeconds: 60,
            permissionMode: 'accept-edits',
        );
        $without = (new BackgroundSupervisor())->buildSessionDaemonCode(
            socketPath: '/tmp/s.sock',
            bufferPath: '/tmp/s.buffer',
            tokenPath: '/tmp/s.token',
            sessionId: 'sess_x',
            task: 't',
            workingDirectory: '/tmp',
            provider: 'anthropic',
            model: 'm',
            timeoutSeconds: 60,
        );

        // Top-level key, exactly once: the delegation block owns its own
        // permissionMode and a second copy of the SAME key inside it would
        // silently re-widen the bypass-inheritance the owner ruling protects.
        $this->assertSame(1, substr_count($with, '"permissionMode":"accept-edits"'));
        $this->assertStringNotContainsString('"permissionMode"', $without);
    }

    public function testTheWiredSpawnModeIsTypedAndReadableBack(): void
    {
        $supervisor = new BackgroundSupervisor();
        $this->assertNull($supervisor->spawnPermissionMode(), 'an unwired supervisor — every local TUI — keeps the daemon default');

        $supervisor->setSpawnPermissionMode(\SugarCraft\Code\Permissions\PermissionMode::Plan);
        $this->assertSame('plan', $supervisor->spawnPermissionMode());

        $supervisor->setSpawnPermissionMode(null);
        $this->assertNull($supervisor->spawnPermissionMode());
    }

    /**
     * The guard runs BEFORE any file is created: a spawn config carrying a
     * poison-pill mode would otherwise reach the daemon's fail-closed gate
     * resolution and die at the first heartbeat, after the supervisor had
     * already written its IPC files and index record.
     */
    public function testSpawnSessionRefusesAModeThatIsNotAModeBeforeTouchingTheFileSystem(): void
    {
        $tempRoot = sys_get_temp_dir() . '/bgmode_' . bin2hex(random_bytes(4));
        mkdir($tempRoot, 0o700);
        $supervisor = new BackgroundSupervisor(tempRoot: $tempRoot);

        try {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('not a permission mode: paln');
            $supervisor->spawnSession(
                name: 'n',
                agent: $this->makeAgent(),
                task: 't',
                workingDirectory: '/tmp',
                permissionMode: 'paln',
            );
        } finally {
            $this->assertSame(['.', '..'], scandir($tempRoot), 'no IPC directory, no records: refused before the first write');
            @rmdir($tempRoot);
        }
    }

    public function testTickTreatsAnAdvancingSessionBufferAsAHeartbeat(): void
    {
        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        $this->ageHeartbeat($session, 20);
        $supervisor->addSession($session);

        $bufferPath = tempnam(sys_get_temp_dir(), 'crush_bg_tick_');
        file_put_contents($bufferPath, "[session:heartbeat] pid=1\n");
        $this->setIpc($supervisor, 's1', $bufferPath);

        try {
            $supervisor->tick();
        } finally {
            @unlink($bufferPath);
        }

        $this->assertSame(BackgroundSessionStatus::Running, $supervisor->getSession('s1')->status);
    }

    public function testTickStillStallsASessionWhoseBufferStoppedMoving(): void
    {
        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        $supervisor->addSession($session);

        $bufferPath = tempnam(sys_get_temp_dir(), 'crush_bg_tick_');
        file_put_contents($bufferPath, "[session:heartbeat] pid=1\n");
        $this->setIpc($supervisor, 's1', $bufferPath);

        try {
            // First tick absorbs the initial mtime; the file never changes
            // afterwards, so the session must still be reported as stalled.
            $supervisor->tick();
            $this->ageHeartbeat($supervisor->getSession('s1'), 20);
            $supervisor->tick();
        } finally {
            @unlink($bufferPath);
        }

        $this->assertSame(BackgroundSessionStatus::Stalled, $supervisor->getSession('s1')->status);
    }

    public function testSpawnedSessionActuallyRunsItsTaskAndBecomesRetrievable(): void
    {
        foreach (['proc_open', 'pcntl_fork', 'posix_setsid', 'stream_socket_server'] as $fn) {
            if (!function_exists($fn)) {
                $this->markTestSkipped("{$fn}() unavailable");
            }
        }

        $previousCmd = getenv('CANDY_CODE_BACKEND_CMD');
        $previousProvider = getenv('CANDY_CODE_PROVIDER');
        putenv('CANDY_CODE_PROVIDER=');
        putenv('CANDY_CODE_BACKEND_CMD=cat >/dev/null; printf BGDONE42');

        $supervisor = new BackgroundSupervisor();
        $agent = new Agent(
            name: 'bg-agent',
            description: 'Background agent',
            prompt: '',
            model: '',
            provider: '',
            tools: [],
            skillNames: [],
            hooks: [],
            isActive: true,
        );

        try {
            $session = $supervisor->spawnSession(
                name: 'bg task',
                agent: $agent,
                task: 'run the background work',
                workingDirectory: sys_get_temp_dir(),
                timeoutSeconds: 30,
            );

            $ipc = (new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc'))
                ->getValue($supervisor)[$session->id];

            $deadline = microtime(true) + 20.0;
            $buffer = '';
            while (microtime(true) < $deadline) {
                $buffer = (string) @file_get_contents($ipc['bufferPath']);
                if (str_contains($buffer, '[session:daemon:exit]')) {
                    break;
                }
                usleep(100_000);
            }

            $this->assertStringContainsString('[session:task:start]', $buffer);
            $this->assertStringContainsString('BGDONE42', $buffer, 'the daemon never ran the task');
            $this->assertStringContainsString('[session:task:completed]', $buffer);

            // Wait for the daemon process itself to be gone so reconnect() sees
            // a settled session rather than a still-running one.
            while (microtime(true) < $deadline && posix_kill($ipc['pid'], 0)) {
                usleep(100_000);
            }

            $restored = $supervisor->reconnect();
            $this->assertArrayHasKey($session->id, $restored);
            $this->assertStringContainsString('BGDONE42', $restored[$session->id]->output);
            $this->assertSame(BackgroundSessionStatus::Completed, $restored[$session->id]->status);
        } finally {
            putenv($previousCmd === false ? 'CANDY_CODE_BACKEND_CMD' : 'CANDY_CODE_BACKEND_CMD=' . $previousCmd);
            putenv($previousProvider === false ? 'CANDY_CODE_PROVIDER' : 'CANDY_CODE_PROVIDER=' . $previousProvider);
            if (isset($ipc)) {
                @unlink($ipc['socketPath']);
                @unlink($ipc['bufferPath']);
                @unlink($ipc['bufferPath'] . '.log');
                // The token and the private directory too (audit BG-2): the
                // test suite was leaking one candy_code_bg_* dir per run.
                @unlink($ipc['tokenPath'] ?? '');
                @rmdir(dirname($ipc['bufferPath']));
            }
        }
    }

    public function testASpawnWithAPermissionWindowMintsItsAnswerFileBeforeTheDaemonStarts(): void
    {
        // F1 (ISS-004): the answer path is the servers, minted at spawn with
        // a nonce the daemon can only learn from this spawns config, and the
        // file is pre-created empty by the server itself. A granted-shell
        // sleeper inside the daemon cannot plant its answer somewhere else
        // and call it a channel — so the live spawn must prove the minted
        // file is really there, empty, before any daemon byte is written.
        foreach (['proc_open', 'pcntl_fork', 'posix_setsid', 'stream_socket_server'] as $fn) {
            if (!function_exists($fn)) {
                $this->markTestSkipped("{$fn}() unavailable");
            }
        }

        $previousCmd = getenv('CANDY_CODE_BACKEND_CMD');
        $previousProvider = getenv('CANDY_CODE_PROVIDER');
        putenv('CANDY_CODE_PROVIDER=');
        putenv('CANDY_CODE_BACKEND_CMD=cat >/dev/null; printf BGMINT77');

        $supervisor = new BackgroundSupervisor();

        try {
            $session = $supervisor->spawnSession(
                name: 'minted ask',
                agent: $this->makeAgent(),
                task: 'prove the mint',
                workingDirectory: sys_get_temp_dir(),
                timeoutSeconds: 30,
                permissionAskTimeout: 5.0,
            );

            $ipc = (new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc'))
                ->getValue($supervisor)[$session->id];
            $minted = $ipc['answerPath'] ?? null;

            $this->assertIsString($minted, 'a relay-armed spawn records its minted answer path');
            $this->assertTrue(
                BackgroundPermissionRelay::isMintedAnswerPath($ipc['bufferPath'], (string) $minted),
                'the recorded path must pass its own mint door',
            );
            $this->assertFileExists($minted, 'the server pre-creates the answer file empty');
            $this->assertSame('', (string) file_get_contents($minted));
            $this->assertSame(
                $minted,
                $supervisor->permissionAskChannel($session->id)['answerPath'] ?? null,
                'the channel the server answers into is the minted path, not the derived one',
            );
            $this->assertFileDoesNotExist(
                dirname($ipc['bufferPath']) . '/' . $session->id . '.answer',
                'the pre-F1 fixed name is not touched at all',
            );

            // Let the daemon finish so the fixture leaves no live child, then
            // sweep every file the spawn created (ask/mint included).
            $deadline = microtime(true) + 20.0;
            while (microtime(true) < $deadline && posix_kill($ipc['pid'], 0)) {
                usleep(100_000);
            }
            $buffer = (string) @file_get_contents($ipc['bufferPath']);
            $this->assertStringContainsString('BGMINT77', $buffer, 'the minted spawn still ran its task');
        } finally {
            putenv($previousCmd === false ? 'CANDY_CODE_BACKEND_CMD' : 'CANDY_CODE_BACKEND_CMD=' . $previousCmd);
            putenv($previousProvider === false ? 'CANDY_CODE_PROVIDER' : 'CANDY_CODE_PROVIDER=' . $previousProvider);
            if (isset($ipc)) {
                $dir = dirname($ipc['bufferPath']);
                @unlink($ipc['socketPath']);
                @unlink($ipc['bufferPath']);
                @unlink($ipc['bufferPath'] . '.log');
                @unlink($ipc['tokenPath'] ?? '');
                foreach ([$dir . '/' . ($session->id ?? '') . '.ask', (string) ($ipc['answerPath'] ?? '')] as $channelFile) {
                    if ($channelFile !== '') {
                        @unlink($channelFile);
                    }
                }
                @rmdir($dir);
            }
        }
    }

    public function testTickReapsAFinishedDaemonInsteadOfCallingItStalled(): void
    {
        $listener = new class implements SessionNotificationInterface {
            /** @var list<string> */
            public array $events = [];
            public function onSessionCompleted(BackgroundSession $session): void { $this->events[] = 'completed'; }
            public function onSessionFailed(BackgroundSession $session): void { $this->events[] = 'failed'; }
            public function onSessionStalled(BackgroundSession $session): void { $this->events[] = 'stalled'; }
            public function onSessionResumed(BackgroundSession $session): void { $this->events[] = 'resumed'; }
            public function onSessionStreaming(BackgroundSession $session, string $chunk): void {}
        };
        $supervisor = (new BackgroundSupervisor())->withListener($listener);
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        // A finished daemon stops touching its buffer, so the heartbeat looks
        // exactly as dead as a wedged one - the pid is what tells them apart.
        $this->ageHeartbeat($session, 20);
        $supervisor->addSession($session);

        $bufferPath = tempnam(sys_get_temp_dir(), 'crush_bg_reap_');
        file_put_contents(
            $bufferPath,
            "[session:task:start]\nthe background answer\n[session:task:completed]\n[session:daemon:exit]\n"
        );
        $this->setIpc($supervisor, 's1', $bufferPath, $this->deadPid());

        try {
            $supervisor->tick();
        } finally {
            @unlink($bufferPath);
        }

        $settled = $supervisor->getSession('s1');
        $this->assertSame(BackgroundSessionStatus::Completed, $settled->status);
        $this->assertSame("the background answer\n", $settled->output);
        $this->assertSame(['completed'], $listener->events);
        $this->assertSame([], $supervisor->getActiveSessions());
    }

    public function testTickReportsAFinishedDaemonThatNeverCompletedAsFailed(): void
    {
        $listener = new class implements SessionNotificationInterface {
            /** @var list<string> */
            public array $events = [];
            public function onSessionCompleted(BackgroundSession $session): void { $this->events[] = 'completed'; }
            public function onSessionFailed(BackgroundSession $session): void { $this->events[] = 'failed'; }
            public function onSessionStalled(BackgroundSession $session): void { $this->events[] = 'stalled'; }
            public function onSessionResumed(BackgroundSession $session): void { $this->events[] = 'resumed'; }
            public function onSessionStreaming(BackgroundSession $session, string $chunk): void {}
        };
        $supervisor = (new BackgroundSupervisor())->withListener($listener);
        $supervisor->addSession($this->makeSession('s1', BackgroundSessionStatus::Running));

        $bufferPath = tempnam(sys_get_temp_dir(), 'crush_bg_reap_');
        file_put_contents($bufferPath, "[session:task:start]\n[session:task:failed] provider refused\n");
        $this->setIpc($supervisor, 's1', $bufferPath, $this->deadPid());

        try {
            $supervisor->tick();
        } finally {
            @unlink($bufferPath);
        }

        $this->assertSame(BackgroundSessionStatus::Failed, $supervisor->getSession('s1')->status);
        $this->assertSame(['failed'], $listener->events);
    }

    public function testTickDoesNotFlapAStalledSessionBackToRunning(): void
    {
        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        $this->ageHeartbeat($session, 20);
        $supervisor->addSession($session);

        $supervisor->tick();
        $this->assertSame(BackgroundSessionStatus::Stalled, $supervisor->getSession('s1')->status);

        // Marking a session Stalled must not itself count as a heartbeat, or
        // the transcript fills with alternating stalled/running notices.
        $supervisor->tick();
        $this->assertSame(BackgroundSessionStatus::Stalled, $supervisor->getSession('s1')->status);
    }

    // =========================================================================
    // Audit M5 — IPC trust pins (spawn-side)
    // =========================================================================

    public function testSpawnedSessionIpcFilesAreOwnerPrivate(): void
    {
        foreach (['proc_open', 'pcntl_fork', 'posix_setsid', 'stream_socket_server', 'posix_getuid'] as $fn) {
            if (!function_exists($fn)) {
                $this->markTestSkipped("{$fn}() unavailable");
            }
        }

        $previousCmd = getenv('CANDY_CODE_BACKEND_CMD');
        $previousProvider = getenv('CANDY_CODE_PROVIDER');
        putenv('CANDY_CODE_PROVIDER=');
        putenv('CANDY_CODE_BACKEND_CMD=cat >/dev/null; printf PRIVDONE7');

        $supervisor = new BackgroundSupervisor();
        $ipc = null;

        try {
            $session = $supervisor->spawnSession(
                name: 'perms probe',
                agent: $this->makeAgent(),
                task: 'probe the permissions',
                workingDirectory: sys_get_temp_dir(),
                timeoutSeconds: 30,
            );
            $ipc = (new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc'))
                ->getValue($supervisor)[$session->id];

            // The pre-M5 shape was a world-visible socket + buffer sitting
            // loose in /tmp. Everything must now live inside one 0700 directory
            // and every file inside it must be 0600.
            $dir = dirname($ipc['socketPath']);
            $dirStat = stat($dir);
            $this->assertIsArray($dirStat);
            $this->assertSame(0o0700, $dirStat['mode'] & 0o777, 'IPC dir must be owner-only');
            $this->assertSame(posix_getuid(), $dirStat['uid']);

            foreach ([$ipc['tokenPath'], $ipc['bufferPath'], $ipc['bufferPath'] . '.log'] as $privateFile) {
                $fileStat = stat($privateFile);
                $this->assertIsArray($fileStat, "{$privateFile} missing");
                $this->assertSame(0o0600, $fileStat['mode'] & 0o777, "{$privateFile} must be owner-only");
            }

            $token = trim((string) file_get_contents($ipc['tokenPath']));
            $this->assertSame(32, strlen($token), 'token is bin2hex(random_bytes(16))');
            $this->assertTrue(ctype_xdigit($token));

            // Let the daemon finish so its own files settle before cleanup.
            $deadline = microtime(true) + 20.0;
            while (microtime(true) < $deadline && posix_kill($ipc['pid'], 0)) {
                usleep(100_000);
            }
        } finally {
            putenv($previousCmd === false ? 'CANDY_CODE_BACKEND_CMD' : 'CANDY_CODE_BACKEND_CMD=' . $previousCmd);
            putenv($previousProvider === false ? 'CANDY_CODE_PROVIDER' : 'CANDY_CODE_PROVIDER=' . $previousProvider);
            if ($ipc !== null) {
                @unlink($ipc['socketPath']);
                @unlink($ipc['bufferPath']);
                @unlink($ipc['bufferPath'] . '.log');
                @unlink($ipc['tokenPath']);
                @rmdir(dirname($ipc['socketPath']));
            }
        }
    }

    public function testStrangerCannotStopALiveSessionButTheTokenHolderCan(): void
    {
        foreach (['proc_open', 'pcntl_fork', 'posix_setsid', 'stream_socket_server'] as $fn) {
            if (!function_exists($fn)) {
                $this->markTestSkipped("{$fn}() unavailable");
            }
        }

        $previousCmd = getenv('CANDY_CODE_BACKEND_CMD');
        $previousProvider = getenv('CANDY_CODE_PROVIDER');
        // The worker sleeps, so the daemon stays alive and is serving clients
        // on its re-bound socket while this test attacks it.
        putenv('CANDY_CODE_PROVIDER=');
        putenv('CANDY_CODE_BACKEND_CMD=sleep 8; printf LATE99');

        $supervisor = new BackgroundSupervisor();
        $ipc = null;

        try {
            $session = $supervisor->spawnSession(
                name: 'stop probe',
                agent: $this->makeAgent(),
                task: 'hold while the socket is probed',
                workingDirectory: sys_get_temp_dir(),
                timeoutSeconds: 30,
            );
            $ipc = (new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc'))
                ->getValue($supervisor)[$session->id];

            // The supervisor closes its server after the handshake; the daemon
            // unlinks and re-binds the same path. Retry until it answers.
            $deadline = microtime(true) + 15.0;
            $daemon = @stream_socket_client('unix://' . $ipc['socketPath'], $errno, $errstr, 1.0);
            while ($daemon === false && microtime(true) < $deadline) {
                usleep(100_000);
                $daemon = @stream_socket_client('unix://' . $ipc['socketPath'], $errno, $errstr, 1.0);
            }
            $this->assertNotFalse($daemon, 'daemon never re-bound its socket');

            // (a) A cold STOP — the pre-M5 wire in full — must be refused in
            // silence: no reply, the daemon stays alive, and the buffer keeps
            // the forensic record.
            stream_set_timeout($daemon, 2);
            fwrite($daemon, "STOP\n");
            $reply = (string) fread($daemon, 4096);
            fclose($daemon);
            $this->assertStringNotContainsString('OK:stopping', $reply);

            $this->assertTrue(posix_kill($ipc['pid'], 0), 'refusal must not disturb the daemon');

            $buffer = (string) @file_get_contents($ipc['bufferPath']);
            $authDeadline = microtime(true) + 5.0;
            while (!str_contains($buffer, '[session:auth:refused]') && microtime(true) < $authDeadline) {
                usleep(100_000);
                $buffer = (string) @file_get_contents($ipc['bufferPath']);
            }
            $this->assertStringContainsString('[session:auth:refused]', $buffer);

            // (b) The same STOP behind the token the spawn minted is honoured.
            $token = trim((string) file_get_contents($ipc['tokenPath']));
            $daemon = stream_socket_client('unix://' . $ipc['socketPath'], $errno, $errstr, 2.0);
            $this->assertNotFalse($daemon, 'daemon socket vanished between probes');
            stream_set_timeout($daemon, 2);
            fwrite($daemon, BackgroundSessionRunner::AUTH_PREFIX . $token . "\nSTOP\n");
            $reply = (string) fread($daemon, 4096);
            fclose($daemon);
            $this->assertStringContainsString('OK:stopping', $reply);

            // And the stop actually lands: the worker is escalated and the
            // daemon logs the settled stop.
            $stopDeadline = microtime(true) + 15.0;
            while (!str_contains($buffer, '[session:task:stopped]') && microtime(true) < $stopDeadline) {
                usleep(100_000);
                $buffer = (string) @file_get_contents($ipc['bufferPath']);
            }
            $this->assertStringContainsString('[session:task:stopped]', $buffer);
        } finally {
            putenv($previousCmd === false ? 'CANDY_CODE_BACKEND_CMD' : 'CANDY_CODE_BACKEND_CMD=' . $previousCmd);
            putenv($previousProvider === false ? 'CANDY_CODE_PROVIDER' : 'CANDY_CODE_PROVIDER=' . $previousProvider);
            if ($ipc !== null) {
                @posix_kill($ipc['pid'], 15);
                @unlink($ipc['socketPath']);
                @unlink($ipc['bufferPath']);
                @unlink($ipc['bufferPath'] . '.log');
                @unlink($ipc['tokenPath']);
                @rmdir(dirname($ipc['socketPath']));
            }
        }
    }

    public function testRecycledPidWithWrongStartTimeIsNotKeptAlive(): void
    {
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('posix_kill() unavailable');
        }
        $realStart = BackgroundSupervisor::procStartTime(getmypid());
        if ($realStart === null) {
            $this->markTestSkipped('/proc start-time fingerprint unavailable');
        }

        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        $this->ageHeartbeat($session, 20);
        $supervisor->addSession($session);

        $bufferPath = tempnam(sys_get_temp_dir(), 'crush_bg_ident_');
        file_put_contents(
            $bufferPath,
            "[session:task:start]\nthe background answer\n[session:task:completed]\n[session:daemon:exit]\n"
        );

        try {
            // A LIVE pid (this test process) presented with someone else's
            // start time is the pid-reuse spoof: the number is running, but it
            // is not the session's daemon, so the session must settle from the
            // buffer rather than be kept Running on a stranger's liveness.
            $this->setIpc($supervisor, 's1', $bufferPath, getmypid(), $realStart + 1_000_000);
            $supervisor->tick();
            $this->assertSame(
                BackgroundSessionStatus::Completed,
                $supervisor->getSession('s1')->status,
                'a recycled pid must read as DEAD',
            );
        } finally {
            @unlink($bufferPath);
        }
    }

    public function testMatchingIdentityKeepsTheSessionAlive(): void
    {
        if (!function_exists('posix_kill')) {
            $this->markTestSkipped('posix_kill() unavailable');
        }
        $realStart = BackgroundSupervisor::procStartTime(getmypid());
        if ($realStart === null) {
            $this->markTestSkipped('/proc start-time fingerprint unavailable');
        }

        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        $this->ageHeartbeat($session, 20);
        $supervisor->addSession($session);

        $bufferPath = tempnam(sys_get_temp_dir(), 'crush_bg_ident_');
        file_put_contents($bufferPath, "[session:heartbeat] pid=1\n");
        $this->setIpc($supervisor, 's1', $bufferPath, getmypid(), $realStart);

        try {
            // Same fixture shape as the keep-alive refusal above, correct
            // identity this time: one tick absorbs the mtime as a heartbeat and
            // the session stays Running — the guard discriminates, it does not
            // simply kill every setIpc-installed session.
            $supervisor->tick();
            $this->assertSame(BackgroundSessionStatus::Running, $supervisor->getSession('s1')->status);
        } finally {
            @unlink($bufferPath);
        }
    }

    private function ageHeartbeat(BackgroundSession $session, int $seconds): void
    {
        $prop = new \ReflectionProperty(BackgroundSession::class, 'lastHeartbeat');
        $prop->setValue($session, time() - $seconds);
    }

    /**
     * Register IPC state for a session. The pid defaults to this very test
     * process so the session reads as a LIVE daemon — a dead pid is the
     * supervisor's completion signal and would settle the session instead.
     */
    private function setIpc(BackgroundSupervisor $supervisor, string $id, string $bufferPath, ?int $pid = null, ?int $startTime = null): void
    {
        $prop = new \ReflectionProperty(BackgroundSupervisor::class, 'sessionIpc');
        $ipc = $prop->getValue($supervisor);
        $ipc[$id] = [
            'socketPath' => $bufferPath . '.sock',
            'bufferPath' => $bufferPath,
            'pid' => $pid ?? getmypid(),
            'startTime' => $startTime,
        ];
        $prop->setValue($supervisor, $ipc);
    }

    /** A pid that is guaranteed to be gone: spawn a process and wait it out. */
    private function deadPid(): int
    {
        $proc = proc_open(
            escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('exit(0);'),
            [['file', HostProc::devNull(), 'r'], ['file', HostProc::devNull(), 'a'], ['file', HostProc::devNull(), 'a']],
            $pipes
        );
        $this->assertIsResource($proc);
        $pid = (int) proc_get_status($proc)['pid'];
        proc_close($proc);

        return $pid;
    }

    public function testOnSessionStreamingAppendsOutput(): void
    {
        $supervisor = new BackgroundSupervisor();
        $session = $this->makeSession('s1', BackgroundSessionStatus::Running);
        $supervisor->addSession($session);

        // Simulate streaming chunks
        $supervisor->onSessionStreaming($session, 'Hello, ');
        $supervisor->onSessionStreaming($session, 'World!');

        // Verify output is accumulated in the session stored in supervisor
        $updatedSession = $supervisor->getSession('s1');
        $this->assertSame('Hello, World!', $updatedSession->output);
    }

    /**
     * isProcessRunning() ends in a signal-0 probe, and on a build without
     * ext-posix that probe does not exist: the liveness check must answer
     * from procfs instead of fataling on an undefined posix_kill(). `php -n`
     * loads no shared extensions, which is the posix-less build this guards.
     * Both polarities run in the same child — a live pid (the child itself)
     * and a pid the kernel does not list — so "true" is not an accident of a
     * check that answers true for everything.
     */
    public function testLivenessWithoutPosixAnswersFromProcfs(): void
    {
        if (!is_readable('/proc/self/stat')) {
            $this->markTestSkipped('procfs is not mounted; the posix-less witness is procfs');
        }

        $autoload = \dirname(__DIR__, 2) . '/vendor/autoload.php';
        $code = 'require ' . var_export($autoload, true) . ';'
            . '$s = new ' . BackgroundSupervisor::class . '();'
            . '$m = new ReflectionMethod($s, "isProcessRunning");'
            . '$gone = 1; while (file_exists("/proc/" . $gone)) { $gone++; }'
            . 'echo json_encode(["posix" => function_exists("posix_kill"),'
            . ' "self" => $m->invoke($s, getmypid()), "gone" => $m->invoke($s, $gone)]);';

        $process = proc_open(
            [PHP_BINARY, '-n', '-r', $code],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        $decoded = json_decode($out, true);
        $this->assertSame(0, $exit, "the posix-less liveness check failed:\n" . $out . $err);
        $this->assertIsArray($decoded, "the probe reported nothing usable:\n" . $out . $err);
        $this->assertFalse($decoded['posix'], 'php -n still loaded ext-posix; this probe cannot see the guard');
        $this->assertTrue($decoded['self'], 'a running process read as not running');
        $this->assertFalse($decoded['gone'], 'a pid the kernel does not list read as running');
    }
}
