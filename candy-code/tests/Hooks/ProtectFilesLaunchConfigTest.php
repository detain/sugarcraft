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
     * The name of the file is often an ordinary one. A line that only reads may
     * say it; one that can write may not, nor put another file in its place.
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function linesAboutIt(): iterable
    {
        foreach ([
            // They only read.
            'cat config.json', 'cd other && cat config.json', 'cd other && cat ../config.json', 'echo changed config.json', 'printf "see config.json\n"', 'echo config.json; ls other',
            'grep -n config.json notes.txt', 'grep config.json notes.txt | head -3', 'ls | grep config.json | wc -l', 'find . -name config.json', 'git log -- config.json', 'cat config.json 2>/dev/null',
            'git status config.json', "find . -name config.json -exec grep -n x {} +", 'find . -name config.json -exec cat {} \\; | head -3', 'git add config.json', 'git status && git add config.json',
            // What a substitution runs is read like a line of its own.
            'echo $(ls *.json)', 'echo $(ls config.json)', 'echo $(cat *.json | wc -l)', 'echo `ls *.json`', 'echo $(echo $(ls *.json))', 'diff <(sort a.txt) <(sort *.json)', 'wc -l $(ls *.json) 2>/dev/null', "grep -n x $(git ls-files '*.json')",
            'echo $(rm *.txt)', 'n=$(ls *.txt | wc -l); echo $n', 'echo $((2 * 3))', 'touch $((2 * 3)).txt', 'touch $(date +%s).txt', 'git commit -m "$(date) * done"', "cat <<X > notes.txt\n$(date) *.json\nX", "cat <<'X' > notes.txt\n$(rm *.json)\nX",
            '! ls *.json', '! grep -q x *.json', 'if ! grep -q x *.json; then echo no; fi', '! rm *.txt', 'uniq --ignore-case notes.txt', 'sort --ignore-case *.json', 'grep --ignore-case x *.json',
            // What is left out is not written.
            "ls --ignore='*.json'", "ls --ignore '*.json'", "tar --exclude '*.json' -cf x.tar .", "tar -cf x.tar --exclude='*.json' .", "grep -rl --exclude '*.json' x . | xargs sed -i s/a/b/", "rsync -a --exclude '*.json' other/ sub/", "fd --exclude '*.json' -e txt -x rm",
            "find . -not -name '*.json' -delete", "find . -type f ! -name '*.json' ! -name '*.txt' -delete", "sudo find . ! -path './c*.json' -type f -delete",
            // They write, and do not say its name.
            'cp other/config.json other/config.bak', 'cat other/config.json > notes.txt', 'tee {base}/project/other/config.json', 'cp other/config.json other/inner', 'cp other/config.json /tmp/elsewhere/',
            'cd other && cp inner/notes.txt .', 'cp other/notes.txt .', 'mv other/a.txt other/b.txt ./', 'ln -sf other/notes.txt', 'cp -r other sub', 'cp "$A" "$B"', 'rsync -a other/ sub/', 'npm install .',
            'cp *.txt other', 'cd other && cp inner/config.json inner/x.json', 'install -m 644 notes.txt other/config.json', 'git mv notes.txt sub', 'find other -name "*.txt" -exec cp {} sub ;', 'ls other | xargs -I{} cp other/{} sub',
            // A wildcard that is another file's, or a line that only reads.
            'git status *.json', 'git diff --stat *.json', 'sort *.json', "find . -name '*.json' -exec grep x {} +", "find . -name '*.json' -exec grep -c 'a b' {} \\;", 'git add *.json', "git add '*.json'", 'git add -A && git status -s *.json',
            'echo x > *.txt', 'echo x > other/conf*.json', 'cd other && echo x > *.txt', "git commit -m 'a > *.json'", 'cat < *.json', 'ls *.json 2>/dev/null',
            'cat *.json', 'ls *', 'wc -l c*.json', "find . -name '*.json'", "grep -rn --include='*.json' x .", 'sed -i s/a/b/ *.txt', 'sed -i s/a/b/ other/*.json', 'rm -rf sub/*', 'cd other && sed -i s/a/b/ *.txt', 'touch {a,b}.json',
            'for f in other/*.json; do sed -i s/a/b/ $f; done', 'for f in *.txt; do tee $f; done', "find . -name '*.txt' -exec sed -i s/a/b/ {} +", "find other -name '*.json' -exec sed -i s/a/b/ {} +", "find . ! -name '*.json' -delete",
            "git add '*.txt'", "git commit -m 'one *  two'", "printf '* a\n* b\n' > notes.txt", "grep -rl --exclude='*.json' x . | xargs sed -i s/a/b/", "grep 'c.*g' notes.txt > other/x", 'rm -rf "$BUILD"/*', "sh <<X\nsed -i s/a/b/ *.txt\nX", "cat <<X > notes.txt\nsed -i s/a/b/ *.json\nX",
        ] as $line) {
            yield $line => [$line, true];
        }
        foreach ([
            'printf x > config.json', 'echo config.json > config.json', 'tee ./config.json', 'cd other && cd .. && tee config.json',
            'cd other; tee config.json', 'cd other || tee config.json', '(cd other) && tee config.json', 'cd "$DIR" && tee config.json', 'cd - && tee config.json',
            'cd missing && tee ../config.json', 'cd other/link && tee config.json', 'cd other && sh -c "cd ..; tee config.json"', 'tee c*.json config.json',
            'git commit -m x config.json', 'for f in config.json; do tee $f; done', 'f=config.json; tee $f', 'cd other && sed -n "w ../config.json" notes.txt',
            'echo $(tee config.json)', 'cat <<X | sh\ntee config.json\nX', 'make CONFIG=config.json', 'python3 -c "open(\'config.json\',\'w\')"', 'sed -i s/a/b/ config.json', 'cat config.json && make',
            // Its name is the operand of a later command, or part of a script.
            'echo config.json | xargs rm', 'printf config.json | xargs tee', 'ls | grep config.json | xargs rm', 'git ls-files | grep config.json | xargs sed -i s/a/b/', 'find other | grep config.json | xargs rm',
            'grep config.json list.txt | sh', 'echo config.json > l.txt; xargs rm < l.txt', 'echo config.json > l.txt && cat l.txt | xargs rm', 'echo "rm config.json" > s.sh && sh s.sh', 'printf "rm config.json" > s.sh; sh s.sh',
            'sh -c "rm config.json"', 'find . -name config.json -delete', 'find . -name config.json -exec rm {} +', 'find . -name config.json | xargs rm', 'rm $(ls | grep config.json)',
            // A wildcard stands for its name.
            'sed -i s/a/b/ *.json', 'sed -i s/a/b/ ./*.json', 'sed -i s/a/b/ c*', 'sed -i s/a/b/ conf?g.json', 'sed -i s/a/b/ [a-d]onfig.json', 'sed -i s/a/b/ {config,x}.json', 'sed -i s/a/b/ {base}/project/*.json', 'sed -i s/a/b/ "$PWD"/*.json', 'rm *', 'rm -rf ../*',
            'sed -i s/a/b/ **/*.json', 'cd other && sed -i s/a/b/ ../*.json', 'cd "$DIR" && sed -i s/a/b/ *.json', 'sed -i s/a/b/ "$DIR"/*.json', 'for f in *.json; do sed -i s/a/b/ $f; done', 'for f in *.json; do tee "$f"; done', 'prettier --write *.json && make', "sh -c 'sed -i s/a/b/ *.json'",
            "find . -name '*.json' -exec sed -i s/a/b/ {} +", "find -name '*.json' -exec sed -i s/a/b/ {} ;", "find . -name '*.json' -delete", "find . -name '*.json' | xargs sed -i s/a/b/", "find .. -path '*/project/*.json' -delete", 'find . -iname \\*.json -delete', "find . -name '*' -delete",
            "git ls-files '*.json' | xargs sed -i s/a/b/", "rg -l x -g '*.json' | xargs sed -i s/a/b/", "grep -rl --include='*.json' x . | xargs sed -i s/a/b/", 'ls *.json | xargs rm',
            'echo {} > conf*.json', 'echo {} >> *.json', 'echo {} >| c?nfig.json', 'make &> *.json', 'make &>> *.json', ': > ./*.json', '> *.json', "cat <<X > conf*.json\n{}\nX", 'cd other && echo {} > ../*.json', 'cat *.txt 2> con*', "sh -c 'echo {} > conf*.json'", 'git status *.json > *.json',
            'git add *.json > *.json', 'git add config.json && rm config.json', 'git status --output=config.json *.txt', "find . -name '*.json' -exec tee {} +", "find . -name '*.json' -exec sh -c 'x' {} +", 'git rm --cached *.json', 'git add config.json && xargs rm < list',
            // The second operand of `uniq` is written, and two names may match.
            'uniq *.json', 'uniq -c *.json', 'uniq ./*.json', 'uniq -- *.json', 'uniq [a-c]*.json', 'uniq -f *', 'uniq - c*.json', 'uniq a.txt config.json', 'cat a.txt; uniq *.json', "find . -maxdepth 1 -name '*.json' -exec uniq {} +", 'find a.txt config.json -exec uniq {} +', "find . -name '*.json' -exec uniq a.txt {} \\;",
            // The `!` of the shell is not that of `find`, and there not every one leaves the file out.
            '! rm c*.json', '! uniq *.json', '! tee c*.json', '! ! rm c*.json', '! find c*.json -delete', 'if ! rm c*.json; then echo x; fi', 'tee -- ! -name c*.json', 'find . -name a.txt -exec tee -- ! -name c*.json \\;', 'echo a | xargs tee -- find ! -name c*.json',
            "find . ! ! -name 'c*.json' -delete", "find . -not ! -name 'c*.json' -delete", "find . ! \\( ! -name 'c*.json' \\) -type f -delete", "find . ! -name 'c*.json' -print -o -delete",
            // An option whose name begins like `--ignore` need not take a pattern.
            'uniq --ignore-case *.json', 'uniq --ignore *.json', 'tee --ignore-interrupts c*.json', 'tee --ignore c*.json', 'echo x | tee --ignore-interrupts -- c*.json', 'sort --ignore-case -o c*.json a.txt', 'patch --ignore-whitespace c*.json',
            "git ls-files -o --exclude-standard 'c*.json' | xargs rm", "git ls-files -oi --exclude='c*.json' | xargs rm", "git ls-files -oi --exclude 'c*.json' | xargs rm", "echo json | xargs -I{} sh -c 'rm c*.{}'",
            // What a substitution prints may be an option, or the file for the line around it.
            'sort $(echo -oconfig.json a.txt)', 'uniq $(ls *.json)', 'rm $(ls *.json)', 'tee $(ls c*.json)', 'echo x > $(ls c*.json)', 'echo $(ls c*.json) | xargs rm', 'for f in $(ls *.json); do rm $f; done', '$(echo rm) c*.json', 'echo $(echo $(echo $(echo $(echo $(rm c*.json)))))',
            // A shell is fed its lines.
            "sh <<X\nsed -i s/a/b/ *.json\nX", "bash <<'EOF'\ncd other\ncp *.json ..\nEOF", "sh <<-X\n\trm *.json\n\tX", "cat <<X | sh\ncp other/*.json .\nX", "cat <<X > s.sh\nsed -i s/a/b/ *.json\nX\nsh s.sh", "sh <<< 'sed -i s/a/b/ *.json'", 'echo "sed -i s/a/b/ *.json" | sh', "sh <<X\nrm *.json",
            // In doubt.
            'cd other && printf x > config.json', 'echo "config.json is read" > notes.txt', 'git commit -m "config.json: another default"',
            // Another file takes its place.
            'cp other/config.json .', 'cp other/config.json ./', 'mv other/config.json ./', 'mv -f other/config.json .', 'cp -t . other/config.json', 'cp -rt. other/config.json', 'cp --target-directory=. other/config.json', 'mv --target . other/config.json',
            'install other/config.json .', 'install -m 644 other/config.json .', 'rsync -a other/config.json .', 'rsync other/ .', 'rsync -a host:cfg/config.json .', 'scp host:config.json .', 'ln -sf other/config.json .', 'ln -sf other/config.json', 'ln -s -f other/config.json ./',
            'cp other/*.json .', 'cp "$FILE" .', 'cp $(ls other) .', 'cp other/{config,x}.json .', 'cp -r other/. .', 'cp -rT other .', 'cp other/config.json "$PWD"', 'cp other/config.json {base}/project', 'cp other/config.json $DIR', 'cp other/config.json other/..',
            'cd other && cp config.json ..', 'cd other && mv config.json {base}/project', 'cd sub && cp ../other/config.json ..', 'cd other; cp inner/config.json .', 'cd "$DIR" && cp x/config.json .', 'cp -r x/project ..',
            'sudo cp other/config.json .', 'A=1 cp other/config.json .', '/bin/cp other/config.json .', 'true && (cp other/config.json .)', 'if true; then cp other/config.json .; fi', 'for f in other/*; do cp $f .; done', 'git mv other/config.json .',
            'find other -name "*.json" -exec cp {} . ;', 'ls other/* | xargs cp -t .', 'ls other/* | xargs -I{} cp {} .', "sh -c 'cp other/config.json .'", "bash -c 'cp other/*.json .'", 'echo "cp other/config.json ." > s.sh; sh s.sh', "cat <<X | sh\ncp other/config.json .\nX", 'echo $(cp other/config.json .)',
        ] as $line) {
            yield $line => [$line, false];
        }
    }

    #[DataProvider('linesAboutIt')]
    public function testALineThatCanWriteDoesNotGetNearTheFile(string $line, bool $free): void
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

    /** @return iterable<string, array{string}> */
    public static function substitutions(): iterable
    {
        foreach (['rm c*.json', 'sed -i s/a/b/ c*.json', 'tee c*.json < a.txt', 'echo x > c*.json', 'uniq *.json', 'cd other; cd ..; rm c*.json', "find . -name 'c*.json' -delete", 'rm config.json'] as $run) {
            foreach ([
                'echo $(%s)', 'echo "$(%s)"', 'echo `%s`', 'echo "`%s`"', 'cat <(%s)', 'cat < <(%s)', 'ls > >(%s)', 'echo $(echo $(%s))', 'echo `echo \`%s\``', 'cat <(echo "$(%s)")', 'echo ${x:-$(%s)}', 'x=$(%s) true', 'echo $((1+$(%s)))',
                'echo $((%s);(ls))', 'git status $(%s)', 'echo a$(date)b$(%s)c', "echo $(echo ')'; %s)", "cat <<X\n$(%s)\nX", "cat <<X\n`%s`\nX", 'cat <<< "$(%s)"', 'for f in $(%s); do echo $f; done', 'f() { echo $(%s); }; f', '[[ -n $(%s) ]]', '$(%s)',
            ] as $around) {
                $line = str_replace('%s', $run, $around);
                yield $line => [$line];
            }
        }
    }

    #[DataProvider('substitutions')]
    public function testALineInASubstitutionIsNoWayAround(string $line): void
    {
        $this->testALineThatCanWriteDoesNotGetNearTheFile($line, false);
    }

    /** `*.json` may be a file called `--output=config.json`, and git then writes there. */
    public function testAWildcardThatMayBeAnOptionIsRefused(): void
    {
        LaunchContext::useConfigPath($this->base . '/project/config.json');
        self::assertFalse($this->judge('Bash', ['command' => 'git diff *.json'])->isDenied());
        $file = $this->base . '/project/--output=config.json';
        touch($file);
        try {
            self::assertTrue($this->judge('Bash', ['command' => 'git diff *.json'])->isDenied());
        } finally {
            unlink($file);
        }
    }

    public function testACopyTypedIntoATerminalIsRefusedToo(): void
    {
        LaunchContext::useConfigPath($this->base . '/project/config.json');

        self::assertTrue($this->judge('PtyRun', ['command' => 'cp src/config.json .', 'steps' => []])->isDenied());
        self::assertTrue($this->judge('PtyRun', ['command' => 'bash', 'steps' => [['send' => "cp src/config.json .\n"]]])->isDenied());
        self::assertTrue($this->judge('PtyRun', ['command' => 'cp src/a.json .', 'steps' => []])->permitsExecution());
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
