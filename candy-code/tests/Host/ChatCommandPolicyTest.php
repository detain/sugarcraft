<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\CallForecast;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatCommandPolicy;
use SugarCraft\Code\Host\ChatTextJudge;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\ToolCall;

final class ChatCommandPolicyTest extends TestCase
{
    /** @var list<string> the calls the policy asked about, `Tool(first argument)` */
    private array $asked = [];

    /**
     * A new command must be put on one of the lists: read what it does, and
     * whether a person in a chat may do that without an approver.
     */
    public function testEveryCommandTheHostRunsIsClassifiedOnce(): void
    {
        $hosted = array_map(
            static fn (BuiltInCommand $command): string => $command->name(),
            array_filter(BuiltInCommands::all(), static fn (BuiltInCommand $command): bool => $command->hostCommand !== null),
        );
        self::assertNotSame([], $hosted);
        $missing = array_filter($hosted, static fn (string $name): bool => !ChatCommandPolicy::classifies($name));
        self::assertSame([], array_values($missing), 'commands ChatCommandPolicy does not know');

        $listed = [...ChatCommandPolicy::FREE, ...array_keys(ChatCommandPolicy::SHOWS), ...ChatCommandPolicy::CALLS];
        self::assertSame($listed, array_values(array_unique($listed)), 'one command, one list');
        self::assertSame([], array_values(array_diff($listed, $hosted)), 'names no host command has');
    }

    #[TestWith(['made-up', '/made-up'])]
    #[TestWith(['fast', '/fast on'])]
    #[TestWith(['model', '/model other'])]
    #[TestWith(['effort', '/effort high'])]
    #[TestWith(['output-style', '/output-style brief'])]
    #[TestWith(['permissions', '/permissions mode auto'])]
    #[TestWith(['permissions', '/permissions forget 1'])]
    #[TestWith(['agents', '/agents use reviewer'])]
    #[TestWith(['agents', '/agents accept reviewer'])]
    #[TestWith(['skills', '/skills accept howto'])]
    #[TestWith(['mcp', '/mcp login docs'])]
    #[TestWith(['schedules', '/schedules remove 1'])]
    #[TestWith(['insights', '/insights'])]
    #[TestWith(['loop', '/loop 1m look again'])]
    #[TestWith(['loop', '/loop 90s /status'])]
    #[TestWith(['goal', '/goal the tests pass'])]
    #[TestWith(['goal', '/goal stop the leak'])]
    #[TestWith(['grind', '/grind the tests pass'])]
    #[TestWith(['grind', '/grind clear the backlog'])]
    #[TestWith(['share', '/share serve'])]
    #[TestWith(['memory', '/memory import claude'])]
    #[TestWith(['handoff', '/handoff --remote host1'])]
    #[TestWith(['bg', '/bg !touch marker'])]
    #[TestWith(['bg', '/bg read @notes.txt'])]
    #[TestWith(['fork', '/fork use $howto'])]
    public function testThisNeedsANamedApprover(string $name, string $text): void
    {
        self::assertNotNull($this->refusal($name, $text, ChatApproval::Open));
        self::assertNull($this->refusal($name, $text, ChatApproval::Named));
    }

    #[TestWith(['help', '/help'])]
    #[TestWith(['fast', '/fast'])]
    #[TestWith(['permissions', '/permissions explain Bash'])]
    #[TestWith(['agents', '/agents reviewer'])]
    #[TestWith(['mcp', '/mcp list'])]
    #[TestWith(['schedules', '/schedules'])]
    #[TestWith(['loop', '/loop'])]
    #[TestWith(['goal', '/goal'])]
    #[TestWith(['goal', '/goal clear'])]
    #[TestWith(['goal', '/goal  STOP '])]
    #[TestWith(['grind', '/grind'])]
    #[TestWith(['grind', '/grind off'])]
    #[TestWith(['context', '/context'])]
    #[TestWith(['memory', '/memory list'])]
    #[TestWith(['workflow', '/workflow list'])]
    #[TestWith(['shells', '/shells'])]
    #[TestWith(['tasks', '/tasks'])]
    #[TestWith(['rewind', '/rewind 1'])]
    public function testThisIsFreeAndAsksAboutNoCall(string $name, string $text): void
    {
        self::assertNull($this->refusal($name, $text, ChatApproval::None, PermissionAction::Deny));
        self::assertSame([], $this->asked);
    }

    #[TestWith(['commit', '/commit a message', "Bash(git commit -m 'a message')"])]
    #[TestWith(['diff', '/diff', 'Bash(git diff)'])]
    #[TestWith(['export', '/export', 'Write(export.txt)'])]
    #[TestWith(['export', '/export out.md', 'Write(out.md)'])]
    #[TestWith(['share', '/share --file=out.md', 'Write(out.md)'])]
    #[TestWith(['context', '/context --raw dump.txt', 'Write(dump.txt)'])]
    #[TestWith(['memory', '/memory add likes tea', 'Memory(add)'])]
    #[TestWith(['rewind', '/rewind 1 --files', 'Write(.)'])]
    #[TestWith(['undo', '/undo', 'Write(.)'])]
    #[TestWith(['websearch', '/websearch tea', 'WebSearch(tea)'])]
    #[TestWith(['generate', '/generate a cat', 'GenerateImage(a cat)'])]
    #[TestWith(['workflow', '/workflow run nightly', 'Workflow(nightly)'])]
    #[TestWith(['bg', '/bg count the files', 'Task(bg)'])]
    #[TestWith(['shells', '/shells stop 3', 'ShellStop(3)'])]
    #[TestWith(['shells', '/shells send 3 y', 'ShellSend(3)'])]
    #[TestWith(['play', '/play clip.mp4', 'Read(clip.mp4)'])]
    public function testThisIsTheToolCallItStandsFor(string $name, string $text, string $call): void
    {
        self::assertNotNull($this->refusal($name, $text, ChatApproval::Named, PermissionAction::Deny));
        self::assertSame($call, $this->asked[0]);
        self::assertNull($this->refusal($name, $text, ChatApproval::None, PermissionAction::Allow));
    }

    #[TestWith(['export', '/export ../out.txt'])]
    #[TestWith(['share', '/share /etc/out.md'])]
    #[TestWith(['play', '/play ../clip.mp4'])]
    public function testNoFileOutsideTheProject(string $name, string $text): void
    {
        self::assertNotNull($this->refusal($name, $text, ChatApproval::Named));
    }

    private function refusal(string $name, string $text, ChatApproval $approval, PermissionAction $answer = PermissionAction::Allow): ?string
    {
        $this->asked = [];
        $gate = new PermissionGate(PermissionMode::Default, [new PermissionRule('*', $answer)]);
        $forecast = function (ToolCall $call) use ($gate): CallForecast {
            $this->asked[] = $call->name . '(' . (array_values($call->arguments)[0] ?? '') . ')';

            return CallForecast::of($call, sys_get_temp_dir(), null, $gate, null);
        };

        return ChatCommandPolicy::refusal($name, $text, ChatTextJudge::new($forecast, $approval, sys_get_temp_dir()));
    }
}
