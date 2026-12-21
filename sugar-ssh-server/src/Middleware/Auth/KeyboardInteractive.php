<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Middleware\Auth;

use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Lang;
use SugarCraft\SshServer\Middleware;
use SugarCraft\SshServer\Session;
use SugarCraft\SshServer\StreamHelper;

/**
 * Challenge-response keyboard-interactive authentication.
 *
 * **Informational only — this middleware does NOT negotiate the
 * RFC 4256 wire format.** The real SSH_MSG_USERAUTH_INFO_REQUEST /
 * INFO_RESPONSE binary packets are completed inside sshd before a
 * ForceCommand process like this one ever runs (mirrors the honest
 * disclaimer on {@see \SugarCraft\SshServer\Middleware\AuthMethods} for
 * RFC 4252). What ships here is an app-line stdio simulation: it
 * writes plaintext prompt lines to the session's STDOUT and reads
 * newline-delimited answers from STDIN.
 *
 * This middleware:
 *
 *   1. Writes Name, Instruction, prompt count, and per-prompt
 *      prompt/echo-flag lines to STDOUT following the RFC 4256
 *      *shape* (as plain application lines, not SSH packets).
 *   2. Reads newline-delimited responses from STDIN until all
 *      prompts have been answered. Each read is BOUNDED (audit
 *      sugar-ssh-server-054): {@see readLine()} waits at most
 *      {@see DEFAULT_PROMPT_IDLE_CAP_SECONDS} of silence per line,
 *      shortened by the session Context's deadline, and a window that
 *      expires refuses the exchange exactly like an EOF. See
 *      {@see readResponses()} for the per-connection-process reasoning.
 *   3. Optionally validates the responses via a callback. An EOF
 *      that leaves any prompt unanswered rejects the session before
 *      the validator runs; a short exchange never authenticates. So does
 *      an answer longer than {@see MAX_RESPONSE_BYTES} — the exchange is
 *      refused rather than slurped into memory without a bound. A validator
 *      that returns `false` rejects the session with a message on
 *      stderr; a validator that returns `true` (or no validator)
 *      passes control to `$next`.
 *
 * **Echo is a label, not terminal state (2026-11 audit).** `echo: false`
 * changes nothing about how the characters reach you: the terminal that
 * `sshd` allocated for this session is still in its own echo state, so a
 * password typed at a `echo: false` prompt is written onto the user's
 * screen and into their scrollback exactly like one at `echo: true`.
 * Because that is the opposite of what the flag name promises, the class
 * says the truth out loud at the point of typing: when any challenge
 * carries `echo: false`, one line is appended after the prompt list
 * warning that the terminal echoes what you type. Suppressing echo for
 * real means clearing `ECHO` on the caller's terminal; this library does
 * not do that, and the termios surface it depends on (sugar-pty's
 * {@see \SugarCraft\Pty\Contract\Termios}) offers only `makeRaw()`, which
 * additionally clears `ICANON` and `ISIG` — line editing and `Ctrl-C` —
 * where an authenticating prompt wants `ECHO` off and everything else
 * kept. That gap is upstream work, recorded in the library CALIBER notes;
 * do not treat the warning line as a substitute for hiding the input.
 * If a secret must not be visible, collect it over a channel you control
 * instead of this one.
 *
 * Line format (RFC-4256-shaped, plaintext). Challenges are emitted with
 * LF line endings only; a client may answer with CRLF, and each response
 * line is read whole and its trailing CR trimmed, so both shapes land as
 * the same value:
 *
 *     Name\n
 *     Instruction\n
 *     NumberOfPrompts\n
 *     Prompt1\n
 *     Echo1\n          <-- 'true' or 'false', a label only
 *     Prompt2\n
 *     Echo2\n          <-- 'true' or 'false', a label only
 *     ...
 *     [warning line]   <-- only when some challenge has echo: false
 *
 *     Response1\n
 *     Response2\n
 *     ...
 */
final class KeyboardInteractive implements Middleware
{
    /**
     * Longest answer this middleware will accept, in bytes (2026-11 audit).
     *
     * `fgets()` without a limit will happily read as much as a peer is
     * willing to write, and the exchange runs before any of the transport's
     * own bounds exist. A line that overruns this budget refuses the
     * session rather than growing an unbounded string.
     */
    public const MAX_RESPONSE_BYTES = 4096;

