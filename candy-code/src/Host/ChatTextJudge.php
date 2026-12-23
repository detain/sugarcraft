<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Attachments\ContextMentions;
use SugarCraft\Code\Backend\CallForecast;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\McpToolBridge;
use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Core\Util\PathJail as CorePathJail;

/**
 * Whether a shortcut in a chat's text may run: each is held to the tool call
 * it stands for, as if the model had made that call for the sender.
 *
 * A `!` line, an `@mention`, a skill and some host commands do their work
 * without the model, so without this the session's rules would bind what the
 * model does for a person in a chat and not what the person types there.
 *
 * What the session allows runs, what it refuses does not, and what it would
 * ask about runs for a sender who may answer that question
 * ({@see ChatApproval::answersAsk()}). A method answers the reason why not, to
 * be put into a sentence, or null; the ones for a command that is already
 * running throw it.
 */
final class ChatTextJudge
{
    /**
     * @param \Closure(ToolCall): CallForecast $forecast what the session would answer to a call
     * @param string $root where the session's relative paths begin
     */
    private function __construct(
        private readonly \Closure $forecast,
        private readonly ChatApproval $approval,
        private readonly string $root,
    ) {
    }

    /** @param \Closure(ToolCall): CallForecast $forecast */
    public static function new(\Closure $forecast, ChatApproval $approval, string $root): self
    {
        return new self($forecast, $approval, $root);
    }

    /** Why $call may not be made for the sender, or null. */
    public function refusal(ToolCall $call): ?string
    {
        $forecast = ($this->forecast)($call);

        return match (true) {
            $forecast->unseen => Lang::t('host.chat.reason.unseen'),
            $forecast->decision === PermissionDecision::Deny => Lang::t('host.chat.reason.denied', ['tool' => $call->name]),
            $forecast->decision === PermissionDecision::Ask && !$this->approval->answersAsk()
                => Lang::t('host.chat.reason.ask', ['tool' => $call->name]),
            default => null,
        };
    }

    /** Whether the sender is a named approver, who may see and change what is not this conversation's. */
    public function isNamed(): bool
    {
        return $this->approval->isNamed();
    }

    /** Why the sender may not change permissions or settings, or null. */
    public function needsNamed(): ?string
    {
        return $this->approval->isNamed() ? null : Lang::t('host.chat.reason.named');
    }

    /** Why the shell line $command may not run, or null. */
    public function shell(string $command): ?string
    {
        return $this->refusal(new ToolCall('Bash', ['command' => $command]));
    }

    /** Why the skill $name may not be used, or null. */
    public function skill(string $name): ?string
    {
        return $this->refusal(new ToolCall('Skill', ['name' => $name]));
    }

    /** Why the file $path may not be read, or null. */
    public function file(string $path): ?string
    {
        try {
            $this->fileToRead($path);
        } catch (ChatTextRefused $refused) {
            return $refused->reason;
        }

        return null;
    }

    /** Why the file $path may not be written, or null. */
    public function write(string $path): ?string
    {
        try {
            $this->fileToWrite($path);
        } catch (ChatTextRefused $refused) {
            return $refused->reason;
        }

        return null;
    }

    /**
     * Where the file $path is that may be read, links followed. Whoever reads
     * it uses this answer and not $path again, so that the file that was
     * judged is the file that is opened.
     *
     * It has to be inside the root, whoever asks, and is judged as it is
     * written and as the file it leads to: a rule may name either.
     *
     * @throws ChatTextRefused
     */
    public function fileToRead(string $path): string
    {
        return $this->located('Read', $path, $this->inside($path, PathJail::resolve(...)));
    }

    /**
     * {@see fileToRead()} for a file that may be written, or a directory that
     * may be written to.
     *
     * @throws ChatTextRefused
     */
    public function fileToWrite(string $path): string
    {
        return $this->located('Write', $path, $this->inside($path, PathJail::resolveForCreate(...)));
    }

    /**
     * {@see fileToWrite()} for an entry of a directory that will be replaced
     * or deleted: a link there is taken away itself and never written
     * through, so only the directory it is in is followed.
     *
     * @throws ChatTextRefused
     */
    public function entryToReplace(string $path): string
    {
        $at = strrpos($path, '/');
        $name = $at === false ? $path : substr($path, $at + 1);
        $directory = \in_array($name, ['', '.', '..'], true)
            ? null
            : $this->inside($at === false ? '.' : \dirname($path), PathJail::resolveForCreate(...));

        return $this->located('Write', $path, $directory === null ? null : rtrim($directory, '/') . '/' . $name);
    }

    /**
     * Hold the sender to $call, for a command that knows only on its way what
     * it is about to do.
     *
     * @throws ChatTextRefused
     */
    public function hold(ToolCall $call): void
    {
        self::refuse($this->refusal($call));
    }

    /** @throws ChatTextRefused unless the sender is a named approver */
    public function holdToNamed(): void
    {
        self::refuse($this->needsNamed());
    }

    /** @throws ChatTextRefused */
    private function located(string $tool, string $path, ?string $resolved): string
    {
        if ($resolved === null) {
            throw ChatTextRefused::because(Lang::t('host.chat.reason.outside'));
        }
        $this->hold(new ToolCall($tool, ['file_path' => $path]));
        $this->hold(new ToolCall($tool, ['file_path' => $resolved]));

        return $resolved;
    }

    /**
     * $path as $resolve finds it inside the root, or null.
     *
     * A leading `~` is somebody's home to whoever expands it and a plain name
     * to everybody else, so it is never taken for a file of the root. And the
     * jail lets a tool read back its own saved output from outside the root,
     * which is nothing a person in a chat has been given.
     *
     * @param \Closure(string, string): ?string $resolve
     */
    private function inside(string $path, \Closure $resolve): ?string
    {
        $resolved = str_starts_with($path, '~') ? null : $resolve($this->root, $path);
        $real = $resolved === null ? false : realpath($resolved);
        $root = realpath($this->root);

        return $real === false || ($root !== false && CorePathJail::within($real, $root)) ? $resolved : null;
    }

    /** @throws ChatTextRefused */
    private static function refuse(?string $reason): void
    {
        if ($reason !== null) {
            throw ChatTextRefused::because($reason);
        }
    }

    /**
     * Why the keyword mention `@$keyword` ({@see ContextMentions}) may not be
     * attached, or null.
     */
    public function keyword(string $keyword): ?string
    {
        [$kind, $rest] = [...explode(':', $keyword, 2), ''];

        return match ($kind) {
            // A revision the scanner refuses never reaches git.
            'diff' => $this->shell($rest !== '' && ContextMentions::isDiffRef($rest) ? 'git diff ' . $rest : 'git diff'),
            'pr' => $this->shell(ContextMentions::isPrNumber($rest) ? 'gh pr diff ' . $rest : 'gh pr diff'),
            // `Recall` reads this conversation only and the mention any stored
            // one, also somebody else's, so the tool's own answer is not enough.
            'session' => $this->refusal(new ToolCall('Recall', ['ref' => $keyword])) ?? $this->needsNamed(),
            'mcp' => $this->refusal(new ToolCall(
                McpToolBridge::wireNameFor(explode(':', $rest, 2)[0], 'read_resource'),
                ['uri' => explode(':', $rest, 2)[1] ?? ''],
            )),
            // Attaches one sentence that names the agent; the model's own call is judged when it makes it.
            'agent' => null,
            default => $this->refusal(new ToolCall('WebFetch', ['url' => $keyword])),
        };
    }
}
