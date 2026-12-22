<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools\BuiltIn;

use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\ApprovalVerdict;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Tools\Catalog\BuildsFromCatalog;
use SugarCraft\Code\Tools\Catalog\BuiltInTool;
use SugarCraft\Code\Tools\Catalog\ToolBuildContext;
use SugarCraft\Code\Tools\Catalog\ToolPermissionClass;
use SugarCraft\Code\Tools\DelegatesToEngine;
use SugarCraft\Code\Tools\RelaysPermissionAsks;
use SugarCraft\Code\Tools\TakesToolCallId;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;

/**
 * The model asks the person at the keyboard one question and waits for the
 * answer (roadmap 5.7-2): a fact the code cannot answer, a choice between
 * designs, a confirmation before a plan commits to something.
 *
 * THE QUESTION RIDES THE 1.C ASK CHANNEL, NOT A CHANNEL OF ITS OWN. The tool
 * puts it to the approver the turn runs with — the same closure a gate `Ask`
 * reaches ({@see RelaysPermissionAsks}): in the TUI the turn child's
 * {@see \SugarCraft\Code\Backend\ChildChannel}, so the question crosses the
 * socket as an `ask` frame and opens the 1.C-2 modal; under
 * `candy-code serve` the same frame becomes the durable
 * `permission.requested` event every client sees. The reply vocabulary is the
 * modal's, read as an answer:
 *
 * - `y` (a permitting reply) takes option 1, the recommended one — or "yes"
 *   for a question with no options;
 * - `r` and a typed note is the answer in the user's own words; a note that
 *   is just an option's number picks that option;
 * - `n` declines, which the model reads as "no" for a yes/no question;
 * - nobody answering (the turn ended under the question) is an error result,
 *   never an answer.
 *
 * PERMISSION CLASS: no-ask. The call itself is the prompt, so a gate `Ask`
 * in front of it would put the same person two questions for one; under
 * `plan` it must run, since asking is half of what plan mode is for. A
 * `permissionRules` Deny still turns it off.
 *
 * WHO CAN BE ASKED. Without an approver, under `dont-ask`, or in a run
 * {@see withoutInteractiveUser()} marked (the `-p` path,
 * {@see \SugarCraft\Code\Cli\NonInteractive}), the call fails closed with a
 * result telling the model to decide for itself and say what it assumed — a
 * question nobody can answer must not stall a headless run or be read as a
 * "no". It is a {@see DelegatesToEngine} tool only to read the turn's
 * permission mode; the side effect of that interface is wanted too: every
 * engine-bound tool is withheld from Task sub-agents and workflow stages, and
 * a sub-agent must not interrupt the user directly (Kilo's `question: false`,
 * Claude Code's subagent tool removals).
 *
 * {@see \SugarCraft\Code\Backend\EngineBackend::turnTools()} binds the
 * turn's approver through {@see withPermissionApprover()}: the TUI child's
 * channel (the 1.C modal), `serve`'s `permission.requested`.
 *
 * S-X06 (2026-11-13): this class's with*() methods hand-carry their constructor
 * inputs (fewer than seven, so exempt from the mutate() sweep); the ruling and
 * its guard live in tests/Support/MutateDriftGuardTest.php.
 */
