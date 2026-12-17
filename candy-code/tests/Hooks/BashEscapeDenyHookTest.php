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