    /**
     * Default silence budget per response line, in seconds.
     *
     * Audit sugar-ssh-server-054: before this, a dead-but-connected peer that never sent a newline
     * and never disconnected held the ForceCommand child open forever:
     * sshd's LoginGraceTime belongs to the pre-authentication exchange
     * and had already expired. Sixty seconds of silence on one line is
     * the bounded default the finding asked for; an operator re-arms it
     * through the constructor's `$promptIdleCap`, and a session Context
     * deadline moves it down (this is an idle cap, not a total-exchange
     * budget — a further deadline does not stretch it).
     */
    public const DEFAULT_PROMPT_IDLE_CAP_SECONDS = 60.0;

    /** @var list<array{prompt: string, echo: bool}> */
    private array $challenges;

    /** @var callable(list<string>): bool|null */
    private $validate;

    /** @var resource */
    private $stdout;

    /** @var resource */
    private $stdin;

    /** @var resource */
    private $stderr;

    /** RFC-4256 Name field (written as first line of challenge output) */
    private string $name;

    /** Silence budget per response line; see {@see DEFAULT_PROMPT_IDLE_CAP_SECONDS}. */
    private float $promptIdleCap;

    /**
     * Clock seam returning epoch seconds, the same timespace the Context
     * deadlines live in. Injectable so the bounded-read pins (audit 054)
     * drive deadline expiry from a fake clock instead of wall sleeps —
     * the S43 fake-clock policy.
     *
     * @var \Closure(): float
     */
    private \Closure $clock;

    /** RFC-4256 Instruction field (written as second line of challenge output) */
    private string $instruction;

    /**
     * @param list<array{prompt: string, echo?: bool}|string> $challenges Prompt list; a bare
     *        string is the prompt with `echo: true` (2026-11 audit: shapes
     *        that used to be silently skipped at write time are refused
     *        here instead)
     * @param callable(list<string>): bool|null        $validate   Receives responses, returns true to accept
     * @param string                                   $name       RFC-4256 Name (e.g. "Login")
     * @param string                                   $instruction RFC-4256 Instruction
     * @param resource|null                           $stdout
     * @param resource|null                           $stdin
     * @param resource|null                           $stderr
     * @param float|null $promptIdleCap Silence budget per response line in
     *        seconds (null = {@see DEFAULT_PROMPT_IDLE_CAP_SECONDS}; must be
     *        positive and finite)
     * @param callable|null $clock Returns the current time in epoch seconds;
     *        null uses `microtime(true)`. Test seam (audit 054): the deadline
     *        arm of the bounded read is driven from this clock, never from a
     *        wall sleep.
     */
    public function __construct(
        array $challenges,
        ?callable $validate = null,
        string $name = '',
        string $instruction = '',
        $stdout = null,
        $stdin = null,
        $stderr = null,
        ?float $promptIdleCap = null,
        ?callable $clock = null,
    ) {
        if ($promptIdleCap !== null && (!\is_finite($promptIdleCap) || $promptIdleCap <= 0.0)) {
            throw new \InvalidArgumentException(\sprintf(
                'promptIdleCap must be a positive finite number of seconds, got %s',
                \var_export($promptIdleCap, true),
            ));
        }
        $this->challenges = self::normaliseChallenges($challenges);
        $this->validate = $validate;
        $this->promptIdleCap = $promptIdleCap ?? self::DEFAULT_PROMPT_IDLE_CAP_SECONDS;
        $this->clock = \Closure::fromCallable($clock ?? static fn (): float => (float) \microtime(true));
        $this->name = $name;
        $this->instruction = $instruction;
        // Fail-fast validation of injected streams happens at the
        // boundary: a bad stdin now throws here, not
        // deep inside the first fgets().
        $this->stdout = StreamHelper::openOrValidate($stdout, 'php://stdout');
        $this->stdin = StreamHelper::openOrValidate($stdin, 'php://stdin', 'r');
        $this->stderr = StreamHelper::openOrValidate($stderr);
    }

    /**
     * Accept the two shapes a caller can mean and refuse every other one.
     *
     * Reading `$challenge['prompt']` on an entry shaped differently used to
     * produce nothing at all: the count line promised N prompts, the loop
     * emitted fewer, and the exchange could not complete (2026-11 audit).
     * A prompt list is operator-authored configuration, so a malformed
     * entry is a programming error and is raised at construction.
     *
     * @param array<array-key,mixed> $challenges
     * @return list<array{prompt: string, echo: bool}>
     */
    private static function normaliseChallenges(array $challenges): array
    {
        $normalised = [];
        foreach ($challenges as $index => $challenge) {
            if (\is_string($challenge)) {
                $normalised[] = ['prompt' => $challenge, 'echo' => true];
                continue;
            }
            if (\is_array($challenge) && isset($challenge['prompt']) && \is_string($challenge['prompt'])) {
                $normalised[] = [
                    'prompt' => $challenge['prompt'],
                    'echo'   => (bool) ($challenge['echo'] ?? true),
                ];
                continue;
            }
            throw new \InvalidArgumentException(
                Lang::t('keyboardinteractive.bad_challenge', [
                    'index' => (string) $index,
                    'got'   => \get_debug_type($challenge),
                ])
            );
        }
        return $normalised;
    }

