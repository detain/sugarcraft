<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools\Script;

use SugarCraft\Code\Support\PrivateDir;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Tools\Sandbox\SandboxBackend;
use SugarCraft\Core\Util\Proc\BoundedShutdown;

/**
 * The engine half of Code Mode: run one model-written PHP script in a child
 * whose ONLY channel to the outside world is a tool bridge on descriptor 3.
 *
 * ## Why a child at all
 *
 * One model call can then chain many tool calls — the script computes between
 * calls instead of round-tripping the conversation per call — while every
 * effect still passes, per call, through a closure the CALLER injected. This
 * class deliberately holds no policy: it knows no PermissionGate, no hook
 * chain, no session. The wiring step (`Script` as a catalog tool) hands in a
 * `$dispatch` that routes through the SAME gate the in-process tools use, and
 * a runner that validated anything of its own would be the second validator
 * this plan has repeatedly treated as the bug. What the engine owes is only
 * this: every well-formed `call` frame reaches dispatch exactly once, in
 * order, and nothing malformed or over-budget ever reaches it at all.
 *
 * ## The shape of the run
 *
 * The script is staged 0600 in a private, random-named scratch directory under
 * the system temp dir; the child is `PHP_BINARY` with `-n` (core PHP plus
 * json — see {@see ScriptPrelude}) execed through
 * {@see ProcessContainment::spawnSpec} with {@see ProcessContainment::scrubbedEnv()},
 * optionally behind a {@see SandboxBackend} the caller supplies (its argv
 * makes the scratch the only writable root and the project read-only; the
 * no-network promise is the CALLER's choice of backend, exactly like Bash's).
 * {@see ScriptBridgeSocket} carries the NDJSON bridge: a unix socketpair on
 * POSIX (the child's end arrives as descriptor 3), and a token-gated loopback
 * dial-in on Windows, where no descriptor past 2 reaches the child. The
 * parent's own end is {@see ProcessContainment::closeOnExec()}-ed where that
 * applies, so no descendant inherits it.
 * The loop is `stream_select` over stdout, stderr and the bridge in
 * {@see SLICE_SECONDS} slices (the bridge's write side joins while an answer
 * larger than the socket buffer is still draining to the child), calling
 * `$onWait` once per slice so an embedder
 * (the serve loop, a TUI) can pump its own machinery while the script runs.
 *
 * ## Bounds — process bounds, not LLM bounds, so the timeout ban is untouched
 *
 * The wall clock counts SCRIPT time only: it pauses while a bridged call is
 * in flight, so a permission ask or a long inner Bash never kills the script.
 * On expiry the recorded group gets TERM, then KILL, via the standard ladder.
 * Frames are capped at {@see ScriptBridge::MAX_BRIDGE_FRAME_BYTES}, calls at
 * {@see MAX_CALLS}, stdout and stderr tails at {@see MAX_OUTPUT_BYTES} each
 * and the return value at {@see MAX_RETURN_BYTES}. No cap cuts silently:
 * every breach is a named entry on {@see ScriptRun}, and the tail that
 * survives is the TAIL (dropped bytes counted from the front).
 *
 * ## Teardown
 *
 * Every path out of the spawn — normal end, expiry, dispatch blowup, a throw
 * from this method's own bookkeeping — runs the reaper on the child with the
 * group id measured at signal time, closes every descriptor, and deletes
 * the scratch directory, all in the one `finally` of {@see run()} (the spawn
 * deliberately lives in `run()` itself because that finally is what the
 * SHORT receipt row in tests/Support/DescriptorInheritanceGuardTest.php is
 * keyed on).
 */
final class ScriptRunner
{
    /** One `stream_select` slice; `$onWait` rides once per slice. */
    public const SLICE_SECONDS = 0.2;

    /** Bridged tool calls permitted per run; the next one is refused. */
    public const MAX_CALLS = 256;

