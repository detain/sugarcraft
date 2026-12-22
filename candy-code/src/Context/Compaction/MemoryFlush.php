<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context\Compaction;

use SugarCraft\Code\App\App;
use SugarCraft\Code\Context\PromptFence;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookInterface;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Messages\AssistantMessage;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Runtime;
use SugarCraft\Code\Tools\BuiltIn\MemoryTool;

/**
 * The memory flush before a compaction (roadmap 2.11, OpenClaw's pre-compaction
 * flush): one silent, tool-enabled step in which the model may save to memory
 * whatever is worth keeping beyond the session, before the summary replaces
 * the rows it would have read it from.
 *
 * WHY. A compaction summary is written for the conversation's next step: it
 * keeps what the task needs and drops the rest. A fact that matters to the
 * NEXT session — a user preference, a correction, a decision and why it was
 * taken, how the project builds — is exactly what it drops, and the memory
 * store ({@see MemoryTool}, roadmap 5.1) is where such a fact belongs. This is
 * the last moment the model can still read it.
 *
 * SILENT. The flush's request and reply never join the conversation: they are
 * not in the transcript, not shown, and not sent again. What persists is what
 * the Memory tool wrote. Its usage is billed like any step.
 *
 * CACHED. The request is the request the model was last sent — same system
 * prompt, same tool schemas, same history through the same ledger — plus one
 * user row ({@see INSTRUCTION}), the shape the step summary uses
 * ({@see StepSummarizer}), so its prefix is one the provider already holds.
 * Every tool stays advertised; this hook, registered on the flush's own copy
 * of the PreToolUse chain, refuses every call but the Memory tool's, and the
 * flush answers every permission question with no — nobody is asked anything
 * during a step nobody sees.
 *
 * IT ONLY ADDS TO WHAT PEOPLE WROTE. Nobody is asked and nobody watches, so its
 * Memory tool is the automatic one ({@see MemoryTool::asAutomatic()}): it
 * deletes nothing and edits only automatic notes nobody changed, each copied
 * first.
 *
 * ONCE PER COMPACTION CYCLE. The engine runs it right before a step summary it
 * is about to write, and not again until that summary has landed: a summary
 * that fails and is retried on a later step does not flush twice.
 */