    public function handle(Context $ctx, Session $session, callable $next): void
    {
        $this->writeChallenges();
        $responses = $this->readResponses($ctx);

        if (\count($responses) !== \count($this->challenges)) {
            // EOF before the exchange finished: the client hung up mid-
            // prompt. An incomplete exchange is a failed authentication,
            // never a passed one — reject without ever
            // consulting a validator, which would face a short list.
            $session->markRefused();
            fwrite($this->stderr, Lang::t('keyboardinteractive.auth_failed') . "\n");
            return;
        }

        if ($this->validate !== null && !($this->validate)($responses)) {
            $session->markRefused();
            fwrite($this->stderr, Lang::t('keyboardinteractive.auth_failed') . "\n");
            return;
        }

        $derived = $ctx->withValue('auth.ki.responses', $responses);
        $next($derived, $session);
    }

    /**
     * Write challenges to stdout in the RFC 4256 *shape*.
     *
     * Emits: Name, Instruction, Count, then per-challenge Prompt and Echo
     * flag; when any challenge asks for hidden input, one more line saying
     * that this prompt cannot actually hide it (2026-11 audit).
     */
    private function writeChallenges(): void
    {
        $count = \count($this->challenges);
        $hidden = false;
        fwrite($this->stdout, $this->name . "\n");
        fwrite($this->stdout, $this->instruction . "\n");
        fwrite($this->stdout, (string) $count . "\n");
        foreach ($this->challenges as $challenge) {
            $echo = $challenge['echo'];
            $hidden = $hidden || !$echo;
            fwrite($this->stdout, $challenge['prompt'] . "\n");
            fwrite($this->stdout, ($echo ? 'true' : 'false') . "\n");
        }
        if ($hidden) {
            fwrite($this->stdout, Lang::t('keyboardinteractive.input_visible') . "\n");
        }
        fflush($this->stdout);
    }

    /**
     * Read exactly `$count` lines from stdin.
     *
     * **Blocking by contract.** This middleware runs in
     * the dedicated per-connection PHP process that `sshd` forks under
     * the ForceCommand model (see {@see \SugarCraft\SshServer\Server}), and
     * the transport walks the middleware chain synchronously *before*
     * any pump loop is started — there is no shared event loop this read
     * could stall. Waiting here has the semantics of an interactive
     * prompt at a login shell: it waits for a human to type.
     *
     * Four properties bound the wait (2026-12 audit 054 rewrote the
     * first two's honest-but-fatal "nothing else" into a bound):
     *   - a client disconnect surfaces as EOF on the stdio pipe, so the
     *     read returns nothing and this loop ends immediately;
     *     handle() then rejects the incomplete exchange;
     *   - an answer longer than {@see MAX_RESPONSE_BYTES} ends the exchange
     *     the same way, so a peer cannot make this read allocate without a
     *     ceiling;
     *   - {@see DEFAULT_PROMPT_IDLE_CAP_SECONDS} of silence on one line ends
     *     it the same way — the shape a dead-but-connected peer used to
     *     present, holding this process open indefinitely because sshd's
     *     `LoginGraceTime` belongs to the pre-authentication exchange and
     *     had already expired by the time the post-authentication
     *     `ForceCommand` child started asking questions. The Keepalive
     *     middleware was no cure either: its idle NUL into the child's
     *     stdin produces no newline here (see
     *     {@see \SugarCraft\SshServer\Middleware\Keepalive});
     *   - the session `Context`'s deadline shortens each read window to
     *     what the run has left (audit 017's boundary guard between
     *     prompts stays on top of it).
     *
     * The bound is imposed with `stream_select()` readiness, which real
     * stdio pipes support; a stream that cannot report readiness (an
     * injected `php://memory` buffer) keeps the legacy blocking shape —
     * there the deadline stays a boundary, not a preemption.
     *
     * @return list<string> lines read so far — fewer than the prompt
     *                      count only when stdin hit EOF mid-exchange
     *                      (a done context raises instead, audit 017)
     */
    private function readResponses(Context $ctx): array
    {
        $responses = [];
        $count = \count($this->challenges);
        for ($i = 0; $i < $count; $i++) {
            $abort = $ctx->err();
            if ($abort !== null) {
                throw $abort;
            }
            // Cooperative abort between prompts (audit sugar-ssh-server-017):
            // a context cancelled or expired earlier in the chain ends the
            // exchange at the next line boundary — the guard runs after each
            // response lands, so the answers collected so far are never fed
            // to a validator. Since audit 054 the boundary guard is no
            // longer the whole story: readLine() bounds a parked read too.
            $line = $this->readLine($ctx);
            if ($line === null) {
                break;
            }
            if (\strlen($line) > self::MAX_RESPONSE_BYTES && !\str_ends_with($line, "\n")) {
                // A peer writing past the budget is not typing an answer.
                // Refuse the exchange by returning short; handle() turns
                // that into the same auth_failed path as an EOF, and the
                // validator is never fed an oversized blob.
                break;
            }
            $responses[] = \rtrim($line, "\r\n");
        }
        return $responses;
    }

