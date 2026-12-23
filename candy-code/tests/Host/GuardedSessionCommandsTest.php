<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Config\Settings\SettingsWriter;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SubmitOptions;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Tests\Host\Support\GuardedSession;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\ModeCeiling;

/** A person uses the commands their policy lists and no other, whatever the command would do. */
final class GuardedSessionCommandsTest extends TestCase
{
    private ?GuardedSession $chat = null;

    /** @var list<array<string, mixed>> what was saved in the owner's settings */
    private array $saved = [];

    protected function tearDown(): void
    {
        $this->chat?->close();
    }

    /** @param list<string> $commands */
    private function open(array $commands, ApproveLevel $approve = ApproveLevel::None, PermissionMode $mode = PermissionMode::BypassPermissions, ModeCeiling $ceiling = ModeCeiling::Auto): string
    {
        $this->chat = GuardedSession::open(static fn (string $root): array => [new Bash($root)], $mode, services: [
            ScheduleRegistry::class => ScheduleRegistry::inMemory(),
            SettingsWriter::class => SettingsWriter::new('/never/config.json', function (array $set, array $unset): string {
                $this->saved[] = [$set, $unset];

                return '/never/config.json';
            }),
        ]);

        return $this->chat->authorize('Jane', GuardedSession::policy(['*'], [], $ceiling, $commands, $approve));
    }

    private function chat(): GuardedSession
    {
        return $this->chat ?? throw new \LogicException('not open');
    }

    /** @return iterable<string, array{string}> */
    public static function hosted(): iterable
    {
        foreach (BuiltInCommands::all() as $command) {
            foreach ($command->hostCommand === null ? [] : $command->spellings() as $name) {
                yield $name => [$name];
            }
        }
    }

    /** Also those anybody in an unguarded chat may use: what they show may be nothing for this person. */
    public function testNoCommandRunsThatIsNotListed(): void
    {
        $jane = $this->open(['made-up']);
        $before = $this->chat()->transcript();
        foreach (self::hosted() as $name => $_) {
            foreach ([$this->chat()->exec($name, '', $jane), $this->chat()->send('/' . $name, $jane)] as $answer) {
                self::assertInstanceOf(RpcError::class, $answer, $name);
                $own = BuiltInCommands::forSpelling($name)?->name() ?? '';
                self::assertStringContainsString(Lang::t('host.access.command', ['name' => $own]), $answer->getMessage());
            }
        }

        self::assertSame($before, $this->chat()->transcript());
    }

    #[TestWith(['context', 'tokens'])]
    #[TestWith(['tokens', 'context'])]
    #[TestWith(['status', 'status'])]
    public function testAListedCommandRunsUnderEachOfItsNames(string $listed, string $typed): void
    {
        $jane = $this->open([$listed]);

        self::assertIsArray($this->chat()->exec($typed, '', $jane));
        self::assertIsArray($this->chat()->send('/' . $typed, $jane));
    }

    /** @return iterable<string, array{string, list<string>, bool}> */
    public static function files(): iterable
    {
        yield 'a command file' => ['/deploy', ['deploy'], true];
        yield 'a command file nobody listed' => ['/deploy', ['status'], false];
        yield 'one in a folder' => ['/deploy/staging', ['deploy/staging'], true];
        yield 'one in a folder is not the one beside it' => ['/deploy/staging', ['deploy'], false];
        yield 'one of a bundle' => ['/reviewkit:review now', ['reviewkit:review'], true];
        yield 'one of a bundle under the bundle alone' => ['/reviewkit:review now', ['reviewkit'], false];
        yield 'a prompt of a server' => ['/mcp__docs__ask', ['status'], false];
        yield 'a file in the place of a built-in' => ['/status', ['help'], false];
        yield 'a name with words behind a colon' => ['/deploy:now', ['deploy'], true];
        yield 'a name with words behind a colon nobody listed' => ['/deploy:now', ['deploy:now'], false];
    }

    /** @param list<string> $listed */
    #[DataProvider('files')]
    public function testACommandFileIsUsedByItsWholeName(string $text, array $listed, bool $runs): void
    {
        $specs = [];
        foreach (['deploy', 'deploy/staging', 'reviewkit:review', 'mcp__docs__ask', 'status'] as $name) {
            $specs[$name] = new CommandSpec($name, 'a file', 'Session', template: 'say hello');
        }
        $host = SessionHost::new('s', WorkspaceContext::new(
            backend: EngineBackend::new(new ScriptedProvider([new CompleteResponse(content: 'done')]), 'm')->withPermissionGate(new PermissionGate(PermissionMode::Default)),
        ), customCommands: $specs);
        $jane = $host->authorize(GuardedSession::person('Jane'), GuardedSession::policy(['*'], commands: $listed));
        $answer = $host->submit($text, SubmitOptions::new()->withAuthorization($jane));

        self::assertSame($runs, $answer->isAdmitted(), (string) $answer->reason);
        if (!$runs) {
            self::assertStringContainsString(Lang::t('host.access.command', ['name' => explode(' ', $text)[0] === '/deploy:now' ? 'deploy' : substr(explode(' ', $text)[0], 1)]), (string) $answer->reason);
        }
        $host->cancel();
        $host->release();
        GuardedSession::letTurnsEnd();
    }

