<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Commands;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Commands\CommandRegistry;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Commands\Specs\BuiltInCommand;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Commands\Specs\CommandArguments;
use SugarCraft\Code\Commands\Specs\MidTurnPolicy;
use SugarCraft\Code\Host\Commands\HostCommand;
use SugarCraft\Code\Host\Commands\PermissionsCommand;

/**
 * DH-CMDS: the built-in commands are one spec file each under
 * `builtin-commands/`, discovered and sorted, and `Chat::dispatchCommand()`
 * routes through the handler each file names. These are the table's own
 * invariants; the routing itself is driven end to end by {@see SlashDispatchTest}.
 */
final class BuiltInCommandsTest extends TestCase
{
    private static function specDir(): string
    {
        return \dirname(__DIR__, 2) . '/builtin-commands';
    }

    public function testEverySpecFileIsDiscoveredInFileNameOrder(): void
    {
        $files = array_values(array_filter(
            array_map('basename', glob(self::specDir() . '/*.php') ?: []),
            static fn (string $f): bool => preg_match(BuiltInCommands::FILE_PATTERN, $f) === 1,
        ));
        sort($files, \SORT_STRING);

        $expected = array_map(
            static fn (string $f): string => (string) preg_replace('/^\d{4}-|\.php$/', '', $f),
            $files,
        );

        self::assertNotSame([], $expected);
        self::assertSame($expected, array_map(static fn (BuiltInCommand $c): string => $c->name(), BuiltInCommands::all()));
        self::assertSame($expected, array_map(static fn (CommandSpec $s): string => $s->name, CommandRegistry::all()));
    }

    public function testEveryFileInTheDirectoryIsASpecFile(): void
    {
        // The specs live outside src/ precisely so no class shares their
        // directory; a misnamed spec would be skipped, so the loader refuses it.
        $files = glob(self::specDir() . '/*') ?: [];
        self::assertNotSame([], $files);
        foreach ($files as $path) {
            self::assertMatchesRegularExpression(BuiltInCommands::FILE_PATTERN, basename($path), basename($path) . ' is not a spec file');
        }
        self::assertSame(self::specDir(), BuiltInCommands::specDir());
    }

    public function testEveryHandlerIsAChatMethodTakingWhatItsSpecHandsIt(): void
    {
        $chat = new \ReflectionClass(Chat::class);
        foreach (BuiltInCommands::all() as $command) {
            if ($command->handler === null) {
                continue;
            }

            self::assertTrue($chat->hasMethod($command->handler), "/{$command->name()} names Chat::{$command->handler}(), which does not exist");
            $method = $chat->getMethod($command->handler);
            self::assertFalse($method->isStatic(), "Chat::{$command->handler}() must be an instance method");

            $params = $method->getParameters();
            $expected = match ($command->arguments) {
                CommandArguments::None => [],
                CommandArguments::Text => ['string'],
                CommandArguments::Word, CommandArguments::Parsed => ['array'],
            };
            self::assertSame(
                $expected,
                array_map(static fn (\ReflectionParameter $p): string => (string) $p->getType(), $params),
                "Chat::{$command->handler}() does not take what /{$command->name()}'s spec hands it",
            );
        }
    }

    public function testAPaletteOnlyRowHasNoHandlerAndEveryVisibleRowHasOne(): void
    {
        foreach (BuiltInCommands::all() as $command) {
            self::assertSame(
                $command->spec->slashVisible,
                $command->handler !== null,
                "/{$command->name()}: a slash-visible row needs a handler and a palette-only row must not have one",
            );
            if ($command->handler === null) {
                self::assertSame([], $command->aliases, "/{$command->name()} is palette-only, so an alias would dispatch nothing");
            }
        }
    }

    public function testEverySpellingResolvesToItsOwnCommand(): void
    {
        foreach (BuiltInCommands::all() as $command) {
            foreach ($command->spellings() as $spelling) {
                self::assertSame($command, BuiltInCommands::forSpelling($spelling));
            }
        }

        self::assertNull(BuiltInCommands::forSpelling('new-picker'), 'a palette-only row is not a dispatching spelling');
        self::assertSame('handleNewCommand', BuiltInCommands::forSpelling('new')?->handler, '`/new` dispatches since its folder picker');
        self::assertNull(BuiltInCommands::forSpelling('zzzsecret'));
        self::assertSame(['quit', 'config', 'agent', 'tokens', 'background', 'schedule'], BuiltInCommands::aliases());
    }

    public function testAnArgumentLessCommandAcceptsOnlyItsBareName(): void
    {
        $exit = BuiltInCommands::forSpelling('exit');
        self::assertNotNull($exit);
        self::assertTrue($exit->accepts('/exit', 'exit'));
        self::assertTrue($exit->accepts('/quit', 'quit'));
        self::assertFalse($exit->accepts('/exit now', 'exit'));

        $rename = BuiltInCommands::forSpelling('rename');
        self::assertNotNull($rename);
        self::assertTrue($rename->accepts('/rename later', 'rename'));
    }

    public function testTheWrapperIsImmutable(): void
    {
        $spec = CommandSpec::new('zz', 'z', 'App');
        $bare = BuiltInCommand::new($spec);
        $routed = $bare->withHandler('handleKeysCommand', CommandArguments::None)->withAliases('zzz');

        self::assertNull($bare->handler);
        self::assertSame([], $bare->spellings());
        self::assertSame('handleKeysCommand', $routed->handler);
        self::assertSame(CommandArguments::None, $routed->arguments);
        self::assertSame(['zz', 'zzz'], $routed->spellings());
        self::assertSame($spec, $routed->spec);
    }

