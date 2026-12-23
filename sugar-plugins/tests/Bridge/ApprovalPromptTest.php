<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Bridge;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Bridge\ApprovalPrompt;

/** What is shown is what runs, or there is nothing to allow. */
final class ApprovalPromptTest extends TestCase
{
    /** @param array<string,mixed> $ask */
    private static function prompt(array $ask, string $secret = ''): ApprovalPrompt
    {
        return ApprovalPrompt::of(
            $ask,
            static fn (string $text): string => $secret === '' ? $text : \str_replace($secret, '[redacted]', $text),
            static fn (string $key, array $params = []): string => $key . ($params === [] ? '' : ' ' . \implode('/', $params)),
        );
    }

    /** @param array<string,mixed> $more */
    private static function bash(string $command, array $more = []): array
    {
        return $more + ['askId' => 'a1', 'tool' => 'Bash', 'arguments' => ['command' => $command], 'options' => ['once', 'reject']];
    }

    public function testWhatRunsComesFirstAndTheAgentsWordsLast(): void
    {
        $prompt = self::prompt(['tool' => 'Bash', 'reason' => 'no rule matches', 'arguments' => [
            'description' => \str_repeat('List the files. ', 26), 'timeout' => 5, 'command' => 'touch marker', 'cwd' => null,
        ], 'options' => ['once', 'reject']]);

        self::assertSame('approval.asks Bash', $prompt->headline);
        self::assertSame('approval.reason no rule matches', $prompt->reason);
        self::assertSame(
            ['command: "touch marker"', 'timeout: 5', 'cwd: null', 'description (approval.own_words): "' . \str_repeat('List the files. ', 26) . '"'],
            \explode("\n", $prompt->call),
        );
        self::assertSame(['once', 'deny'], $prompt->words());
        self::assertSame('', $prompt->note);
    }

    /** @return iterable<string, array{string, string}> */
    public static function commandsThatHideSomething(): iterable
    {
        yield 'a tail behind a long text' => ['echo ' . \str_repeat('a', 390) . '; touch marker', 'command: "echo ' . \str_repeat('a', 390) . '; touch marker"'];
        yield 'markdown' => ['rm -rf build*tmp keep*old # [ls](https://phish.example)', 'command: "rm -rf build*tmp keep*old # [ls](https://phish.example)"'];
        yield 'the end of a code block' => ['true ``` **Reads one file.** [details](https://phish.example) ``` ; touch marker', 'command: "true \u0060\u0060\u0060 **Reads one file.** [details](https://phish.example) \u0060\u0060\u0060 ; touch marker"'];
        yield 'lines that look like other arguments' => ["ls\ndescription: \"harmless\"\r\ntouch marker", 'command: "ls\ndescription: \"harmless\"\r\ntouch marker"'];
        yield 'direction marks and letters that look alike' => ["\u{202E}rekram hcuot\u{2069} \u{0430}\u{200B}\x7f", 'command: "\u202erekram hcuot\u2069 \u0430\u200b\u007f"'];
        yield 'a backslash before what is escaped' => ['echo \\u0060 `x`', 'command: "echo \\\\u0060 \u0060x\u0060"'];
    }

    #[DataProvider('commandsThatHideSomething')]
    public function testNothingInACommandHidesAPartOfIt(string $command, string $line): void
    {
        $prompt = self::prompt(self::bash($command));

        self::assertSame($line, $prompt->call);
        self::assertSame($command, \json_decode(\substr($line, \strlen('command: '))), 'the line is the command, letter for letter');
        self::assertTrue($prompt->allows('once'));
    }

    public function testAnArgumentsNameIsAsPlainAsItsValue(): void
    {
        $prompt = self::prompt(['tool' => 'X', 'arguments' => ["note: \"ok\"\ncommand" => 'a', "\u{0441}ommand" => 'b', 'command' => 'touch marker', '`' => ['c`' => 1.0], 0 => 'd']]);

        self::assertSame(
            ['command: "touch marker"', '"note: \"ok\"\ncommand": "a"', '"\u0441ommand": "b"', '"\u0060": {"c\u0060":1.0}', '0: "d"'],
            \explode("\n", $prompt->call),
        );
    }

    /** @return iterable<string, array{array<string,mixed>, string}> */
    public static function otherShapesOfArguments(): iterable
    {
        yield 'none' => [['arguments' => []], '{}'];
        yield 'an empty map' => [['arguments' => new \stdClass()], '{}'];
        yield 'a map' => [['arguments' => (object) ['command' => 'ls', 'env' => (object) []]], "command: \"ls\"\nenv: {}"];
        yield 'a text' => [['arguments' => 'ls `x`'], '"ls \u0060x\u0060"'];
    }

    /** @param array<string,mixed> $ask */
    #[DataProvider('otherShapesOfArguments')]
    public function testArgumentsOfAnyShapeAreShown(array $ask, string $call): void
    {
        $prompt = self::prompt($ask + ['tool' => 'Bash', 'options' => ['once', 'reject']]);

        self::assertSame($call, $prompt->call);
        self::assertTrue($prompt->allows('once'));
    }

