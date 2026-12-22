<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Agent;
use SugarCraft\Code\Agents\AgentManager;
use SugarCraft\Code\Agents\GitPatternLimit;
use SugarCraft\Code\Agents\ScopedBashGrant;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Tests\Support\RosterAgent;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\Read;

/**
 * What an agent whose `tools` scope Bash may run, asserted through the check
 * every delegated and stage call goes through
 * ({@see AgentManager::grantRefusalFor()}).
 */
final class ScopedBashGrantTest extends TestCase
{
    private const READER = ['Read', 'Grep', 'Bash(git fetch *)', 'Bash(git diff *)'];

    /** @return iterable<string, array{string}> */
    public static function readOnlyLines(): iterable
    {
        yield 'a file' => ['cat README.md'];
        yield 'a filter on a granted command' => ['git diff HEAD~1 | head -50'];
        yield 'a granted command, then a read' => ['git fetch -q origin && ls src'];
        yield 'a list' => ['git fetch -q origin; git log -1'];
        yield 'two lines' => ["git fetch -q origin\nwc -l README.md"];
        yield 'a loop' => ['for f in a b; do git diff $f; wc -l $f; done'];
        yield 'a read after cd into the project' => ['cd src && cat Chat.php'];
        yield 'stderr folded in' => ['git diff HEAD 2>&1 | tail -3'];
    }

    #[DataProvider('readOnlyLines')]
    public function testAnAgentThatMayReadFilesMayRunCommandsThatOnlyRead(string $command): void
    {
        $this->assertNull(self::refusal(self::READER, $command));
        $this->assertNotNull(
            self::refusal(['Grep', 'Bash(git fetch *)', 'Bash(git diff *)'], $command),
            'without Read the agent keeps only its patterns',
        );
    }

    /** @return iterable<string, array{string}> */
    public static function writingLines(): iterable
    {
        yield 'redirection' => ['cat README.md > copy.md'];
        yield 'appending' => ['git diff HEAD >> all.diff'];
        yield 'tee' => ['git diff HEAD | tee all.diff'];
        yield 'sed -i' => ['sed -i s/a/b/ README.md'];
        yield 'find -delete' => ['find . -name x -delete'];
        yield 'find -exec' => ['find . -name x -exec rm {} \;'];
        yield 'git commit' => ['git commit -m x'];
        yield 'git branch creation' => ['git branch topic'];
        yield 'git config write' => ['git config user.name x'];
        yield 'git log --output' => ['git log --output=f'];
        yield 'substitution' => ['cat $(rm x)'];
        yield 'backticks' => ['cat `rm x`'];
        yield 'process substitution' => ['cat <(rm x)'];
        yield 'parameter expansion' => ['cat ${x:=y}'];
        yield 'unknown command' => ['frobnicate README.md'];
        yield 'does not parse' => ['cat "README.md'];
        yield 'a write behind a read' => ['cat README.md && rm README.md'];
        yield 'a write inside a loop' => ['for f in a b; do cat $f; rm $f; done'];
        yield 'a shell fed by a pipe' => ['git diff HEAD | sh'];
        yield 'a background job' => ['git fetch -q origin & cat README.md'];
        yield 'find -delete spelled as a Unicode escape' => ["find . \$'\\u002ddelete'"];
        yield 'find -delete ended by a NUL' => ["find . \$'-delete\\0x'"];
        yield 'git --output spelled as a Unicode escape' => ["git diff \$'\\u002d\\u002doutput=src/x.php'"];
        yield 'a loop value spelled as a Unicode escape' => ["for f in \$'\\u002ddelete'; do find . \$f; done"];
        yield 'outside the project' => ['cat /etc/passwd'];
        yield 'outside the project by cd' => ['cd /etc && cat passwd'];
        yield 'outside the project by redirection' => ['cat < /etc/passwd'];
        yield 'outside the project behind -e' => ['grep -e. /etc/passwd'];
        yield 'outside the project by brace expansion' => ['cat {/etc/passwd,/etc/hosts}'];
        yield 'outside the project by a loop' => ['echo /etc/passwd | while read -r f; do cat "$f"; done'];
        yield 'another registry' => ['npm view x --@a:registry=http://evil.example'];
        yield 'another host' => ['git remote show https://evil.example/x'];
        yield 'home' => ['cat ~/.ssh/id_rsa'];
        yield 'a protected file' => ['cat .env'];
        yield 'a protected file behind a grant' => ['git fetch -q origin && cat .env'];
    }

