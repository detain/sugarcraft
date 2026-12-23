<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Hooks;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\LaunchConfigFile;
use SugarCraft\Code\Permissions\LaunchConfigLine;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * The file `--config` names decides what the session may do, as
 * `~/.candy-code/config.json` does without it, and is protected as that one.
 */
#[CoversClass(LaunchConfigFile::class)]
#[CoversClass(LaunchConfigLine::class)]
final class ProtectFilesLaunchConfigTest extends TestCase
{
    use HomeSandboxTrait;

    private const FILES = ['/home/session.json', '/project/conf/team.json', '/project/notes.txt', '/project/linked.json', '/project/conf/next.json'];

    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/launch-config-' . getmypid() . '-' . bin2hex(random_bytes(4));
        foreach (['', '/home', '/project', '/project/conf', '/project/src'] as $directory) {
            mkdir($this->base . $directory, 0o700);
        }
        $this->useHomeSandbox($this->base . '/home');
        foreach (['/home/session.json', '/project/conf/team.json', '/project/notes.txt'] as $file) {
            file_put_contents($this->base . $file, '{}');
        }
        symlink('../home/session.json', $this->base . '/project/linked.json');
        symlink('later.json', $this->base . '/project/conf/next.json');
        LaunchContext::useConfigPath($this->base . '/home/session.json');
    }

    protected function tearDown(): void
    {
        LaunchContext::useConfigPath(null);
        $this->restoreHomeSandbox();
        foreach (self::FILES as $file) {
            unlink($this->base . $file);
        }
        foreach (['/project/src', '/project/conf', '/project', '/home', ''] as $directory) {
            rmdir($this->base . $directory);
        }
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function writes(): iterable
    {
        yield 'its path' => ['Write', ['file_path' => '{base}/home/session.json', 'content' => 'x']];
        yield 'from the home directory' => ['Edit', ['file_path' => '~/session.json', 'old_string' => 'a', 'new_string' => 'b']];
        yield 'another way there' => ['Write', ['file_path' => 'src/../../home/session.json', 'content' => 'x']];
        yield 'a link to it' => ['Write', ['file_path' => 'linked.json', 'content' => 'x']];
        yield 'a patch' => ['ApplyPatch', ['patch' => "*** Begin Patch\n*** Update File: linked.json\n@@\n-a\n+b\n*** End Patch"]];
        yield 'a redirection' => ['Bash', ['command' => 'printf x > {base}/home/session.json']];
        yield 'a redirection through the link' => ['Bash', ['command' => 'printf x >linked.json']];
        yield 'after a cd' => ['Bash', ['command' => 'cd ../home && printf x > session.json']];
        yield 'after a cd to the home directory' => ['Bash', ['command' => 'cd && printf x > session.json']];
        yield 'the home directory in a variable' => ['Bash', ['command' => 'printf x > "$HOME"/session.json']];
        yield 'quotes inside the name' => ['Bash', ['command' => "printf x > {base}/home/sess''ion.json"]];
        yield 'the value of an option' => ['Bash', ['command' => 'git diff --output={base}/home/session.json']];
        yield 'inside a program text' => ['Bash', ['command' => "python3 -c \"open('{base}/home/session.json','w')\""]];
        yield 'a command inside a command' => ['Bash', ['command' => "sh -c 'cd /; printf x > ~/session.json'"]];
        yield 'typed into a terminal' => ['PtyRun', ['command' => 'bash', 'steps' => [['send' => 'printf x > ~/session.json']]]];
        yield 'another server' => ['mcp__files__write', ['path' => '{base}/home/session.json']];
        yield 'another server, a command' => ['mcp__sh__run', ['nested' => ['command' => 'cp a ~/session.json']]];
    }

    /** @param array<string, mixed> $args */
    #[DataProvider('writes')]
    public function testNoCallWritesTheFileOfTheLaunch(string $tool, array $args): void
    {
        foreach (PermissionMode::cases() as $mode) {
            $verdict = $this->judge($tool, $args, $mode);

            self::assertTrue($verdict->isDenied(), $mode->value . ': ' . $verdict->message);
            self::assertStringContainsString('the file this session was launched with (--config)', (string) $verdict->message);
        }
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function others(): iterable
    {
        yield 'reading it' => ['Read', ['file_path' => '{base}/home/session.json']];
        yield 'searching it' => ['Grep', ['pattern' => 'x', 'path' => 'linked.json']];
        yield 'a file of that name elsewhere' => ['Write', ['file_path' => 'src/session.json', 'content' => 'x']];
        yield 'that name in a text' => ['Bash', ['command' => 'printf "see session.json and session.json.bak" > notes.txt']];
        yield 'a longer name' => ['Bash', ['command' => 'touch {base}/home/session.json.bak {base}/home/my-session.json']];
        yield 'another file' => ['Write', ['file_path' => 'notes.txt', 'content' => 'x']];
    }

    /** @param array<string, string> $args */
    #[DataProvider('others')]
    public function testNothingElseIsRefused(string $tool, array $args): void
    {
        self::assertTrue($this->judge($tool, $args)->permitsExecution());
    }

    public function testAFileInTheProjectIsProtectedUnderItsRelativeName(): void
    {
        LaunchContext::useConfigPath($this->base . '/project/conf/team.json');

        foreach (['tee conf/team.json', 'cd conf; tee team.json', 'tee ./conf//team.json', "php -r \"touch('conf/team.json');\"", 'tee $PWD/conf/team.json'] as $command) {
            self::assertTrue($this->judge('Bash', ['command' => $command])->isDenied(), $command);
        }
        self::assertTrue($this->judge('Bash', ['command' => 'tee src/conf/team.json'])->permitsExecution(), 'another one');
        self::assertTrue($this->judge('Write', ['file_path' => '../home/session.json', 'content' => 'x'])->permitsExecution(), 'not the file of this launch');
    }

    /**
     * The name of the file is often an ordinary one, and said where another is meant.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function linesThatSayItsName(): iterable
    {
        foreach ([
            'cd other && cat config.json', 'cd other && printf x > config.json', 'cd ./other/ && tee config.json', 'cd {base}/project/other && rm config.json',
            'cd other && cd inner && touch config.json', 'cat other/config.json', 'cp other/config.json other/config.bak', 'tee {base}/project/other/config.json',
            'echo changed config.json', 'printf "see config.json\n"', 'echo "config.json is read" > notes.txt', 'echo config.json; ls other',
            'git commit -m "config.json: another default"', 'grep -n config.json notes.txt', 'grep config.json notes.txt | head -3', 'cd other && echo config.json > list.txt',
        ] as $line) {
            yield $line => [$line, true];
        }
        foreach ([
            'cat config.json', 'printf x > config.json', 'echo config.json > config.json', 'tee ./config.json', 'cd other && cat ../config.json', 'cd other && cd .. && tee config.json',
            'cd other; tee config.json', 'cd other || tee config.json', '(cd other) && tee config.json', 'cd other | tee config.json', 'cd "$DIR" && tee config.json', 'cd - && tee config.json',
            'cd missing && tee ../config.json', 'cd other/link && tee config.json', 'pushd other && tee config.json', 'cd other && eval "cd ..; tee config.json"', 'cd other && sh -c "cd ..; tee config.json"',
            'echo config.json | xargs rm', 'printf config.json | xargs tee', 'cd other && cp config.json ..', 'cd other && mv config.json {base}/project', 'tee c*.json config.json',
            'grep -r x .; tee config.json', 'grep -f config.json notes.txt', 'git commit -m x config.json', 'for f in config.json; do tee $f; done', 'f=config.json; tee $f', 'cd other && sed -n "w ../config.json" notes.txt',
            'cd() { :; }; cd other && tee config.json', 'echo $(tee config.json)', 'cat <<X | sh\ntee config.json\nX', 'CDPATH=.. cd other && tee config.json', 'make CONFIG=config.json', 'python3 -c "open(\'config.json\',\'w\')"',
            'other/run config.json', 'cd other & tee config.json', '{ cd other; } && tee config.json', 'cd other && tar xf ../a.tar config.json -C ..',
        ] as $line) {
            yield $line => [$line, false];
        }
    }

    #[DataProvider('linesThatSayItsName')]
    public function testALineThatOnlySaysItsNameDoesNotTouchTheFile(string $line, bool $free): void
    {
        LaunchContext::useConfigPath($this->base . '/project/config.json');
        file_put_contents($this->base . '/project/config.json', '{}');
        mkdir($this->base . '/project/other/inner', 0o700, true);
        mkdir($this->base . '/project/sub', 0o700);
        symlink('..', $this->base . '/project/other/link');
        try {
            $verdict = $this->judge('Bash', ['command' => $line]);
        } finally {
            unlink($this->base . '/project/other/link');
            unlink($this->base . '/project/config.json');
            foreach (['/project/sub', '/project/other/inner', '/project/other'] as $directory) {
                rmdir($this->base . $directory);
            }
        }

        self::assertSame($free, !$verdict->isDenied(), (string) $verdict->message);
    }

    /** The launch may name a link: a write through it and one that turns it elsewhere both count. */
    public function testALinkGivenToConfigIsProtectedWithWhatItLeadsTo(): void
    {
        LaunchContext::useConfigPath($this->base . '/project/linked.json');
        self::assertTrue($this->judge('Bash', ['command' => 'ln -sf notes.txt linked.json'])->isDenied());
        self::assertTrue($this->judge('Write', ['file_path' => '~/session.json', 'content' => 'x'])->isDenied());

        LaunchContext::useConfigPath($this->base . '/project/conf/next.json');
        self::assertTrue($this->judge('Write', ['file_path' => 'conf/next.json', 'content' => 'x'])->isDenied(), 'it leads nowhere yet');
        self::assertTrue($this->judge('Write', ['file_path' => 'conf/later.json', 'content' => 'x'])->isDenied());
    }

    public function testWithoutTheOptionThereIsNoSuchFile(): void
    {
        LaunchContext::useConfigPath(null);

        self::assertTrue($this->judge('Write', ['file_path' => 'linked.json', 'content' => 'x'])->permitsExecution());
    }

    /** @param array<string, mixed> $args */
    private function judge(string $tool, array $args, PermissionMode $mode = PermissionMode::Default): HookResult
    {
        array_walk_recursive($args, function (mixed &$value): void {
            $value = \is_string($value) ? str_replace('{base}', $this->base, $value) : $value;
        });

        return (new ProtectFilesHook(modeReader: static fn (): PermissionMode => $mode))->execute(new HookContext(
            sessionId: 's',
            toolName: $tool,
            toolArgs: $args,
            toolInput: (string) json_encode($args),
            toolOutput: '',
            model: 'm',
            provider: 'p',
            projectRoot: $this->base . '/project',
        ));
    }
}