    /**
     * Read one response line under the exchange's bounded default (audit
     * sugar-ssh-server-054).
     *
     * The window for each byte is `min($promptIdleCap, deadline-left)` —
     * silence longer than the window ends the line unread, so a stalled
     * peer is refused on the same path an EOF already used (handle()
     * returns short → markRefused → auth_failed). A stream that cannot
     * report readiness (ValueError from `stream_select()`, e.g. an
     * injected php://memory in tests) falls back to the legacy blocking
     * `fgets()`; the bound cannot be imposed where readiness does not
     * exist, and that fallback is what keeps the stream-injection pins
     * byte-identical.
     *
     * @return string|null the raw line including its trailing newline, or
     *                     null when the line cannot be completed: EOF, a
     *                     read error, the idle cap expiring in silence, or
     *                     the Context deadline falling before the answer
     *                     lands. Oversized lines come back untrimmed past
     *                     {@see MAX_RESPONSE_BYTES} for the caller to refuse
     *                     by length, exactly as the legacy read reported them.
     */
    private function readLine(Context $ctx): ?string
    {
        $buf = '';
        while (true) {
            $wait = $this->remainingReadWindow($ctx);
            if ($wait === null) {
                return null;
            }
            $read = [$this->stdin];
            $write = null;
            $except = null;
            $sec = (int) $wait;
            // stream_select() wants a sub-second remainder under a million
            // microseconds; a float rounding up to exactly 1e6 would be a
            // parameter error, so clamp it.
            $usec = \min(999_999, (int) \round(($wait - $sec) * 1_000_000));
            try {
                $ready = @\stream_select($read, $write, $except, $sec, $usec);
            } catch (\ValueError) {
                // Non-selectable stream: no kernel readiness to wait on.
                $ready = false;
            }
            if ($ready === false) {
                // Unselectable (or signal-interrupted) stream — the legacy
                // blocking shape, +2 so a full budget plus its newline still
                // reads as a line and anything beyond is detectable by length.
                $line = \fgets($this->stdin, self::MAX_RESPONSE_BYTES + 2);
                return $line === false ? null : $line;
            }
            if ($ready === 0) {
                // A full window of silence: idle cap or deadline, whichever
                // owned it, has expired. The exchange is refused like an EOF.
                return null;
            }
            $byte = \fread($this->stdin, 1);
            if ($byte === '' || $byte === false) {
                return null;
            }
            $buf .= $byte;
            if ($byte === "\n") {
                return $buf;
            }
            if (\strlen($buf) > self::MAX_RESPONSE_BYTES) {
                // Past the budget the peer is not typing an answer; hand the
                // partial line back for the caller's length test to refuse.
                return $buf;
            }
        }
    }

    /**
     * Seconds left for the next read window, or null when the bound has
     * already fallen. The Context deadline (the chain's earliest —
     * {@see Context::deadline()}) is measured against the injected clock
     * so pins can drive expiry without wall sleeps (S43 policy).
     */
    private function remainingReadWindow(Context $ctx): ?float
    {
        $deadline = $ctx->deadline();
        if ($deadline !== null) {
            $left = (float) $deadline->format('U.u') - ($this->clock)();
            if ($left <= 0.0) {
                return null;
            }
            return \min($left, $this->promptIdleCap);
        }
        return $this->promptIdleCap;
    }
}
