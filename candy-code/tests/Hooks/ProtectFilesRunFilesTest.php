<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Hooks;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\ReadOnlyCommands;
use SugarCraft\Code\Permissions\RunStageFiles;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * What a workflow run keeps of its stages lies below the workflows directory,
 * and a command stage is handed those paths. They are no policy; everything
 * beside them is.
 */
final class ProtectFilesRunFilesTest extends TestCase
{
    use HomeSandboxTrait;

    private const STAGED_RUN = 'bk-20bacb87';

    private string $home;

    private string $runs;

    protected function setUp(): void
    {
        $this->home = (string) realpath(sys_get_temp_dir()) . '/run-files-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->runs = $this->home . '/.candy-code/workflows/.running';
        mkdir($this->runs . '/' . self::STAGED_RUN . '.stages', 0700, true);
        mkdir($this->runs . '/my flow-20bacb87.stages');
        mkdir($this->home . '/project');
        file_put_contents($this->runs . '/' . self::STAGED_RUN . '.stages/0-drive.txt', 'found');
        symlink('../..', $this->runs . '/' . self::STAGED_RUN . '.stages/up');
        symlink('../../later.yaml', $this->runs . '/' . self::STAGED_RUN . '.stages/dangling');
        $this->useHomeSandbox($this->home);
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        foreach (['0-drive.txt', 'up', 'dangling'] as $file) {
            unlink($this->runs . '/' . self::STAGED_RUN . '.stages/' . $file);
        }
        foreach (['.candy-code/workflows/.running/' . self::STAGED_RUN . '.stages', '.candy-code/workflows/.running/my flow-20bacb87.stages', '.candy-code/workflows/.running', '.candy-code/workflows', '.candy-code', 'project', ''] as $directory) {
            rmdir($this->home . '/' . $directory);
        }
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function runFiles(): iterable
    {
        yield 'a program that is given a capture' => ['Bash', ['command' => 'php book.php {stages}/0-drive.txt']];
        yield 'a capture that is not there yet' => ['Bash', ['command' => 'php book.php {stages}/1-next.txt']];
        yield 'an option with it' => ['Bash', ['command' => 'php book.php --in={stages}/0-drive.txt --json']];
        yield 'two of them' => ['Bash', ['command' => 'cp {stages}/0-drive.txt {stages}/copy.txt']];
        yield 'code that takes it as an argument' => ['Bash', ['command' => "sh -c 'date > \"\$1/started\"' sh {stages}"]];
        yield 'the directory itself' => ['Bash', ['command' => 'mkdir -p {stages}/own/deep']];
        yield 'a redirection' => ['Bash', ['command' => 'date > {stages}/started']];
        yield 'a workflow whose name has a space' => ['Bash', ['command' => "php book.php '{runs}/my flow-20bacb87.stages/0-drive.txt'"]];
        yield 'a run that is not there yet' => ['Bash', ['command' => 'php book.php {runs}/plan-0a1b2c3d-1.stages/0-a.txt']];
        yield 'a message with the path in it' => ['Bash', ['command' => "php report.php 'stage book: command exited with code 1: {stages}/0-drive.txt'"]];
        yield 'a file tool' => ['Write', ['file_path' => '{stages}/notes.txt', 'content' => 'x']];
    }

    /** @param array<string, string> $args */
    #[DataProvider('runFiles')]
    public function testTheFilesOfARunAreNotAskedAbout(string $tool, array $args): void
    {
        $verdict = $this->judge($tool, $args);

        self::assertTrue($verdict->permitsExecution(), (string) $verdict->message);
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function policy(): iterable
    {
        yield 'the record of a run' => ['Bash', ['command' => 'php fix.php {runs}/bk-20bacb87.json']];
        yield 'its stored plan' => ['Bash', ['command' => 'php fix.php {runs}/plan-0a1b2c3d-1.plan']];
        yield 'the plan kept for editing' => ['Bash', ['command' => 'php fix.php {stages}/plan.yaml']];
        yield 'the plan kept for editing, by a file tool' => ['Write', ['file_path' => '{stages}/plan.yaml', 'content' => 'x']];
        yield 'a copy that becomes that plan' => ['Bash', ['command' => 'cp plan.yaml {stages}']];
        yield 'a workflow file' => ['Bash', ['command' => 'touch {workflows}/a.yaml']];
        yield 'the directory of the records' => ['Bash', ['command' => 'touch {runs}']];
        yield 'a second path in the line' => ['Bash', ['command' => 'cp {stages}/0-drive.txt {workflows}/a.yaml']];
        yield 'a second command' => ['Bash', ['command' => 'cat {stages}/0-drive.txt; date > {workflows}/a.yaml']];
        yield 'dots behind it' => ['Bash', ['command' => 'touch {stages}/../../a.yaml']];
        yield 'dots behind a quote' => ['Bash', ['command' => "touch '{stages}'/../../a.yaml"]];
        yield 'dots of the code' => ['Bash', ['command' => "sh -c 'touch \"\$1/../../a.yaml\"' sh {stages}"]];
        yield 'dots of the code after a quote' => ['Bash', ['command' => "sh -c 'touch \"\$1\"/../../a.yaml' sh {stages}"]];
        yield 'its parent by a program' => ['Bash', ['command' => "sh -c 'touch \"\$(dirname \"\$(dirname \"\$1\")\")/a.yaml\"' sh {stages}"]];
        yield 'after a cd' => ['Bash', ['command' => 'cd {stages} && touch ../../a.yaml']];
        yield 'after a cd, by a variable' => ['Bash', ['command' => 'P=../..; cd {stages}; touch $P/a.yaml']];
        yield 'a directory option' => ['Bash', ['command' => 'tar -C {stages} -xf a.tar']];
        yield 'a link that leads out' => ['Bash', ['command' => 'touch {stages}/up/a.yaml']];
        yield 'a link that leads out, by a file tool' => ['Write', ['file_path' => '{stages}/up/a.yaml', 'content' => 'x']];
        yield 'a link to a file nobody has made yet' => ['Bash', ['command' => 'php fix.php {stages}/dangling']];
        yield 'a link the line makes' => ['Bash', ['command' => 'ln -s ../.. {stages}/l; date > {stages}/l/a.yaml']];
        yield 'names the shell expands' => ['Bash', ['command' => 'touch {stages}/{a,../../b.yaml}']];
        yield 'a variable' => ['Bash', ['command' => 'touch {stages}/$NAME']];
        yield 'a name that is no run' => ['Bash', ['command' => 'touch {runs}/x.stages/a']];
        yield 'a name of two words, not quoted' => ['Bash', ['command' => 'touch {runs}/my flow-20bacb87.stages/a']];
        yield 'the same directory of a project' => ['Bash', ['command' => 'touch .candy-code/workflows/.running/bk-20bacb87.stages/a']];
        yield 'a name of two words, quoted and not' => ['Bash', ['command' => "cp '{runs}/my flow-20bacb87.stages/a' {runs}/my"]];
        yield 'an agent preset' => ['Bash', ['command' => 'cp {stages}/0-drive.txt .candy-code/agents/a.md']];
    }

    /** @param array<string, string> $args */
    #[DataProvider('policy')]
    public function testWhatLiesBesideThemStillIs(string $tool, array $args): void
    {
        $verdict = $this->judge($tool, $args);

        self::assertTrue($verdict->isAsk(), (string) $verdict->message);
    }

    /** `~/.candy-code/workflows` may be a link. */
    public function testALinkedWorkflowsDirectoryMakesNoDifference(): void
    {
        rename($this->home . '/.candy-code/workflows', $this->home . '/wf');
        symlink('../wf', $this->home . '/.candy-code/workflows');
        try {
            foreach ([$this->runs, $this->home . '/wf/.running'] as $runs) {
                self::assertTrue($this->judge('Bash', ['command' => "php book.php {$runs}/bk-20bacb87.stages/0-drive.txt"])->permitsExecution(), $runs);
                self::assertTrue($this->judge('Bash', ['command' => "php book.php {$runs}/bk-20bacb87.json"])->isAsk(), $runs);
            }
        } finally {
            unlink($this->home . '/.candy-code/workflows');
            rename($this->home . '/wf', $this->home . '/.candy-code/workflows');
        }
    }

    /** What the lint takes for a run that has not started is one of these paths too. */
    public function testTheSampleOfARunIsOneOfThem(): void
    {
        $files = RunStageFiles::ofThisUser();
        $sample = (string) $files->sampleDirectory();

        self::assertStringStartsWith($this->runs . '/', $sample);
        self::assertTrue($files->holds($sample . '/0-x.txt'));
        self::assertFalse($files->holds($this->runs));
        self::assertSame(['a  b', '', 'c'], $files->without(["a {$sample} b", $sample, 'c']));
    }

    /** What only reads such a file needs no rule either. */
    public function testReadingACaptureIsAllowedWithoutARule(): void
    {
        $stages = $this->runs . '/' . self::STAGED_RUN . '.stages';

        self::assertTrue(ReadOnlyCommands::autoAllows("wc -w {$stages}/0-drive.txt", $this->home . '/project'));
        self::assertTrue(ReadOnlyCommands::autoAllows("grep -c found < {$stages}/0-drive.txt", $this->home . '/project'));
        self::assertTrue(ReadOnlyCommands::autoAllows("cat '{$this->runs}/my flow-20bacb87.stages/0-a.txt'", $this->home . '/project'));
        foreach (["wc -w {$this->runs}/bk-20bacb87.json", "cat {$stages}/up/a.yaml", "cat {$stages}/../bk-20bacb87.json", "cat {$stages}/0-drive.txt {$this->home}/x", "cat {$stages}/0-drive.txt > {$stages}/copy"] as $line) {
            self::assertFalse(ReadOnlyCommands::autoAllows($line, $this->home . '/project'), $line);
        }
    }

    /** @param array<string, string> $args */
    private function judge(string $tool, array $args): HookResult
    {
        $args = str_replace(['{stages}', '{runs}', '{workflows}'], [$this->runs . '/' . self::STAGED_RUN . '.stages', $this->runs, \dirname($this->runs)], $args);

        return (new ProtectFilesHook())->execute(new HookContext(
            sessionId: 's',
            toolName: $tool,
            toolArgs: $args,
            toolInput: (string) json_encode($args),
            toolOutput: '',
            model: 'm',
            provider: 'p',
            projectRoot: $this->home . '/project',
        ));
    }
}
