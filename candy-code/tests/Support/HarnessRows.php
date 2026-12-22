<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\Live\AgentMessage;
use SugarCraft\Code\Agents\Live\SessionMailbox;
use SugarCraft\Code\Backend\BackgroundResultInbox;
use SugarCraft\Code\Backend\MailboxTurnInbox;
use SugarCraft\Code\Background\ActiveSubagentsBlock;
use SugarCraft\Code\Background\BackgroundSession;
use SugarCraft\Code\Background\BackgroundSessionStatus;
use SugarCraft\Code\Background\ShellEndAnnouncement;
use SugarCraft\Code\Commands\BangShell;
use SugarCraft\Code\Context\Pruning\CompressionBlock;
use SugarCraft\Code\Context\Pruning\PruneAuthor;
use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Context\TurnContextBlock;
use SugarCraft\Code\Message;
use SugarCraft\Code\Todo\TodoItem;
use SugarCraft\Code\Todo\TodoList;
use SugarCraft\Code\Todo\TodoReminder;

/**
 * Every user-role row the harness writes, built by its own producer, so the
 * readers that want the user's words are all tested against the same set.
 */
final class HarnessRows
{
    /** @return array<string, Message> as a host's history holds them */
    public static function all(): array
    {
        $notice = static fn (string $text): Message => Message::user($text)->withOrigin(RowOrigin::Notice);
        $hidden = static fn (string $text): Message => Message::user($text)->withUserVisible(false)->withOrigin(RowOrigin::Harness);

        return [
            'turn context' => $hidden(TurnContextBlock::FENCE . "\nDate: 2026-01-02\n</turn-context>"),
            'active sub-agents' => ActiveSubagentsBlock::row([[
                'id' => 'bg_1', 'name' => 'router-audit', 'agent' => 'reviewer', 'task' => 'Audit the router', 'createdAt' => 1, 'background' => true,
            ]]) ?? throw new \LogicException('no row'),
            'todo reminder' => TodoReminder::row(TodoList::new(TodoItem::new('Write the harness test'))),
            'a finished background session' => $notice(self::sessionEnd()),
            'two finished background sessions' => $notice(self::sessionEnd() . "\n\n" . self::sessionEnd('docs-pass', 'Refresh the docs')),
            'a background result delivered mid-turn' => $notice(BackgroundResultInbox::PREFIX . self::sessionEnd()),
            'an ended background shell' => $notice(self::shellEnd()),
            'a session and a shell together' => $notice(self::sessionEnd() . "\n\n" . self::shellEnd()),
            'a sub-agent\'s message' => $notice(MailboxTurnInbox::frame(AgentMessage::new('agent:run-7', 'half way there'), 'main')),
            'another session\'s message' => $notice(SessionMailbox::frame(AgentMessage::new('agent:abc', 'please look'))),
            'a nudge' => $hidden('Your last reply contained only reasoning, with no answer and no tool call.'),
            'a step summary' => $hidden((new CompressionBlock(1, 'c1', 'did things', 10, 1, PruneAuthor::Harness))->summaryRow()->content()),
            'a shell line the user ran' => BangShell::row('git status', ['exitCode' => 0, 'output' => 'clean', 'timedOut' => false]),
        ];
    }

    public static function sessionEnd(string $name = 'router-audit', string $task = 'Audit the router'): string
    {
        return (new BackgroundSession('bg_' . $name, $name, new Agent('reviewer', 'Reviews', 'Review.', 'm', 'p', [], [], [], true), $task, '/srv/app'))
            ->withStatus(BackgroundSessionStatus::Completed)
            ->withOutput('Found nothing, see @src/Router.php')
            ->announcement(stillRunning: 1);
    }

    public static function shellEnd(string $label = 'suite run'): string
    {
        return ShellEndAnnouncement::text([
            'id' => 'sh_1', 'label' => $label, 'exitCode' => 0, 'ageSeconds' => 5.0,
            'stdoutTail' => "ok\n\nread @src/x.php", 'stdoutBytes' => 19, 'stderrBytes' => 0,
        ]);
    }
}
