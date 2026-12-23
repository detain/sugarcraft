<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Commands\BangShell;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Host\SubmittedText;
use SugarCraft\Code\Host\TurnController;
use SugarCraft\Code\Skills\Skill;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Skills\SkillSlashInvocation;
use SugarCraft\Plugins\Bridge\CommandLine;
use SugarCraft\Plugins\Support\PromptFence;

/**
 * A chat bridge decides by {@see CommandLine} which messages it sends to the
 * host on their own, and which it may put other people's words in front of or
 * behind. It has to take for a command whatever the host does: a miss makes
 * the words of one person the arguments of another person's command.
 */
final class ChatCommandLineParityTest extends TestCase
{
    /** What a message can begin with. */
    private const OPENINGS = ['', ' ', '!', '! ', "!\n", '!!', '/', '/ ', '//', '\\'];

    /** What can stand in front of that unseen: zero-width characters, a byte order mark, bidi controls, a soft hyphen, a Unicode tag, blanks. */
    private const UNSEEN = ["\u{200B}", "\u{200C}", "\u{200D}", "\u{FEFF}", "\u{2060}", "\u{202E}", "\u{2066}", "\u{200E}", "\u{00AD}", "\u{E0041}", ' ', "\n"];

    /** What can follow: words, built-in commands, names of command files and of a skill. */
    private const WORDS = [
        '', 'ls', 'status', 'STATUS', 'help', 'exit', 'foo', 'über', '2fa', '_x', 'v1.2', 'v1', 'ops:sub', 'ops:sub:now',
        'deploy/staging', 'deploy', 'mcp', 'mcp auth', "mcp\tauth", "mcp\nauth", 'mcp authors', 'mcp:auth', 'shipit', 'auth', '-', "\0",
    ];

    /** How it can go on. */
    private const ENDINGS = ['', ' ', '.', '!?', '…', ':', ' now', "\nnow", "\r\nnow", "\tnow", "\u{E0041} now", "\u{A0}now", ' example'];

    private const COMMAND_FILES = ['deploy/staging', 'ops:sub', 'v1.2', 'v1', '2fa', '_x'];

    private TurnController $turns;

    /** @var array<string, CommandSpec> */
    private array $files = [];

    private SkillRegistry $skills;

    protected function setUp(): void
    {
        $this->turns = TurnController::new();
        foreach (self::COMMAND_FILES as $name) {
            $this->files[$name] = CommandSpec::new(name: 'any', description: 'x', category: 'project', template: 'body');
        }
        $this->skills = new SkillRegistry();
        $this->skills->register(['shipit' => new Skill('shipit', 'x', true, false, null, null, null, null, '', [], 'body', 'SKILL.md')]);
    }

    public function testWhatTheHostTakesForACommandTheBridgeDoesToo(): void
    {
        $seen = [];
        foreach (self::texts() as $text) {
            $taken = $this->taken($text);
            $seen[$taken ?? 'prose'] = true;
            self::assertSame($taken === 'shell', CommandLine::isShell($text), 'a shell line: ' . \json_encode($text));
            if ($taken !== null) {
                self::assertTrue(CommandLine::is($text), 'the host takes it for a ' . $taken . ': ' . \json_encode($text));
            }
        }
        \ksort($seen);

        self::assertSame(['built-in', 'command file', 'prose', 'shell', 'skill'], \array_keys($seen), 'every way the host has was tried');
    }

    public function testTheHostTakesNoTextsSentTogetherForACommand(): void
    {
        foreach (self::texts() as $before) {
            foreach (['touch it', 'auth now', '!ls', '/status', ''] as $text) {
                $both = CommandLine::together([$before, $text]);
                self::assertNull($this->taken($both), \json_encode($both));
            }
        }
    }

    public function testWhatTheHostTakesForACommandIsNotPutWithOthers(): void
    {
        foreach (self::texts() as $text) {
            if ($this->taken($text) !== null) {
                self::assertTrue(CommandLine::standsAlone($text), \json_encode($text));
            }
        }
    }

    /** How the host takes $text once the fence of the bridge has passed it, or null for a message to the model. */
    private function taken(string $text): ?string
    {
        $text = SubmittedText::read(PromptFence::stripUnicodeTags($text));

        return match (true) {
            BangShell::commandOf($text) !== null => 'shell',
            $this->turns->resolveCustomCommand($text, $this->files) !== null => 'command file',
            SkillSlashInvocation::draft($text, $this->skills) !== null => 'skill',
            TurnController::isBareMcpAuthCommand($text),
            \str_starts_with($text, '/') && !TurnController::isSlashProse($text) => 'built-in',
            default => null,
        };
    }

    /** @return list<string> */
    private static function texts(): array
    {
        $texts = [];
        foreach (self::OPENINGS as $opening) {
            foreach (self::WORDS as $word) {
                foreach (self::ENDINGS as $ending) {
                    $texts[] = $opening . $word . $ending;
                }
            }
        }
        foreach (['', ...self::UNSEEN] as $first) {
            foreach (self::UNSEEN as $second) {
                foreach (['!', '!ls', "!ls\nls", '/status', '/deploy/staging', '/2fa now', '/über', 'mcp auth', "mcp\u{200B} auth now", 'ls'] as $line) {
                    $texts[] = $first . $second . $line;
                }
            }
        }

        return $texts;
    }
}