    public function testACommandThatWaitedNeedsToBeListedWhenItRuns(): void
    {
        $jane = $this->open(['fast']);
        $joan = $this->chat()->authorize('Joan', GuardedSession::policy());
        $this->chat()->hold();
        $this->chat()->send('WAIT', $joan);
        self::assertSame('queued', $this->chat()->exec('fast', 'on', $jane)['admitted'] ?? null);
        $this->chat()->authorize('Jane', GuardedSession::policy(['*']));
        $this->chat()->release();
        $this->chat()->settle();

        self::assertStringContainsString(Lang::t('host.access.command', ['name' => 'fast']), implode("\n", $this->chat()->transcript()));
    }

    /** What stays in the conversation is theirs to change; what the owner saved is not. */
    public function testAListedCommandSavesNothingForSomebodyWhoMayNotAnswerForAll(): void
    {
        $jane = $this->open(['effort', 'permissions', 'loop'], ApproveLevel::Own);

        self::assertIsArray($this->chat()->exec('effort', 'auto', $jane));
        self::assertSame([], $this->saved);
        self::assertIsArray($this->chat()->exec('permissions', 'mode plan', $jane));
        self::assertSame(PermissionMode::Plan, $this->chat()->session()->permissionMode());
        self::assertIsArray($this->chat()->exec('loop', '60 again', $jane));

        $joan = $this->chat()->authorize('Joan', GuardedSession::policy(['*'], commands: ['effort'], approve: ApproveLevel::Any));
        self::assertIsArray($this->chat()->exec('effort', 'auto', $joan));
        self::assertCount(1, $this->saved);
    }

    /** A person's own ceiling says nothing about the mode everybody else's work runs in. */
    #[TestWith([PermissionMode::BypassPermissions])]
    #[TestWith([PermissionMode::Auto])]
    public function testThePermissionsCommandSpeaksOfTheSessionsMode(PermissionMode $mode): void
    {
        $jane = $this->open(['permissions'], ApproveLevel::Any, $mode, ModeCeiling::Default);
        $ceiling = Lang::t('host.permissions.ceiling', ['mode' => 'default']);

        self::assertIsArray($this->chat()->exec('permissions', '', $jane));
        $report = implode("\n", $this->chat()->transcript());
        self::assertStringContainsString('Permission mode: ' . $mode->value . ' ', $report);
        self::assertStringContainsString($mode->description() . "\n" . $ceiling, $report);
        self::assertSame($mode !== PermissionMode::Auto, str_contains($report, Lang::t('host.permissions.breaker_idle', ['auto' => 'auto', 'mode' => $mode->value])));

        self::assertIsArray($this->chat()->exec('permissions', 'mode ?', $jane));
        self::assertStringContainsString('This session is in `' . $mode->value . '`', implode("\n", $this->chat()->transcript()));
        self::assertIsArray($this->chat()->exec('permissions', 'mode default', $jane));
        self::assertSame(PermissionMode::Default, $this->chat()->session()->permissionMode());
        self::assertStringContainsString(Lang::t('host.permissions.mode_switched', ['from' => $mode->value, 'mode' => 'default']), implode("\n", $this->chat()->transcript()));

        $before = \count($this->chat()->transcript());
        self::assertIsArray($this->chat()->exec('permissions', '', $jane));
        self::assertStringNotContainsString($ceiling, implode("\n", \array_slice($this->chat()->transcript(), $before)), 'it is no lower any more');
    }

    #[TestWith(['rendermode', 'plain'])]
    #[TestWith(['output-style', 'brief'])]
    #[TestWith(['rules', 'off'])]
    #[TestWith(['skills', 'accept howto'])]
    #[TestWith(['mcp', 'login docs'])]
    #[TestWith(['agents', 'accept reviewer'])]
    #[TestWith(['schedules', 'add nightly 1h look'])]
    #[TestWith(['insights', ''])]
    #[TestWith(['share', 'serve'])]
    #[TestWith(['handoff', '--remote host1'])]
    public function testBeingListedIsNotEnoughForWhatOutlivesTheConversation(string $name, string $args): void
    {
        foreach ([ApproveLevel::None, ApproveLevel::Own] as $approve) {
            $jane = $this->open([$name], $approve);
            $refused = $this->chat()->exec($name, $args, $jane);

            self::assertInstanceOf(RpcError::class, $refused);
            self::assertStringContainsString(Lang::t('host.chat.reason.named'), $refused->getMessage());
            $this->chat()->close();
            $this->chat = null;
        }
    }

    public function testTheOwnersCommandsAreAsTheyWereWhereNobodyIsAuthorized(): void
    {
        $this->chat = GuardedSession::open(static fn (string $root): array => [new Bash($root)]);

        self::assertIsArray($this->chat->exec('status', '', null));
        self::assertInstanceOf(RpcError::class, $this->chat->exec('fast', 'on', null, 'open'));
        self::assertIsArray($this->chat->exec('fast', 'on', null, 'named'));
    }
}