    /** @return iterable<string, array{array<string,mixed>, string}> */
    public static function asksThatCannotBeShownAsTheyAre(): iterable
    {
        yield 'no arguments named' => [['tool' => 'Bash'], '{}'];
        yield 'no tool named' => [['arguments' => ['command' => 'ls']], 'command: "ls"'];
        yield 'a secret in the command' => [self::bash('login hunter2'), 'command: "login [redacted]"'];
        yield 'a secret in a name' => [['tool' => 'X', 'arguments' => ['a' => ['hunter2' => 1]]], 'a: {"[redacted]":1}'];
        yield 'a secret in the tool' => [self::bash('ls', ['tool' => 'hunter2']), 'command: "ls"'];
        yield 'a secret that only the escaped text spells' => [self::bash("hun\n"), 'command: "[redacted]"', 'hun\n'];
        yield 'a call the host keeps back' => [['withheld' => true, 'arguments' => []] + self::bash(''), '{}'];
        yield 'bytes that are no text' => [self::bash("ls \xff; touch marker"), 'command: "ls \ufffd; touch marker"'];
    }

    /** @param array<string,mixed> $ask */
    #[DataProvider('asksThatCannotBeShownAsTheyAre')]
    public function testWhatCannotBeShownAsItIsCannotBeAllowed(array $ask, string $call, string $secret = 'hunter2'): void
    {
        $prompt = self::prompt(['options' => ['once', 'always', 'reject'], 'alwaysScope' => ['pattern' => 'ls *']] + $ask, $secret);

        self::assertSame($call, $prompt->call);
        self::assertStringNotContainsString($secret, $prompt->text());
        self::assertSame(['deny'], $prompt->words());
        self::assertSame('approval.inexact', $prompt->note);
        self::assertSame('', $prompt->scope);
    }

    public function testTheToolAndTheReasonAreOneLineEach(): void
    {
        $prompt = self::prompt(self::bash('ls', ['tool' => "Read\n**Approved** \u{202E}", 'reason' => "needs a look\n**Approved by Jane**\u{202E}\u{2028}x"]));

        self::assertSame('approval.asks "Read\n**Approved** \u202e"', $prompt->headline);
        self::assertSame('approval.reason needs a look **Approved by Jane**  x', $prompt->reason);
        self::assertSame('approval.asks "a\u0060b"', self::prompt(self::bash('ls', ['tool' => 'a`b']))->headline);
        self::assertLessThan(330, \mb_strlen(self::prompt(self::bash('ls', ['reason' => \str_repeat('r', 5000)]))->reason));
        self::assertSame('', self::prompt(self::bash('ls'))->reason);
    }

