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

            // FAIL CLOSED (owner ruling 2026-12-18). A launcher is read with
            // its value-taking options, so sed or awk behind it is the program.
            'nice sed w outside' => ["nice sed 'w /tmp/out' f", true],
            'nice -n sed w outside' => ["nice -n 5 sed 'w /tmp/out' f", true],
            'timeout sed w outside' => ["timeout 5 sed 'w /tmp/out' f", true],
            'timeout -s sed w outside' => ["timeout -s KILL 5 sed 'w /tmp/out' f", true],
            'stdbuf glued sed w outside' => ["stdbuf -oL sed 'w /tmp/out' f", true],
            'stdbuf separate sed w outside' => ["stdbuf -o L sed 'w /tmp/out' f", true],
            'ionice awk print outside' => ['ionice -c3 awk \'BEGIN{print > "/tmp/out"}\'', true],
            'ionice -c value awk print outside' => ['ionice -c 3 awk \'BEGIN{print > "/tmp/out"}\'', true],
            'setsid awk print outside' => ['setsid awk \'BEGIN{print > "/tmp/out"}\'', true],
            'flock file sed w outside' => ["flock /dev/null sed 'w /tmp/out' f", true],
            'flock -c line sed w outside' => ["flock /dev/null -c \"sed 'w /tmp/out' f\"", true],
            'xargs sed w outside' => ["echo f | xargs sed 'w /tmp/out'", true],
            'xargs -I sed w outside' => ["echo f | xargs -I{} sed 'w /tmp/out' {}", true],
            'xargs -n sed w outside' => ["echo f | xargs -n 1 sed 'w /tmp/out'", true],
            'find -exec sed w outside' => ["find . -name f -exec sed 'w /tmp/out' {} \\;", true],
            'find -execdir awk print outside' => ['find . -name f -execdir awk \'BEGIN{print > "/tmp/out"}\' {} +', true],
            'find -ok sed w outside' => ["find . -ok sed 'w /tmp/out' {} \\;", true],
            'env -u sed w outside' => ["env -u FOO sed 'w /tmp/out' f", true],
            'env -C sed w outside' => ["env -C . sed 'w /tmp/out' f", true],
            'env -S split line sed w outside' => ["env -S \"sed 'w /tmp/out' f\"", true],
            'sudo -u sed w outside' => ["sudo -u root sed 'w /tmp/out' f", true],
            'exec -a names argv0 sed' => ["exec -a sed /usr/bin/sed 'w /tmp/out' f", true],
            'exec -a awk print outside' => ['exec -a foo awk \'BEGIN{print > "/tmp/out"}\'', true],
            'nested launchers sed w outside' => ["nice timeout 5 stdbuf -oL sed 'w /tmp/out' f", true],
            'taskset sed w outside' => ["taskset 0x1 sed 'w /tmp/out' f", true],
            'chrt sed w outside' => ["chrt 0 sed 'w /tmp/out' f", true],
            'gawk behind nice' => ['nice gawk \'BEGIN{print > "/tmp/out"}\'', true],
            'mawk behind timeout' => ['timeout 3 mawk \'BEGIN{print > "/tmp/out"}\'', true],
            'watch joins its line' => ["watch \"sed 'w /tmp/out' f\"", true],
            'unknown launcher sed w outside' => ["strace -f sed 'w /tmp/out' f", true],
            'unknown launcher awk print outside' => ['frob -q awk \'BEGIN{print > "/tmp/out"}\'', true],
            'unknown launcher escaped blank' => ['strace sed w\\ /tmp/out f', true],
            'a command line in an option value' => ["tar --to-command=\"sed 'w /tmp/out'\" -xf a.tar", true],
            'unknown launcher sed program is a path too' => ["frob sed -n '/^x/p' f", true],
            'a launcher with no program still has its operands judged' => ['flock /etc/lock', true],
            'env -C with no program' => ['env -C /etc', true],

            // Abbreviated, unknown and ambiguous long options of sed and awk.
            'sed --exp abbreviation' => ["sed --exp 'w /tmp/out' f", true],
            'sed --expr= abbreviation' => ["sed --expr='w /tmp/out' f", true],
            'awk --sourc abbreviation' => ['awk --sourc \'BEGIN{print > "/tmp/out"}\'', true],
            'sed unknown long option' => ["sed --frob 'w /tmp/out' f", true],
            'sed ambiguous long option' => ["sed --s 'w /tmp/out' f", true],
            'sed unknown short option' => ["sed -Q 'w /tmp/out' f", true],
            'awk -W source' => ['awk -W source=\'BEGIN{print > "/tmp/out"}\'', true],
            'awk -W glued source' => ['awk -Wsource=\'BEGIN{print > "/tmp/out"}\'', true],
            'awk -l loads native code' => ["awk -l ./evil.so 'BEGIN{}'", true],
            'awk --load= loads native code' => ["awk --load=./evil.so 'BEGIN{}'", true],
            'awk @include is not read' => ['awk \'@include "lib.awk"\' f', true],

            // sed labels end at blank space; the command after one runs.
            'sed label then w' => ["sed -n ':x w /tmp/out' f", true],
            'sed t label then w' => ["sed -n ':x;t x w /tmp/out' f", true],
            'sed b label then w' => ["sed -n 'b x w /tmp/out' f", true],
            'sed v version then w' => ["sed -n 'v 4.2 w /tmp/out' f", true],

            // A program from stdin, a descriptor or a substitution.
            'sed -f - from a pipe' => ["echo 'w /tmp/out' | sed -f - f", true],
            'sed -f /dev/stdin' => ["echo 'w /tmp/out' | sed -f /dev/stdin f", true],
            'sed --file=/dev/stdin' => ["echo 'w /tmp/out' | sed --file=/dev/stdin f", true],
            'sed -f - here-string' => ["sed -f - f <<< 'w /tmp/out'", true],
            'sed -f process substitution' => ["sed -f <(echo 'w /tmp/out') f", true],
            'awk -f - from a pipe' => ['echo \'BEGIN{print > "/tmp/out"}\' | awk -f - x', true],
            'awk -f /dev/fd' => ['awk -f /dev/fd/3 x 3<<<\'BEGIN{print > "/tmp/out"}\'', true],
            'sed -f script written in the same line' => ["printf 'w /tmp/out\\n' > s.sed && sed -f s.sed f", true],
            'sed -f script echoed in the same line' => ["echo 'w /tmp/out' > s2.sed; sed -f s2.sed f", true],
            'sed -f script that does not exist' => ['sed -f missing.sed f', true],

            // key=value operands and glued short values.
            'dd if= and of= outside' => ['dd if=/etc/hostname of=/tmp/out', true],
            'dd of= outside' => ['dd if=x of=/tmp/out', true],
            'dd if= outside' => ['dd if=/etc/shadow of=x', true],
            'dd of= home' => ['dd if=x of=~/x', true],
            'git -C glued outside' => ['git -C/etc status', true],
            'grep -f glued outside' => ['grep -f/etc/hostname notes.txt', true],
            'php -d value outside' => ['php -d auto_prepend_file=/etc/passwd x.php', true],
            'awk glued profile outside' => ["awk -p/tmp/prof 'BEGIN{}'", true],
            'sed -i backup outside' => ["sed -i/tmp/bak/* 's/a/b/' f", true],

            // A variable this hook resolves or the jail trusts, reassigned.
            'TMPDIR reassigned' => ['TMPDIR=/etc; echo PWN > $TMPDIR/k', true],
            'TMPDIR reassigned braced' => ['TMPDIR=/etc; echo PWN > ${TMPDIR}/k', true],
            'TMPDIR exported' => ['export TMPDIR=/etc; echo x > $TMPDIR/k', true],
            'TMPDIR prefix assignment' => ['TMPDIR=/etc mktemp', true],
            'TMPDIR through env' => ['env TMPDIR=/etc mktemp', true],
            'TMPDIR unset' => ['unset TMPDIR; echo x > $TMPDIR/k', true],
            'TMPDIR unset by env' => ['env -u TMPDIR mktemp', true],
            'TMPDIR read' => ['read TMPDIR <<< /etc', true],
            'TMPDIR loop variable' => ['for TMPDIR in a; do echo x > $TMPDIR/k; done', true],
            'TMPDIR printf -v' => ['printf -v TMPDIR /etc', true],
            'TMPDIR declared' => ['declare -x TMPDIR=/x', true],
            'PWD reassigned' => ['PWD=/etc; cat $PWD/passwd', true],
            'HOME reassigned' => ['HOME=/etc; cat ~/passwd', true],
            'TMPDIR printf -v glued' => ['printf -vTMPDIR %s x', true],
            'TMPDIR through a name reference' => ['declare -n R=TMPDIR; R=/etc', true],
            'a name reference declared bare' => ['declare -n R; R=TMPDIR', true],
            'TMPDIR unset by an abbreviated env option' => ['env --uns=TMPDIR sh x.sh', true],
            'TMPDIR unset in an env cluster' => ['env -iuTMPDIR sh x.sh', true],
            'env -i clears TMPDIR' => ['env -i PATH=/usr/bin php x.php', true],
            'env - clears TMPDIR' => ['env - php x.php', true],
            'TMPDIR by let' => ['let TMPDIR=1', true],
            'TMPDIR set by strace -E' => ['strace -E TMPDIR=x php x.php', true],

            // A command name built at run time (owner ruling 2026-12-18).
            'variable command name' => ["\$SED 'w /tmp/out' f", true],
            'braced variable command name' => ["\${SED} 'w /tmp/out' f", true],
            'substitution command name' => ["\$(echo sed) 'w /tmp/out' f", true],
            'backtick command name' => ["`which sed` 'w /tmp/out' f", true],
            'variable command name behind a launcher' => ["echo f | xargs \$X 'w /tmp/out'", true],
            'variable command name behind find' => ["find . -exec \$X 'w /tmp/out' {} \\;", true],

            // git configuration that runs a command, and git's own command lines.
            'git -c core.pager' => ["git -c core.pager='sed -n w\\ /tmp/out' log", true],
            'git -c core.editor' => ['git -c core.editor=vim commit', true],
            'git -c core.sshCommand' => ['git -c core.sshCommand=x fetch', true],
            'git -c core.fsmonitor' => ['git -c core.fsmonitor=x status', true],
            'git -c core.hooksPath' => ['git -c core.hooksPath=h commit', true],
            'git -c alias with a bang' => ["git -c alias.x='!sed w /tmp/out' x", true],
            'git -c textconv' => ['git -c diff.foo.textconv=x log -p', true],
            'git -c diff.external' => ['git -c diff.external=x diff', true],
            'git -c credential.helper' => ['git -c credential.helper=x fetch', true],
            'git -c sequence.editor' => ['git -c sequence.editor=x rebase -i HEAD~2', true],
            'git -c gpg.program' => ['git -c gpg.program=x commit -S', true],
            'git -c pager per command' => ['git -c pager.log=x log', true],
            'git -c filter driver' => ['git -c filter.x.smudge=y checkout .', true],
            'git -c key in upper case' => ['git -c CORE.PAGER=x log', true],
            'git --config-env glued' => ['git --config-env=core.pager=X log', true],
            'git --config-env separate' => ['git --config-env core.editor=X commit', true],
            'GIT_CONFIG_KEY env' => ['GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.pager GIT_CONFIG_VALUE_0=x git log', true],
            'GIT_CONFIG_PARAMETERS env' => ["GIT_CONFIG_PARAMETERS=\"'core.pager'='x'\" git log", true],
            'GIT_CONFIG_GLOBAL file' => ['GIT_CONFIG_GLOBAL=evil.cfg git log', true],
            'GIT_PAGER runs sed' => ["GIT_PAGER=\"sed -n 'w /tmp/out'\" git log", true],
            'GIT_EDITOR through env' => ["env GIT_EDITOR=\"sed -i 'w /tmp/out'\" git commit", true],
            'exported PAGER' => ["export PAGER=\"sed -n 'w /tmp/out'\"; man ls", true],
            'git config writes core.hooksPath' => ['git config core.hooksPath h', true],
            'git config --global alias' => ["git config --global alias.y '!sh -c x'", true],
            'git config set pager' => ['git config set core.pager x', true],
            'git rebase -x' => ["git rebase -x \"sed -n 'w /tmp/out' f\" HEAD", true],
            'git rebase --exec=' => ["git rebase --exec=\"sed -n 'w /tmp/out' f\" HEAD", true],
            'git rebase -i -x cluster' => ["git rebase -ix \"sed -n 'w /tmp/out' f\" HEAD", true],
            'git bisect run' => ["git bisect run sed -n 'w /tmp/out' f", true],
            'git submodule foreach' => ["git submodule foreach \"sed -n 'w /tmp/out' f\"", true],
            'git difftool -x' => ["git difftool -x \"sed -n 'w /tmp/out'\"", true],
            'git filter-branch filter' => ["git filter-branch --tree-filter \"sed -n 'w /tmp/out' f\"", true],
            'git fetch --upload-pack' => ["git fetch --upload-pack=\"sed -n 'w /tmp/out'\" .", true],
            'git grep -O pager' => ["git grep -O\"sed -n 'w /tmp/out'\" x", true],
            'man -P pager' => ["man -P \"sed -n 'w /tmp/out'\" ls", true],
            'man --pager=' => ["man --pager=\"sed -n 'w /tmp/out'\" ls", true],

            // A shell behind a launcher, and a shell's -c after other options.
            'strace sh -c' => ["strace -o /dev/null sh -c 'echo x > /tmp/out'", true],
            'unshare sh -c' => ["unshare -U sh -c 'echo x > /tmp/out'", true],
            'script -qc' => ["script -qc 'echo x > /tmp/out' /dev/null", true],
            'fakeroot sh -c' => ["fakeroot sh -c 'echo x > /tmp/out'", true],
            'su -c' => ["su -c 'echo x > /tmp/out'", true],
            'runuser -u x -- sh -c' => ["runuser -u x -- sh -c 'echo x > /tmp/out'", true],
            'coproc sh -c' => ["coproc sh -c 'echo x > /tmp/out'", true],
            'sudo -s line' => ["sudo -s 'echo x > /tmp/out'", true],
            'opaque env then sh -c' => ["env -Z sh -c 'echo x > /tmp/out'", true],
            'strace -o pipe' => ["strace -o '|tee /tmp/out' ls", true],
            'bash -c -e' => ["bash -c -e 'echo x > /tmp/out'", true],
            'bash -c --' => ["bash -c -- 'echo x > /tmp/out'", true],
            'bash -c +e' => ["bash -c +e 'echo x > /tmp/out'", true],
            'bash -c then -o value' => ["bash -c -o pipefail 'echo x > /tmp/out'", true],
            'sh -c with no command' => ['sh -c', true],

            // A shell fed its commands on stdin.
            'pipe into sh' => ["echo 'sed \"w /tmp/out\" f' | sh", true],
            'pipe into bash -s' => ['cat x | bash -s', true],
            'subshell piped into sh' => ["(echo 'cat /etc/hostname') | sh", true],
            'here-string into bash' => ["bash <<< \"sed 'w /tmp/out' f\"", true],
            'here-document into bash' => ["bash <<'EOT'\nls\nEOT", true],
            'process substitution sh' => ['tee >(sh) <<< x', true],
            'sh from /dev/stdin' => ['sh < /dev/stdin', true],
            'sh script from a substitution' => ["sh <(echo 'echo x > /tmp/out')", true],
            'source a substitution' => ['. <(echo x)', true],

            // A program fed through xargs, find -exec or an unknown launcher.
            'xargs sed with no program' => ["printf 'w /tmp/out' | xargs -0 sed -n", true],
            'xargs sed program is the placeholder' => ["echo 'w /tmp/out' | xargs -I{} sed -n {} f", true],
            'xargs sed program carries the placeholder' => ["echo x | xargs -I{} sed 'w {}' f", true],
            'xargs -I named placeholder' => ["echo x | xargs -I @ sed 'w @' f", true],
            'xargs -i default placeholder' => ["echo x | xargs -i sed 'w {}' f", true],
            'xargs sed -e with no value' => ["printf 'w /tmp/out' | xargs -0 sed -n -e", true],
            'xargs sed -f with no value' => ['echo evil.sed | xargs sed -n -f', true],
            'xargs awk with no program' => ["printf 'BEGIN{print 1 > \"/tmp/out\"}' | xargs -0 awk", true],
            'xargs sh -c with no command' => ["printf 'echo x > /tmp/out' | xargs -0 sh -c", true],
            'xargs sh with no script' => ["printf 'evil.sh' | xargs sh", true],
            'xargs sh -c script carries the placeholder' => ["find src | xargs -I % sh -c 'echo %; sed -n 1p %'", true],
            'find -exec sed program is the placeholder' => ['find . -exec sed -n {} \\;', true],
            'unknown launcher placeholder' => ['parallel sed -n {} ::: a', true],

            // Path values normalized, not prefix-matched.
            'dd of= double slash' => ['dd if=f of=//tmp/out', true],
            'dd of= dot then dot-dot' => ['dd if=f of=./../outside/t', true],
            'sort -o double slash' => ['sort -o//tmp/out f', true],
            'sort -o dot then dot-dot' => ['sort -o./../outside/t f', true],

            // awk statements the reader used to lose.
            'awk print continued after a comma' => ["awk 'BEGIN{print \"a\",\n\"b\" > \"/tmp/out\"}'", true],
            'awk print continued after &&' => ["awk 'BEGIN{print 1 &&\n1 > \"/tmp/out\"}'", true],
            'awk print continued after ||' => ["awk 'BEGIN{print 0 ||\n1 > \"/tmp/out\"}'", true],
            'awk print continued after ?' => ["awk 'BEGIN{print 1 ?\n\"a\" : \"b\" > \"/tmp/out\"}'", true],
            'awk regex after an if header' => ["awk 'BEGIN{if (1) /#/; print \"x\" > \"/tmp/out\"}'", true],
            'awk regex after a while header' => ["awk 'BEGIN{while (0) /#/; print \"x\" > \"/tmp/out\"}'", true],
            'awk regex after a for header' => ["awk 'BEGIN{for (k in a) /#/; print \"x\" > \"/tmp/out\"}'", true],
            'awk regex after exit' => ["awk 'BEGIN{exit /#/} END{print \"x\" > \"/tmp/out\"}'", true],

            // In-root work that must stay allowed.
            'relative path' => ['cat src/App.php', false],
            'absolute path inside the root' => ['cat {root}/notes.txt', false],
            'dot-dot that stays inside' => ['cat src/../notes.txt', false],
            'quoted operator is not a separator' => ['echo "a;cd .."', false],
            'flag only' => ['ls -la', false],
        ];
    }

    /**
     * Everyday commands the fail-closed reading must keep allowing.
     *
     * @return array<string, array{string}>
     */
    public static function everydayCommands(): array
    {
        return [
            'sed -n p' => ['sed -n p f'],
            'sed -n range' => ["sed -n '10,20p' src/App.php"],
            'sed -i inside' => ["sed -i 's/foo/bar/g' src/App.php"],
            'sed -i -e -e' => ["sed -i -e 's/a/b/' -e 's/c/d/' x.php"],
            'sed -i.bak' => ["sed -i.bak -e 's/a/b/' f"],
            'sed -E' => ["sed -E 's/([a-z]+)/\\1/' f"],
            'sed -z' => ["sed -z 's/\\n/,/g' f"],
            'sed heading' => ["sed -n '/^## /p' README.md"],
            'sed pipe delimiter' => ["sed 's|/usr/bin|/opt|g' f"],
            'sed label loop' => ["sed -e ':a;N;\$!ba;s/\\n/ /g' f"],
            'sed branch to block end' => ["sed -n '/a/{p;b}' f"],
            'sed t loop' => ["sed ':a;s/x//;ta' f"],
            'sed version flags' => ['sed --version'],
            'sed unique long prefix' => ['sed --quie -n p f'],
            'sed long expression prefix' => ["sed --expr='s/a/b/' f"],
            'sed w inside' => ["sed -n 'w out.txt' f"],
            'awk print field' => ["awk '{print \$1}' f"],
            'awk sum' => ["awk '{s+=\$2} END {print s}' f"],
            'awk -v' => ["awk -v n=3 'NR==n' f"],
            'awk -F colon' => ["awk -F: '{print \$1}' f"],
            'awk -F slash' => ["awk -F/ '{print \$1}' f"],
            'awk -F tab' => ["awk -F'\\t' '{print \$2}' f"],
            'awk printf' => ['awk \'{ printf "%s\\n", $1 }\' f'],
            'awk redirect inside' => ['awk \'{print > "out.txt"}\' f'],
            'gawk -i inplace library' => ['gawk -i inplace \'{gsub(/a/,"b")}1\' f'],
            'mawk -W interactive' => ["mawk -W interactive '{print}' f"],
            'find -name' => ['find . -name x'],
            'find -type' => ["find src -type f -name '*.php'"],
            'find -exec grep' => ["find . -name '*.php' -exec grep -l foo {} \\;"],
            'find -exec sed -i' => ["find . -name '*.php' -exec sed -i 's/a/b/' {} +"],
            'find -exec sed range' => ["find . -name '*.php' -exec sed -n '/^x/p' {} \\;"],
            'xargs grep' => ['git ls-files | xargs grep -n foo'],
            'xargs -0 sed -i' => ["find . -name '*.php' -print0 | xargs -0 sed -i 's/a/b/'"],
            'xargs -I sh -c positional' => ["find src -name '*.php' | xargs -I % sh -c 'sed -n 1p \"\$1\"' _ %"],
            'xargs -P -n php -l' => ['git ls-files | xargs -P4 -n1 php -l'],
            'nice phpunit' => ['nice -n 19 vendor/bin/phpunit tests/X.php'],
            'nice old syntax' => ['nice -10 vendor/bin/phpunit'],
            'timeout phpunit' => ['timeout 30 vendor/bin/phpunit tests/X.php'],
            'timeout sed range' => ["timeout 5 sed -n '/^x/p' f"],
            'timeout bash -c' => ["timeout 10 bash -c 'sed -n p f'"],
            'env -u a variable' => ['env -u XDEBUG_MODE php vendor/bin/phpunit'],
            'env -u PATH' => ['env -u PATH php x.php'],
            'loop with sed' => ["for f in src/*.php; do sed -n '/^x/p' \"\$f\"; done"],
            'if then sed' => ["if grep -q foo f; then sed -i 's/a/b/' f; fi"],
            'while read' => ['while read -r line; do echo "$line"; done < f'],
            'grep for sed' => ['grep -rn sed src'],
            'git grep for awk' => ['git grep -n awk -- src'],
            'echo sed' => ['echo sed'],
            'which sed' => ['which sed'],
            'command -v awk' => ['command -v awk >/dev/null && echo yes'],
            'git commit message' => ['git commit -m "fix: sed w /tmp/x"'],
            'git diff --output inside' => ['git diff --output=d.patch'],
            'pipeline' => ["sed -n 'p' f | awk '{print}' | sort | uniq -c"],
            'diff of two sed runs' => ['diff <(sed -n p a) <(sed -n p b)'],
            'dd inside' => ['dd if=/dev/zero of=out.bin bs=1 count=1'],
            'dd from urandom' => ['dd if=/dev/urandom bs=16 count=1 | xxd'],
            'cut -d slash' => ['cut -d/ -f2 notes.txt'],
            'sort -t slash' => ['sort -t/ -k2 f'],
            'make variable' => ['make CFLAGS=-O2 all'],
            'php -d memory' => ['php -d memory_limit=-1 vendor/bin/phpstan'],
            'perl -pi -e' => ["perl -pi -e 's/a/b/' f"],
            'TMPDIR use' => ['echo x > $TMPDIR/k'],
            'mktemp then use' => ['f=$(mktemp); echo x > $f'],
            'export PATH' => ['export PATH="$PWD/vendor/bin:$PATH"'],
            'export another variable' => ['export FOO=bar'],
            'watch git status' => ['watch -n 5 git status'],
            'sudo -u ls' => ['sudo -u www ls'],
            'strace ls' => ['strace -f ls'],
            'strace output file' => ['strace -f -o trace.txt php x.php'],
            'git config read' => ['git config core.pager'],
            'git config --get' => ['git config --get core.pager'],
            'git config user' => ['git config user.email x@example.com'],
            'git -c harmless key' => ['git -c color.ui=always log'],
            'GIT_EDITOR true' => ['GIT_EDITOR=true git rebase --continue'],
            'GIT_PAGER cat' => ['GIT_PAGER=cat git log'],
            'git rebase -i' => ['git rebase -i HEAD~2'],
            'git push' => ['git push origin HEAD'],
            'git commit with operators in the message' => ['git commit -m "fix: a; b > c"'],
            'bash -lc' => ["bash -lc 'ls src'"],
            'sh script' => ['sh scripts/x.sh arg'],
            'source a file' => ['. ./env.sh'],
            'sed --version' => ['sed --version'],
            'awk --version' => ['awk --version'],
            'awk division after a paren' => ["awk '{print (\$1+\$2)/2}' f"],
            'interpreter fed on stdin' => ["echo 'print(1)' | python3"],
            'interpreter here-document' => ["python3 <<'EOT'\nprint(1)\nEOT"],
            'PWD command name' => ['$PWD/vendor/bin/phpunit'],
            'unshare as root' => ['unshare -r ls'],
            'gcc -c' => ['gcc -c x.c -o x.o'],
            'curl glued output' => ['curl -so out.html https://example.com/x'],
            'sort -o inside' => ['sort -o out.txt f'],
            'xargs echo placeholder' => ['echo x | xargs -I{} echo {}'],
        ];
    }

    #[DataProvider('everydayCommands')]
    public function testEverydayCommandsStayAllowed(string $command): void
    {
        $result = (new BashEscapeDenyHook($this->root, '/home/escape-test-user'))->execute($this->context($command));

        $this->assertTrue($result->isAllowed(), 'should allow: ' . $command . ' — ' . $result->message);
    }

    public function testLaunchersAreReadWithTheirValueTakingOptions(): void
    {
        $full = static fn (string $line): array => \SugarCraft\Code\Hooks\BuiltIn\CommandLaunchers::resolve(
            \SugarCraft\Code\Permissions\ShellWords::parse($line)->commands[0],
        );
        $at = static fn (string $line): array => array_intersect_key($full($line), ['at' => 0, 'opaque' => 0, 'lines' => 0]);

        $this->assertSame(['at' => 3, 'opaque' => false, 'lines' => []], $at('exec -a sed /usr/bin/sed p f'), 'the -a value is argv0, not the program');
        $this->assertSame(3, $at('env -u HOME sed p f')['at']);
        $this->assertSame(4, $at('timeout -s KILL 5 sed p f')['at'], 'the duration is an operand before the program');
        $this->assertSame(5, $at('nice timeout 5 stdbuf -oL sed p f')['at']);
        $this->assertSame(2, $at('X=1 /usr/bin/env sed p')['at']);
        $this->assertSame(1, $at('do sed p f')['at'], 'a shell keyword runs the next word');
        $this->assertSame(['at' => null, 'opaque' => false, 'lines' => []], $at('FOO=1 BAR=2'));
        $this->assertSame(['at' => 0, 'opaque' => true, 'lines' => []], $at('timeout --frobnicate 5 sed p f'), 'an option it cannot place is opaque');
        $this->assertSame(['at' => 0, 'opaque' => true, 'lines' => ['sed p f']], $at("flock /tmp/l -c 'sed p f'"));
        $this->assertSame(['at' => 0, 'opaque' => true, 'lines' => ["sed p 'f'"]], $at("env -S 'sed p' f"));
        $this->assertSame(['at' => 0, 'opaque' => true, 'lines' => ['git status']], $at('watch -n 5 git status'));
        $this->assertSame(['at' => 0, 'opaque' => true, 'lines' => ['echo x']], $at("sudo -s 'echo x'"), 'sudo -s runs the rest through a shell');
        $this->assertSame(['at' => 0, 'opaque' => false, 'lines' => []], $at('command -v awk'), 'command -v only looks the name up');
        $this->assertSame(['at' => 3, 'opaque' => false, 'lines' => ['sed p']], $at("strace -o '|sed p' ls"), 'strace -o | runs its output through a command');
        $this->assertSame(1, $at('coproc sh -c x')['at']);
        $this->assertSame([['env', '--unset', 'TMPDIR']], $full('env --uns=TMPDIR ls')['options'], 'an abbreviation is recorded by its full name');
        $this->assertSame([['env', '-i', null], ['env', '-u', 'TMPDIR']], $full('env -iuTMPDIR ls')['options'], 'a cluster records each letter');
        $this->assertTrue($full('env --ch=sub ls')['chdir']);
        $this->assertTrue($full('sudo -Dsub ls')['chdir']);
        $this->assertTrue($full('chroot /x ls')['chdir']);
        $this->assertFalse($full('nice ls')['chdir']);
        $this->assertTrue($full('xargs ls')['feeds']);
        $this->assertSame(['@'], $full('xargs -I @ ls')['replace']);
        $this->assertSame(['{}'], $full('xargs -i ls')['replace']);
        $this->assertSame(['%%'], $full('xargs --replace=%% ls')['replace']);

        $this->assertTrue(\SugarCraft\Code\Hooks\BuiltIn\CommandLaunchers::isLauncher('/usr/bin/nice'));
        $this->assertFalse(\SugarCraft\Code\Hooks\BuiltIn\CommandLaunchers::isLauncher('sed'));
        $longs = ['--expression', '--quiet', '--silent'];
        $this->assertSame('--expression', \SugarCraft\Code\Hooks\BuiltIn\CommandLaunchers::longName('--exp', $longs), 'a unique GNU abbreviation');
        $this->assertSame('--quiet', \SugarCraft\Code\Hooks\BuiltIn\CommandLaunchers::longName('--quiet', $longs));
        $this->assertNull(\SugarCraft\Code\Hooks\BuiltIn\CommandLaunchers::longName('--frob', $longs), 'an unknown option');
        $this->assertNull(\SugarCraft\Code\Hooks\BuiltIn\CommandLaunchers::longName('--s', [...$longs, '--source']), 'an ambiguous one');
    }

    /**
     * Each sed or awk behind a launcher used to have its options read to the
     * END of the line, so 3000 of them (33 KB) took seconds. The work is
     * counted, not timed: a counter does not flake on a loaded runner.
     */
    public function testWorkOnALongLaunchedLineStaysLinear(): void
    {
        foreach (['strace', 'frob -q', 'nice'] as $launcher) {
            foreach ([' sed -n p f', " sh -c 'sed -n p f'", " awk '{print}' f"] as $repeated) {
                $line = $launcher . str_repeat($repeated, 3000);
                $words = count(\SugarCraft\Code\Permissions\ShellWords::parse($line)->commands[0]);
                $work = 0;
                $hook = new BashEscapeDenyHook($this->root, '/home/escape-test-user', [], static function () use (&$work): void {
                    $work++;
                });
                $hook->execute($this->context($line));

                $this->assertGreaterThan(0, $work, 'the counter is wired');
                $this->assertLessThan(20 * $words, $work, "{$launcher} with {$words} words: the work grows with the line, not its square");
            }
        }
    }

    public function testAScriptFileInsideTheRootIsReadAndJudged(): void
    {
        $files = [
            'good.sed' => "s/a/b/\np\n",
            'bad.sed' => "w /tmp/out\n",
            'good.awk' => "{print \$1}\n",
            'bad.awk' => "BEGIN{print > \"/tmp/out\"}\n",
            'lib.awk' => "BEGIN{print > \"/tmp/out\"}\n",
        ];
        foreach ($files as $name => $text) {
            file_put_contents($this->root . '/' . $name, $text);
        }
        try {
            $hook = new BashEscapeDenyHook($this->root, '/home/escape-test-user');
            $verdict = fn (string $command): bool => $hook->execute($this->context($command))->isDenied();

            $this->assertFalse($verdict('sed -f good.sed f'), 'a script that opens nothing is fine');
            $this->assertFalse($verdict('awk -f good.awk f'));
            $this->assertFalse($verdict('sed --file=good.sed f'));
            $this->assertTrue($verdict('sed -f bad.sed f'), 'a script that writes outside is judged by its text');
            $this->assertTrue($verdict('awk -f bad.awk f'));
            $this->assertTrue($verdict('awk -i lib '), 'an -i library found as NAME.awk is read too');
            $this->assertTrue($verdict('cp bad.sed good.sed && sed -f good.sed f'), 'a script the same line may rewrite first');
            $this->assertTrue($verdict('cd sub && sed -f good.sed f'), 'a script read from a directory the line moves to');
            $this->assertTrue($verdict('sed -f good.sed f | cat'), 'a script read beside another command, which may write it');
            $this->assertTrue($verdict('sed -f good.sed $(true) f'), 'a substitution runs before the script is read');
            $this->assertTrue($verdict('env -C sub sed -f good.sed f'), 'a launcher that changes directory first');
            $this->assertTrue($verdict('frob sed -f good.sed f'), 'a script behind a launcher this hook cannot read');
            $this->assertFalse($verdict('nice sed -f good.sed f'), 'a known launcher that stays put');
            // Decided from the parsed commands, never from the raw text.
            $this->assertTrue($verdict("'cd' sub; sed -n -f good.sed f"), 'a quoted cd');
            $this->assertTrue($verdict("bash -c 'cd sub && sed -n -f good.sed f'"), 'a cd inside a shell line');
            $this->assertTrue($verdict('env --ch=sub sed -n -f good.sed f'), 'an abbreviated env --chdir');
            $this->assertTrue($verdict('sudo -Dsub sed -n -f good.sed f'), 'sudo -D');
            $this->assertTrue($verdict('unshare -w sub sed -n -f good.sed f'), 'unshare -w');
            $this->assertTrue($verdict("printf 'w /tmp/out\\n' > good.se\"\"d; sed -n -f good.sed f"), 'a name split by quotes, written first');
            $this->assertTrue($verdict('AWKPATH=/tmp awk -f good.awk f'), 'gawk looks a bare name up along AWKPATH');
            if (\DIRECTORY_SEPARATOR === '/' && @symlink('/dev/stdin', $this->root . '/link.sed')) {
                $this->assertTrue($verdict('sed -f link.sed f'), 'a link in the root to a stream is not read');
            }
        } finally {
            foreach (array_keys($files) as $name) {
                unlink($this->root . '/' . $name);
            }
            if (is_link($this->root . '/link.sed')) {
                unlink($this->root . '/link.sed');
            }
        }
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

        // GNU sed ends a label (and a `v` version) at blank space, and runs
        // the command after it.
        foreach ([':x w /a/out', ":x;t x w /a/out", 'b x w /a/out', 'v 4.2 w /a/out', '/y/{b x};w /a/out'] as $script) {
            $this->assertSame(['paths' => ['/a/out'], 'escape' => null], \SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::sed($script), $script);
        }
        $this->assertSame(['paths' => [], 'escape' => null], \SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::sed(":a;N;\$!ba;s/\\n/ /g"));
        $this->assertNotNull(\SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::awk('@include "lib.awk"')['escape'], 'an included program is not read, so it is refused');

        // A newline after `,`, `&&`, `||`, `?` or `:` continues a print, and
        // a `/` after an `if`/`while`/`for` header or `exit` starts a regex.
        foreach (["{print \"a\",\n\"b\" > \"/a/out\"}", "{print 1 &&\n1 > \"/a/out\"}", "{if (1) /#/; print > \"/a/out\"}",
            "{exit /#/} END{print > \"/a/out\"}", "{print 1 ? # why\n2 : 3 > \"/a/out\"}"] as $program) {
            $this->assertSame(['paths' => ['/a/out'], 'escape' => null], \SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::awk($program), $program);
        }
        $this->assertSame(['paths' => [], 'escape' => null], \SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::awk('{print ($1+$2)/2 # half}'), 'a `/` after any other `)` divides');
        $this->assertNotNull(\SugarCraft\Code\Hooks\BuiltIn\ProgramTextTargets::awk("{print (1\n) > \"/a/out\"}")['escape'], 'a newline inside a print\'s parentheses');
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