final readonly class MemoryFlush implements HookInterface
{
    public const NAME = 'memory-flush';

    /** The flush's one user row. */
    public const INSTRUCTION = 'The conversation above is about to be compacted: the harness will replace its older part '
        . 'with a summary, and anything the summary does not carry will be lost. Before that, save what is worth '
        . 'keeping beyond this session with the Memory tool — durable facts about the project, the user\'s '
        . 'preferences and corrections, decisions and why they were taken — using "save", or "str_replace" to '
        . 'correct a note that was saved automatically; no other note can be changed and none deleted here, so '
        . 'save a correction to one of those as a new note. Do not save task progress or anything the summary will carry, and '
        . 'prefer saving nothing to saving noise. When a note says why something failed, write the cause as '
        . '"suspected" unless the output of a command above proves it: a later session reads a note as fact. `tags` is '
        . 'a JSON array of strings. Only the Memory tool runs here. If there is nothing to save, '
        . 'reply NONE and call no tool.';

    /** How long ago, in seconds, a note may have changed and still be offered as the one to update. */
    public const RECENT_SECONDS = 900;

    /** Most of those notes the request names, and the characters shown of each. */
    private const RECENT_NOTES = 10;
    private const RECENT_NOTE_CHARS = 300;

    /** What a call to any other tool is told during the flush. */
    public const REFUSAL = 'Only the Memory tool runs during the pre-compaction memory flush.';

    public static function new(): self
    {
        return new self();
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function event(): HookEvent
    {
        return HookEvent::PreToolUse;
    }

    public function matcher(): string
    {
        return '.*';
    }

    public function execute(HookContext $context): HookResult
    {
        return $context->toolName === MemoryTool::NAME
            ? HookResult::allow()
            : HookResult::deny(self::REFUSAL);
    }

    /**
     * Whether $tools can flush at all: no Memory tool, nowhere to write.
     *
     * @param iterable<mixed> $tools
     */
    public static function available(iterable $tools): bool
    {
        foreach ($tools as $tool) {
            if ($tool instanceof MemoryTool) {
                return true;
            }
        }

        return false;
    }

    /**
     * {@see INSTRUCTION}, and the notes saved in the last few minutes: the
     * automatic memory pass and the model's own saves cover the same stretch of
     * work, and without them the flush wrote the same fact a second time. It is
     * the last row of a request that is sent once, so it may differ each time.
     *
     * @param iterable<mixed> $tools
     */
    public static function request(iterable $tools, ?\DateTimeImmutable $now = null): string
    {
        $since = ($now ?? new \DateTimeImmutable())->modify('-' . self::RECENT_SECONDS . ' seconds');
        $lines = [];
        foreach ($tools as $tool) {
            if (!$tool instanceof MemoryTool) {
                continue;
            }
            foreach (\array_slice($tool->notesChangedSince($since), 0, self::RECENT_NOTES) as $entry) {
                $text = trim((string) preg_replace('/\s+/u', ' ', $entry->content()));
                $lines[] = '- ' . $entry->id() . ($tool->mayEditUnasked($entry) ? ' (automatic): ' : ': ') . PromptFence::escape(
                    mb_strlen($text) > self::RECENT_NOTE_CHARS ? mb_substr($text, 0, self::RECENT_NOTE_CHARS) . '…' : $text,
                );
            }
            break;
        }

        return $lines === [] ? self::INSTRUCTION : self::INSTRUCTION
            . "\n\nSaved in the last few minutes, by you or by the harness. Do not save again what one of them says. Correct "
            . "one marked (automatic) with \"str_replace\" instead of saving another:\n" . implode("\n", $lines);
    }

    /**
     * Run the flush step on $runtime — whose hook chain carries this hook —
     * over $app's conversation. Returns one entry per Memory call that
     * wrote ({@see MemoryTool::WRITE_ACTIONS}) and succeeded: its result
     * row, whole (ISS-070 — the bare count the caller threw away is why a
     * silent flush could rewrite memory with nothing on the transcript to
     * show it). count() of the list is the saved number; a `view` or
     * `recall` the flush made on the way is not a saved note.
     * A flush that fails costs the compaction nothing: it throws only what
     * the caller chooses to let through, and the engine swallows it.
     *
     * @param \Closure(AssistantMessage): void $onAssistant bills the step's response
     * @return list<string> one result row per writing Memory call that reported success
     */
    public static function run(
        Runtime $runtime,
        App $app,
        \Closure $onAssistant,
        ?callable $onProgress = null,
        ?callable $onHeartbeat = null,
    ): array {
        $request = $app->withMessages([...$app->messages, UserMessage::harness(self::request($app->tools))]);
        $request = $request->withTools(array_map(
            static fn (mixed $tool): mixed => $tool instanceof MemoryTool ? $tool->asAutomatic() : $tool,
            $app->tools,
        ));
        $refuseAsks = static fn (): bool => false;

        $saved = [];
        // Call id => whether that Memory call writes. A flush that looks its
        // notes up before saving succeeds at a `view` or `recall` too, and
        // those rows are no saved note.
        $writes = [];
        foreach ($runtime->run($request, null, $refuseAsks, null, $onProgress, $onHeartbeat) as $message) {
            if ($message instanceof AssistantMessage) {
                $onAssistant($message);
                foreach ($message->toolCalls() ?? [] as $call) {
                    $writes[$call->id()] = $call->name() === MemoryTool::NAME
                        && \in_array($call->arguments()['action'] ?? null, MemoryTool::WRITE_ACTIONS, true);
                }
            } elseif ($message instanceof ToolResultMessage && !$message->isError() && ($writes[$message->toolCallId()] ?? false)) {
                $saved[] = $message->content();
            }
        }

        return $saved;
    }
}
