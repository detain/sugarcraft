<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Hooks;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Hooks\BuiltIn\BashEscapeDenyHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookEvent;

/**
 * @see BashEscapeDenyHook
 */
final class BashEscapeDenyHookTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        // Spelled with `/` because the root is pasted into shell lines unquoted, and a
        // shell eats a bare backslash: a Windows temp dir (`C:\Users\...`) would reach
        // the hook as `C:Users...`. `C:/Users/...` is how a Git Bash user types it, and
        // on a POSIX host the replacement is the identity.
        $this->root = strtr(sys_get_temp_dir(), '\\', '/') . '/bash_escape_deny_' . uniqid('', true);
        mkdir($this->root, 0700, true);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->root)) {
            rmdir($this->root);
        }
    }

    // =========================================================================
    // Basic Interface Tests
    // =========================================================================

    public function testName(): void
    {
        $this->assertSame('bash-escape-deny', (new BashEscapeDenyHook($this->root))->name());
    }

    public function testEvent(): void
    {
        $this->assertSame(HookEvent::PreToolUse, (new BashEscapeDenyHook($this->root))->event());
    }

    public function testMatcher(): void
    {
        // ISS-002: derived from the shell-subject roster — PtyRun drives the
        // same /bin/sh -c and its typed steps can spell the same escapes.
        $matcher = (new BashEscapeDenyHook($this->root))->matcher();
        $this->assertSame('^(?:' . implode('|', \SugarCraft\Code\Permissions\ShellSubjectTools::NAMES) . ')$', $matcher);
        foreach (\SugarCraft\Code\Permissions\ShellSubjectTools::NAMES as $tool) {
            $this->assertSame(1, preg_match('/' . $matcher . '/i', $tool), 'matcher must arm for ' . $tool);
        }
    }

    public function testATypedStepEscapingTheWorktreeDeniesLikeABashCommand(): void
    {
        $outside = \dirname($this->root) . '/outside-target-' . bin2hex(random_bytes(4));
        $hook = new BashEscapeDenyHook($this->root);
        $args = ['command' => 'sh', 'steps' => [['send' => 'echo written > ' . $outside] ] ];

        $deny = $hook->execute(new HookContext(
            sessionId: 'test-session',
            toolName: 'PtyRun',
            toolArgs: $args,
            toolInput: json_encode($args),
            toolOutput: '',
            model: 'test-model',
            provider: 'test-provider',
            projectRoot: $this->root,
        ));
        $this->assertFalse($deny->isAllowed(), 'a step redirect outside the jail must deny as the same Bash line would');
        $this->assertStringContainsString($outside, $deny->message);

        $inside = new HookContext(
            sessionId: 'test-session',
            toolName: 'PtyRun',
            toolArgs: ['command' => 'sh', 'steps' => [['send' => 'echo written > ./inside'] ] ],
            toolInput: '',
            toolOutput: '',
            model: 'test-model',
            provider: 'test-provider',
            projectRoot: $this->root,
        );
        $this->assertTrue($hook->execute($inside)->isAllowed(), 'steps inside the root stay through');
    }

    // =========================================================================
    // Escaping-path Denial Tests
    // =========================================================================

    public function testDeniesAbsolutePathOutsideRoot(): void
    {
        $hook = new BashEscapeDenyHook($this->root);

        $result = $hook->execute($this->context('cat /etc/passwd'));

        $this->assertTrue($result->isDenied());
        $this->assertStringContainsString('/etc/passwd', $result->message);
    }

    public function testDeniesRelativeDotDotEscape(): void
    {
        $hook = new BashEscapeDenyHook($this->root);

        $result = $hook->execute($this->context('cat ../../etc/passwd'));

        $this->assertTrue($result->isDenied());
    }

    public function testDeniesRedirectionOutsideRoot(): void
    {
        $hook = new BashEscapeDenyHook($this->root);

        $result = $hook->execute($this->context('echo pwned > /etc/cron.d/x'));

        $this->assertTrue($result->isDenied());
    }

    // =========================================================================
    // In-jail Allow Tests
    // =========================================================================

    public function testAllowsRelativeInJailPath(): void
    {
        $hook = new BashEscapeDenyHook($this->root);

        $result = $hook->execute($this->context('cat notes.txt'));

        $this->assertTrue($result->isAllowed());
    }

    public function testAllowsAbsoluteInJailPath(): void
    {
        $hook = new BashEscapeDenyHook($this->root);

        $result = $hook->execute($this->context('cat ' . $this->root . '/notes.txt'));

        $this->assertTrue($result->isAllowed());
    }

    public function testAllowsCommandWithNoPaths(): void
    {
        $hook = new BashEscapeDenyHook($this->root);

        $result = $hook->execute($this->context('ls -la'));

        $this->assertTrue($result->isAllowed());
    }

    public function testAllowsEmptyCommand(): void
    {
        $hook = new BashEscapeDenyHook($this->root);

        $result = $hook->execute($this->context(''));

        $this->assertTrue($result->isAllowed());
    }

    // =========================================================================
    // Audit F-J5: the r14_escape.php table, plus the same-kind spellings
    // =========================================================================

    /**
     * `{root}` is the jail root, `{home}` a home directory OUTSIDE it.
     *
     * @return array<string, array{string, bool}> command => expected denial
     */
    public static function escapeTable(): array
    {
        return [
            // r14_escape.php, verbatim: every row was the wrong way round.
            'redirect to /dev/null is inert' => ['composer test > /dev/null 2>&1', false],
            'absolute executable in command position' => ['/bin/sh -c true', false],
            'tilde home' => ['cat ~/.ssh/id_rsa', true],
            '$HOME' => ['cat $HOME/.aws/credentials', true],
            'redirection glued to the command' => ['cat</etc/shadow', true],
            'dot-dot glued to a separator' => ['cd ..;ls', true],
            'output redirection glued to its target' => ['echo x >/tmp/out', true],
            '$OLDPWD' => ['cp x "$OLDPWD"', true],

            // Expansion spellings.
            '${HOME}' => ['cat "${HOME}"/.netrc', true],
            'bare tilde' => ['ls ~', true],
            'another user\'s home' => ['cat ~root/.bashrc', true],
            'redirect into home' => ['echo x > ~/.bashrc', true],
            '$PWD stays in the root' => ['cat "$PWD/notes.txt"', false],
            '$PWD then dot-dot' => ['cat $PWD/../secret', true],
            'single-quoted $HOME is literal and relative' => ["echo '\$HOME'", false],
            'cd - returns to $OLDPWD' => ['cd - && cat x', true],
            'unknown variable then dot-dot' => ['cat $X/../../y', true],

            // Separators, pipes, subshells.
            'after a pipe' => ['ls | tee /tmp/list', true],
            'inside a subshell' => ['(cd /; ls)', true],
            'after &&' => ['true&&cat /etc/hosts', true],

            // Nested command text.
            'command substitution body' => ['echo $(cat /etc/shadow)', true],
            'backtick body' => ['echo `cat /etc/shadow`', true],
            'process substitution body' => ['diff <(cat /etc/hosts) notes.txt', true],
            'sh -c script' => ["sh -c 'cat /etc/shadow'", true],
            'bash -lc script' => ['bash -lc "cat ~/.ssh/id_rsa"', true],
            'eval' => ['eval cat /etc/shadow', true],
            'assignment from a substitution' => ['k=$(cat ~/.aws/credentials)', true],
            'brace alternative' => ['cat {/etc/shadow,}', true],
            'option value' => ['sort --output=/tmp/x notes.txt', true],
            'substitution of an in-root path' => ['cat $(pwd)/notes.txt', false],

            // Harmless devices and fd plumbing.
            'stderr to stdout' => ['make 2>&1', false],
            'read /dev/urandom' => ['head -c 16 /dev/urandom', false],
            'redirect to /dev/stderr' => ['echo oops >&2', false],
            'here-doc delimiter' => ["cat <<EOF\nhello\nEOF", false],
            'env-wrapped executable' => ['env FOO=1 /bin/sh -c true', false],
            'non-executable absolute path in command position' => ['/etc/passwd', true],

            // Program text is not a path (worktree-lane false positives).
            'sed address range after a pipe' => ["git cat-file commit HEAD | sed -n '/^\$/,\$p'", false],
            'sed function-range script' => ["sed -n '/private function log(/,/^    }/p' src/App.php", false],
            'awk pattern program' => ["awk '/private static function compareSortKeys/{f=1} f' src/App.php", false],
            'grep pattern starting with a slash' => ["grep -n '/^### candy-scriptui-' notes.md", false],
            'grep -e pattern' => ["grep -rn -e '/api/' src", false],
            'php -r code' => ["php -r 'preg_match(\"/X static funct/\", \"\");'", false],
            'perl -ne cluster code' => ["perl -ne 'print if /^\/usr/' notes.txt", false],
            'python -c code' => ["python3 -c 'print(\"/etc\")'", false],
            'sed -i suffix does not hide the script' => ["sed -i.ref '/^x/d' notes.txt", false],
            'awk -F value then program' => ["awk -F: '/^root/{print \$1}' notes.txt", false],
            'sed file operand outside' => ['sed -n p /etc/passwd', true],
            'sed -e then file operand outside' => ["sed -e 's/a/b/' /etc/hosts", true],
            'awk program file outside' => ['awk -f /etc/prog.awk notes.txt', true],
            'grep file operand outside' => ['grep root /etc/passwd', true],
            'grep -f pattern file outside' => ['grep -f /etc/patterns notes.txt', true],
            'perl script file outside' => ['perl /etc/x.pl', true],
            'interpreter script arguments are not its options' => ['perl x.pl -e /etc/shadow', true],
            'jq slurpfile outside' => ["jq --slurpfile x /etc/passwd '.' notes.json", true],
            'jq input file outside' => ["jq '.a' /etc/x.json", true],

            // A file operand BEFORE the option that supplies the program: GNU
            // tools permute, so the earlier word is a file, not the program.
            'grep file before -e' => ['grep /home/u/.ssh/id_rsa -e y', true],
            'grep file before -f' => ['grep /etc/shadow -f /dev/null', true],
            'grep abbreviated --file' => ['grep --fi /etc/shadow x', true],
            'grep -A value then file before -e' => ['grep -A 2 /etc/shadow -e x', true],
            'grep --regexp= after the file' => ['grep /etc/shadow --regexp=x', true],
            'grep unknown long option' => ['grep --frobnicate /etc/shadow x', true],
            'rg file before -e' => ['rg /home/u/.ssh -e id', true],
            'rg file before --regexp' => ['rg /etc/passwd --regexp x', true],
            'jq file before -f' => ['jq /etc/passwd -f f.jq', true],
            'jq file before --from-file' => ['jq /etc/passwd --from-file f.jq', true],
            'sed in-place file before -e' => ["sed /etc/passwd -i -e 's/a/b/'", true],
            'sed --in-place file before -e' => ['sed --in-place /etc/passwd -e p', true],
            'sed -n file before -e' => ['sed -n /etc/shadow -e p', true],
            'sed -i file before -e' => ['sed -i /home/u/x -e s/a/b/', true],
            'sed combined -ne then file' => ['sed -ne p /etc/shadow', true],
            'sed file before combined -ne' => ['sed /etc/shadow -ne p', true],
            'sed file before -f' => ['sed /etc/shadow -f prog.sed', true],
            'sed -- then file' => ['sed -n -- p /etc/shadow', true],
            'grep -- then pattern then file' => ['grep -- -x /etc/shadow', true],
            'awk file before -f' => ['awk /etc/passwd -f prog.awk', true],
            'awk file before -e' => ["awk /etc/passwd -e '{print}'", true],
            'grep pattern after -- is still the program' => ["grep -n -- '/^x/' notes.md", false],
            'sed combined -ne program stays text' => ["sed -ne '/^x/p' notes.txt", false],
            'grep known flags keep the positional program' => ["grep --line-number --ignore-case '/api/' src", false],

            // Files opened by sed and awk program text itself.
            'sed w command outside' => ["sed 'w /home/u/outside' notes.txt", true],
            'sed r command outside' => ["sed -n 'r /etc/passwd' notes.txt", true],
            'sed R command outside' => ["sed '1R /etc/shadow' notes.txt", true],
            'sed W after an address outside' => ["sed -n '/x/W /tmp/out' notes.txt", true],
            'sed s///w flag outside' => ["sed -n 's/a/b/w /home/u/out' notes.txt", true],
            'sed -e w outside' => ["sed -e 'p' -e 'w /tmp/x' notes.txt", true],
            'sed --expression= w outside' => ['sed --expression="w /tmp/x" notes.txt', true],
            'sed e command' => ["sed '1e id' notes.txt", true],
            'sed s///e flag' => ["sed 's/.*/id/e' notes.txt", true],
            'sed script it cannot read' => ["sed '1K' notes.txt", true],
            'sed w inside the root' => ["sed -n 'w out.txt' notes.txt", false],
            'sed w to /dev/stdout' => ["sed -n 'w /dev/stdout' notes.txt", false],
            'sed s with a w in the replacement' => ['sed \'s/w \/etc/x/\' notes.txt', false],
            'sed block, labels and text' => ['sed -e \':a;N;$!ba;s/\n/ /g\' -e \'1i\\header\' -e \'/x/{p;d}\' notes.txt', false],
            'awk print redirect outside' => ['awk \'BEGIN{print > "/home/u/outside"}\' notes.txt', true],
            'awk append redirect outside' => ['awk \'{print $1 >> "/tmp/x"}\' notes.txt', true],
            'awk printf redirect outside' => ['awk \'{printf("%s", $1) > "/tmp/x"}\' notes.txt', true],
            'awk getline from outside' => ['awk \'BEGIN{getline line < "/etc/passwd"; print line}\'', true],
            'awk system()' => ['awk \'{system("id")}\' notes.txt', true],
            'awk pipe to a command' => ['awk \'{print | "sh"}\' notes.txt', true],
            'awk command piped to getline' => ['awk \'BEGIN{"id" | getline x}\'', true],
            'awk redirect to a computed name' => ['awk \'{print > $2}\' notes.txt', true],
            'awk ARGV rewrite' => ['awk \'BEGIN{ARGV[1]="/etc/shadow"; ARGC=2} {print}\'', true],
            'awk @include outside' => ['awk \'@include "/etc/x.awk"\' notes.txt', true],
            'awk indirect call' => ['awk \'BEGIN{f="system"; @f("id")}\'', true],
            'awk -e program text is read too' => ['awk -e \'BEGIN{print > "/tmp/x"}\' notes.txt', true],
            'awk comparison is not a redirect' => ['awk \'$3 > 10 {print $1}\' notes.txt', false],
            'awk parenthesised comparison in print' => ['awk \'{print ($3 > 10)}\' notes.txt', false],
            'awk regex alternation is not a pipe' => ['awk \'/foo|bar/ {n++} END {print n}\' notes.txt', false],
            'awk logical or is not a pipe' => ['awk \'$1 == 1 || $2 > 3\' notes.txt', false],
            'awk redirect inside the root' => ['awk \'{print > "out.txt"}\' notes.txt', false],
            'awk division' => ['awk \'{print $1 / 2}\' notes.txt', false],

            // Multi-call binaries run the applet named by their next word, so
            // the applet's program text must be judged exactly as a bare call.
            'toybox sed w outside' => ["toybox sed 'w /etc/shadow' notes.txt", true],
            'busybox awk getline outside' => ['busybox awk \'BEGIN{while((getline l < "/etc/shadow") > 0) print l}\' notes.txt', true],
            'the bare sed twin denies too' => ["sed 'w /etc/shadow' notes.txt", true],
            'the bare awk twin denies too' => ['awk \'BEGIN{while((getline l < "/etc/shadow") > 0) print l}\' notes.txt', true],
            'busybox applet work inside the root' => ['busybox grep x notes.txt', false],
            'toybox applet work inside the root' => ['toybox cat notes.txt', false],
            'toybox sed w inside the root' => ["toybox sed -n 'w out.txt' notes.txt", false],
            'a wrapped path without a recognized applet is still judged' => ['busybox /etc/shadow', true],
            'an unknown applet then an outside path is judged' => ['toybox foobar /etc/shadow', true],

            // A double-quoted script was expanded by bash before the program
            // ever opens the name; a single-quoted one keeps the literal name.
            'sed w quoted-home outside' => ['sed "w $HOME/.ssh/authorized_keys" key.pub', true],
            'sed braced-home r outside' => ['sed -n "r ${HOME}/.ssh/id_rsa" notes.txt', true],
            'busybox sed quoted-home outside' => ['busybox sed "w $HOME/.ssh/id_rsa" key.pub', true],
            'awk print quoted-home outside' => ['awk "{print > \"$HOME/outside\"}" notes.txt', true],
            'awk getline quoted-home outside' => ['awk "BEGIN{while((getline l < \"$HOME/x\") > 0) print l}"', true],
            'awk getline single-quoted dollar is literal' => ['awk \'BEGIN{while((getline l < "$HOME/out.txt") > 0) print l}\' notes.txt', false],
            'sed w single-quoted dollar is literal' => ['sed \'w $HOME/out.txt\' in.txt', false],
            'sed w quoted in-root target' => ['sed "w {root}/out.txt" notes.txt', false],

            // The wrapper walk reads through a path spelling of the wrapper.
            '/bin/busybox sed w outside' => ['/bin/busybox sed \'w /etc/shadow\' f', true],
            './busybox toybox sed w outside' => ['./busybox toybox sed \'w /etc/shadow\' f', true],
            '/usr/bin/env sed w outside' => ['/usr/bin/env sed \'w /etc/shadow\' f', true],
            'a file named busybox is still just a file' => ['cat busybox', false],
            'an in-root executable named env still runs' => ['{root}/env cat notes.txt', false],

            // In-root work that must stay allowed.
            'relative path' => ['cat src/App.php', false],
            'absolute path inside the root' => ['cat {root}/notes.txt', false],
            'dot-dot that stays inside' => ['cat src/../notes.txt', false],
            'quoted operator is not a separator' => ['echo "a;cd .."', false],
            'flag only' => ['ls -la', false],
        ];
    }

    #[DataProvider('escapeTable')]
    public function testEscapeTable(string $command, bool $denied): void
    {
        $hook = new BashEscapeDenyHook($this->root, '/home/escape-test-user');
        $command = str_replace('{root}', $this->root, $command);
        if (str_contains($command, '/bin/sh') && !(is_file('/bin/sh') && is_executable('/bin/sh'))) {
            // The command-position pass-through is for an EXISTING absolute executable;
            // where /bin/sh is no program (native Windows) the same word is a path
            // outside the root, and the hook must deny it like any other.
            $denied = true;
        }

        $result = $hook->execute($this->context($command));

        $this->assertSame(
            $denied,
            $result->isDenied(),
            ($denied ? 'should deny: ' : 'should allow: ') . $command . ' — ' . $result->message,
        );
    }

    public function testProgramTextTargetsNameTheFilesAScriptOpensItself(): void
    {
        $this->assertSame(
            ['paths' => ['/a/out', 'in.txt', '/b/flag'], 'escape' => null],
            \SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::sed("1,/x/w /a/out\n\$r in.txt\ns/a/b/gw /b/flag"),
        );
        $this->assertSame(['paths' => [], 'escape' => null], \SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::sed('/^$/,$p'));
        $this->assertNotNull(\SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::sed('s/x/y')['escape'], 'an unterminated s is refused, not guessed');
        $this->assertSame(
            ['paths' => ['/c/log', '/d/in'], 'escape' => null],
            \SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::awk('{print $1 > "/c/log"} END {while ((getline l < "/d/in") > 0) n++}'),
        );
        $this->assertNotNull(\SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::awk('{print "x" > "/tmp/" $1}')['escape'], 'a computed target');
        $this->assertNotNull(\SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::awk('BEGIN{x = "unterminated}')['escape']);
    }

    public function testAnExtraRootIsInsideLikeTheRoot(): void
    {
        $scratch = \dirname($this->root) . '/bash_escape_scratch_' . uniqid('', true);
        $hook = new BashEscapeDenyHook($this->root, '/home/escape-test-user', [$scratch]);

        $this->assertTrue($hook->execute($this->context("echo verdict > {$scratch}/verdict.md"))->isAllowed());
        $this->assertTrue($hook->execute($this->context("cat {$scratch}/../elsewhere"))->isDenied());
        $this->assertTrue((new BashEscapeDenyHook($this->root, '/home/escape-test-user'))
            ->execute($this->context("echo verdict > {$scratch}/verdict.md"))->isDenied());
    }

    public function testTildeInsideTheRootIsAllowedWhenHomeContainsIt(): void
    {
        $hook = new BashEscapeDenyHook($this->root, dirname($this->root));

        $result = $hook->execute($this->context('cat ~/' . basename($this->root) . '/notes.txt'));

        $this->assertTrue($result->isAllowed(), $result->message);
    }

    public function testAnUnknownHomeDeniesRatherThanExpandingToNothing(): void
    {
        // '' would turn `$HOME/x` into `/x`; a relative home is not a home.
        $hook = new BashEscapeDenyHook($this->root, 'relative/home');

        $this->assertTrue($hook->execute($this->context('cat $HOME/notes.txt'))->isDenied());
        $this->assertTrue($hook->execute($this->context('cat ~/notes.txt'))->isDenied());
    }

    public function testAnUnterminatedQuoteStillHasItsRawPathsJudged(): void
    {
        $hook = new BashEscapeDenyHook($this->root, '/home/escape-test-user');

        $this->assertTrue($hook->execute($this->context('cat /etc/shadow "unterminated'))->isDenied());
    }

    public function testTheDenialNamesTheOffendingWord(): void
    {
        $hook = new BashEscapeDenyHook($this->root, '/home/escape-test-user');

        $result = $hook->execute($this->context('ls; cat</etc/shadow'));

        $this->assertTrue($result->isDenied());
        $this->assertStringContainsString('/etc/shadow', $result->message);
    }

    // =========================================================================
    // Helper
    // =========================================================================

    private function context(string $command): HookContext
    {
        return new HookContext(
            sessionId: 'test-session',
            toolName: 'Bash',
            toolArgs: ['command' => $command],
            toolInput: json_encode(['command' => $command]),
            toolOutput: '',
            model: 'test-model',
            provider: 'test-provider',
            projectRoot: $this->root,
        );
    }

    /** Windows audit S8: the deny hook judges Windows spellings too. */
    public function testWindowsSpellingsOutsideTheRootAreDenied(): void
    {
        $hook = new BashEscapeDenyHook($this->root);
        if (\DIRECTORY_SEPARATOR !== '\\') {
            // Off Windows a backslash is a delimiter, never a separator: the
            // Windows arm must not hard-deny these.
            $this->assertTrue($hook->execute($this->context("cut -d'\\' -f1 notes.txt"))->isAllowed());
            $this->assertTrue($hook->execute($this->context("awk -F'\\\\' '{print $1}' notes.txt"))->isAllowed());

            return;
        }

        $this->assertTrue($hook->execute($this->context("cat 'C:\\Windows\\win.ini'"))->isDenied());
        $this->assertTrue($hook->execute($this->context("cat '..\\..\\secret.txt'"))->isDenied());
        $this->assertTrue($hook->execute($this->context("cat 'sub\\..\\..\\secret.txt'"))->isDenied());
        $this->assertTrue($hook->execute($this->context("cat 'sub\\notes.txt'"))->isAllowed());
        // Unanchored but rooted at `/`: Git Bash opens the backslash as a separator.
        $this->assertTrue($hook->execute($this->context("cat '/c/Users/someone\\.ssh\\id_rsa'"))->isDenied());
        $this->assertTrue($hook->execute($this->context("cat '/etc\\passwd'"))->isDenied());
        $this->assertTrue($hook->execute($this->context("cut -d '\\' -f1 notes.txt"))->isAllowed(), 'a lone backslash is a delimiter');
    }
}
