<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\ApprovalVerdict;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Permissions\StopAtRefusal;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;
use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * The turn child's half of the two-way frame channel (roadmap 1.C-1 =
 * Appendix O §5.1, frame vocabulary decision D1).
 *
 * {@see EngineBackend::completeAsync()} forks the turn and, until this class,
 * used the socketpair ONE way: the child wrote `token`/`reasoning`/`started`/
 * `finished`/`subagent`/`spend_cap`/`result` frames and the parent never wrote
 * at all. That is why an ASK raised inside a TUI turn could only be refused —
 * the question had no way out of the child and an answer had no way back in.
 *
 * Same framing in both directions (4-byte big-endian length + `serialize()`,
 * decoded with `allowed_classes => false`), so the parent's existing reader
 * needed new KINDS rather than a new codec:
 *
 * | Direction     | `kind`        | Fields                                                    |
 * |---------------|---------------|-----------------------------------------------------------|
 * | child→parent  | `ask`         | `askId`, `toolCallId`, `tool`, `arguments`, `reason`, `source`, `mode`, `suggestions`, `alwaysScope` (`tool`, and `pattern` when `always` remembers one), optional `alwaysAsks` (why a question offering no `always` is put every time), optional `origin` (P-E2) |
 * | parent→child  | `ask_reply`   | `askId`, `reply` (`once`/`always`/`reject`), `note`, optional `scope` (`file`/`dir` on a policy `always`), optional `byUser` (`true` on a refusal a person made) |
 * | parent→child  | `steer`       | `steerId`, `text`                                         |
 * | parent→child  | `cancel_soft` | —                                                         |
 * | parent→child  | `cancel_tool` | `callId`                                                  |
 * | parent→child  | `agent_cancel` | `agentId`, `callId`                                      |
 * | child→parent  | `steer_ack`   | `steerId`, `step`                                         |
 * | child→parent  | `usage`       | `step`, `usage`                                           |
 * | child→parent  | `step`        | `step`, `maxSteps`                                        |
 * | child→parent | `client_call` | `callId`, `toolCallId`, `name`, `arguments`, `deadlineSeconds` |
 * | parent→child | `client_result` | `callId`, `content`, `isError` |
 *
 * 1.C-1 built the channel and the ask round trip; the other kinds ride the
 * same seam. adds the OTHER round trip on this same socket: a
 * `client__*` proxy's call leaves the turn child as a `client_call`, the
 * parent hands it to the registered client, and the answer comes back as a
 * `client_result`. It is not an approver's verdict wearing another hat — a
 * permission answer is an `ApprovalVerdict` whose note is clipped and whose
 * `permission.requested` event reaches every client, and a tool RESULT is
 * neither of those things — which is why it is two kinds and not one flag. Inbound `steer`/`cancel_*` frames are parsed and BUFFERED here
 * (an ask blocked on its reply must not drop a steer that overtook the
 * reply). Since roadmap 1.C-4 every forked turn carries a channel, not only
 * an interactive one: the turn loop writes a `step` frame before each
 * provider call and a `usage` frame after each response through
 * {@see send()}, and asks {@see softCancelRequested()} at each step boundary,
 * so a `cancel_soft` from the parent ends the turn once the step's tools have
 * finished. Steering (1.C-3) reads {@see takeSteers()} through
 * {@see SocketSteerInbox}, which answers each delivered steer with a
 * `steer_ack`. A `cancel_tool{callId}` (1.C-4b) stops only that running
 * call: the turn child reads it through {@see takeToolCancels()} (behind
 * {@see \SugarCraft\Code\Support\ToolCancelRequests}), kills a concurrent
 * member's process or stops a lone Task at its next boundary, and the call
 * settles as cancelled while the turn goes on to its boundary. An
 * `agent_cancel{agentId, callId}` (P-E1) is the Agent View's hard stop of
 * one delegated run: read through {@see takeAgentCancels()} (behind
 * {@see \SugarCraft\Code\Support\AgentCancelRequests}), it SIGTERMs a
 * concurrent member — SIGKILL two seconds later if it has not gone — and
 * stops a lone Task at its next boundary.
 *
 * ## No deadline in the child
 *
 * {@see ask()} waits for as long as it takes, with no deadline of its own. The
 * parent owns the policy — it pauses its idle ceiling while a question is open,
 * and tears the turn down on cancel — and the parent going away shows up here
 * as EOF, which settles the question as unanswered (`Permission required:`),
 * never as a grant. {@see callClient()} obeys the same law for a client's
 * answer: the deadline rides the parent's timer, and EOF settles as an error
 * result, never as content.
 *
 * ## Promise form (P4-12 CC-1 e)
 *
 * {@see ask()} and {@see callClient()} return a promise. On the turn's own
 * fiber of a loop-driven turn ({@see LoopDrivenTurn}, CC-1 e0) the promise is
 * pending until the reply frame arrives: the loop resolves it, and nothing
 * blocks on the socket. A cancelled question (the parent went away) rejects
 * with {@see ChildRequestCancelled}, never with a grant.
 *
 * The synchronous callers that the turn's tool batches use ({@see approver()},
 * {@see clientCaller()}) keep their return types and suspend the turn's fiber
 * on the promise through {@see awaitTurn()}, so the loop does the waiting.
 *
 * ### Named exceptions: paths that block by design
 *
 * Three paths still block while a question is open. Each is deliberate, and
 * none of them is the loop-driven turn's own fiber.
 *
 * - An ask or client call raised inside a NESTED fiber of the turn (a
 *   workflow's, say) keeps the blocking socket wait. Suspending the nested
 *   fiber would hand its own driver a promise it never asked for, so the wait
 *   stays on the socket, and the promise {@see ask()} or {@see callClient()}
 *   returns is already settled when it comes back. It is documented here and
 *   covered by its own follow-up row, not by CC-1 e.
 * - A turn that is not loop-driven (no {@see attachLoop()}) has no loop to
 *   resume a suspended fiber, so its ask or client call blocks on the socket.
 * - A grandchild member's question goes over its own
 *   {@see \SugarCraft\Code\Support\PermissionAskRelay}, and the member blocks
 *   there until its reply arrives. That wait is on the relay socket, never the
 *   turn socket.
 *
 * ## Owned by one process
 *
 * A parallel Task sub-agent runs in a GRANDCHILD forked below the turn child,
 * and it inherits this object (through the approver the turn's engine copies
 * into the sub-engine) and the socket under it. Two processes writing one
 * stream interleave frames, which is the same reason the sub-agent emitter is
 * pid-bound in {@see EngineBackend}. So every write checks the pid it was
 * built in, and an ask from any other process is refused with
 * {@see GRANDCHILD_REFUSAL}.
 *
 * Since roadmap 1.C-5 that refusal is the FALLBACK, not the rule: the turn
 * child opens a {@see \SugarCraft\Code\Support\PermissionAskRelay} per
 * parallel Task member, the member asks over it, and the turn child puts the
 * question to the parent through THIS channel — so a parallel sub-agent's
 * write reaches the user's modal like any other. Only a member whose relay
 * could not be opened still gets the refusal. The member also gives up its
 * inherited copy of the turn socket ({@see releaseInherited()}), so nothing
 * in it can write onto this stream even by accident.
 */
final class ChildChannel
{
    public const ASK = 'ask';
    public const ASK_REPLY = 'ask_reply';
    public const STEER = 'steer';
    public const STEER_ACK = 'steer_ack';
    public const CANCEL_SOFT = 'cancel_soft';
    public const CANCEL_TOOL = 'cancel_tool';
    public const AGENT_CANCEL = 'agent_cancel';
    public const USAGE = 'usage';
    public const STEP = 'step';
    public const CLIENT_CALL = 'client_call';
    public const CLIENT_RESULT = 'client_result';

    /** The D1 kinds the child writes (appended `client_call`). */
    public const TO_PARENT = [self::ASK, self::STEER_ACK, self::USAGE, self::STEP, self::CLIENT_CALL];

    /** The D1 kinds the parent writes (appended `client_result`). */
    public const TO_CHILD = [self::ASK_REPLY, self::STEER, self::CANCEL_SOFT, self::CANCEL_TOOL, self::AGENT_CANCEL, self::CLIENT_RESULT];

    /** A reply's `note` and a cancellation's reason are clipped to this many bytes (§5.1). */
    public const MAX_NOTE_BYTES = 2048;

    public const GRANDCHILD_REFUSAL = 'approval from a parallel sub-agent is not yet supported; run it alone or allow it by rule';

    public const PARENT_GONE = 'the turn ended before the question was answered';

    /**
     * Consecutive failed `stream_select()` calls (EINTR and friends) tolerated
     * before the socket is treated as gone, so a select that fails for good
     * cannot spin the child forever.
     */
    private const MAX_SELECT_FAILURES = 100;

    private const MAX_HELD_REPLIES = 64;

    /**
     * Every channel built in this process or inherited by it through a fork,
     * held weakly, so {@see releaseInherited()} can find the ones a forked
     * process does not own.
     *
     * @var list<\WeakReference<self>>
     */
    private static array $live = [];

    private string $inbound = '';

    private bool $closed = false;

    /**
     * The `always` answers given during this turn, remembered with the SAME
     * scope the parent remembers them with
     * ({@see \SugarCraft\Code\Permissions\SessionPermissionMemo} — a
     * pattern such as `Bash(sed * | sort * | uniq *)`, else the exact call),
     * so a later call of this turn, a parallel member's included, that the
     * parent's grant covers is not put again. It was the exact call only, so
     * `a` on `git status` still asked about `git status -s` until the turn
     * ended.
     */
    private \SugarCraft\Code\Permissions\SessionPermissionMemo $grants;

    /** @var list<array{steerId: string, text: string, interrupt: bool, notice?: true}> */
    private array $steers = [];

    /** @var list<array<string, mixed>> buffered `cancel_soft` / `cancel_tool` / `agent_cancel` frames */
    private array $controls = [];

    /** Latched once a `cancel_soft` has been read: a soft cancel is never withdrawn. */
    private bool $softCancelled = false;

    /**
     * @var array<string, array<string, mixed>> `ask_reply` frames that arrived
     *      for a question other than the one being waited on, by askId — kept,
     *      not dropped, so a read that happens to carry two replies cannot
     *      lose the second; bounded by {@see MAX_HELD_REPLIES}
     */
    private array $heldReplies = [];

    /**
     * @var array<string, array<string, mixed>> `client_result` frames that
     *      arrived for a call other than the one being waited on, by callId —
     *      the same hold-not-drop law as {@see $heldReplies}, same bound
     */
    private array $heldResults = [];

    /**
     * The loop and the turn's fiber, set by {@see attachLoop()} for the turn
     * {@see LoopDrivenTurn} runs. Both null means the turn is not loop-driven,
     * and an ask or client call blocks on the socket as it always did.
     */
    private ?LoopInterface $loop = null;

    private ?\Fiber $turnFiber = null;

    /** True once the socket is registered on {@see $loop} (registered lazily, at the first suspension). */
    private bool $watched = false;

    /** @var array<string, Deferred> asks suspended on their `ask_reply`, by askId */
    private array $pendingAsks = [];

    /** @var array<string, Deferred> client calls suspended on their `client_result`, by callId */
    private array $pendingCalls = [];

    /**
     * Settlements routed during a read pass, delivered once the pass has ended:
     * a settled fiber can run and call back into this channel, so nothing
     * resumes while the socket is still being read.
     *
     * @var list<array{0: Deferred, 1: array<string, mixed>|null}>
     */
    private array $settled = [];

    /**
     * @param resource                                              $socket      the child's end
     * @param \Closure(array<string, mixed>): void                  $writeFrame  writes one frame (and ends the
     *                                                                           process on a dead stream, as
     *                                                                           every other child write does)
     * @param \Closure(string, bool): list<array<string, mixed>>    $drainFrames by-reference `(string &$buffer,
     *                                                                           bool &$corrupt)`: the parent's
     *                                                                           own frame decoder
     * @param string|null                                           $projectRoot the turn's root: a leading
     *                                                                           in-project `cd` is not part of
     *                                                                           the per-turn memo's key
     */
    public function __construct(
        private $socket,
        private readonly \Closure $writeFrame,
        private readonly \Closure $drainFrames,
        private readonly string $mode,
        private readonly int $ownerPid,
        private readonly ?string $projectRoot = null,
    ) {
        // Reads go select-then-fread. With PHP's own read buffer in between,
        // bytes it had already pulled off the fd would be invisible to the
        // next select and the child would block on a reply it already has.
        if (is_resource($this->socket)) {
            stream_set_read_buffer($this->socket, 0);
        }
        $this->grants = \SugarCraft\Code\Permissions\SessionPermissionMemo::new();
        self::$live[] = \WeakReference::create($this);
    }

    /**
     * Close this process's copy of every channel socket it inherited rather
     * than built (roadmap 1.C-5, the RELAY design's "the grandchild closes
     * its copy of the turn socket"). Called by a forked member that has a
     * channel of its own: the turn's frame writers it inherited also hold
     * the socket, and a write from here would interleave with the turn
     * child's frames — with the copy closed, such a write fails instead.
     * The turn child's own end is untouched (a separate descriptor table).
     *
     * @return int how many sockets were closed
     */
    public static function releaseInherited(): int
    {
        $pid = (int) getmypid();
        $closed = 0;
        $kept = [];
        foreach (self::$live as $ref) {
            $channel = $ref->get();
            if ($channel === null) {
                continue;
            }
            if ($channel->ownerPid === $pid) {
                $kept[] = $ref;

                continue;
            }
            if (is_resource($channel->socket)) {
                @fclose($channel->socket);
                $closed++;
            }
            $channel->closed = true;
        }
        self::$live = $kept;

        return $closed;
    }

    /**
     * @param resource                                           $socket
     * @param \Closure(array<string, mixed>): void               $writeFrame
     * @param \Closure(string, bool): list<array<string, mixed>> $drainFrames
     */
    public static function new($socket, \Closure $writeFrame, \Closure $drainFrames, string $mode = '', ?string $projectRoot = null): self
    {
        return new self($socket, $writeFrame, $drainFrames, $mode, (int) getmypid(), $projectRoot);
    }

    /**
     * The approver {@see EngineBackend::withPermissionApprover()} takes: put
     * the question to the parent and grant only on an actual `once`/`always`.
     *
     * It answers an {@see ApprovalVerdict} rather than a `bool` (roadmap
     * 1.C-2), because the settlement carries two things a bit drops: a
     * question nobody answered (the parent gone, the stream corrupt) reaches
     * the model as `Permission required:` rather than as a refusal, and a
     * reply's note — the user's feedback, or {@see GRANDCHILD_REFUSAL} —
     * reaches it beside the question.
     *
     * @return \Closure(ToolCall, HookResult): ApprovalVerdict
     */
    public function approver(): \Closure
    {
        return fn (ToolCall $call, HookResult $ask): ApprovalVerdict => ApprovalVerdict::fromResolution(self::awaitTurn(
            $this->ask($call, $ask),
            static fn (ChildRequestCancelled $cancelled): PermissionResolved => PermissionResolved::cancelled($cancelled->requestId, $cancelled->getMessage()),
        ));
    }

    /**
     * Put one ASK to the parent and return its answer as a promise.
     *
     * On the turn's own fiber of a loop-driven turn the promise stays pending
     * until the `ask_reply` arrives, and the loop resolves it. Anywhere else
     * (a nested fiber, a turn that is not loop-driven) the wait blocks on the
     * socket and the promise comes back already settled; see the class
     * docblock's named exception.
     *
     * A question nobody answered (the parent went away) rejects with
     * {@see ChildRequestCancelled}: it is never a grant.
     *
     * $call is the call that will RUN — {@see \SugarCraft\Code\Runtime::settleAsk()}
     * applies the question's rewrite before it reaches an approver.
     *
     * @return PromiseInterface<PermissionResolved>
     */
    public function ask(ToolCall $call, HookResult $ask): PromiseInterface
    {
        $frame = PendingAsk::describe($call, $ask, $this->mode, $this->projectRoot === '' ? null : $this->projectRoot);
        $askId = (string) $frame['askId'];

        if ((int) getmypid() !== $this->ownerPid) {
            return resolve(PermissionResolved::replied($askId, PermissionReply::Reject, self::GRANDCHILD_REFUSAL));
        }

        $root = $this->projectRoot === '' ? null : $this->projectRoot;
        $rememberable = $ask->isRememberable();
        if ($rememberable && $this->grants->allows($call->name(), $call->arguments(), $root)) {
            return resolve(PermissionResolved::replied($askId, PermissionReply::Always));
        }

        if ($this->closed) {
            return reject(new ChildRequestCancelled($askId, self::PARENT_GONE));
        }

        // Asked by a closing stage of a run the user stopped: shown all the same.
        ($this->writeFrame)(StopAtRefusal::isLifted(StopAtRefusal::turn()) ? $frame + ['closing' => true] : $frame);

        return $this->awaitReply($askId)->then(
            function (?array $reply) use ($askId, $call, $rememberable, $root): PermissionResolved {
                if ($reply === null) {
                    throw new ChildRequestCancelled($askId, self::PARENT_GONE);
                }

                if (($reply['stop'] ?? null) === true) {
                    StopAtRefusal::heard();
                }
                $parsed = PermissionReply::tryFrom(is_string($reply['reply'] ?? null) ? $reply['reply'] : '');
                $note = self::clipNote(is_string($reply['note'] ?? null) ? $reply['note'] : '');
                // A policy answer names which subjects it covered; anything else
                // is not consent to a scope, so it reads as none.
                $scope = in_array($reply['scope'] ?? null, ['file', 'dir'], true) ? (string) $reply['scope'] : '';
                // An answer this build cannot read is not consent.
                $byUser = $parsed === PermissionReply::Reject && ($reply['byUser'] ?? null) === true;
                $resolution = PermissionResolved::replied($askId, $parsed ?? PermissionReply::Reject, $note, $scope, $byUser);

                if ($parsed === PermissionReply::Always && $rememberable) {
                    // The rest of the turn follows the scope that was written,
                    // and one that cannot be read grants it nothing.
                    $pattern = $reply['pattern'] ?? '';
                    $this->grants = $pattern === ''
                        ? $this->grants->withGrant($call->name(), $call->arguments(), $root)
                        : (is_string($pattern) ? $this->grants->withPattern($pattern, $call->name(), $call->arguments(), $root) : null) ?? $this->grants;
                }

                return $resolution;
            },
        );
    }

    /**
     * The outcome of an ask or client call, for a caller that must have it
     * now: the turn's tool batches, which call an approver or a client caller
     * and expect the answer back.
     *
     * A promise that is already settled is read at once. A pending one exists
     * only on a loop-driven turn's own fiber (see {@see ask()}), so the fiber
     * suspends on it and {@see LoopDrivenTurn} resumes it with the outcome
     * when the frame arrives. A cancellation goes to $onCancelled rather than
     * being thrown, so a hang-up never fails the turn.
     *
     * @template T
     *
     * @param PromiseInterface<T>                         $promise
     * @param \Closure(ChildRequestCancelled): T          $onCancelled
     *
     * @return T
     */
    public static function awaitTurn(PromiseInterface $promise, \Closure $onCancelled): mixed
    {
        $outcome = null;
        $promise->then(
            static function (mixed $value) use (&$outcome): void {
                $outcome = [true, $value];
            },
            static function (\Throwable $error) use (&$outcome): void {
                $outcome = [false, $error];
            },
        );

        if ($outcome === null) {
            // Pending: the loop resumes this fiber with the outcome. The
            // suspended promise never rejects, so the loop never fails the turn.
            $outcome = \Fiber::suspend($promise->then(
                static fn (mixed $value): array => [true, $value],
                static fn (\Throwable $error): array => [false, $error],
            ));
        }

        [$resolved, $value] = $outcome;
        if ($resolved) {
            return $value;
        }
        if ($value instanceof ChildRequestCancelled) {
            return $onCancelled($value);
        }

        throw $value;
    }

    /**
     * The caller {@see \SugarCraft\Code\Tools\RelaysClientToolCalls::withClientCaller()}
     * takes: hand one announced call to the parent, block until the client's
     * answer arrives or the parent is gone.
     *
     * @return \Closure(string, string, array<string, mixed>, int): ToolResult
     */
    public function clientCaller(): \Closure
    {
        return fn (string $toolCallId, string $name, array $arguments, int $deadlineSeconds): ToolResult => self::awaitTurn(
            $this->callClient($toolCallId, $name, $arguments, $deadlineSeconds),
            static fn (ChildRequestCancelled $cancelled): ToolResult => self::clientCallGone($toolCallId),
        );
    }

    /**
     * Put one client-hosted call to the parent and return its answer as a
     * promise. The same two shapes as {@see ask}: pending on
     * the turn's own fiber, settled on a nested fiber's blocking wait, and a
     * call the parent never answers rejects with {@see ChildRequestCancelled}.
     *
     * The child waits without a deadline exactly like {@see ask()}: the
     * parent owns the policy (it pauses the idle ceiling while a call is
     * open and answers the call itself when its deadline fires). EOF is an
     * ERROR result, never content — a call whose parent vanished has no
     * answer to report. A grandchild (foreign-pid writer) is refused here
     * the way an inherited ask is: by roster a sub-agent never even holds a
     * client proxy (DelegatesToEngine withholding), so this leg is defense
     * in depth, same as {@see GRANDCHILD_REFUSAL} is for asks.
     *
     * @param array<string, mixed> $arguments
     *
     * @return PromiseInterface<ToolResult>
     */
    public function callClient(string $toolCallId, string $name, array $arguments, int $deadlineSeconds): PromiseInterface
    {
        $frame = PendingClientCall::describe(
            PendingClientCall::callId($toolCallId, $name, $arguments),
            $toolCallId,
            $name,
            $arguments,
            $deadlineSeconds,
        );
        $callId = (string) $frame['callId'];

        if ((int) getmypid() !== $this->ownerPid) {
            return resolve(new ToolResult(
                toolCallId: $toolCallId,
                content: 'a client-hosted tool cannot be called from a parallel sub-agent; the client channel belongs to the turn',
                isError: true,
            ));
        }

        if ($this->closed) {
            return reject(new ChildRequestCancelled($callId, self::PARENT_GONE));
        }

        ($this->writeFrame)($frame);

        return $this->awaitResult($callId)->then(
            static function (?array $answer) use ($toolCallId, $callId): ToolResult {
                if ($answer === null) {
                    throw new ChildRequestCancelled($callId, self::PARENT_GONE);
                }

                $content = $answer['content'] ?? null;
                if (!is_string($content)) {
                    // An answer this build cannot read is not an answer: fail closed,
                    // the same judgement an unreadable permission reply gets.
                    return new ToolResult(toolCallId: $toolCallId, content: 'the client answer could not be read', isError: true);
                }

                return new ToolResult(
                    toolCallId: $toolCallId,
                    content: $content,
                    isError: ($answer['isError'] ?? false) === true,
                );
            },
        );
    }

    /** The EOF/corruption settlement for a waited-on client call. */
    private static function clientCallGone(string $toolCallId): ToolResult
    {
        return new ToolResult(
            toolCallId: $toolCallId,
            content: 'the turn ended before the client answered',
            isError: true,
        );
    }

    /**
     * Write one child→parent frame that is not a round trip of its own
     * (`steer_ack`, `usage`, `step`). Neither `ask` nor `client_call` goes
     * through here: each carries its own pending state and must ride its
     * builder ({@see ask()}, {@see callClient()}).
     *
     * @param array<string, mixed> $fields
     *
     * @return bool false when it was not written: an unknown kind, or a
     *              process that does not own the socket
     */
    public function send(string $kind, array $fields = []): bool
    {
        if ($kind === self::ASK || $kind === self::CLIENT_CALL || !in_array($kind, self::TO_PARENT, true)) {
            return false;
        }
        if ((int) getmypid() !== $this->ownerPid) {
            return false;
        }

        ($this->writeFrame)(['kind' => $kind] + $fields);

        return true;
    }

    /**
     * Steers the parent sent, in arrival order, each handed out once. Polls
     * the socket without blocking first, so a steer is seen at a step
     * boundary even when no ask was open to buffer it.
     *
     * @return list<array{steerId: string, text: string, interrupt: bool, notice?: true}>
     */
    public function takeSteers(): array
    {
        $this->poll();
        $steers = $this->steers;
        $this->steers = [];

        return $steers;
    }

    /**
     * Buffered `cancel_soft` / `cancel_tool` / `agent_cancel` frames, each
     * handed out once.
     *
     * @return list<array<string, mixed>>
     */
    public function takeControls(): array
    {
        $this->poll();
        $controls = $this->controls;
        $this->controls = [];

        return $controls;
    }

    /**
     * Whether the parent has asked the turn to stop at its next step boundary
     * (`cancel_soft`, roadmap 1.C-4). Polls the socket without blocking first,
     * and takes every `cancel_soft` out of the buffered controls while leaving
     * any other control (`cancel_tool`) for {@see takeControls()}. Latched:
     * once true it stays true, however many times it is asked.
     *
     * Always false in a process that does not own the socket — a grandchild
     * that inherited this object has no turn loop to stop.
     */
    public function softCancelRequested(): bool
    {
        if ((int) getmypid() !== $this->ownerPid) {
            return false;
        }

        $this->poll();
        $kept = [];
        foreach ($this->controls as $control) {
            if (($control['kind'] ?? null) === self::CANCEL_SOFT) {
                $this->softCancelled = true;
            } else {
                $kept[] = $control;
            }
        }
        $this->controls = $kept;

        return $this->softCancelled;
    }

    /**
     * The call ids the parent has asked to stop (`cancel_tool{callId}`,
     * roadmap 1.C-4b), each handed out once, in arrival order. Polls the
     * socket without blocking first, and takes only the `cancel_tool` frames
     * out of the buffered controls, so a `cancel_soft` waiting for
     * {@see softCancelRequested()} is never consumed here.
     *
     * Always empty in a process that does not own the socket.
     *
     * @return list<string>
     */
    public function takeToolCancels(): array
    {
        if ((int) getmypid() !== $this->ownerPid) {
            return [];
        }

        $this->poll();
        $ids = [];
        $kept = [];
        foreach ($this->controls as $control) {
            if (($control['kind'] ?? null) !== self::CANCEL_TOOL) {
                $kept[] = $control;

                continue;
            }
            $callId = $control['callId'] ?? null;
            if (is_string($callId) && $callId !== '') {
                $ids[] = $callId;
            }
        }
        $this->controls = $kept;

        return $ids;
    }

    /**
     * The delegated runs the parent has asked to hard-stop
     * (`agent_cancel{agentId, callId}`, roadmap P-E1), each handed out once,
     * in arrival order. Polls without blocking first and takes only the
     * `agent_cancel` frames, leaving every other control where it is.
     *
     * Always empty in a process that does not own the socket.
     *
     * @return list<array{agentId: string, callId: string}>
     */
    public function takeAgentCancels(): array
    {
        if ((int) getmypid() !== $this->ownerPid) {
            return [];
        }

        $this->poll();
        $requests = [];
        $kept = [];
        foreach ($this->controls as $control) {
            if (($control['kind'] ?? null) !== self::AGENT_CANCEL) {
                $kept[] = $control;

                continue;
            }
            $agentId = $control['agentId'] ?? null;
            $callId = $control['callId'] ?? null;
            if (is_string($agentId) && $agentId !== '' && is_string($callId) && $callId !== '') {
                $requests[] = ['agentId' => $agentId, 'callId' => $callId];
            }
        }
        $this->controls = $kept;

        return $requests;
    }

    /**
     * True once the parent's end has been seen closed (or the stream stopped
     * parsing): every later ask settles unanswered without writing.
     */
    public function isClosed(): bool
    {
        return $this->closed;
    }

    public static function clipNote(string $note): string
    {
        return strlen($note) <= self::MAX_NOTE_BYTES ? $note : mb_strcut($note, 0, self::MAX_NOTE_BYTES, 'UTF-8');
    }

    private function poll(): void
    {
        if ($this->closed || (int) getmypid() !== $this->ownerPid) {
            return;
        }
        $reply = null;
        $this->readInbound(false, null, $reply);
        $this->settle();
    }

    /**
     * Hand this channel to the loop its turn runs on. Called by
     * {@see LoopDrivenTurn} before the turn's fiber starts; the socket is only
     * registered with the loop once an ask or client call first suspends.
     */
    public function attachLoop(LoopInterface $loop, \Fiber $turn): void
    {
        $this->loop = $loop;
        $this->turnFiber = $turn;
    }

    /** Undo {@see attachLoop()} and stop watching the socket. Idempotent. */
    public function detachLoop(): void
    {
        $this->unwatch();
        $this->loop = null;
        $this->turnFiber = null;
    }

    /**
     * The reply frame for one ask, or null when the parent is gone, as a
     * promise. On a loop-driven turn's own fiber the promise is pending until
     * the `ask_reply` arrives and the loop resolves it. Otherwise the socket is
     * read here, blocking, and the promise comes back already settled.
     *
     * @return PromiseInterface<array<string, mixed>|null>
     */
    private function awaitReply(string $askId): PromiseInterface
    {
        $reply = $this->heldReplies[$askId] ?? null;
        unset($this->heldReplies[$askId]);
        if ($reply !== null) {
            return resolve($reply);
        }

        if ($this->suspendable()) {
            $deferred = new Deferred();
            $this->pendingAsks[$askId] = $deferred;
            $this->watch();

            return $deferred->promise()->then(function (mixed $answer) use ($askId): ?array {
                unset($this->pendingAsks[$askId]);

                return is_array($answer) ? $answer : null;
            });
        }

        while (true) {
            if (!$this->readInbound(true, $askId, $reply)) {
                return resolve(null);
            }
            if ($reply !== null) {
                return resolve($reply);
            }
        }
    }

    /**
     * The result frame for one client call, or null when the parent is gone.
     * The same two shapes as {@see awaitReply()}.
     *
     * @return PromiseInterface<array<string, mixed>|null>
     */
    private function awaitResult(string $callId): PromiseInterface
    {
        $answer = $this->heldResults[$callId] ?? null;
        unset($this->heldResults[$callId]);
        if ($answer !== null) {
            return resolve($answer);
        }

        if ($this->suspendable()) {
            $deferred = new Deferred();
            $this->pendingCalls[$callId] = $deferred;
            $this->watch();

            return $deferred->promise()->then(function (mixed $result) use ($callId): ?array {
                unset($this->pendingCalls[$callId]);

                return is_array($result) ? $result : null;
            });
        }

        $reply = null;
        while (true) {
            if (!$this->readInbound(true, null, $reply, $callId, $answer)) {
                return resolve(null);
            }
            if ($answer !== null) {
                return resolve($answer);
            }
        }
    }

    /**
     * Whether an ask or client call may suspend the current fiber: this turn
     * is loop-driven, the caller runs in the turn's own fiber (not a nested
     * one that would swallow the suspension), and the caller is the process
     * that owns the socket.
     */
    private function suspendable(): bool
    {
        return $this->loop !== null
            && $this->turnFiber !== null
            && $this->turnFiber === \Fiber::getCurrent()
            && !$this->closed
            && (int) getmypid() === $this->ownerPid;
    }

    private function watch(): void
    {
        if ($this->watched || $this->loop === null) {
            return;
        }
        $this->loop->addReadStream($this->socket, function (): void {
            $this->onReadable();
        });
        $this->watched = true;
    }

    /** Stop watching the socket. Idempotent; the next suspension registers it again. */
    private function unwatch(): void
    {
        if ($this->watched && $this->loop !== null) {
            $this->loop->removeReadStream($this->socket);
        }
        $this->watched = false;
    }

    /**
     * The socket is readable on the loop: read once and settle what it answered.
     *
     * WHY THE SOCKET LEAVES THE LOOP AT EOF. Once the parent hangs up the
     * socket reads as EOF on every poll. A turn that is still running (a
     * bare suspension, say) would then have the loop wake on it each turn
     * and never sleep, so the watch is dropped on the first EOF.
     */
    private function onReadable(): void
    {
        $reply = null;
        $result = null;
        if (!$this->readInbound(false, null, $reply, null, $result)) {
            $this->unwatch();
            $this->failPending();
        }
        $this->settle();
    }

    /** The parent is gone: every suspended ask and client call settles unanswered. */
    private function failPending(): void
    {
        foreach ($this->pendingAsks as $deferred) {
            $this->settled[] = [$deferred, null];
        }
        foreach ($this->pendingCalls as $deferred) {
            $this->settled[] = [$deferred, null];
        }
        $this->pendingAsks = [];
        $this->pendingCalls = [];
    }

    private function settle(): void
    {
        $settled = $this->settled;
        $this->settled = [];
        foreach ($settled as [$deferred, $frame]) {
            $deferred->resolve($frame);
        }
    }

    /**
     * Read what the socket has and route every whole frame in it.
     *
     * @param ?array<string, mixed> $reply  set to the `ask_reply` for $awaiting when one arrives
     * @param ?array<string, mixed> $result set to the `client_result` for $awaitingCall when one arrives
     *
     * @return bool false once the parent's end is gone
     */
    private function readInbound(bool $block, ?string $awaiting, ?array &$reply, ?string $awaitingCall = null, ?array &$result = null): bool
    {
        $failures = 0;
        while (true) {
            if (!is_resource($this->socket)) {
                $this->closed = true;

                return false;
            }
            $read = [$this->socket];
            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, $block ? null : 0);
            if ($ready === false) {
                if (++$failures >= self::MAX_SELECT_FAILURES || feof($this->socket)) {
                    $this->closed = true;

                    return false;
                }

                continue;
            }
            if ($ready === 0) {
                return true;
            }

            $chunk = @fread($this->socket, 65536);
            if ($chunk === '' || $chunk === false) {
                $this->closed = true;

                return false;
            }

            $this->inbound .= $chunk;
            $corrupt = false;
            foreach (($this->drainFrames)($this->inbound, $corrupt) as $frame) {
                $this->route($frame, $awaiting, $reply, $awaitingCall, $result);
            }
            if ($corrupt) {
                // The offset no longer means anything, so no later reply can
                // be trusted either: the question settles unanswered.
                $this->closed = true;

                return false;
            }

            if (!$block || $reply !== null || $result !== null) {
                return true;
            }
        }
    }

    /**
     * @param array<string, mixed>  $frame
     * @param ?array<string, mixed> $reply
     * @param ?array<string, mixed> $result
     */
    private function route(array $frame, ?string $awaiting, ?array &$reply, ?string $awaitingCall = null, ?array &$result = null): void
    {
        $kind = $frame['kind'] ?? null;

        if ($kind === self::ASK_REPLY) {
            $askId = $frame['askId'] ?? null;
            if (!is_string($askId)) {
                return;
            }
            if ($awaiting !== null && $reply === null && $askId === $awaiting) {
                $reply = $frame;

                return;
            }
            if (isset($this->pendingAsks[$askId])) {
                $this->settled[] = [$this->pendingAsks[$askId], $frame];
                unset($this->pendingAsks[$askId]);

                return;
            }
            // The parent settles each question once, so a reply for another
            // id is held for the ask that will want it rather than dropped.
            if (!isset($this->heldReplies[$askId]) && count($this->heldReplies) < self::MAX_HELD_REPLIES) {
                $this->heldReplies[$askId] = $frame;
            }

            return;
        }

        if ($kind === self::CLIENT_RESULT) {
            $callId = $frame['callId'] ?? null;
            if (!is_string($callId)) {
                return;
            }
            if ($awaitingCall !== null && $result === null && $callId === $awaitingCall) {
                $result = $frame;

                return;
            }
            if (isset($this->pendingCalls[$callId])) {
                $this->settled[] = [$this->pendingCalls[$callId], $frame];
                unset($this->pendingCalls[$callId]);

                return;
            }
            // Hold, not drop: two answers in one read must not lose the second.
            if (!isset($this->heldResults[$callId]) && count($this->heldResults) < self::MAX_HELD_REPLIES) {
                $this->heldResults[$callId] = $frame;
            }

            return;
        }

        if ($kind === self::STEER) {
            $text = $frame['text'] ?? null;
            if (is_string($text) && $text !== '') {
                $steerId = $frame['steerId'] ?? null;
                // `interrupt` (queueMode `interrupt`) is the one steer that may
                // skip the step's unstarted calls; absent means a plain steer.
                $this->steers[] = [
                    'steerId' => is_string($steerId) ? $steerId : '',
                    'text' => $text,
                    'interrupt' => ($frame['interrupt'] ?? false) === true,
                    // Harness-written: the user never typed it.
                    ...(($frame['notice'] ?? false) === true ? ['notice' => true] : []),
                ];
            }

            return;
        }

        if ($kind === self::CANCEL_SOFT || $kind === self::CANCEL_TOOL || $kind === self::AGENT_CANCEL) {
            $this->controls[] = $frame;
        }
    }
}
