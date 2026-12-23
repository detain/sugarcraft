<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Code\Attachments\ContextMentions;
use SugarCraft\Code\Backend\CallForecast;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\PathJail;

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
 * ({@see ChatApproval::answersAsk()}). Every method answers the reason why not,
 * to be put into a sentence, or null.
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

    /**
     * Why the file $path may not be read, or null. It has to be inside the
     * root, as for the `Read` tool, and is judged as it is written and as the
     * file it leads to: a rule may name either.
     */
    public function file(string $path): ?string
    {
        $resolved = PathJail::resolve($this->root, $path);
        if ($resolved === null) {
            return Lang::t('host.chat.reason.outside');
        }

        return $this->refusal(new ToolCall('Read', ['file_path' => $path]))
            ?? $this->refusal(new ToolCall('Read', ['file_path' => $resolved]));
    }

    /** Why the file $path may not be written, or null. */
    public function write(string $path): ?string
    {
        $resolved = PathJail::resolveForCreate($this->root, $path);
        if ($resolved === null) {
            return Lang::t('host.chat.reason.outside');
        }

        return $this->refusal(new ToolCall('Write', ['file_path' => $path]))
            ?? $this->refusal(new ToolCall('Write', ['file_path' => $resolved]));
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
                'mcp__' . explode(':', $rest, 2)[0] . '__read_resource',
                ['uri' => explode(':', $rest, 2)[1] ?? ''],
            )),
            // Attaches one sentence that names the agent; the model's own call is judged when it makes it.
            'agent' => null,
            default => $this->refusal(new ToolCall('WebFetch', ['url' => $keyword])),
        };
    }
}