    /** Bytes kept (the TAIL) of each of stdout and stderr. */
    public const MAX_OUTPUT_BYTES = 65_536;

    /** The cap on the script's JSON return frame, in bytes. */
    public const MAX_RETURN_BYTES = 65_536;

    /**
     * The most a loopback run's capture file may hold. Only the tail is kept
     * in memory, but the file is on disk and the child writes it unpaused, so
     * the size is what bounds the disk, not the tail; past it the run is ended.
     */
    public const MAX_CAPTURE_BYTES = 16_777_216;

    /** Consecutive `stream_select()` failures ridden out before giving up. */
    private const MAX_SELECT_FAILURES = 50;

    /**
     * Run $code as $chdir against the injected dispatch/catalog pair.
     *
     * @param \Closure(string, array<array-key, mixed>): array{content?: string, isError?: bool} $dispatch
     *        invoked once per accepted `call` frame; its result shape is the
     *        bridge's `{content,isError}` contract, and the contract says
     *        content IS A STRING: a dispatcher that answers with any other
     *        shape is answered with a named error frame for THAT call — the
     *        same voice as a throw (below) — never as a silent empty success
     *        (PHPD-03; unreachable while `ToolResult::content()` is typed
     *        `: string`, live the day that contract widens). The caller owns
     *        everything it does — gate, hooks, ledger — and this runner calls
     *        it on no other path. A throw from dispatch is answered as an
     *        error frame for THAT call (the bridge must not die mid-run) and
     *        never replays.
     * @param \Closure(): list<array{name: string, signature?: string}> $catalog
     *        invoked per `list` frame; the budgeted one-line signatures
     *        Code Mode's `tools()` shows.
     * @param SandboxBackend|null $jail null runs unjailed — legal because
     *        the runner holds no policy and the caller decides what absence
     *        of a jail means; a named backend whose binary cannot resolve on
     *        this host refuses WITHOUT spawning (a deeper "does it start?"
     *        probe belongs to the caller's capture path, not a second spawn
     *        site here).
     * @param float $wallSeconds SCRIPT-time ceiling; paused across dispatch,
     *        never a request timeout.
     * @param (\Closure(): void)|null $onWait called once per select slice.
     */
    public static function run(
        string $code,
        string $chdir,
        \Closure $dispatch,
        \Closure $catalog,
        ?SandboxBackend $jail,
        float $wallSeconds,
        ?\Closure $onWait = null,
    ): ScriptRun {
        if (!is_dir($chdir)) {
            return ScriptRun::refused('the working directory ' . $chdir . ' does not exist');
        }

        if ($jail !== null && $jail->resolvedBinary() === '') {
            return ScriptRun::refused(
                'the ' . $jail->name() . ' jail binary was not found on this host, so the script '
                    . 'would run OUTSIDE its jail; refusing rather than promising a fence that is not there',
            );
        }

        $scratch = sys_get_temp_dir() . '/candy-code-script-' . bin2hex(random_bytes(8));
        $staged = $scratch . '/script.php';
        try {
            PrivateDir::ensure($scratch, 'script scratch');
            $head = ltrim($code);
            $payload = $head !== '' && !str_starts_with($head, '<?php') ? "<?php\n" . $code : $code;
            if (@file_put_contents($staged, $payload, LOCK_EX) === false) {
                return ScriptRun::refused('the scratch directory rejected the staged script');
            }
            @chmod($staged, 0o600);
        } catch (\Throwable $t) {
            self::discardScratch($scratch);

            return ScriptRun::refused('script staging failed: ' . get_class($t) . ': ' . $t->getMessage());
        }

        // The loopback shape is reachable only without a network-unsharing
        // jail: bubblewrap's --unshare-all takes the loopback with it, so a
        // jailed script on that host would run with no bridge at all.
        if ($jail !== null && ScriptBridgeSocket::usesLoopback()) {
            self::discardScratch($scratch);

            return ScriptRun::refused(
                'the tool bridge runs over loopback on this host, which the ' . $jail->name()
                    . ' jail unshares; refusing rather than running a jailed script with no bridge',
            );
        }

        $transport = ScriptBridgeSocket::open();
        if ($transport === null) {
            self::discardScratch($scratch);

            return ScriptRun::refused('the tool bridge could not be opened on this host');
        }

        $argv = [
            ...($jail?->argv($scratch, false, null, $chdir) ?? []),
            \PHP_BINARY,
            '-n',
            '-d',
            'display_errors=stderr',
            '-d',
            'memory_limit=256M',
            '-r',
            ScriptPrelude::source(),
            '--',
            $staged,
        ];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        if ($transport->childDescriptor() !== null) {
            $descriptors[3] = $transport->childDescriptor();
        }
        // On the loopback shape the child's output goes to files in the
        // private scratch and the parent tails them. A proc pipe cannot be
        // read safely on Windows: stream_select reports every pipe ready
        // whether or not it holds data, so a read of an empty stdout blocks
        // until the child exits, and a child waiting on its bridge answer
        // never exits. Sockets keep the select loop; files never block.
        $fileCapture = $transport->isLoopback();
        if ($fileCapture) {
            $descriptors[1] = ['file', $scratch . '/stdout', 'w'];
            $descriptors[2] = ['file', $scratch . '/stderr', 'w'];
        }
        $pipes = [];
        $process = @\proc_open(
            ProcessContainment::spawnSpec($argv),
            $descriptors,
            $pipes,
            $chdir,
            // The bridge endpoint is this run's only child-environment write, and
            // the variable name stays a literal here so the environment page's
            // census can place it (EnvReadScanner reads scrubbedEnv maps as exports).
            ProcessContainment::scrubbedEnv(
                $transport->isLoopback() ? ['CANDY_CODE_SCRIPT_BRIDGE' => $transport->endpoint()] : [],
            ),
        );

        $exitCode = -1;
        // The group id is measured AT SIGNAL TIME in the finally, never here:
        // MEASURED (GitCommandHandlers.php's own comment records it), a
        // groupId() taken immediately after the spawn answers null because
        // the setsid wrapper has not reached setsid(2) yet, and the kill then
        // reaches the script leader alone while its children survive. The
        // finally's reap covers every path, spawn failures included, and a
        // null answer there degrades to proc_terminate — the correct answer
        // for a child that never led a group.
        $stdout = '';
        $stderr = '';
        $stdoutDropped = 0;
        $stderrDropped = 0;
        $calls = [];
        $capBreaches = [];
        $notes = [];
        $return = null;
        $timedOut = false;
        $captureExceeded = false;
        $spawnFailed = false;
        $bridgeFailed = false;
        $parentEnd = null;
        $captureFiles = [];

        try {
            // attach() consumes the child's stdin (on the loopback shape it
            // carries the token, then the pipe closes) and drops the parent's
            // copy of the child's socket end, or no bridge read would ever see EOF.
            $parentEnd = \is_resource($process) ? $transport->attach($process, $pipes[0]) : null;
            if (!\is_resource($process)) {
                $spawnFailed = true;
            } elseif ($parentEnd === null) {
                $bridgeFailed = true;
            } else {
                $bridge = new ScriptBridge();
                if ($fileCapture) {
                    $captureFiles = [
                        'stdout' => @\fopen($scratch . '/stdout', 'rb'),
                        'stderr' => @\fopen($scratch . '/stderr', 'rb'),
                    ];
                    $readable = ['bridge' => $parentEnd] + $captureFiles;
                } else {
                    $readable = ['bridge' => $parentEnd, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
                }
                foreach ($readable as $stream) {
                    stream_set_blocking($stream, false);
                }
                $eof = ['bridge' => false, 'stdout' => false, 'stderr' => false];
                $startedAt = microtime(true);
                $pausedSeconds = 0.0;
                $callCount = 0;
                $selectFailures = 0;
                // Bytes owed to the child, oldest first. The bridge end is
                // non-blocking, so one fwrite() of a frame larger than the
                // socket's send buffer writes only a PREFIX: MEASURED on a
                // host with the stock 208 KiB wmem_default, a clipped 1 MiB
                // response lost its tail and newline, the child's fgets()
                // waited for a line that never came, and the wall clock
                // killed a script that had done nothing wrong (exit -1). The
                // remainder therefore rides here and drains through the
                // select loop's write set as the child reads.
                $outbox = '';
                // While anything is owed, no further frame is decoded and the
                // bridge is not read: the prelude never sends before it has
                // its answer, and a script that writes without reading must
                // not grow parent memory without bound — it stalls itself,
                // and its own clock ends it.
                $pump = static function () use (
                    $bridge,
                    $dispatch,
                    $catalog,
                    $parentEnd,
                    &$callCount,
                    &$calls,
                    &$capBreaches,
                    &$notes,
                    &$return,
                    &$pausedSeconds,
                    &$outbox,
                ): void {
                    while ($outbox === '' && ($frame = $bridge->next()) !== null) {
                        $frameBytes = $bridge->lastFrameBytes();
                        $pauseStart = microtime(true);
                        $return = self::handleFrame(
                            $frame,
                            $frameBytes,
                            $dispatch,
                            $catalog,
                            $callCount,
                            $outbox,
                            $calls,
                            $capBreaches,
                            $notes,
                            $return,
                        );
                        $pausedSeconds += microtime(true) - $pauseStart;
                        $outbox = self::flush($parentEnd, $outbox);
                    }
                };

                while (true) {
                    $elapsed = (microtime(true) - $startedAt) - $pausedSeconds;
                    if ($elapsed >= $wallSeconds) {
                        $timedOut = true;
                        break;
                    }

                    if ($onWait !== null) {
                        $onWait();
                    }

                    // Frames decoded while an earlier answer was still
                    // draining are acted on the moment the outbox empties.
                    $pump();

                    if ($fileCapture) {
                        // The status is read BEFORE the drain: a child seen
                        // exited has written everything it will, so the drain
                        // that follows is the last one. The loop ends only
                        // once the bridge has reached EOF as well, so a final
                        // return frame still in the socket is read first.
                        // While the child runs a drain reads one chunk per file, so
                        // the wall clock above is re-read every pass: a child that
                        // writes without pause cannot hold the loop past its budget.
                        $childRunning = (bool) (\proc_get_status($process)['running'] ?? false);
                        foreach ($captureFiles as $name => $handle) {
                            if (!\is_resource($handle)) {
                                continue;
                            }
                            // The file is on disk, so a child writing freely could
                            // fill it within the wall clock; past the cap the run
                            // ends and the process group is terminated below.
                            $size = (int) (\fstat($handle)['size'] ?? 0);
                            if ($size > self::MAX_CAPTURE_BYTES) {
                                // The tail kept is the file's own last window, not
                                // whatever the drains had reached before the breach.
                                $from = max(0, $size - self::MAX_OUTPUT_BYTES);
                                \fseek($handle, $from);
                                $window = (string) \stream_get_contents($handle);
                                if ($name === 'stdout') {
                                    $stdout = $window;
                                    $stdoutDropped = $from;
                                } else {
                                    $stderr = $window;
                                    $stderrDropped = $from;
                                }
                                $captureExceeded = true;
                                continue;
                            }
                            for ($pass = 0; !$childRunning || $pass < 1; $pass++) {
                                $chunk = @\fread($handle, 65_536);
                                if ($chunk === false || $chunk === '') {
                                    break;
                                }
                                if ($name === 'stdout') {
                                    [$stdout, $stdoutDropped] = self::appendTail($stdout, $chunk, $stdoutDropped);
                                } else {
                                    [$stderr, $stderrDropped] = self::appendTail($stderr, $chunk, $stderrDropped);
                                }
                            }
                        }
                        if ($captureExceeded || (!$childRunning && $eof['bridge'])) {
                            break;
                        }
                    }

                    $slice = min(self::SLICE_SECONDS, max($wallSeconds - $elapsed, 0.001));
                    $watch = [];
                    foreach ($readable as $name => $stream) {
                        if ($eof[$name] || ($name === 'bridge' && $outbox !== '') || ($fileCapture && $name !== 'bridge')) {
                            continue;
                        }
                        $watch[] = $stream;
                    }
                    /** @var list<resource>|null $write stream_select() narrows it to the ready set, so it may come back empty */
                    $write = $outbox !== '' ? [$parentEnd] : null;
                    if ($watch === [] && $write === null) {
                        if (!$fileCapture) {
                            break;
                        }
                        // The bridge has closed while the child is still exiting:
                        // nothing to select on, so pace the wait and keep the clock.
                        \usleep((int) (self::SLICE_SECONDS * 1_000_000));
                        continue;
                    }

                    $except = null;
                    $seconds = (int) $slice;
                    $micros = (int) (($slice - $seconds) * 1_000_000);
                    $ready = @stream_select($watch, $write, $except, $seconds, $micros);
                    if ($ready === false) {
                        if (++$selectFailures > self::MAX_SELECT_FAILURES) {
                            $timedOut = true;
                            $notes[] = 'stream_select failed repeatedly; the run was abandoned as timed out';
                            break;
                        }
                        continue;
                    }
                    $selectFailures = 0;

                    if ($write !== null && $write !== []) {
                        $outbox = self::flush($parentEnd, $outbox);
                    }

                    foreach ($readable as $name => $stream) {
                        if (!in_array($stream, $watch, true)) {
                            continue;
                        }
                        $chunk = @fread($stream, 65_536);
                        if ($chunk === false || $chunk === '') {
                            $eof[$name] = feof($stream);
                            continue;
                        }

                        if ($name === 'bridge') {
                            $bridge->feed($chunk);
                            $pump();
                            if ($bridge->discardingOversize()) {
                                // A child streaming past a cap without
                                // terminating a frame: the breach is NAMED
                                // the moment it is real (the byte count
                                // accrues when the line closes), and the
                                // clock — which is running — will end it.
                                $capBreaches['frame'] ??= 0;
                            }
                            $over = $bridge->takeOversizeBytes();
                            if ($over > 0) {
                                $capBreaches['frame'] = ($capBreaches['frame'] ?? 0) + $over;
                            }
                            continue;
                        }

                        if ($name === 'stdout') {
                            [$stdout, $stdoutDropped] = self::appendTail($stdout, $chunk, $stdoutDropped);
                            continue;
                        }
                        [$stderr, $stderrDropped] = self::appendTail($stderr, $chunk, $stderrDropped);
                    }

                    if (array_filter($eof) === $eof) {
                        break;
                    }
                }
            }
        } finally {
            foreach ($captureFiles as $handle) {
                if (\is_resource($handle)) {
                    \fclose($handle);
                }
            }
            // Releases the listener and any child end still open: the success
            // path already dropped the child end inside attach(), and bridge
            // EOF depends on that.
            $transport->close();
            foreach ([$parentEnd, $pipes[0] ?? null, $pipes[1] ?? null, $pipes[2] ?? null] as $stream) {
                if (\is_resource($stream)) {
                    fclose($stream);
                }
            }
            // THE reap, on every path, called UNCONDITIONALLY at the
            // finally's own level: BoundedShutdown::terminateBounded() is idempotent by
            // contract (a false handle answers null), and the depth-keyed
            // ChildLifetimeScanner reads an if-wrapped closer as conditional.
            // The group id is measured HERE, at signal time, where the
            // kernel's answer is current: at expiry the child is alive by
            // definition (the loop saw it running), and after its exit the
            // zombie's pgid still reads until proc_close reaps it — so a
            // self-exited script's surviving children ride the group kill
            // too. The id rides the standard ladder (TERM, bounded wait,
            // KILL, bounded wait), then proc_close.
            $exitCode = BoundedShutdown::terminateBounded($process, groupPid: ProcessContainment::groupId($process)) ?? -1;
            self::discardScratch($scratch);
        }

        if ($spawnFailed) {
            return ScriptRun::refused('the script child could not be spawned');
        }

        if ($bridgeFailed) {
            return ScriptRun::refused('the script child never opened the tool bridge');
        }

        if ($stdoutDropped > 0) {
            $capBreaches['stdout'] = ($capBreaches['stdout'] ?? 0) + $stdoutDropped;
        }
        if ($stderrDropped > 0) {
            $capBreaches['stderr'] = ($capBreaches['stderr'] ?? 0) + $stderrDropped;
        }
        if ($timedOut) {
            $notes[] = 'the script wall clock expired; the process group was terminated';
        }
        if ($captureExceeded) {
            $notes[] = 'the script wrote more than ' . self::MAX_CAPTURE_BYTES
                . ' bytes to stdout or stderr; the process group was terminated';
        }

        return new ScriptRun(
            stdout: $stdout,
            stderr: $stderr,
            exitCode: $exitCode,
            return: $return,
            calls: $calls,
            timedOut: $timedOut,
            refusal: null,
            capBreaches: $capBreaches,
            notes: $notes,
        );
    }

    /**
     * Act on one decoded frame; returns the possibly-updated return value.
     *
     * Every refusal path here — over-budget call, unknown method, malformed
     * frame the bridge synthesised — answers the child and NEVER touches
     * dispatch: the dispatcher runs exactly once per accepted `call` frame,
     * which is the property the pairing test pins.
     *
     * @param array<string, mixed> $frame
     * @param array<string, int>   $capBreaches in-out: named breaches
     * @param list<array<string, mixed>> $calls in-out: the ledger
     * @param string               $outbox in-out: bytes owed to the child;
     *                               every answer is appended, never written
     *                               here (see {@see flush()})
     * @param list<string>         $notes in-out
     */
    private static function handleFrame(
        array $frame,
        int $frameBytes,
        \Closure $dispatch,
        \Closure $catalog,
        int &$callCount,
        string &$outbox,
        array &$calls,
        array &$capBreaches,
        array &$notes,
        mixed $return,
    ): mixed {
        $id = isset($frame['id']) && is_int($frame['id']) ? $frame['id'] : null;

        if (array_key_exists('error', $frame) && !array_key_exists('method', $frame)) {
            // A bridge-synthesised refusal (malformed or oversized line). The
            // id, if the bytes named one, gets the echo; an uncorrelatable
            // one answers id null and the prelude surfaces it to the script.
            self::writeFrame($outbox, ScriptBridge::encode(ScriptBridge::errorFrame($id, (string) $frame['error'])));

            return $return;
        }

        switch ($frame['method'] ?? null) {
            case 'call':
                $name = (string) ($frame['params']['name'] ?? '');
                if ($callCount >= self::MAX_CALLS) {
                    $capBreaches['calls'] = ($capBreaches['calls'] ?? 0) + 1;
                    $line = ScriptBridge::encode(ScriptBridge::errorFrame(
                        $id,
                        'script-runner: call budget of ' . self::MAX_CALLS . ' exceeded',
                    ));
                    self::writeFrame($outbox, $line);
                    $calls[] = ['name' => $name, 'outcome' => ScriptRun::OUTCOME_DENIED, 'bytes' => $frameBytes + strlen($line)];

                    return $return;
                }
                $callCount++;

                $arguments = is_array($frame['params']['arguments'] ?? null) ? $frame['params']['arguments'] : [];
                try {
                    $result = $dispatch($name, $arguments);
                } catch (\Throwable $t) {
                    $result = ['content' => 'script-runner: dispatch raised ' . get_class($t), 'isError' => true];
                    $notes[] = 'dispatch raised ' . get_class($t) . ' for tool ' . $name;
                }
                if (!is_array($result)) {
                    $result = ['content' => 'script-runner: dispatch returned no result', 'isError' => true];
                }

                $rawContent = $result['content'] ?? null;
                if (is_string($rawContent)) {
                    $content = $rawContent;
                    $isError = (bool) ($result['isError'] ?? false);
                } else {
                    // PHPD-03: a dispatcher that answered with non-string
                    // content broke the shape contract; that is named in the
                    // same voice as the raised-throw and no-result arms
                    // above, never delivered as a silent empty success.
                    // Unreachable while ToolResult::content() is typed
                    // string — it is the loud belt for the contract widening.
                    $content = 'script-runner: ' . $name . ' answered with non-string content; tool result content must be a string, got ' . gettype($rawContent);
                    $isError = true;
                }
                [$line, $dropped] = self::boundedResponseLine((int) ($id ?? 0), $content, $isError);
                if ($dropped > 0) {
                    $capBreaches['response'] = ($capBreaches['response'] ?? 0) + $dropped;
                }
                self::writeFrame($outbox, $line);
                $calls[] = [
                    'name' => $name,
                    'outcome' => $isError ? ScriptRun::OUTCOME_ERROR : ScriptRun::OUTCOME_OK,
                    'bytes' => $frameBytes + strlen($line),
                ];

                return $return;

            case 'list':
                try {
                    $rows = $catalog();
                } catch (\Throwable $t) {
                    self::writeFrame($outbox, ScriptBridge::encode(ScriptBridge::errorFrame(
                        $id,
                        'script-runner: catalog raised ' . get_class($t),
                    )));

                    return $return;
                }
                $tools = [];
                $listDropped = 0;
                foreach (is_array($rows) ? $rows : [] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $tools[] = ['name' => (string) ($row['name'] ?? ''), 'signature' => (string) ($row['signature'] ?? '')];
                }
                // The list rides the same frame cap as everything else: rows
                // past the cap are dropped from the END (the catalog is
                // ordered by the caller) and the drop is named.
                $line = ScriptBridge::encode(['id' => $id, 'result' => ['tools' => $tools]]);
                while (strlen($line) > ScriptBridge::MAX_BRIDGE_FRAME_BYTES && $tools !== []) {
                    $droppedRow = array_pop($tools);
                    $listDropped += strlen(ScriptBridge::encode(['name' => $droppedRow['name'], 'signature' => $droppedRow['signature']]));
                    $line = ScriptBridge::encode(['id' => $id, 'result' => ['tools' => $tools]]);
                }
                if ($listDropped > 0) {
                    $capBreaches['response'] = ($capBreaches['response'] ?? 0) + $listDropped;
                }
                self::writeFrame($outbox, $line);

                return $return;

            case 'return':
                if ($frameBytes > self::MAX_RETURN_BYTES) {
                    $capBreaches['return'] = ($capBreaches['return'] ?? 0) + ($frameBytes - self::MAX_RETURN_BYTES);
                    $notes[] = 'the script return frame exceeded the ' . self::MAX_RETURN_BYTES . ' byte cap and was dropped';

                    return null;
                }
                if (array_key_exists('error', $frame)) {
                    // The prelude's not-JSON-encodable variant: the value is
                    // absent because it COULD not be carried, and the reason
                    // is the frame's own sentence.
                    $notes[] = 'script return: ' . (string) $frame['error'];

                    return null;
                }

                return $frame['value'] ?? null;

            default:
                self::writeFrame($outbox, ScriptBridge::encode(ScriptBridge::errorFrame(
                    $id,
                    'script-runner: unknown method ' . json_encode($frame['method'] ?? null),
                )));

                return $return;
        }
    }

    /** Queue one encoded frame for the child; {@see flush()} delivers it. */
    private static function writeFrame(string &$outbox, string $line): void
    {
        $outbox .= $line;
    }

    /**
     * One non-blocking write of the outbox; returns what is still owed.
     *
     * A short write keeps the remainder for the next writable slice — a frame
     * is never cut, because the child reads whole lines and a lost tail is a
     * response that never arrives. A failed write means the child has closed
     * the bridge: what was owed is dropped, the loop notices EOF on its own,
     * and a script still waiting on the parent dies with the group in the
     * finally — no second teardown channel is worth its drift risk.
     */
    private static function flush($parentEnd, string $outbox): string
    {
        if ($outbox === '') {
            return '';
        }
        $written = @fwrite($parentEnd, $outbox);
        if ($written === false) {
            return '';
        }

        return substr($outbox, $written);
    }

    /**
     * The `{content,isError}` response line, clipped to one frame with the
     * dropped byte count; content clips from the END (the head of a tool
     * result is the useful half) and the clip is named in the content itself.
     *
     * A clip may land inside a UTF-8 sequence, in which case json refuses and
     * {@see ScriptBridge::encode()}'s fallback answers with the named error
     * instead — honest loss beats a corrupted byte slice, and the breach is
     * already counted by then.
     *
     * @return array{0: string, 1: int}
     */
    private static function boundedResponseLine(int $id, string $content, bool $isError): array
    {
        $line = ScriptBridge::encode(['id' => $id, 'result' => ['content' => $content, 'isError' => $isError]]);
        if (strlen($line) <= ScriptBridge::MAX_BRIDGE_FRAME_BYTES) {
            return [$line, 0];
        }

        // ASCII-only on purpose: json escapes a non-ASCII marker (an ellipsis
        // costs \u2026 — 6 bytes, not 3), and the clip arithmetic above is
        // byte-for-byte escape-neutral only while the appended marker is
        // unescaped. MEASURED: a multibyte marker lands the "clipped" line 3
        // bytes OVER the cap and the child reads a truncated uncorrelated
        // frame. 71 bytes.
        $marker = '[content truncated by the script-runner frame cap]';
        $original = strlen($content);
        $over = strlen($line) - ScriptBridge::MAX_BRIDGE_FRAME_BYTES;
        // The marker rides INSIDE the clipped region: content loses
        // $over + strlen($marker) bytes and gets strlen($marker) back, so the
        // re-encode nets out at exactly the cap for unescaped content, and
        // below it whenever the removed tail had cost json escaping.
        $keep = max(0, $original - $over - strlen($marker));
        $content = substr($content, 0, $keep) . $marker;
        $line = ScriptBridge::encode(['id' => $id, 'result' => ['content' => $content, 'isError' => $isError]]);

        return [$line, max(0, $original - $keep)];
    }

    /**
     * Append $chunk to a capped TAIL buffer, returning [buffer, dropped].
     *
     * @return array{0: string, 1: int}
     */
    private static function appendTail(string $buffer, string $chunk, int $dropped): array
    {
        $combined = $buffer . $chunk;
        $limit = self::MAX_OUTPUT_BYTES;
        if (strlen($combined) <= $limit) {
            return [$combined, $dropped];
        }

        return [substr($combined, -$limit), $dropped + strlen($combined) - $limit];
    }

    /**
     * Delete the scratch: the staged file is flat by design, but a script (or
     * a jailed one writing into its only writable root) can leave siblings;
     * the enumeration unlinks NAMES and never reads content, and a directory
     * that refuses to empty survives silently rather than throwing inside a
     * finally.
     */
    private static function discardScratch(string $scratch): void
    {
        foreach (@scandir($scratch) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $scratch . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                foreach (@scandir($path) ?: [] as $leaf) {
                    if ($leaf !== '.' && $leaf !== '..') {
                        @unlink($path . '/' . $leaf);
                    }
                }
                @rmdir($path);
            }
            @unlink($path);
        }
        @rmdir($scratch);
    }
}