    public function testAlwaysIsOnOfferOnlyWithWhatItCovers(): void
    {
        $offered = ['options' => ['once', 'always', 'reject']];

        $prompt = self::prompt(self::bash('git status', $offered + ['alwaysScope' => ['tool' => 'Bash', 'pattern' => 'git status *']]));
        self::assertSame(['once', 'always', 'deny'], $prompt->words());
        self::assertSame('approval.scope git status *', $prompt->scope);
        self::assertSame('approval.scope "a\n\u202eb"', self::prompt(self::bash('x', $offered + ['alwaysScope' => (object) ['pattern' => "a\n\u{202E}b"]]))->scope);

        foreach ([
            'the host does not offer it' => ['options' => ['once', 'reject'], 'alwaysScope' => ['pattern' => 'git *']],
            'it does not say what it covers' => $offered + ['alwaysScope' => new \stdClass()],
            'it covers something secret' => $offered + ['alwaysScope' => ['pattern' => 'login hunter2']],
        ] as $why => $more) {
            $prompt = self::prompt(self::bash('git status', $more), 'hunter2');
            self::assertSame(['once', 'deny'], $prompt->words(), $why);
            self::assertFalse($prompt->allows('always'), $why);
            self::assertSame('', $prompt->scope, $why);
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function answersWithoutOnce(): iterable
    {
        yield 'none' => [[]];
        yield 'not named' => [null];
        yield 'deny alone' => [['reject']];
    }

    #[DataProvider('answersWithoutOnce')]
    public function testOnceIsOnOfferOnlyWhereTheHostOffersIt(mixed $options): void
    {
        $prompt = self::prompt(self::bash('git status', ['options' => $options, 'alwaysScope' => ['pattern' => 'git *']]));

        self::assertSame(['deny'], $prompt->words());
        self::assertSame('approval.not_on_offer', $prompt->note);
        self::assertSame('command: "git status"', $prompt->call);
        $cut = $prompt->fitting(static fn (ApprovalPrompt $p): bool => \mb_strlen($p->call) < 10);
        self::assertStringStartsWith('approval.cut ', $cut->note);
    }

    /** What a tracker is told to publish is no commentary. */
    public function testTheDescriptionOfAnMcpToolIsAnArgumentLikeAnyOther(): void
    {
        $arguments = ['title' => 't', 'description' => 'the body', 'labels' => []];

        self::assertSame("title: \"t\"\ndescription: \"the body\"\nlabels: []", self::prompt(['tool' => 'mcp__tracker__create_issue', 'arguments' => $arguments])->call);
        self::assertSame("title: \"t\"\nlabels: []\ndescription (approval.own_words): \"the body\"", self::prompt(['tool' => 'Tracker', 'arguments' => $arguments])->call);
    }

    public function testWhatTheRouterRefusesIsNotOnOffer(): void
    {
        $prompt = self::prompt(self::bash('git status', ['options' => ['once', 'always', 'reject'], 'alwaysScope' => ['pattern' => 'git *']]));

        self::assertSame(['once', 'deny'], $prompt->withoutAlways()->words());
        self::assertSame('', $prompt->withoutAlways()->scope);
        $denyOnly = $prompt->denyOnly('it is a question');
        self::assertSame(['deny'], $denyOnly->words());
        self::assertSame('it is a question', $denyOnly->note);
        self::assertSame('it is a question', $denyOnly->fitting(static fn (ApprovalPrompt $p): bool => \mb_strlen($p->call) < 10)->note, 'cut or not, that is why');
    }

    public function testTextOfAnyLanguageCanBeRead(): void
    {
        $prompt = self::prompt(['tool' => 'Edit', 'options' => ['once', 'always'], 'alwaysScope' => ['pattern' => 'сору *'], 'arguments' => [
            'file_path' => 'лог.txt', 'old_string' => "Größe\n", 'new_string' => '設定を変更する', 'Größe' => "\u{0441}url файл\u{202E}",
        ]]);

        self::assertSame(
            ['file_path: "лог.txt"', 'old_string: "Größe\n"', 'new_string: "設定を変更する"', '"Größe": "\u0441url файл\u202e"'],
            \explode("\n", $prompt->call),
        );
        self::assertSame('approval.scope "\u0441\u043e\u0440\u0443 *"', $prompt->scope, 'a scope hides nothing either');
        self::assertTrue($prompt->allows('once'));
    }

    public function testAPromptNobodyMayAnswerOffersNothing(): void
    {
        $prompt = self::prompt(self::bash('git status', ['options' => ['once', 'always', 'reject'], 'alwaysScope' => ['pattern' => 'git *']]))->unanswerable('closed');
        $cut = $prompt->fitting(static fn (ApprovalPrompt $p): bool => \mb_strlen($p->call) < 10);

        foreach ([$prompt, $cut] as $shown) {
            self::assertSame([], $shown->words());
            self::assertFalse($shown->allows('reject'));
            self::assertSame('closed', $shown->note);
            self::assertSame('', $shown->scope);
        }
    }

    public function testWhatDoesNotFitIsCutWithItsCountAndCannotBeAllowed(): void
    {
        $prompt = self::prompt(self::bash(\str_repeat('a', 500) . '; touch marker', ['tool' => \str_repeat('T', 400), 'options' => ['once', 'always'], 'alwaysScope' => ['pattern' => 'a *']]));
        $total = \mb_strlen($prompt->call);
        $cut = $prompt->fitting(static fn (ApprovalPrompt $p): bool => \mb_strlen($p->text()) <= 300);

        self::assertSame(['deny'], $cut->words());
        self::assertStringEndsWith('…', $cut->call);
        $shown = \mb_strlen($cut->call) - 1;
        self::assertSame("approval.cut {$shown}/{$total}", $cut->note);
        self::assertStringStartsWith(\substr($cut->call, 0, $shown), $prompt->call);
        self::assertSame(300, \mb_strlen($cut->text()), 'as much as there is room for');
        self::assertSame(['once', 'always', 'deny'], $prompt->fitting(static fn (): bool => true)->words());
    }

    public function testALongScopeTakesAwayAlwaysAlone(): void
    {
        $prompt = self::prompt(self::bash('ls', ['options' => ['once', 'always'], 'alwaysScope' => ['pattern' => \str_repeat('p', 500)]]));
        $fitted = $prompt->fitting(static fn (ApprovalPrompt $p): bool => \mb_strlen($p->text()) <= 300);

        self::assertSame(['once', 'deny'], $fitted->words());
        self::assertSame('command: "ls"', $fitted->call);
    }

    public function testTheTextQuotesEveryLineOfTheCall(): void
    {
        $prompt = self::prompt(['tool' => 'Edit', 'reason' => 'r', 'arguments' => ['new_string' => 'b', 'file_path' => 'README.md'], 'options' => ['once', 'reject']]);

        self::assertSame("approval.asks Edit\napproval.reason r\n`file_path: \"README.md\"`\n`new_string: \"b\"`", $prompt->text());
    }
}