    #[DataProvider('writingLines')]
    public function testEverythingElseIsRefusedEvenWithRead(string $command): void
    {
        $this->assertStringContainsString('is outside the tool grant agent "scoped"', (string) self::refusal(self::READER, $command));
    }

    public function testCombinationsOfListedPatternsRunWithoutRead(): void
    {
        $grant = ['Bash(git fetch *)', 'Bash(git diff *)'];

        foreach ([' && ', ' || ', '; ', ' | ', "\n"] as $joiner) {
            $this->assertNull(self::refusal($grant, 'git fetch -q origin' . $joiner . 'git diff HEAD'));
        }
        $this->assertNotNull(self::refusal($grant, 'git fetch -q origin && git push'));
    }

    /** Pins {@see \SugarCraft\Code\Agents\GitPatternLimit}. @return iterable<string, array{string, bool}> */
    public static function gitLines(): iterable
    {
        yield 'the log' => ['git log -1 --format=%h', true];
        yield 'an older position' => ['git show HEAD@{1}', true];
        yield 'an option that only begins alike' => ['git log -p --output-indicator-new=x', true];
        yield 'names after --' => ['git log --oneline -- src/*.php $f', true];
        yield 'a commit message that looks like one' => ["git commit -m '--output'", true];
        yield 'names for git add' => ['git add *.php $f', true];
        yield 'writes a file' => ["git log -1 --format='x' --output=/home/other/.profile", false];
        yield 'writes a file, value apart' => ['git diff --output src/x.php', false];
        yield 'writes a file, shortened' => ['git diff --outpu=src/x.php', false];
        yield 'writes a file, quoted' => ['git diff --out"put"=src/x.php', false];
        yield 'runs a configured program' => ['git log -p --ext-diff', false];
        yield 'runs a configured program, shortened' => ['git show --ext', false];
        yield 'through another directory' => ['git -C src log --output=x', false];
        yield 'by its path' => ['/usr/bin/git log --output=x', false];
        yield 'made from braces' => ['git log --out{put,}=x', false];
        yield 'made from a loop value' => ['for x in --output=f; do git log $x; done', false];
        yield 'a -- that is a value' => ['git log -S -- --output=x', false];
        yield 'behind an allowed command' => ['git log -1 && git log --output=x', false];
    }

    #[DataProvider('gitLines')]
    public function testAGitPatternDoesNotIncludeTheOptionsThatWriteOrRun(string $command, bool $allowed): void
    {
        $refusal = self::refusal(['Bash(git*)', 'Bash(/usr/bin/git*)'], $command);
        $allowed ? $this->assertNull($refusal) : $this->assertNotNull($refusal);
    }

    public function testAPatternThatNamesTheOptionIncludesIt(): void
    {
        $this->assertNull(self::refusal(['Bash(git diff --output=build/*)'], 'git diff --output=build/all.diff'));
        $this->assertNull(self::refusal(['Bash(git log -p --ext-diff)'], 'git log -p --ext-diff'));
        $this->assertNotNull(self::refusal(['Bash(git diff --output=build/*)'], 'git diff --output=build/all.diff --ext-diff'));
        $this->assertSame(['--ext-diff'], GitPatternLimit::optionsIn('ls && git log --ext'));
        $this->assertStringContainsString('--output', (string) self::refusal(['Bash(git log*)'], 'git log --output=x'));
    }

