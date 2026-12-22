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