#[BuiltInTool(name: self::NAME, permission: ToolPermissionClass::NoAsk, position: 21, gloss: 'put one question to the user, with optional choices, and wait for the answer')]
final readonly class AskUserTool implements Tool, BuildsFromCatalog, DelegatesToEngine, RelaysPermissionAsks, TakesToolCallId
{
    public const NAME = 'AskUser';

    public const MAX_QUESTION_CHARS = 2000;

    public const MAX_OPTIONS = 6;

    public const MAX_OPTION_CHARS = 200;

    /** What the result says before the user's own words. */
    private const ANSWERED = 'The user answered: ';

    /**
     * The same for words with a blank line in them. A blank line is also what
     * sets off a note a hook adds to the result, so the result says how many
     * lines are the user's.
     */
    private const ANSWERED_LINES = 'The user answered, in %d lines: ';

    /** What it says before the option the user picked, with the option's number. */
    private const CHOSE = 'The user chose option %d: ';

    private const DECLINED = 'The user declined the question.';

    /** The one-line label the modal's call row shows is cut at this many characters. */
    private const LABEL_CHARS = 120;

    /**
     * @param ?\Closure(ToolCall, HookResult): mixed $approver the turn's approver; null when nothing can answer
     * @param ?PermissionMode                        $mode     the turn's permission mode, null when unknown
     * @param string                                 $noUser   why nobody can be asked in this run; '' when someone might
     */
    private function __construct(
        private ?\Closure $approver = null,
        private ?PermissionMode $mode = null,
        private string $noUser = '',
    ) {
    }

    public static function new(): self
    {
        return new self();
    }

    public static function fromCatalog(ToolBuildContext $context): self
    {
        return self::new();
    }

    /**
     * Bound per turn: the copy knows the turn's permission mode, and keeps
     * whatever approver and headless marking this one carries.
     */
    public function withEngine(EngineBackend $engine, ?\Closure $heartbeat = null, ?\Closure $subAgentEmitter = null): self
    {
        return new self($this->approver, $engine->permissionGate()?->mode(), $this->noUser);
    }

    /**
     * @param \Closure(ToolCall, HookResult): mixed $approver
     */
    public function withPermissionApprover(\Closure $approver): self
    {
        return new self($approver, $this->mode, $this->noUser);
    }

    /**
     * A copy that never asks, whatever approver it is later bound to:
     * `$why` says why nobody can answer here ("this is a non-interactive
     * `-p` run"), and the model reads it.
     */
    public function withoutInteractiveUser(string $why): self
    {
        return new self($this->approver, $this->mode, trim($why) === '' ? 'nobody is at the keyboard' : trim($why));
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function description(): string
    {
        return 'Ask the user one question and wait for the answer. Use it when the work depends on something '
            . 'the code cannot tell you — a requirement, a preference, a choice between designs — and a wrong '
            . 'guess would be expensive; do not use it for things you can find out by reading the project. One '
            . 'question per call. When there are clear alternatives, pass them as `options`, put the one you '
            . 'recommend first and say why in the question; the user can still answer in their own words. The '
            . 'answer comes back as the result. If nobody can answer (a non-interactive run), decide yourself '
            . 'and state the assumption in your reply.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'question' => [
                    'type' => 'string',
                    'description' => sprintf('The question, complete on its own (at most %d characters)', self::MAX_QUESTION_CHARS),
                ],
                'options' => [
                    'type' => 'array',
                    \SugarCraft\Code\Tools\ArgumentCheck::COMMA_LIST => false,
                    'description' => sprintf(
                        'Optional choices, 2 to %d, the recommended one first (each at most %d characters)',
                        self::MAX_OPTIONS,
                        self::MAX_OPTION_CHARS,
                    ),
                    'items' => ['type' => 'string'],
                ],
            ],
            'required' => ['question'],
        ];
    }

    public function execute(array $args): ToolResult
    {
        $refusal = $this->whyNobodyCanAnswer();
        if ($refusal !== null) {
            return new ToolResult('', $refusal, true);
        }

        try {
            [$question, $options] = self::parse($args);
        } catch (\InvalidArgumentException $e) {
            return new ToolResult('', 'Error: ' . $e->getMessage() . '. Nothing was asked.', true);
        }

        $callId = is_string($args['id'] ?? null) ? $args['id'] : '';
        // The row carries the question alone: the modal that renders this
        // very call prints its own header, and the old prefix made the same
        // sentence appear twice on one screen.
        $call = new ToolCall($callId, self::NAME, [
            'description' => self::label($question),
            'question' => $question,
            'options' => $options,
        ]);

        try {
            /** @var \Closure(ToolCall, HookResult): mixed $approver */
            $approver = $this->approver;
            $verdict = ApprovalVerdict::of($approver($call, HookResult::ask(self::prompt($question, $options))));
        } catch (\Throwable $e) {
            $verdict = ApprovalVerdict::unanswered('the question could not be put: ' . $e->getMessage());
        }

        return self::answer($verdict, $options);
    }

    /**
     * The answer the model reads for `$verdict` — see the class docblock for
     * the reply vocabulary.
     *
     * @param list<string> $options
     */
    public static function answer(ApprovalVerdict $verdict, array $options): ToolResult
    {
        if ($verdict->isUnanswered()) {
            $why = $verdict->feedback === '' ? 'the turn ended before it was answered' : $verdict->feedback;

            return new ToolResult('', "Nobody answered the question ({$why}). Decide yourself, state the assumption in your reply, and go on.", true);
        }

        $typed = self::typedAnswer($verdict->feedback);
        if ($typed === null) {
            // Feedback that is not the user's words: a refusal the harness
            // wrote (a parallel member with no channel of its own, a timeout)
            // or somebody else's (an approver in a chat channel). It gives its
            // own reason, so nothing is said here about who saw the question.
            return new ToolResult('', "The question was not answered: {$verdict->feedback}. Decide yourself, state the assumption in your reply, and go on.", true);
        }

        if ($typed !== '') {
            $picked = self::pickedOption($typed, $options);

            return new ToolResult('', $picked === null
                ? (str_contains($typed, "\n\n") ? sprintf(self::ANSWERED_LINES, substr_count($typed, "\n") + 1) : self::ANSWERED) . $typed
                : sprintf(self::CHOSE, $picked + 1) . $options[$picked]);
        }

        if ($verdict->permits()) {
            return new ToolResult('', $options === []
                ? self::ANSWERED . 'yes'
                : sprintf(self::CHOSE, 1) . $options[0]);
        }

        return new ToolResult('', self::DECLINED . ' Read that as "no" if it was a yes/no question; '
            . 'otherwise do not ask it again — decide yourself and state the assumption in your reply.');
    }

    /**
     * The user's answer in a result {@see answer()} wrote: the option picked,
     * the words typed, '' for a declined question; null when $result holds no
     * answer. What the transcript shows, live and after a reload, since the
     * result's text is all that is kept of it. A note a hook added to the
     * result is not part of it.
     */
    public static function answerIn(string $result): ?string
    {
        if (str_starts_with($result, self::DECLINED)) {
            return '';
        }
        $number = static fn (string $lead): string => str_replace('%d', '(\d+)', preg_quote($lead, '/'));
        if (preg_match('/\A' . $number(self::ANSWERED_LINES) . '(.*)\z/s', $result, $match) === 1) {
            return trim(implode("\n", \array_slice(explode("\n", $match[2]), 0, (int) $match[1])));
        }
        foreach ([preg_quote(self::ANSWERED, '/'), $number(self::CHOSE)] as $lead) {
            if (preg_match('/\A' . $lead . '/', $result, $match) === 1) {
                return trim(explode("\n\n", substr($result, \strlen($match[0])), 2)[0]);
            }
        }

        return null;
    }

    /** Why this call cannot be put to anyone, or null when it can. */
    private function whyNobodyCanAnswer(): ?string
    {
        $fallback = ' Decide yourself, state the assumption in your reply, and go on.';
        if ($this->noUser !== '') {
            return "No one can answer here: {$this->noUser}." . $fallback;
        }
        if ($this->mode === PermissionMode::DontAsk) {
            return 'No one can answer here: the session runs in `dont-ask` mode, which puts nothing to the user.' . $fallback;
        }
        if ($this->approver === null) {
            return 'No one can answer here: no interactive user is attached to this run.' . $fallback;
        }

        return null;
    }

    /**
     * The question as one text: the question, then its options numbered, the
     * recommended one marked. What the web card shows, what a screen reader
     * announces and what an MCP elicitation reuses.
     *
     * No answer keys: the TUI modal lays the question out from the call's own
     * `question` / `options` and prints its keys in its own footer
     * ({@see \SugarCraft\Code\Tui\PermissionModal\QuestionFormLayout}), and
     * a key line here was TUI text that the web card printed and a screen
     * reader announced in place of the question.
     *
     * PUBLIC since C-MCP-3.b: an MCP elicitation is put to the same modal,
     * and reusing this shape (not imitating it) is what keeps the TUI modal
     * and the web permission card rendering server questions with no new UI.
     *
     * @param list<string> $options
     */
    public static function prompt(string $question, array $options): string
    {
        $lines = [$question];
        if ($options !== []) {
            $lines[] = '';
            foreach ($options as $i => $option) {
                $lines[] = sprintf('%d. %s%s', $i + 1, $option, $i === 0 ? ' (recommended)' : '');
            }
        }

        return implode("\n", $lines);
    }

    /**
     * The user's own words in a refusal's feedback: '' for none, null when
     * the feedback is a reason the harness wrote rather than the user.
     *
     * PUBLIC since C-MCP-3.b: the MCP elicitation adapter reads answers
     * through the same funnel `answer()` does, so one verdict dialect cannot
     * drift into two "what did the user type" interpretations.
     */
    public static function typedAnswer(string $feedback): ?string
    {
        if ($feedback === '') {
            return '';
        }

        // The label ApprovalVerdict puts on a person's note, derived from the
        // verdict itself so a reworded label cannot strand this check.
        $label = substr(ApprovalVerdict::rejectedByUser('x')->feedback, 0, -1);

        return str_starts_with($feedback, $label) ? trim(substr($feedback, \strlen($label))) : null;
    }

    /**
     * @param list<string> $options
     */
    public static function pickedOption(string $typed, array $options): ?int
    {
        if (preg_match('/\A\s*(\d+)\s*[.)]?\s*\z/', $typed, $m) === 1) {
            $index = (int) $m[1] - 1;

            return isset($options[$index]) ? $index : null;
        }

        foreach ($options as $i => $option) {
            if (strcasecmp(trim($typed), $option) === 0) {
                return $i;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function parse(array $args): array
    {
        $question = $args['question'] ?? null;
        if (!is_string($question) || trim($question) === '') {
            throw new \InvalidArgumentException('`question` must be a non-empty string');
        }
        $question = self::clean($question);
        if (mb_strlen($question) > self::MAX_QUESTION_CHARS) {
            throw new \InvalidArgumentException(sprintf('`question` is longer than %d characters', self::MAX_QUESTION_CHARS));
        }

        $raw = $args['options'] ?? [];
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new \InvalidArgumentException('`options` must be a list of strings');
        }

        $options = [];
        foreach ($raw as $option) {
            if (!is_string($option) || trim($option) === '') {
                throw new \InvalidArgumentException('every option must be a non-empty string');
            }
            $option = (string) preg_replace('/\s+/u', ' ', self::clean($option));
            if (mb_strlen($option) > self::MAX_OPTION_CHARS) {
                throw new \InvalidArgumentException(sprintf('an option is longer than %d characters', self::MAX_OPTION_CHARS));
            }
            foreach ($options as $seen) {
                if (strcasecmp($seen, $option) === 0) {
                    throw new \InvalidArgumentException("the option \"{$option}\" is listed twice");
                }
            }
            $options[] = $option;
        }

        if ($options !== [] && (\count($options) < 2 || \count($options) > self::MAX_OPTIONS)) {
            throw new \InvalidArgumentException(sprintf('`options` needs 2 to %d choices, or none', self::MAX_OPTIONS));
        }

        return [$question, $options];
    }

    /**
     * Model text on its way to a person: control bytes dropped (line breaks
     * kept), so the modal and a server client draw what the model meant
     * rather than what a stray escape would make of it.
     */
    private static function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));

        return trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', $text));
    }

    /**
     * One display line for a card title, clipped to {@see LABEL_CHARS}.
     * PUBLIC since C-MCP-3.b so an MCP elicitation labels itself with the
     * same funnel `AskUser` uses — the card rows must not diverge in shape.
     */
    public static function label(string $text): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($line) > self::LABEL_CHARS ? mb_substr($line, 0, self::LABEL_CHARS - 1) . '…' : $line;
    }
}