    /**
     * A spec decides its mid-turn policy once ({@see BuiltInCommand::withMidTurn()})
     * or per draft ({@see BuiltInCommand::withMidTurnForms()}); the resolver is
     * handed the whole draft and wins over the single policy, and the wither
     * leaves the instance it was called on alone.
     */
    public function testTheMidTurnPolicyIsDecidedOnceOrPerForm(): void
    {
        $bare = BuiltInCommand::new(CommandSpec::new('zz', 'z', 'App'))->withHandler('handleKeysCommand');
        self::assertSame(MidTurnPolicy::Refuse, $bare->midTurnFor('/zz list'), 'Refuse unless the spec says otherwise');
        self::assertSame(MidTurnPolicy::Run, $bare->withMidTurn(MidTurnPolicy::Run)->midTurnFor('/zz stop'));

        $seen = [];
        $forms = $bare->withMidTurn(MidTurnPolicy::Run)->withMidTurnForms(static function (string $text) use (&$seen): MidTurnPolicy {
            $seen[] = $text;

            return str_ends_with($text, 'stop') ? MidTurnPolicy::Queue : MidTurnPolicy::Run;
        });
        self::assertNull($bare->midTurnForms);
        self::assertSame(MidTurnPolicy::Run, $forms->midTurnFor('/zz list'));
        self::assertSame(MidTurnPolicy::Queue, $forms->midTurnFor('/zz stop'));
        self::assertSame(['/zz list', '/zz stop'], $seen, 'the resolver reads the whole draft');
    }

    public function testAMidTurnResolverMustAnswerAPolicy(): void
    {
        $spec = BuiltInCommand::new(CommandSpec::new('zz', 'z', 'App'))
            ->withMidTurnForms(static fn (string $text): string => 'run');

        $this->expectException(\UnexpectedValueException::class);
        $spec->midTurnFor('/zz');
    }

    /**
     * The shipped `/workflow` spec watches its own forms: status, list and
     * pause are how you follow or halt a run that is already going, so they
     * Run mid-turn; the verbs that take a turn Queue behind the one running.
     */
    public function testTheShippedWorkflowSpecRunsItsWatchingVerbsMidTurn(): void
    {
        $spec = BuiltInCommands::forSpelling('workflow');
        self::assertNotNull($spec);

        foreach (['/workflow', '/workflow help', '/workflow list', '/workflow status 7'] as $draft) {
            self::assertSame(MidTurnPolicy::Run, $spec->midTurnFor($draft), $draft . ' answers at once');
        }

        foreach (['/workflow run plan.yaml', '/workflow resume 7', '/workflow lint plan.yaml'] as $draft) {
            self::assertSame(MidTurnPolicy::Queue, $spec->midTurnFor($draft), $draft . ' waits behind the turn');
        }

        // `pause` belongs to a workflow turn only (that pass is Chat's mid-run
        // control arm) and unknown words never run: outside those lanes the
        // family refuses, exactly as before the watching verbs existed.
        foreach (['/workflow pause 7', '/workflow wat'] as $draft) {
            self::assertSame(MidTurnPolicy::Refuse, $spec->midTurnFor($draft), $draft . ' is refused mid-turn');
        }
    }

    /**
     * Roadmap O-2h: a command's `hostCommand` is what a headless session runs,
     * built by class name — so every one must be a {@see HostCommand} with a
     * no-argument constructor, and only a dispatching row can carry one.
     */
    public function testEveryHostCommandIsAHostCommandBuiltWithNoArguments(): void
    {
        $hosted = [];
        foreach (BuiltInCommands::all() as $command) {
            if ($command->hostCommand === null) {
                self::assertNull($command->instantiateHostCommand());
                continue;
            }

            self::assertNotNull($command->handler, "/{$command->name()} runs headless, so it must dispatch in the TUI too");
            self::assertInstanceOf(HostCommand::class, $command->instantiateHostCommand());
            $hosted[] = $command->name();
        }

        self::assertContains('permissions', $hosted);
        self::assertNotContains('theme', $hosted, 'a screen-only command has no host body');
    }

    /** A command the server cannot run is no dead end in the browser: the page does it, or says what to do instead. */
    public function testEveryCommandWithoutAHostCommandHasAnAnswerOnTheWeb(): void
    {
        foreach (BuiltInCommands::all() as $command) {
            self::assertFalse($command->webAction !== null && $command->webInstead !== null, "/{$command->name()} has one answer on the web, not two");
            if ($command->hostCommand === null && $command->spec->slashVisible) {
                self::assertTrue(
                    $command->webAction !== null || ($command->webInstead ?? '') !== '',
                    "/{$command->name()} needs withWebAction() or withoutWeb(): typed in the browser it would answer with nothing to do",
                );
            }
        }
    }

    public function testAHostCommandMustImplementTheContract(): void
    {
        $spec = BuiltInCommand::new(CommandSpec::new('zz', 'z', 'App'))->withHandler('handleKeysCommand');

        self::assertSame(PermissionsCommand::class, $spec->withHostCommand(PermissionsCommand::class)->hostCommand);
        $this->expectException(\InvalidArgumentException::class);
        $spec->withHostCommand(\stdClass::class);
    }
}
