<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\LayeredSettings;
use SugarCraft\Code\Config\Settings\RiskClass;
use SugarCraft\Code\Config\Settings\SessionSettings;
use SugarCraft\Code\Config\Settings\SettingsSchema;
use SugarCraft\Code\Config\Settings\UiSettings;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\ReadOnlyCommands;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\ToolCall;

/**
 * User decision 2026-10-11, part 1: under `default` (and `accept-edits`) a
 * `Bash` line made ENTIRELY of read-only commands runs without asking —
 * alone, or as a chain or pipeline of them — after the leading in-project
 * `cd` and with a mid-chain `cd` allowed only into the project. The user's
 * own example, `cd <root> && ls -d *\/ | head -80 && echo "---GIT---" &&
 * git log --oneline -3`, was asked about every time the model re-shaped it.
 *
 * Fail-closed: every line below that writes, runs another program, substitutes,
 * leaves the project or names a protected file still asks — and a configured
 * `Deny` rule and the protect-files hook still win.
 */
final class ReadOnlyAutoAllowTest extends TestCase
{
    use ReadOnlyGateTrait;

    use HomeSandboxTrait;

    private string $base = '';

    private string $root = '';

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/roa-' . bin2hex(random_bytes(4));
        mkdir($base . '/project/sub', 0o700, true);
        mkdir($base . '/elsewhere', 0o700, true);
        // Spelled with `/`: the root is pasted into shell lines unquoted, and a
        // shell eats a bare backslash, so a Windows temp dir would reach the
        // judge as `C:Users...`. `C:/Users/...` is how a Git Bash user types it;
        // on a POSIX host the replacement is the identity.
        $this->base = strtr((string) realpath($base), '\\', '/');
        $this->root = $this->base . '/project';
        SessionSettings::reset();
        UiSettings::forget();
    }

    protected function tearDown(): void
    {
        SessionSettings::reset();
        Bootstrap::useProjectRootForSettings(null);
        UiSettings::forget();
        $this->restoreHomeSandbox();
        $this->removeTree($this->base);
    }

    private function decide(PermissionGate $gate, string $command): PermissionDecision
    {
        $command = str_replace('{root2}', $this->base . '/elsewhere', $command);

        return $gate->evaluate(new ToolCall('Bash', ['command' => str_replace('{root}', $this->root, $command)]), $this->root);
    }

    /** @return array<string, array{string}> */
    public static function readOnlyLines(): array
    {
        return [
            'the user\'s chain' => ['cd {root} && ls -d */ | head -80 && echo "---GIT---" && git log --oneline -3'],
            'status, then a diffstat through head' => ['git status && git diff --stat | head -50'],
            'the external diff explicitly off' => ['git log --no-ext-diff --oneline'],
            'a lone listing' => ['ls -la'],
            'stderr to /dev/null' => ['ls missing 2>/dev/null; pwd'],
            'a mid-chain cd into the project' => ['git status && cd sub && ls'],
            'a relative cd' => ['cd sub && cat a.txt | wc -l'],
            'grep and find' => ['grep -rn foo src | sort | uniq -c | sort -rn | head'],
            'find without an action' => ['find . -name "*.php" -type f | head'],
            'a listing git branch / tag / remote' => ['git branch -a && git tag && git remote -v'],
            'git config read' => ['git config --get user.name'],
            'php lint' => ['php -l src/A.php'],
            'composer show / validate' => ['composer show && composer validate'],
            'npm ls / view' => ['npm ls && npm view react version'],
            'tail -f' => ['tail -f storage/app.log'],
            'jq' => ['jq .name composer.json'],
            'a newline list of reads' => ["ls\npwd"],
            'sed printing a range' => ['sed -n 1,5p f'],
            'an inline awk program' => ["awk '{print}' f"],
            'a read-only loop' => ['for f in src/*.php; do wc -l "$f"; done'],
        ];
    }

    #[DataProvider('readOnlyLines')]
    public function testAReadOnlyLineRunsWithoutAsking(string $command): void
    {
        self::assertSame(PermissionDecision::Allow, $this->decide($this->gate(), $command), $command);
        self::assertSame(PermissionDecision::Allow, $this->decide($this->gate(PermissionMode::AcceptEdits), $command), $command);
    }

    /** @return array<string, array{string}> */
    public static function notReadOnly(): array
    {
        return [
            'piped into a shell' => ['ls | sh'],
            'cat into bash' => ['cat x | bash'],
            'find -exec' => ['find . -exec rm {} +'],
            'find -delete' => ['find . -delete'],
            'find -fprint' => ['find . -fprint out.txt'],
            'git branch -D' => ['git branch -D x'],
            'git branch create' => ['git branch topic'],
            'git commit' => ['git status && git commit -am wip'],
            'git -C elsewhere' => ['git -C /etc status'],
            'sort -o' => ['sort -o out f'],
            'uniq writes its second operand' => ['uniq in out'],
            'echo into a file' => ['echo x > f'],
            'append into a file' => ['ls >> f'],
            'tee' => ['ls | tee f'],
            'a command substitution' => ['cat $(whoami)'],
            'a backtick' => ['ls `x`'],
            'process substitution' => ['diff <(ls) <(ls sub)'],
            'a ${…} expansion' => ['echo ${x:=y}'],
            'env running a command' => ['env rm -rf x'],
            'printenv with a name' => ['printenv HOME'],
            'a protected file' => ['grep x .env'],
            'a key file' => ['cat deploy.pem'],
            'cd out of the project' => ['cd /etc && ls'],
            'cd above the project' => ['cd .. && ls'],
            'cd home' => ['cd && ls'],
            'cd -' => ['cd - && ls'],
            'a relative cd after a cd' => ['cd sub && cd .. && ls'],
            '; with a non-read-only part' => ['ls; rm x'],
            'a newline with a non-read-only part' => ["ls\nrm x"],
            'sed -i' => ['sed -i s/a/b/ f'],
            'awk running a command' => ["awk '{system(\"rm \" \$1)}' f"],
            'xargs rm' => ['ls | xargs rm'],
            'xargs alone' => ['xargs rm'],
            'php running a script' => ['php artisan migrate'],
            'php -r' => ['php -l a.php -r "x"'],
            'composer install' => ['composer install'],
            'npm test' => ['npm test'],
            'rg --pre' => ['rg foo --pre ./x'],
            'a classifier finding' => ['env | grep SECRET'],
            'a background job' => ['ls &'],
            'a glob command name' => ['l? -la'],
            // ISS-010: the environment dump and every machine-anchored read.
            'env and printenv bare' => ['env | sort && printenv'],
            'an absolute read outside the project' => ['cat /etc/hostname'],
            'a home credential store' => ['cat ~/.config/gh/hosts.yml'],
            'a read of the whole home tree' => ['grep -r password ~/'],
            'a dollar-HOME spelling' => ['cat $HOME/.pypirc'],
            'a parent traversal operand' => ['cat ../../etc/passwd'],
            'an absolute path under a different project' => ['head -5 {root2}/README.md'],
            'a machine path as a data file' => ["awk -F: '\$3 > 1000 {print \$1}' /etc/passwd"],
            'a home path as a data file' => ["awk '{print \$1}' ~/.ssh/known_hosts"],
            'an absolute command path' => ['/bin/ls'],
            'an assignment in front' => ['FOO=1 ls'],
            'a here-doc' => ["cat <<EOF\nx\nEOF"],
            // SEC-1: the parent's environment lives at /proc/<pid>/environ —
            // same-uid readable, and the child-env scrub does not reach it.
            // The redirection forms below were SILENTLY AUTO-ALLOWED before
            // the word-level refusal: `< file` is an inert redirection and
            // its target never entered the argument checks.
            'the parent environment, spelled as an operand' => ['cat /proc/12345/environ'],
            'the parent environment, spelled as an input redirection' => ['cat < /proc/12345/environ'],
            'the parent environment through tr' => ['tr \\0 \\n < /proc/1/environ'],
            'the parent environment through wc' => ['wc -c < /proc/self/environ'],
            'the parent environment through sort' => ['sort < /proc/1/environ'],
            'the parent environment with a hop' => ['head -200 /proc/1/../self/environ'],
            'the parent environment with doubled slashes' => ['cat /proc//12345//environ'],
            'the parent environment via brace expansion' => ['cat /proc/{1,2}/environ'],
            // SEC-5: --ext-diff (and any unambiguous prefix of it) runs the
            // repo's diff.external driver — a program, not a read.
            'git log with an external diff driver' => ['git log --ext-diff'],
            'git log abbreviated --ext-d' => ['git log --ext-d'],
            'a function named like a command' => ['ls() (ls|ls); ls'],
            'a function definition with a space before it' => ['ls () ( pwd ); ls'],
        ];
    }

    /**
     * One flag, spelled in every quoting bash decodes and a reader may not.
     *
     * @return array<string, array{string}>
     */
    public static function hiddenOptions(): array
    {
        return [
            'find -delete behind \\u' => ["find . \$'\\u002ddelete'"],
            'find -delete behind \\U' => ["find . \$'\\U0000002ddelete'"],
            'find -exec behind \\u' => ["find src \$'\\u002dexec' rm -r '{}' ';'"],
            'find -delete behind octal' => ["find . \$'\\055delete'"],
            'find -delete behind hex' => ["find . \$'\\x2ddelete'"],
            'find -delete cut by a NUL' => ["find . \$'-delete\\0x'"],
            'find -delete cut by a hex NUL' => ["find . \$'-delete\\x00x'"],
            'find -delete cut by a wrapped octal NUL' => ["find . \$'-delete\\400x'"],
            'find -delete in a translated string' => ['find . $"-delete"'],
            'git diff --output behind \\u' => ["git diff \$'\\u002d\\u002doutput=src/x.php'"],
            'sort -o behind \\u' => ["sort \$'\\u002do' src/x.php y"],
            'php -r behind \\u' => ["php -l \$'\\u002dr' 'x'"],
            'rg --pre behind \\u' => ["rg \$'\\u002d\\u002dpre=./x' foo"],
            'a loop value behind \\u' => ["for f in \$'\\u002ddelete'; do find . \$f; done"],
            'a loop value behind \\u, quoted' => ["for f in \$'\\u002ddelete'; do find . \"\$f\"; done"],
            'a control escape' => ["cat \$'\\cx'"],
            'a carriage return' => ["ls\r"],
            'a raw NUL byte' => ["ls \0"],
        ];
    }

    #[DataProvider('hiddenOptions')]
    public function testAnOptionHiddenByQuotingIsNeverRunUnasked(string $command): void
    {
        self::assertFalse(ReadOnlyCommands::autoAllows($command, $this->root), $command);
        self::assertFalse(ReadOnlyCommands::planAllows($command), $command);
        self::assertSame(PermissionDecision::Ask, $this->decide($this->gate(), $command), $command);
    }

    /**
     * Reads the line does not confine to the project. `plan` lets them run: it
     * withholds writes, not visibility.
     *
     * @return array<string, array{string}>
     */
    public static function readsBeyondTheProject(): array
    {
        $lines = [
            // A file the shell opens.
            'cat < /etc/passwd', 'cat < ~/x', 'cat < ../../x', 'cat < $HOME/x', 'cat < "$OLDPWD/x"', 'wc -l < ~root/x',
            'while read -r l; do echo "$l"; done < /etc/passwd', 'for f in a; do cat < /etc/passwd; done',
            'for f in /etc/pass*; do cat < "$f"; done', 'cd sub && while read -r l; do echo "$l"; done < ../x',
            // The pattern is not the first operand.
            'grep -e. /etc/passwd', 'grep -e . /etc/passwd', 'grep --regexp=. /etc/passwd', 'grep -ie. /etc/passwd',
            'sed -ep /etc/passwd', 'sed -n -e p /etc/passwd', 'sed --expression=p /etc/passwd',
            'rg -e. /etc/shadow', 'rg --regexp . /etc/shadow', 'rg --files /etc', 'ag foo /etc',
            // A file of patterns, a file an option carries.
            'grep -f /etc/passwd x', 'grep -f/etc/passwd x', 'grep -nf/etc/passwd x', 'grep --file /etc/passwd x',
            'grep --exclude-from /etc/passwd -r x .', 'rg --ignore-file /etc/x foo', 'grep --no-such-option x f',
            // Words bash makes out of one.
            'cat ~root/x', 'ls ~+', 'cat {/etc/passwd,/etc/hosts}', 'cat {,x}/etc/passwd', 'cat {.,x}./y', 'cat {a,{b,/etc/x}}',
            'grep -n {-f,x}/etc/passwd', 'cat $OLDPWD/x', 'cat "$OLDPWD"', 'cat $HOME*/.bash_history', 'cat $1', 'ls .*/x', 'cat .?/x',
            'cat {x},/etc/passwd}', 'cat {x\\},/etc/passwd}', "cat {x'}',/etc/passwd}", 'head {a},../x}', 'ls {x}{a,/etc}',
            'for f in {a},/etc/hostname}; do cat "$f"; done', 'for f in *; do cat {"$f",x}; done',
            // git, where it reads files and not its repository.
            'git diff --no-index ~root/.bash_history a.txt', 'git diff ~root/x a.txt', 'git diff --no-index -- a.txt ~-/x', 'git grep --no-index x -- ~root/x',
            'for f in /etc/*; do git --no-pager diff --no-index -- a.txt "$f"; done', 'for f in /etc/*; do git -P diff -- a.txt "$f"; done',
            'while read -r f; do git --no-pager diff --no-index -- a.txt "$f"; done < list', 'for f in /etc/*; do git grep --no-index x -- "$f"; done',
            // Scripts that name files, or read the environment.
            "sed -n 'r /etc/passwd' x", "sed 'R ../x' f", "sed 'r \\x2fetc/passwd' f", "sed 'r x;r /etc/passwd' f", "sed -e 'r x' -e 'r ~/y' f",
            'awk \'BEGIN{ARGV[1]="/etc/passwd";ARGC=2}{print}\' x', 'awk \'BEGIN{SYMTAB["AR" "GV"][1]="x"}{print}\' x',
            "awk 'BEGIN{for (k in ENVIRON) print ENVIRON[k]}' x", "jq -n env", "jq -n '\$ENV'", "jq -n '[env]'",
            "jq 'import \"x\" as \$x; .' f", 'jq -L /etc . f', 'jq --slurpfile a /etc/passwd . f', 'jq --rawfile a ~/x . f',
            'jq -f prog.jq f', 'jq . /etc/passwd',
            // Loop values.
            'for f in /etc/pass*; do cat "$f"; done', 'for f in /etc/pass*; do sed -n 1p "$f"; done',
            'for f in "x /etc/passwd"; do cat $f; done', 'for f in ~root/*; do cat "$f"; done',
            'for d in *; do cat "/$d"; done', 'for d in *; do cat ".$d/x"; done', 'for d in *; do cat "$d./x"; done',
            'for a in *; do for b in *; do cat "$a$b"; done; done',
            'echo /etc/passwd | while read -r f; do cat "$f"; done', 'printf "\\\\057etc" | sort | while read -r f; do ls "$f"; done',
            'ls | sed s,^,/etc/, | while read -r f; do cat "$f"; done', "find . -printf '\\\\057etc' | while read -r f; do cat \"\$f\"; done",
            'while read -r f; do cat "$f"; done <<< /etc/passwd', 'echo /etc | while read -r d; do find "$d/x"; done',
            'for f in a; do echo /etc/passwd; done | while read -r f; do cat "$f"; done',
            'find /etc -name x', 'find . -newer /etc/passwd', 'tree /etc', 'sort /etc/passwd', 'uniq ~/x', 'file /etc/passwd',
        ];

        return array_combine($lines, array_map(static fn (string $line): array => [$line], $lines));
    }

    #[DataProvider('readsBeyondTheProject')]
    public function testAReadThatMayLeaveTheProjectAsks(string $command): void
    {
        self::assertFalse(ReadOnlyCommands::autoAllows($command, $this->root), $command);
        self::assertSame(PermissionDecision::Ask, $this->decide($this->gate(), $command), $command);
    }

    /**
     * Options that write, run a program or reach another host, and any the
     * lists do not know.
     *
     * @return array<string, array{string}>
     */
    public static function optionsNotOnTheLists(): array
    {
        $lines = [
            'npm view git+https://h/r --git=./x.sh', 'npm view git+https://h/r', 'npm view user/repo', 'npm view ./dir', 'npm view x@./dir',
            'npm view x@user/repo', 'npm view x.tgz', 'npm view x@npm:y', 'npm view https://evil.example/x.tgz',
            'npm view x --@a:registry=http://evil.example', 'npm view x --registry=http://evil.example', 'npm view x --reg http://evil.example',
            'npm view x --userconfig=./npmrc', 'npm ls --script-shell=./x', 'npm ls --prefix /etc',
            'composer show -d /tmp/x', 'composer show --working-dir=/tmp/x', 'composer show --all x', 'composer show --latest',
            'composer validate https://evil.example/composer.json',
            'git remote show https://evil.example/x', 'git remote show ext::sh', 'git remote show ../x', 'git remote get-url --add x y',
            'git log --output=f', 'git log --out=f', 'git log --ext-diff', 'git log --show-signature', 'git log --format=%G?', 'git show --textconv x',
            "git branch --format='%(signature)'",
            'git cat-file --filters HEAD:x', 'git grep -O./x foo', 'git grep -nO foo', 'git diff -Oorder', 'git config --file=/etc/x --list',
            'git config --blob=x --get y', 'git config --get a --ad b c', 'git log --no-such-option',
            'sort -o out f', 'sort -uo out f', 'sort --out=x f', 'sort --compress-program=./x f', 'sort -T /tmp f', 'sort --files0-from=x',
            'tree -o out', 'tree -Lo 2 out', 'tree -R -H x', 'tree --fromfile x', 'file -C -m x', 'file -z x', 'file -f x', 'file -p x',
            'rg --pre ./x foo', 'rg --pre=./x foo', 'rg --hostname-bin ./x foo', 'rg -z foo', 'rg --search-zip foo', 'ag --pager ./x foo',
            'find . -fprint0 x', 'find . -fls x', 'find . -okdir x', 'find . -files0-from x', 'find . -no-such-test', 'uniq in out', 'uniq -f 1 in out',
        ];

        return array_combine($lines, array_map(static fn (string $line): array => [$line], $lines));
    }

    #[DataProvider('optionsNotOnTheLists')]
    public function testAnOptionThatIsNotOnTheListsIsNotReadOnly(string $command): void
    {
        self::assertFalse(ReadOnlyCommands::planAllows($command), $command);
        self::assertSame(PermissionDecision::Ask, $this->decide($this->gate(), $command), $command);
    }

    /**
     * The everyday lines the rules above must not catch.
     *
     * @return array<string, array{string}>
     */
    public static function everydayReads(): array
    {
        $lines = [
            'cat < sub/x', 'wc -l < README.md', 'cat x < /dev/null', 'grep x f /dev/null', 'while read -r l; do echo "$l"; done < sub/list',
            'grep -e foo -e bar src', 'grep -rnE "foo$|bar" src tests', 'grep -A3 -B2 foo f', 'grep -rl --include="*.php" --exclude-dir=vendor foo .',
            'grep -c "" f', 'grep "/etc/passwd" src/x.php', 'grep -rn "a{2}" {src,tests}', 'rg -n --hidden -g "*.php" foo src', 'rg --files src',
            'rg -tphp -A5 "/api/v1" src', 'ag -l foo src',
            'cat src/*.php', 'ls *.{js,ts}', 'cat {src,tests}/x.php', 'ls file{1..3}.txt', 'ls -d */', 'head -5 {root}/sub/*',
            "sed -n '/^r /p' f", "sed '/x/r sub/other.txt' f", "sed 'R other.txt' f", "sed -e 's/a/b/' -e p f", "awk -F/ '{print \$2}' f", "awk '/ARG/ {print}' f",
            'jq -r .name f', "jq '.environment | keys' f", "jq --arg a b '{(\$a): .c}' f", 'jq -s . a b', 'cut -d/ -f1 f', 'cut -d: -f1 f',
            'find . -not -path "*/.*" -type f', 'find src tests -name "*.php" -newer composer.json -size -100k', 'find . -maxdepth 2 -type d -printf "%p\\n"',
            'find . \\( -name a -o -name b \\) -prune -o -print', 'sort -t/ -k2,2n f', 'sort -rnu f', 'uniq -c f', 'uniq -f 1 f', 'tree -L 2 -I vendor', 'tree -aL 2 src',
            'file -b --mime-type f', 'rg foo | sort -u | head -20',
            'git log -p -5 --format="%h %s" -- src', 'git log --author=x --since="2 days ago" --graph', 'git diff --stat --cached HEAD~2 -- src',
            'git show HEAD:src/x.php', 'git blame -L 5,10 src/x.php', 'git grep -n foo -- src', 'git rev-parse --abbrev-ref HEAD', 'git status -sb',
            'git ls-files -o --exclude-standard', 'git rev-list --count HEAD', 'git log -S/foo --oneline', 'git config --global --get user.name',
            'git remote show origin', 'git remote show -n other', 'git remote get-url origin', 'git describe --tags --always', 'git status --porcelain',
            'npm view react versions --json', 'npm view @scope/pkg@^1.2 dist.tarball', 'npm ls --depth=0', 'npm ls react', 'composer show -i sugarcraft/sugar-core', 'composer show --direct',
            'for f in src/*.php; do grep -c foo "$f"; done', 'for d in sub; do ls "$d"/*.php; done', 'for f in *.md; do head -1 "sub/$f.bak"; done',
            'grep -rl x src | sort | while read -r f; do wc -l "$f"; done', 'git ls-files | while read -r f; do head -1 "$f"; done',
            'echo start; grep -rl x src | while read -r f; do cat "$f"; done', 'printf "a b" | while read -r a b; do echo "$b"; done',
            'git log --format=%H | while read -r h; do git show --stat "HEAD:$h"; done', 'echo foo | while read -r w; do grep -rn "$w" src; done',
        ];

        return array_combine($lines, array_map(static fn (string $line): array => [$line], $lines));
    }

    #[DataProvider('everydayReads')]
    public function testAnEverydayReadStillRunsWithoutAsking(string $command): void
    {
        mkdir($this->root . '/.git');
        file_put_contents($this->root . '/.git/config', "[core]\n\tbare = false\n[remote \"origin\"]\n\turl = https://example.com/x.git\n");

        self::assertSame(PermissionDecision::Allow, $this->decide($this->gate(), $command), $command);
    }

    public function testGitRemoteShowConnectsOnlyToAConfiguredRemote(): void
    {
        self::assertFalse(ReadOnlyCommands::autoAllows('git remote show origin', $this->root), 'no repository, no remote');
        mkdir($this->root . '/.git');
        file_put_contents($this->root . '/.git/config', "[remote \"origin\"]\n\turl = https://example.com/x.git\n");

        self::assertTrue(ReadOnlyCommands::autoAllows('git remote show origin', $this->root));
        self::assertTrue(ReadOnlyCommands::autoAllows('git --no-pager remote -v show origin', $this->root . '/sub'), 'the repository above the project counts');
        self::assertFalse(ReadOnlyCommands::autoAllows('git remote show elsewhere', $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows('git remote show origin', null));
    }

    public function testPlanStillReadsAnywhere(): void
    {
        foreach (['cat < /etc/passwd', 'grep -e. /etc/passwd', 'cat ~root/x', "sed 'r /etc/passwd' x", 'find /etc -name x', 'for f in /etc/pass*; do cat "$f"; done'] as $command) {
            self::assertTrue(ReadOnlyCommands::planAllows($command), $command);
        }
    }

    #[DataProvider('notReadOnly')]
    public function testAnythingElseStillAsks(string $command): void
    {
        self::assertSame(PermissionDecision::Ask, $this->decide($this->gate(), $command), $command);
    }

    public function testWithoutAProjectRootNoCdQualifies(): void
    {
        $gate = $this->gate();
        self::assertSame(PermissionDecision::Allow, $gate->evaluate(new ToolCall('Bash', ['command' => 'ls'])));
        self::assertSame(PermissionDecision::Ask, $gate->evaluate(new ToolCall('Bash', ['command' => 'cd sub && ls'])));
    }

    public function testAConfiguredDenyRuleStillWins(): void
    {
        $gate = (new PermissionGate(PermissionMode::Default, [
            new PermissionRule('Bash(git log *)', PermissionAction::Deny),
            new PermissionRule('Bash(cat *)', PermissionAction::Ask),
        ]))->withReadOnlyAutoAllow(true);

        self::assertSame(PermissionDecision::Deny, $this->decide($gate, 'git status && git log -3'));
        self::assertSame(PermissionDecision::Ask, $this->decide($gate, 'cat README.md'));
        self::assertSame(PermissionDecision::Allow, $this->decide($gate, 'ls'));
    }

    public function testTheProtectFilesHookStillRefusesARead(): void
    {
        self::assertTrue(ProtectFilesHook::namesProtectedFile('grep x .env'));
        self::assertFalse(ProtectFilesHook::namesProtectedFile('grep x .env.example'));

        $manager = new HookManager(new HookRegistry());
        $manager->registerBuiltIns();
        $manager->register(new PermissionGateHook($this->gate()));

        $denied = $manager->preToolUse($this->context(['command' => 'grep API_KEY .env']));
        self::assertTrue($denied->isDenied(), 'protect-files refuses a read of .env whatever the gate would say');

        $allowed = $manager->preToolUse($this->context(['command' => 'grep -rn foo src | head']));
        self::assertTrue($allowed->isAllowed(), 'an ordinary read-only line runs through the whole chain unasked');
    }

    public function testSwitchedOffEveryShellLineAsksAgain(): void
    {
        $gate = (new PermissionGate(PermissionMode::Default))->withReadOnlyAutoAllow(false);
        self::assertSame(PermissionDecision::Ask, $this->decide($gate, 'ls -la'));

        SessionSettings::apply([ReadOnlyCommands::SETTING => false]);
        self::assertFalse(ReadOnlyCommands::autoAllowEnabled());
        self::assertSame(PermissionDecision::Ask, $this->decide(new PermissionGate(PermissionMode::Default), 'ls -la'), 'the gate reads the setting on use');
        SessionSettings::reset();
        self::assertTrue(ReadOnlyCommands::autoAllowEnabled(), 'on by default');
    }

    public function testTheAutoAllowReadsOnlyInsideTheProject(): void
    {
        // ISS-010: direct helper pins. In-project paths ride the auto-run;
        // anything anchored at $HOME, off the root, or escaping with `..`
        // asks. An unjudgeable root fails closed the same way.
        self::assertTrue(ReadOnlyCommands::autoAllows('cat ' . $this->root . '/sub/a.txt', $this->root));
        self::assertTrue(ReadOnlyCommands::autoAllows('head -3 ./sub/../notes.md', $this->root), 'a ./ walk that lands inside stays');
        self::assertTrue(ReadOnlyCommands::autoAllows('wc -l sub/notes.md', $this->root));
        if (\DIRECTORY_SEPARATOR === '/') {
            self::assertTrue(ReadOnlyCommands::autoAllows('ls -d ' . $this->root . '/*', $this->root), 'a glob under the root is not an anchored literal read of elsewhere');
        } else {
            // A drive-anchored operand is judged by WindowsPath, whose names
            // admit no `*`: the glob is unjudgeable there and asks, fail-closed.
            self::assertFalse(ReadOnlyCommands::autoAllows('ls -d ' . $this->root . '/*', $this->root), 'a drive-anchored glob is not judged on Windows');
        }
        self::assertFalse(ReadOnlyCommands::autoAllows('cat /etc/hostname', $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows('cat ' . $this->base . '/elsewhere/README.md', $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows('cat ~/.pgpass', $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows('cat ~/x.txt', $this->root), 'home is home, dot-file or not');
        self::assertFalse(ReadOnlyCommands::autoAllows('cat sub/../../etc/passwd', $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows('cat /etc/hostname', null), 'no root: anchored operands fail closed');
        self::assertFalse(ReadOnlyCommands::autoAllows('cd ' . $this->root . '/sub && cat ../notes.md', $this->root), 'mid-chain .. is unjudgeable against an untracked cwd');
        self::assertFalse(ReadOnlyCommands::autoAllows('env', $this->root), 'the environment is a credential dump');
        self::assertFalse(ReadOnlyCommands::autoAllows('printenv', $this->root));
    }

    public function testAnOptionCarriedPathFacesTheSameJailAsADetachedOne(): void
    {
        // S-O11: `--opt=/abs` and `-f/abs` attach the path to the option word,
        // which the operand scan used to skip wholesale.
        $r = $this->root;
        // Outside: refused in every spelling, where the detached form refuses.
        self::assertFalse(ReadOnlyCommands::autoAllows('date -f /etc/passwd', $r), 'detached baseline');
        foreach ([
            'date --file=/etc/passwd',
            'date -f/etc/passwd',
            'date --date=/etc/passwd',
            'date -r/etc/shadow',
            'date --reference=~/.ssh/id_rsa',
            'date -f$HOME/.netrc',
            'date --file=../../etc/passwd',
            'grep --exclude-from=/etc/shadow x f',
            'sort --files0-from=/etc/x',
            'sort --fil=names',
            'wc --files0-from=names.txt',
            'wc --files0-from=' . $r . '/names.txt',
            'du --files0-from=-',
            'cat --foo=/etc/hostname f',
        ] as $command) {
            self::assertFalse(ReadOnlyCommands::autoAllows($command, $r), $command);
        }
        self::assertFalse(ReadOnlyCommands::autoAllows('date --file=/etc/passwd', null), 'no root fails closed');
        // Inside, and non-path option values: unchanged.
        foreach ([
            'date --file=' . $r . '/sub/dates.txt',
            'date -f' . $r . '/sub/dates.txt',
            'date --file=sub/dates.txt',
            'date --date=yesterday +%F',
            'grep --color=auto -n5 x f',
            'grep --include=*.php -r x sub',
            'sort -k2 -t, f',
            'wc -l sub/notes.md',
        ] as $command) {
            self::assertTrue(ReadOnlyCommands::autoAllows($command, $r), $command);
        }
    }

    public function testPlanKeepsItsOwnReadOnlyJudgement(): void
    {
        $plan = new PermissionGate(PermissionMode::Plan);
        self::assertSame(PermissionDecision::Allow, $this->decide($plan, 'cd /etc && ls'), 'plan withholds writes, not visibility');
        self::assertSame(PermissionDecision::Allow, $this->decide($plan, 'cat /etc/hostname'), 'ISS-010: the operand scope is the auto-allow\u{2019}s, not plan\u{2019}s');
        self::assertSame(PermissionDecision::Allow, $this->decide($plan, 'env | sort && printenv'), 'plan still lets the env dump through');
        self::assertSame(PermissionDecision::Allow, $this->decide($plan, 'git log -3 | head'));
        self::assertSame(PermissionDecision::Deny, $this->decide($plan, 'ls | sh'));
        self::assertSame(PermissionDecision::Deny, $this->decide($plan, 'echo x > f'));
    }

    public function testDontAskAndAutoAreUnchanged(): void
    {
        self::assertSame(PermissionDecision::Deny, $this->decide(new PermissionGate(PermissionMode::DontAsk), 'ls'));
        self::assertSame(PermissionDecision::Allow, $this->decide(new PermissionGate(PermissionMode::Auto, [], new \SugarCraft\Code\Permissions\SafetyClassifier()), 'ls | head'));
    }

    /**
     * SEC-1: `/proc/<pid>/environ` is the PARENT's environment — same-uid
     * readable, holding the live provider keys, beyond the reach of the
     * child-env scrub. The read-only judgement refuses it in EVERY shape
     * (operand, input redirection, `..` hop, doubled slashes, brace), so no
     * mode that asks-first can run it quietly: `default` and `accept-edits`
     * ask, `plan` and `dont-ask` deny, `auto` puts it in the always-ask
     * security class, and under `bypass-permissions` the user's own `Deny`
     * rule still binds (bypass is allow-ALL by design — the floor it keeps
     * is rules, and this pins that floor holds).
     */
    public function testTheParentProcessEnvironmentIsNeverAReadOnlyRead(): void
    {
        $forms = [
            'cat /proc/12345/environ',
            'cat < /proc/12345/environ',
            'tr \0 \n < /proc/1/environ',
            'wc -c < /proc/self/environ',
            'sort < /proc/1/environ',
            'head -200 /proc/1/../self/environ',
            'cat /proc//12345//environ',
        ];

        foreach ($forms as $command) {
            self::assertFalse(ReadOnlyCommands::autoAllows($command, $this->root), $command);
            self::assertFalse(ReadOnlyCommands::planAllows($command), $command);
            self::assertSame(PermissionDecision::Deny, $this->decide($this->gate(PermissionMode::Plan), $command), $command);
            self::assertSame(PermissionDecision::Deny, $this->decide($this->gate(PermissionMode::DontAsk), $command), $command);
            self::assertSame(PermissionDecision::Ask, $this->decide($this->gate(PermissionMode::Auto), $command), $command);
        }

        self::assertSame(
            PermissionDecision::Deny,
            $this->decide($this->gate(PermissionMode::BypassPermissions, [
                new PermissionRule('Bash(cat /proc/*)', PermissionAction::Deny),
            ]), 'cat /proc/12345/environ'),
            'a configured Deny binds under bypass exactly as it does everywhere else',
        );
    }

    public function testTheSettingIsUserTierAndAProjectMayOnlySwitchItOff(): void
    {
        $definition = SettingsSchema::byKey(ReadOnlyCommands::SETTING);
        self::assertNotNull($definition);
        self::assertTrue($definition->default);
        self::assertSame(RiskClass::Narrowing, $definition->riskClass);

        $home = $this->base . '/home';
        mkdir($home . '/.candy-code', 0o700, true);
        mkdir($this->root . '/' . LayeredSettings::dir(), 0o700, true);
        $this->useHomeSandbox($home);
        file_put_contents($home . '/.candy-code/config.json', (string) json_encode([
            LayeredSettings::PROJECT_SETTINGS_TRUST_KEY => [$this->root],
        ]));
        chmod($home . '/.candy-code/config.json', 0o600);
        Bootstrap::useProjectRootForSettings($this->root);

        $user = static function (array $data) use ($home): void {
            $path = $home . '/.candy-code/' . LayeredSettings::USER_FILE;
            file_put_contents($path, (string) json_encode($data));
            chmod($path, 0o600);
            UiSettings::forget();
        };
        $project = function (array $data): void {
            file_put_contents($this->root . '/' . LayeredSettings::SHARED_PATH, (string) json_encode($data));
            UiSettings::forget();
        };

        self::assertTrue(ReadOnlyCommands::autoAllowEnabled(), 'default on');

        $project([ReadOnlyCommands::SETTING => false]);
        self::assertFalse(ReadOnlyCommands::autoAllowEnabled(), 'a trusted project may switch it off');

        $user([ReadOnlyCommands::SETTING => false]);
        $project([ReadOnlyCommands::SETTING => true]);
        self::assertFalse(ReadOnlyCommands::autoAllowEnabled(), 'and may not switch it back on over the user');

        $user([ReadOnlyCommands::SETTING => true]);
        self::assertTrue(ReadOnlyCommands::autoAllowEnabled());
    }

    /** @param array<string, mixed> $args */
    private function context(array $args): HookContext
    {
        return new HookContext(
            sessionId: 'test-session',
            toolName: 'Bash',
            toolArgs: $args,
            toolInput: json_encode($args) ?: '{}',
            toolOutput: '',
            model: 'test-model',
            provider: 'test-provider',
            projectRoot: $this->root,
        );
    }

    private function removeTree(string $dir): void
    {
        if ($dir === '' || !is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    /**
     * Windows audit S7: drive-letter, UNC and backslash spellings used to
     * read as relative names, so `cat C:\Windows\win.ini` and
     * `cat ..\..\secret` rode the auto-allow out of the project. On every
     * host they now ask: on Windows they are judged against the root, and a
     * POSIX root never contains a drive-anchored path.
     */
    public function testWindowsSpellingsNeverReadOutOfTheProject(): void
    {
        if (\DIRECTORY_SEPARATOR !== '\\') {
            // Off Windows a backslash is a name character or a delimiter, never
            // a separator: the Windows arm must not take these lines over.
            self::assertTrue(ReadOnlyCommands::autoAllows("cut -d'\\' -f1 sub/notes.md", $this->root));
            self::assertTrue(ReadOnlyCommands::autoAllows("cat 'sub\\notes.md'", $this->root));

            return;
        }
        self::assertFalse(ReadOnlyCommands::autoAllows("cat 'C:\\Windows\\win.ini'", $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows('cat C:/Windows/win.ini', $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows("cat '\\\\server\\share\\x'", $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows("cat '..\\..\\secret.txt'", $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows("cat 'sub\\..\\..\\secret.txt'", $this->root));
        self::assertTrue(ReadOnlyCommands::autoAllows("cat 'sub\\notes.md'", $this->root), 'a contained backslash path is still in the project');
        // An unanchored backslash path is not relative when it starts at `/`,
        // `~` or `$HOME`: Git Bash opens the backslash as a separator.
        self::assertFalse(ReadOnlyCommands::autoAllows("cat '/c/Users/someone\\.ssh\\id_rsa'", $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows("cat '/etc\\passwd'", $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows("cat ~\\.ssh\\id_rsa", $this->root));
        self::assertFalse(ReadOnlyCommands::autoAllows("date '--file=/c/Users/someone\\.ssh\\id_rsa'", $this->root));
        self::assertTrue(ReadOnlyCommands::autoAllows("cut -d'\\' -f1 sub/notes.md", $this->root), 'a lone backslash is a delimiter');
    }

    /**
     * readsOnly() is the hook's own question — the strict grammar minus the
     * protected-path veto it exists to answer. Writes, chains, substitutions
     * and empty strings stay outside it exactly as they do outside autoAllows().
     */
    public function testThePolicyReadsOnlyClassifierSkipsOnlyTheProtectedPathVeto(): void
    {
        self::assertTrue(
            ReadOnlyCommands::readsOnly('cat .candy-code/agents/x.md', $this->root),
            'a cat of a policy path is read-only for the guard',
        );
        self::assertFalse(ReadOnlyCommands::readsOnly('', $this->root), 'an empty command reads nothing');
        self::assertFalse(
            ReadOnlyCommands::readsOnly('echo hi > .candy-code/agents/x.md', $this->root),
            'a write-shaped line is never read-only',
        );
        self::assertFalse(
            ReadOnlyCommands::readsOnly('cat $(echo .candy-code/skills/a.md)', $this->root),
            'a substitution is not a readable path',
        );
        self::assertFalse(
            ReadOnlyCommands::readsOnly('cat notes.md; rm -rf build', $this->root),
            'a chain carries its second stage',
        );
    }
}
