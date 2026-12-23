<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Support;

use SugarCraft\Code\Backend\CallForecast;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatCommandPolicy;
use SugarCraft\Code\Host\ChatTextJudge;
use SugarCraft\Code\Host\ChatTextRefused;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Host\Commands\HostCommand;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\ToolCall;

/** A built-in command as a chat's text runs it, without a session around it. */
final class ChatCommandRun
{
    private function __construct()
    {
    }

    /**
     * What $text answers in a chat, or the reason it is refused for.
     *
     * @param \Closure(ChatTextJudge): CommandContext $context
     * @param list<PermissionRule> $rules ahead of one that allows everything
     */
    public static function answer(string $text, ChatApproval $approval, string $root, \Closure $context, array $rules = []): CommandResult|string
    {
        $gate = new PermissionGate(PermissionMode::Default, [...$rules, new PermissionRule('*', PermissionAction::Allow)]);
        $judge = ChatTextJudge::new(static fn (ToolCall $call): CallForecast => CallForecast::of($call, $root, null, $gate, null), $approval, $root);
        $refused = ChatCommandPolicy::refusal(self::nameOf($text), $text, $judge);
        if ($refused !== null) {
            return $refused;
        }
        try {
            return self::command($text)->run($context($judge), $text);
        } catch (ChatTextRefused $late) {
            return $late->reason;
        }
    }

    /** {@see answer()} as text: every row but the echo, or the reason. */
    public static function said(CommandResult|string $answer): string
    {
        return \is_string($answer) ? $answer : implode("\n", array_map(static fn (Message $row): string => $row->content, \array_slice($answer->rows, 1)));
    }

    public static function command(string $text): HostCommand
    {
        return BuiltInCommands::forSpelling(self::nameOf($text))?->instantiateHostCommand() ?? throw new \LogicException($text);
    }

    private static function nameOf(string $text): string
    {
        return ltrim(CommandText::tokens($text)[0], '/');
    }
}