    public function testACommandThatChangesTheShellTakesTheReadCoverAway(): void
    {
        $grant = ['Read', 'Bash(cd *)', 'Bash(export *)'];

        $this->assertNull(self::refusal($grant, 'cd /etc'), 'the pattern itself still admits it');
        $this->assertNotNull(self::refusal($grant, 'cd /etc && cat passwd'));
        $this->assertNotNull(self::refusal($grant, 'export PATH=/tmp/bin && cat README.md'));
        $this->assertNull(self::refusal($grant, 'cd src && cat Chat.php'));
    }

    public function testADenialWinsOverTheReadCoverAndADeniedReaderHasNone(): void
    {
        $this->assertStringContainsString(
            'is refused by the denylist',
            (string) self::refusal(self::READER, 'git diff HEAD | head -5', ['Bash(head *)']),
        );
        foreach (['Read', 'Read(secrets/*)', 'Grep'] as $denial) {
            $this->assertNotNull(self::refusal(self::READER, 'cat secrets/key', [$denial]), $denial);
        }
        $this->assertNotNull(self::refusal(['Read(docs/*)', 'Bash(git diff *)'], 'cat README.md'), 'a scoped Read is not Read');
    }

    public function testTheRefusalNamesThePartAndTheRule(): void
    {
        $withRead = (string) self::refusal(self::READER, 'git diff HEAD | tee all.diff');
        $this->assertStringContainsString('"tee all.diff" is not allowed', $withRead);
        $this->assertStringContainsString('only read files inside the project', $withRead);
        $this->assertStringContainsString('redirects with `>`', (string) self::refusal(self::READER, 'git diff HEAD > f'));

        $without = (string) self::refusal(['Bash(git diff *)'], 'git diff HEAD | head -5');
        $this->assertStringContainsString('"head -5" is not allowed', $without);
        $this->assertStringNotContainsString('only read files', $without);
    }

    public function testTheAgentIsToldItsRuleBeforeItRunsAnything(): void
    {
        $tools = [new Read(), new Bash()];

        $withRead = (string) ScopedBashGrant::promptNote(RosterAgent::named('scoped', self::READER), $tools);
        $this->assertStringContainsString('`git fetch *`, `git diff *`', $withRead);
        $this->assertStringContainsString('sed (no -i)', $withRead);
        $this->assertStringContainsString('must be allowed on its own', $withRead);

        $without = (string) ScopedBashGrant::promptNote(RosterAgent::named('scoped', ['Grep', 'Bash(git diff *)']), $tools);
        $this->assertStringNotContainsString('only read files', $without);
        $this->assertStringContainsString('Use your other tools, not Bash, to read', $without);

        $this->assertNull(ScopedBashGrant::promptNote(RosterAgent::named('scoped', ['Read', 'Bash']), $tools));
        $this->assertNull(ScopedBashGrant::promptNote(RosterAgent::named('scoped', self::READER), [new Read()]), 'no Bash in the run');
        $this->assertStringContainsString(
            '`git push*`',
            (string) ScopedBashGrant::promptNote(self::agent(['Bash'], ['Bash(git push*)']), $tools),
        );
    }

    /**
     * @param list<string> $tools
     * @param list<string> $denied
     */
    private static function refusal(array $tools, string $command, array $denied = []): ?string
    {
        $manager = new AgentManager(new ScriptedProvider([]), new SkillRegistry());
        $manager->register(self::agent($tools, $denied));

        return $manager->grantRefusalFor(
            new ToolCall('Bash', ['command' => $command]),
            $manager->createSubAgent('scoped', 'x'),
            \dirname(__DIR__, 2), // a real one: `cd src` must land in an existing directory
        );
    }

    /**
     * @param list<string> $tools
     * @param list<string> $denied
     */
    private static function agent(array $tools, array $denied): Agent
    {
        return new Agent(
            name: 'scoped',
            description: 'd',
            prompt: 'p',
            model: 'm',
            provider: 'test',
            tools: $tools,
            skillNames: [],
            hooks: [],
            isActive: true,
            disallowedTools: $denied,
        );
    }
}
