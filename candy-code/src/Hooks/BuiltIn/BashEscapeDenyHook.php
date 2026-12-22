<?php

declare(strict_types=1);

namespace SugarCraft\Code\Hooks\BuiltIn;

use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookInterface;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\ShellSubjectTools;
use SugarCraft\Code\Permissions\ShellWords;

/**
 * OPT-IN guard that denies Bash commands referencing filesystem paths outside a
 * jail root — the closest a PreToolUse hook can get to the PathJail that
 * {@see \SugarCraft\Code\Tools\BuiltIn\Edit} et al. enforce, given that Bash
 * itself is intentionally un-jailed.
 *
 * IMPORTANT: this is a best-effort HEURISTIC, NOT a security boundary. For real
 * containment run the process in a jail/container. It is deliberately NOT
 * registered by {@see \SugarCraft\Code\Hooks\HookManager::registerBuiltIns()}
 * — a caller must construct it with a root and register it explicitly
 * ({@see \SugarCraft\Code\Backend\EngineBackend::withWorktreeRoot()}).
 *
 * HOW IT READS A COMMAND (audit F-J5). The first version split the raw string
 * on whitespace, so every spelling bash treats as a separator or a redirection
 * hid the path inside a larger token — `cat</etc/shadow`, `cd..;ls`,
 * `echo x >/tmp/out` were all allowed — while `> /dev/null` and
 * `/usr/bin/php -v` were denied. It now judges the words bash will produce,
 * via the shared quote-aware {@see ShellWords} tokenizer:
 *
 * - every simple command's words and every redirection TARGET are candidates,
 *   so separators, pipes, subshells and glued redirections no longer hide one;
 * - `~`, `~/…`, `$HOME`/`${HOME}` expand to the home directory and
 *   `$PWD`/`${PWD}` to the root (Bash runs every command from it); `$OLDPWD`,
 *   `cd -` and `~user` are unknowable from here and are denied;
 * - the bodies of `$(…)`, backticks, `<(…)`/`>(…)`, `sh -c '…'` (and the other
 *   POSIX shells) and `eval …` are parsed and judged the same way, as is each
 *   alternative of a one-level brace expansion (`{/etc/shadow,}`);
 * - the value of a `--opt=/path` flag is judged; a bare flag is not;
 * - `/dev/null`, `/dev/std{in,out,err}`, `/dev/fd/N` and the read-only random
 *   devices are allowed, as is an absolute path to an existing EXECUTABLE in
 *   command position (`/usr/bin/php -v` runs a program, it names no data);
 * - the PROGRAM TEXT of a text-processing tool or interpreter is not a path:
 *   the first operand of `awk`/`sed`/`grep`/`rg`/`jq`, and the value of
 *   `sed -e`, `grep -e`, `perl -e`, `php -r`, `python -c`, `ruby -e` and
 *   `node -e` ({@see PROGRAM_TEXT}). `sed -n '/^$/,$p'` and
 *   `awk '/function log(/{f=1}'` were denied as paths `/^$/,$p` and
 *   `/function`, which cost worktree agents most of their Bash calls. A
 *   script FILE (`awk -f prog.awk`, `perl script.pl`) is still judged, the
 *   first operand is a file whenever an option anywhere supplies the program
 *   (`grep /etc/x -e y`), and an unknown long option of grep/rg/jq makes
 *   every operand a file. sed and awk program text is READ for the files it
 *   opens itself ({@see ProgramTextTargets}: `w`/`r`, `s///w`, `print >`,
 *   `getline <`), which are judged; a command it runs (sed `e`, awk
 *   `system()` or a pipe), a file named at run time, or text it cannot
 *   read is denied;
 * - sed and awk are read FAIL CLOSED wherever they appear (owner ruling
 *   2026-12-18). The program is found through the launchers
 *   {@see CommandLaunchers} knows with their value-taking options (`nice`,
 *   `timeout 5`, `env -u X`, `sudo -u u`, `exec -a NAME`, `xargs`,
 *   `find -exec … ;`, `strace`, `unshare`, `fakeroot`); behind any OTHER
 *   command a sed or awk word is still judged as a program, and its text is
 *   judged as a path as well. An option it cannot read, an option missing
 *   its value, no program at all (`xargs sed -n`), a program filled in by
 *   `xargs -I`/`find -exec` (`{}`), a program from stdin or a substitution
 *   (`-f -`, `-f /dev/stdin`, `-f <(…)`), and a `-f` script it cannot read
 *   are denials. A `-f` script is read and judged only when it is inside
 *   the root and its sed or awk is the line's one simple command, with no
 *   substitution and no launcher changing directory — decided from the
 *   parsed commands, since any other command may write the file first;
 * - a shell's command line is found as bash finds it, past the options
 *   after `-c` (`bash -c -e '…'`), behind any launcher (`strace sh -c`,
 *   `runuser -- sh -c`, `su -c`, `script -qc`), and judged; `sh -c` with no
 *   line, and a shell reading its commands from a pipe, a here-document, a
 *   stream or `xargs` (`… | sh`, `bash <<EOF`, `tee >(sh)`), are denials;
 * - a command NAME built at run time (`$SED …`, `$(…) …`, a backtick) is
 *   denied (owner ruling 2026-12-18): the program it runs is unknown;
 * - git is read for the command lines it runs: a `-c`/`--config-env`
 *   override (or `GIT_CONFIG_*` entry, or `git config` write) of a key that
 *   runs a command ({@see GIT_EXEC_KEYS}: `core.pager`, `alias.*`,
 *   `*.textconv`, …) is denied, and `rebase -x`, `bisect run`,
 *   `submodule foreach`, `difftool -x`, `filter-branch` filters and
 *   `--upload-pack` lines are judged, as are `man -P` and a pager or editor
 *   variable ({@see COMMAND_ENV}: `GIT_PAGER=cat` passes);
 * - a `key=/path` operand (`dd if=/etc/x of=y`) and a glued short value
 *   (`git -C/etc`, `grep -f/etc/x`) are judged when the value is
 *   path-shaped;
 * - reassigning or unsetting a variable this hook resolves or the jail
 *   trusts ({@see TRUSTED_ENV}: `$TMPDIR`, `$HOME`, `$PWD`, `$OLDPWD`) is
 *   denied, since every later `$TMPDIR/x` is judged as the scratch dir;
 * - the extra roots the hook is built with ({@see $extraRoots}: a worktree
 *   agent's private scratch directory) are inside, like the root itself.
 *
 * WHAT STILL EVADES IT, stated so nobody reads the list above as containment:
 * a variable it cannot know (`X=/etc; cat $X/passwd` — only a `..` beside an
 * unknown expansion is denied), a variable word behind a program it does not
 * know as a launcher (`frob $SED …`), an interpreter's inline code, whether
 * an option or its stdin (`php -r 'readfile("/etc/x");'`, `perl -e`,
 * `python -c`, `echo … | php`, a here-doc into `python3` — left allowed by
 * owner ruling 2026-12-18), a symlink inside the root pointing out, a path
 * built at run time (`printf`, `xargs`, an interpreter's script file), sed
 * or awk under a name it does not know (a copy, a link), a command a
 * program runs from configuration it reads from a FILE (`.git/config`
 * written by an earlier call, `~/.gitconfig`), a background job an earlier
 * call left running that rewrites a `-f` script between this read and
 * sed's, and anything a program opens on its own. Relative paths are judged against the root even after an in-command
 * `cd sub`: resolving against the shallowest directory the
 * command can be in is the conservative choice, so `cd sub && cat../x` is
 * over-denied rather than `cd nope; cat../../x` under-denied.
 *
 * @phpstan-type ScanContext array{sole: bool, stdin: bool, inputs: list<array{0: string, 1: string}>, replace: list<string>}
 * @phpstan-type ProgramSpec array{values: array<string, int>, text: list<string>, textFile: list<string>, positional: bool, stopAtOperand: bool, flags?: list<string>, shortFlags?: list<string>, glued?: list<string>, include?: list<string>, refuse?: array<string, string>, longVia?: string, judge?: string}
 */
final readonly class BashEscapeDenyHook implements HookInterface
{
    /**
     * Devices that read or write no file: the inert redirect targets
     * {@see ShellWords::INERT_OUTPUT_TARGETS} plus the input side.
     */
    private const SAFE_DEVICES = [
        '/dev/null', '/dev/stdin', '/dev/stdout', '/dev/stderr',
        '/dev/zero', '/dev/random', '/dev/urandom',
    ];

    /** Shells whose `-c` operand is itself a command line. */
    private const SHELLS = ['sh', 'bash', 'dash', 'zsh', 'ksh', 'mksh', 'ash'];

    /**
     * Variables whose value this hook resolves (`$HOME`, `$PWD`, `$OLDPWD`)
     * or the jail hands a worktree agent as its scratch directory
     * (`$TMPDIR`): a command line that reassigns or unsets one makes every
     * later use of it something this hook cannot judge.
     */
    private const TRUSTED_ENV = ['TMPDIR', 'HOME', 'PWD', 'OLDPWD'];

    /** Builtins that assign or unset the variable named by an operand. */
    private const ASSIGNING_BUILTIN = '/^(?:export|declare|typeset|local|readonly|unset|read|mapfile|readarray|getopts|printf|for|select|let)$/';

    /**
     * Programs that never run an argument as a command, so a `sed` or `awk`
     * among their words is data (`grep -rn sed src`, `git grep awk`,
     * `which sed`), not a launched program. The text tools of
     * {@see PROGRAM_TEXT} that are not interpreters count too.
     */
    private const INERT = ['echo', 'printf', 'which', 'type', 'command', 'whereis', 'man', 'info', 'whatis', 'apropos',
        'help', 'hash', 'ls', 'cat', 'head', 'tail', 'wc', 'file', 'stat', 'readlink', 'realpath', 'basename',
        'dirname', 'git', 'printenv', 'test', '[', 'true', 'false', 'diff', 'cmp', 'cut', 'tr', 'uniq', 'comm'];

    /**
     * Environment variables whose value git (or a pager-driven tool) runs as
     * a command line; an assignment to one is judged as that line.
     */
    private const COMMAND_ENV = ['GIT_PAGER', 'GIT_EDITOR', 'GIT_SEQUENCE_EDITOR', 'GIT_SSH', 'GIT_SSH_COMMAND',
        'GIT_ASKPASS', 'SSH_ASKPASS', 'GIT_EXTERNAL_DIFF', 'GIT_PROXY_COMMAND', 'PAGER', 'MANPAGER', 'EDITOR',
        'VISUAL', 'BROWSER', 'LESSOPEN', 'LESSCLOSE'];

    /**
     * git configuration keys whose value is a command git runs (or a file or
     * directory of them, or a helper it execs by name), matched case-blind as
     * git compares them: a `-c`/`--config-env` override or a
     * `GIT_CONFIG_KEY_n`/`GIT_CONFIG_PARAMETERS` entry setting one is a
     * command line this hook would have to judge, so it is denied (owner
     * ruling 2026-12-18), and so is a `git config` write of one.
     */
    private const GIT_EXEC_KEYS = '/^(?:core\.(?:pager|editor|sshcommand|fsmonitor|hookspath|askpass|gitproxy|alternaterefscommand)'
        . '|sequence\.editor|diff\.external|interactive\.difffilter|uploadpack\.packobjectshook|init\.templatedir'
        . '|web\.browser|include\.path|(?:alias|pager|credential|filter|difftool|mergetool|guitool|browser|man|sendemail|protocol|includeif)\..+'
        . '|gpg\.(?:[^.]+\.)?program|diff\..+\.command|merge\..+\.driver|remote\..+\.(?:uploadpack|receivepack|vcs)'
        . '|submodule\..+\.update|tar\..+\.command|.+\.textconv)$/i';

    /**
     * The awk libraries gawk installs beside itself, which `gawk -i NAME`
     * loads when the working directory holds no `NAME`/`NAME.awk`. They
     * read and write only what the program hands them (`inplace` rewrites
     * the input files, which are judged as operands).
     */
    private const GAWK_LIBRARIES = ['inplace', 'assert', 'bits2str', 'cliff_rand', 'ctime', 'ftrans', 'getopt',
        'gettime', 'group', 'have_mpfr', 'intdiv0', 'isnumeric', 'join', 'libintl', 'noassign', 'ns_passwd', 'ord',
        'passwd', 'processarray', 'quicksort', 'readable', 'readfile', 'rewind', 'round', 'shellquote', 'strtonum',
        'tocsv', 'walkarray', 'zerofile'];

    /** The largest `-f` script file read for judging; a bigger one is a denial. */
    private const MAX_SCRIPT_BYTES = 262144;

    /**
     * Programs whose command line carries PROGRAM TEXT (a regex, a sed script,
     * an awk program, inline code) beside file operands, keyed by a pattern
     * on the program's basename:
     *
     * - `values`: options that take following words (unless glued as
     *   `-Fx`/`--opt=x`), and how many; any other SHORT letter is a flag;
     * - `flags`: the long options that take no following word. A long option
     *   in neither list — an abbreviation (`--fi` for `--file`) or one this
     *   table does not know — has an unknown arity and may name the program,
     *   so no operand of that command is taken as program text (fail closed);
     * - `text`: options whose value is program text, never judged as a path;
     * - `textFile`: options that name the program's FILE — present, there is
     *   no positional program text;
     * - `positional`: the first non-option operand is program text when no
     *   `text`/`textFile` option appears ANYWHERE among the options — GNU
     *   tools permute, so `grep /etc/x -e y` takes its pattern from `-e` and
     *   `/etc/x` is a file (awk, sed, grep, rg, jq); for an interpreter the
     *   first operand is a script FILE and is judged;
     * - `stopAtOperand`: options end at the first operand (an interpreter's
     *   script arguments are not its own options — `perl x.pl -e /etc/y`);
     * - `glued` (optional): flags whose optional argument is the rest of the
     *   cluster (`sed -i.ref`, `perl -pi.bak`), so no later letter of that
     *   word is read as an option;
     * - `judge` (optional): the program text is read for the files it opens
     *   itself ({@see ProgramTextTargets}) — sed's `w`/`r` and awk's
     *   redirections — and a command it runs is a denial. A judged tool is
     *   read FAIL CLOSED: a long option that is neither listed nor the unique
     *   GNU abbreviation of a listed one (`--exp` is `--expression`), or a
     *   short letter missing from `values`/`shortFlags`/`glued`, is a denial,
     *   because its arity and whether it names the program are unknown;
     * - `include` (optional): options naming a file of MORE program text
     *   (`awk -i lib.awk`), read and judged like a `textFile`;
     * - `refuse` (optional): options that are a denial outright (`awk -l`
     *   loads native code);
     * - `longVia` (optional): a short option whose value is a long option
     *   (`awk -W source=…` is `--source=…`).
     *
     * A value-taking option missing from `values` errs toward judging more
     * words as paths, never fewer.
     */
    private const PROGRAM_TEXT = [
        '/^[gmn]?awk$/' => [
            'values' => ['-F' => 1, '-v' => 1, '-f' => 1, '-i' => 1, '-l' => 1, '-E' => 1, '-e' => 1, '-W' => 1,
                '--field-separator' => 1, '--assign' => 1, '--file' => 1, '--include' => 1, '--load' => 1, '--exec' => 1,
                '--source' => 1],
            'flags' => ['--posix', '--traditional', '--compat', '--re-interval', '--characters-as-bytes',
                '--use-lc-numeric', '--non-decimal-data', '--sandbox', '--optimize', '--no-optimize',
                '--version', '--help', '--usage', '--copyright', '--copyleft', '--bignum', '--csv', '--debug',
                '--dump-variables', '--gen-pot', '--lint', '--pretty-print', '--profile', '--interactive', '--dump',
                '--posix_space', '--sprintf', '--random'],
            'shortFlags' => ['-b', '-c', '-C', '-g', '-h', '-k', '-M', '-n', '-N', '-O', '-P', '-r', '-s', '-S', '-t', '-V'],
            'text' => ['-e', '--source'],
            'textFile' => ['-f', '--file', '-E', '--exec'],
            'include' => ['-i', '--include'],
            'refuse' => ['-l' => 'awk -l loads native code', '--load' => 'awk --load loads native code'],
            'longVia' => '-W',
            'positional' => true,
            'stopAtOperand' => false,
            'glued' => ['-d', '-D', '-L', '-o', '-p'],
            'judge' => 'awk',
        ],
        '/^g?sed$/' => [
            'values' => ['-e' => 1, '-f' => 1, '-l' => 1, '--expression' => 1, '--file' => 1, '--line-length' => 1],
            'flags' => ['--quiet', '--silent', '--in-place', '--regexp-extended', '--separate', '--unbuffered',
                '--null-data', '--zero-terminated', '--posix', '--debug', '--sandbox', '--follow-symlinks',
                '--binary', '--version', '--help'],
            'shortFlags' => ['-n', '-s', '-r', '-z', '-u', '-E', '-b'],
            'text' => ['-e', '--expression'],
            'textFile' => ['-f', '--file'],
            'positional' => true,
            'stopAtOperand' => false,
            'glued' => ['-i'],
            'judge' => 'sed',
        ],
        '/^[ef]?grep$/' => [
            'values' => ['-e' => 1, '-f' => 1, '-m' => 1, '-A' => 1, '-B' => 1, '-C' => 1, '-d' => 1, '-D' => 1,
                '--regexp' => 1, '--file' => 1, '--max-count' => 1, '--after-context' => 1, '--before-context' => 1,
                '--context' => 1, '--directories' => 1, '--devices' => 1, '--label' => 1, '--binary-files' => 1,
                '--include' => 1, '--exclude' => 1, '--exclude-dir' => 1, '--exclude-from' => 1, '--color' => 0,
                '--colour' => 0],
            'flags' => ['--extended-regexp', '--fixed-strings', '--basic-regexp', '--perl-regexp', '--ignore-case',
                '--no-ignore-case', '--word-regexp', '--line-regexp', '--null-data', '--no-messages',
                '--invert-match', '--version', '--help', '--byte-offset', '--line-number', '--line-buffered',
                '--with-filename', '--no-filename', '--only-matching', '--quiet', '--silent', '--text',
                '--recursive', '--dereference-recursive', '--files-without-match', '--files-with-matches',
                '--count', '--initial-tab', '--null', '--binary', '--unix-byte-offsets'],
            'text' => ['-e', '--regexp'],
            'textFile' => ['-f', '--file'],
            'positional' => true,
            'stopAtOperand' => false,
        ],
        '/^rg$/' => [
            'values' => ['-e' => 1, '-f' => 1, '-g' => 1, '-t' => 1, '-T' => 1, '-m' => 1, '-A' => 1, '-B' => 1,
                '-C' => 1, '-j' => 1, '-M' => 1, '-d' => 1, '-E' => 1, '-r' => 1, '--regexp' => 1, '--file' => 1,
                '--glob' => 1, '--iglob' => 1, '--type' => 1, '--type-not' => 1, '--type-add' => 1,
                '--max-count' => 1, '--max-depth' => 1, '--max-columns' => 1, '--threads' => 1, '--encoding' => 1,
                '--replace' => 1, '--pre' => 1, '--sort' => 1, '--sortr' => 1, '--after-context' => 1,
                '--before-context' => 1, '--context' => 1, '--color' => 1, '--colors' => 1, '--max-filesize' => 1,
                '--ignore-file' => 1, '--path-separator' => 1, '--context-separator' => 1, '--field-match-separator' => 1,
                '--engine' => 1, '--type-clear' => 1, '--dfa-size-limit' => 1, '--regex-size-limit' => 1],
            'flags' => ['--ignore-case', '--smart-case', '--case-sensitive', '--fixed-strings', '--word-regexp',
                '--line-regexp', '--line-number', '--no-line-number', '--count', '--count-matches', '--files',
                '--files-with-matches', '--files-without-match', '--hidden', '--no-ignore', '--no-ignore-vcs',
                '--no-ignore-parent', '--no-ignore-dot', '--no-ignore-global', '--follow', '--json', '--vimgrep',
                '--only-matching', '--invert-match', '--multiline', '--multiline-dotall', '--pcre2', '--no-heading',
                '--heading', '--with-filename', '--no-filename', '--null', '--null-data', '--quiet', '--stats',
                '--unrestricted', '--text', '--trim', '--column', '--no-column', '--pretty', '--byte-offset',
                '--search-zip', '--no-messages', '--one-file-system', '--binary', '--crlf', '--passthru',
                '--type-list', '--version', '--help', '--debug', '--trace', '--no-config', '--sort-files',
                '--max-columns-preview', '--no-unicode', '--block-buffered', '--line-buffered', '--invert-match'],
            'text' => ['-e', '--regexp'],
            'textFile' => ['-f', '--file'],
            'positional' => true,
            'stopAtOperand' => false,
        ],
        '/^jq$/' => [
            'values' => ['-f' => 1, '-L' => 1, '--from-file' => 1, '--indent' => 1, '--arg' => 2, '--argjson' => 2,
                '--slurpfile' => 2, '--rawfile' => 2, '--tab' => 0, '--args' => 0, '--jsonargs' => 0],
            'flags' => ['--raw-output', '--raw-output0', '--compact-output', '--slurp', '--null-input', '--exit-status',
                '--sort-keys', '--join-output', '--ascii-output', '--color-output', '--monochrome-output',
                '--raw-input', '--seq', '--stream', '--stream-errors', '--unbuffered', '--version', '--help',
                '--build-configuration'],
            'text' => [],
            'textFile' => ['-f', '--from-file'],
            'positional' => true,
            'stopAtOperand' => false,
        ],
        '/^perl[\d.]*$/' => [
            'values' => ['-e' => 1, '-E' => 1],
            'text' => ['-e', '-E'],
            'textFile' => [],
            'positional' => false,
            'stopAtOperand' => true,
            'glued' => ['-i', '-I', '-M', '-m', '-x', '-C', '-d', '-D'],
        ],
        '/^php[\d.]*$/' => [
            'values' => ['-r' => 1, '-R' => 1, '-B' => 1, '-E' => 1, '-d' => 1, '-c' => 1, '-f' => 1, '-F' => 1,
                '-z' => 1, '-t' => 1, '-S' => 1],
            'text' => ['-r', '-R', '-B', '-E'],
            'textFile' => [],
            'positional' => false,
            'stopAtOperand' => true,
        ],
        '/^python[\d.]*$/' => [
            'values' => ['-c' => 1, '-m' => 1, '-W' => 1, '-X' => 1],
            'text' => ['-c'],
            'textFile' => [],
            'positional' => false,
            'stopAtOperand' => true,
        ],
        '/^ruby[\d.]*$/' => [
            'values' => ['-e' => 1, '-r' => 1, '-I' => 1, '-C' => 1],
            'text' => ['-e'],
            'textFile' => [],
            'positional' => false,
            'stopAtOperand' => true,
        ],
        '/^node(js)?$/' => [
            'values' => ['-e' => 1, '-p' => 1, '-r' => 1, '--eval' => 1, '--print' => 1, '--require' => 1],
            'text' => ['-e', '-p', '--eval', '--print'],
            'textFile' => [],
            'positional' => false,
            'stopAtOperand' => true,
        ],
    ];

    /** Recursion bound for `sh -c`, `eval` and substitution bodies. */
    private const MAX_DEPTH = 4;

    /** Bound on one word's brace-expansion alternatives. */
    private const MAX_BRACE_ALTERNATIVES = 64;

    /**
     * @param ?string $home the directory `~` and `$HOME` expand to; null reads
     *        `HOME` from the environment the Bash child inherits. An empty or
     *        unknown home makes every `~`/`$HOME` path a denial, never a pass.
     * @param list<string>|\Closure(): list<string> $extraRoots further absolute
     *        directories a command may name, judged exactly like the root — a
     *        worktree agent's private scratch directory, where it writes notes
     *        and verdicts that must outlive its worktree. A closure is asked
     *        for every command, for directories that stop counting when a
     *        link takes their place.
     * @param ?\Closure(): void $workCounter called once per word the judge
     *        examines — the seam a test uses to bound the work on a long line
     *        by count rather than by clock.
     */
    public function __construct(
        private string $root,
        private ?string $home = null,
        private array|\Closure $extraRoots = [],
        private ?\Closure $workCounter = null,
    ) {}

    public function name(): string
    {
        return 'bash-escape-deny';
    }

    public function event(): HookEvent
    {
        return HookEvent::PreToolUse;
    }

    public function matcher(): string
    {
        // The shell roster IS the matcher. `PtyRun` types the same
        // paths at a live prompt that `Bash` spawns them from, so `^Bash$`
        // left the interactive driver outside the jail check entirely.
        // ShellSubjectToolsCompletenessTest pins the construction.
        return '^(?:' . implode('|', ShellSubjectTools::NAMES) . ')$';
    }

    public function execute(HookContext $context): HookResult
    {
        // Every text the call puts through the shell — `command`, and for
        // PtyRun each decoded keystroke step: a `cat /etc/shadow`
        // TYPED at a spawned root shell escapes the workspace just as hard
        // as one spawned directly.
        foreach (ShellSubjectTools::judgedShellTexts($context->toolName, $context->toolArgs) as $command) {
            if (trim($command) === '') {
                continue;
            }

            $offender = $this->scanLine($command, 0);
            if ($offender !== null) {
                return HookResult::deny(
                    "This hook denies Bash paths outside the workspace root: $offender"
                );
            }
        }

        return HookResult::allow();
    }

    /**
     * The first word of $line that names (or may name) a path outside the
     * root, or null.
     *
     * Each command is judged with what the LINE around it says about it: a
     * `-f` script is read only when its sed or awk is the line's one simple
     * command with no substitution (anything else may write the file before
     * it is read: `printf … > s.sed; sed -f s.sed f`), and a shell reading
     * its commands from stdin is judged by where stdin comes from — a pipe,
     * or the inside of a substitution, carries commands nobody can see.
     */
    private function scanLine(string $line, int $depth): ?string
    {
        if ($depth > self::MAX_DEPTH) {
            // Nesting this deep is not something a coding agent writes; refusing
            // is cheaper than a recursion nobody has reasoned about.
            return $line;
        }

        $parsed = ShellWords::parse($line);
        $sole = $depth === 0 && count($parsed->commands) === 1 && !$parsed->hasSubstitution();
        $piped = array_intersect(['|', '|&'], $parsed->operators) !== [];

        foreach ($parsed->commands as $index => $words) {
            $inputs = [];
            foreach ($parsed->redirections as $redirection) {
                if ($redirection['command'] === $index && str_starts_with($redirection['op'], '<') && !isset($redirection['variable'])) {
                    $inputs[] = [$redirection['op'], $redirection['target'] ?? ''];
                }
            }
            $offender = $this->scanCommand($words, $parsed->expandable[$index] ?? [], $depth, [
                'sole' => $sole,
                'stdin' => $depth > 0 || ($piped && $index > 0),
                'inputs' => $inputs,
                'replace' => [],
            ]);
            if ($offender !== null) {
                return $offender;
            }
        }

        foreach ($parsed->redirections as $redirection) {
            $offender = $this->scanRedirection($redirection, $depth);
            if ($offender !== null) {
                return $offender;
            }
        }

        if (!$parsed->complete) {
            // An unterminated quote or here-doc still runs (bash warns and
            // carries on for a here-doc), and the tokenizer's words are only a
            // best effort then — so the raw text gets the old whitespace scan
            // too, split on the operator characters the first version missed.
            foreach (preg_split('/[\s;&|<>()]+/', $line) ?: [] as $raw) {
                $offender = $this->judgeArgument(trim($raw, "\"'`"), true);
                if ($offender !== null) {
                    return $offender;
                }
            }
        }

        return null;
    }

    /**
     * @param list<string> $words
     * @param list<bool>   $expandable
     * @param ScanContext  $context
     */
    private function scanCommand(array $words, array $expandable, int $depth, array $context): ?string
    {
        // Substitution bodies run whatever word they sit in — an assignment, a
        // flag, the command name — so they are judged before anything is skipped.
        foreach ($words as $i => $word) {
            $this->tick();
            if (($expandable[$i] ?? false) === false) {
                continue;
            }
            foreach ($this->substitutionBodies($word) as $body) {
                $offender = $this->scanLine($body, $depth + 1);
                if ($offender !== null) {
                    return $offender;
                }
            }
        }

        $launch = CommandLaunchers::resolve($words);
        foreach ($launch['lines'] as $line) {
            $offender = $this->scanLine($line, $depth + 1);
            if ($offender !== null) {
                return $offender;
            }
        }

        $commandAt = $launch['at'];
        $offender = $this->reassignsTrustedEnv($words, $commandAt, $launch['options'])
            ?? $this->judgeAssignments($words, $commandAt, $launch['options'], $depth);
        if ($offender !== null) {
            return $offender;
        }
        if ($commandAt === null) {
            // Assignments only, or a launcher with nothing to launch
            // (`flock /etc/lock`): its operands are still words bash hands it.
            foreach ($words as $i => $word) {
                $offender = $this->isAssignment($word) ? null : $this->judgeArgument($word, $expandable[$i] ?? false);
                if ($offender !== null) {
                    return $offender;
                }
            }

            return null;
        }

        $offender = $this->builtAtRunTime($words[$commandAt], $expandable[$commandAt] ?? false);
        if ($offender !== null) {
            return $offender;
        }

        $program = basename($words[$commandAt]);
        $context['replace'] = [...$context['replace'], ...$launch['replace']];
        // A launcher that moves the program elsewhere, or one this hook
        // cannot read, leaves a `-f` script's name pointing at an unknown file.
        $context['sole'] = $context['sole'] && !$launch['chdir'] && !$launch['opaque'];

        // `find … -exec CMD … ;`: each command `find` runs is judged as one of
        // its own, and its words are not judged again as `find`'s operands.
        $skip = [];
        if ($program === 'find') {
            foreach ($this->execSlices($words, $commandAt) as [$from, $to]) {
                $offender = $this->scanCommand(
                    array_slice($words, $from, $to - $from),
                    array_slice($expandable, $from, $to - $from),
                    $depth + 1,
                    ['sole' => false, 'stdin' => true, 'inputs' => [], 'replace' => ['{}']],
                );
                if ($offender !== null) {
                    return $offender;
                }
                for ($k = $from; $k <= $to; $k++) {
                    $skip[$k] = true;
                }
            }
        }

        $offender = $this->judgeCommandLines($program, $words, $expandable, $commandAt, $depth, $skip);
        if ($offender !== null) {
            return $offender;
        }

        $analysis = $this->programTexts($program, $words, $commandAt);
        $programText = $analysis['texts'];
        $offender = $this->judgeAnalysis($program, $analysis, $expandable, $context, $words);
        if ($offender !== null) {
            return $offender;
        }

        if (in_array($program, [...self::SHELLS, 'source', '.'], true)) {
            $offender = $this->judgeShell($words, $commandAt, $depth, $context, $launch['feeds'], $skip);
            if ($offender !== null) {
                return $offender;
            }
        }

        if ($launch['opaque'] || !$this->isInert($program)) {
            $offender = $this->judgeLaunchedPrograms($words, $expandable, $commandAt + 1, $skip + $programText, $depth, $context['replace']);
            if ($offender !== null) {
                return $offender;
            }
        }

        foreach ($words as $i => $word) {
            $this->tick();
            $isExpandable = $expandable[$i] ?? false;
            if ($i < $commandAt && $this->isAssignment($word)) {
                continue; // an environment assignment names no file
            }
            if (isset($programText[$i]) || isset($skip[$i])) {
                continue; // a regex, script or inline program — text, not a path
            }

            if ($i === $commandAt) {
                if ($this->isExecutable($word)) {
                    continue;
                }
                $offender = $this->judgeArgument($word, $isExpandable);
                if ($offender !== null) {
                    return $offender;
                }
                continue;
            }

            if ($program === 'cd' && $word === '-') {
                return 'cd - (returns to $OLDPWD, which this hook cannot know)';
            }

            if (str_starts_with($word, '-')) {
                $eq = strpos($word, '=');
                if ($eq !== false) {
                    $offender = $this->judgeArgument(substr($word, $eq + 1), $isExpandable);
                    if ($offender !== null) {
                        return $offender;
                    }
                }
                // A glued short value (`-C/etc`, `-f/etc/x`, `-o//tmp/x`) opens
                // what it names exactly as the separate-word spelling does.
                if (!str_starts_with($word, '--') && strlen($word) > 2 && $this->pathLike(substr($word, 2))) {
                    $offender = $this->judgeArgument(substr($word, 2), $isExpandable);
                    if ($offender !== null) {
                        return $offender;
                    }
                }
                continue;
            }

            if ($program === 'eval') {
                $offender = $this->scanLine($word, $depth + 1);
                if ($offender !== null) {
                    return $offender;
                }
            }

            $offender = $this->judgeArgument($word, $isExpandable);
            if ($offender !== null) {
                return $offender;
            }

            // `dd if=/etc/x of=//tmp/y`, `php -d auto_prepend_file=/etc/x`: an
            // operand spelled `key=value` opens its value.
            if ($i > $commandAt && preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*=(.+)$/s', $word, $m) === 1
                && $this->pathLike($m[1])) {
                $offender = $this->judgeArgument($m[1], $isExpandable);
                if ($offender !== null) {
                    return $offender;
                }
            }
        }

        return null;
    }

    /**
     * Whether a glued or `key=` value may name a path worth judging: one
     * carrying a `/` or starting with `~` or `$`. A value of slashes alone
     * is a delimiter (`-F/`, `cut -d/`), never a file.
     */
    private function pathLike(string $value): bool
    {
        if ($value === '' || trim($value, '/') === '') {
            return false;
        }

        return str_contains($value, '/') || $value[0] === '~' || $value[0] === '$';
    }

    /**
     * The denial for a command NAME bash builds at run time (`$SED …`,
     * `${X} …`, `$(…) …`, a backtick form), or null: the program it runs is
     * unknown, so nothing about its arguments can be judged. Only `$HOME`,
     * `$PWD` and `$TMPDIR`, which this hook resolves or trusts, may build one.
     */
    private function builtAtRunTime(string $word, bool $expandable): ?string
    {
        if (!$expandable) {
            return null;
        }
        $rest = (string) preg_replace('/\$(?:\{(?:HOME|PWD|TMPDIR)\}|(?:HOME|PWD|TMPDIR)(?![A-Za-z0-9_]))/', '', $word);

        return str_contains($rest, '$') || str_contains($rest, '`')
            ? "{$word} (a command name built at run time, so the program it runs is unknown)"
            : null;
    }

    /**
     * Judge a shell (or `source`/`.`) at $at by where its commands come from:
     * the `-c` operand, placed past the options bash reads after `-c`
     * (`bash -c -e 'x'`, `bash -c -- 'x'`), is a command line; a script FILE
     * must not be a stream; and a shell reading its commands from stdin is a
     * denial when stdin is a pipe, a here-document, a descriptor or what
     * `xargs` feeds it — a here-string is judged as the line it is.
     *
     * @param list<string> $words
     * @param ScanContext $context
     * @param array<int, mixed> $skip words judged here, marked so the caller does not judge them as paths
     */
    private function judgeShell(array $words, int $at, int $depth, array $context, bool $feeds, array &$skip): ?string
    {
        $program = basename($words[$at]);
        $shell = $this->shellInvocation($words, $at);
        if ($shell['dashC']) {
            if ($shell['script'] === null) {
                return "{$program} -c with no command line this hook can place";
            }
            $skip[$shell['script']] = true;

            return $this->judgeReplaced($program, $words[$shell['script']], $context['replace'])
                ?? $this->scanLine($words[$shell['script']], $depth + 1);
        }

        if ($shell['script'] !== null && !$shell['stdin']) {
            $script = $words[$shell['script']];
            if ($script === '-' || preg_match('#^/(?:dev|proc)/#', $script) === 1
                || str_contains($script, '<(') || str_contains($script, '>(')) {
                return "{$program} script read from stdin or a stream ({$script})";
            }

            return $this->judgeReplaced($program, $script, $context['replace']);
        }

        if ($feeds) {
            return "{$program} reading the commands xargs feeds it, which this hook cannot see";
        }
        $redirected = false;
        foreach ($context['inputs'] as [$op, $target]) {
            if ($op === '<<<') {
                $offender = $this->scanLine($target, $depth + 1);
                if ($offender !== null) {
                    return $offender;
                }
                $redirected = true;
            } elseif ($op === '<') {
                if (preg_match('#^/(?:dev|proc)/#', $target) === 1 && $target !== '/dev/null') {
                    return "{$program} reading its commands from a stream ({$target})";
                }
                $redirected = true;
            } else {
                return "{$program} reading its commands from a here-document or descriptor this hook cannot see";
            }
        }
        if (!$redirected && $context['stdin']) {
            return "{$program} reading its commands from a pipe or substitution this hook cannot see";
        }

        return null;
    }

    /**
     * How the shell at $at was invoked: whether `-c` (or `-s`) appears among
     * its options, and the index of its first operand — the command line
     * under `-c`, the script file otherwise. Options end at the first word
     * that is not one, or after `--` or `-`; `-o`/`-O` (and `+o`/`+O`) take
     * the next word, and so do `--rcfile` and `--init-file`.
     *
     * @param list<string> $words
     * @return array{dashC: bool, stdin: bool, script: ?int}
     */
    private function shellInvocation(array $words, int $at, ?int $end = null): array
    {
        $dashC = false;
        $stdin = false;
        $count = min(count($words), $end ?? PHP_INT_MAX);
        $i = $at + 1;
        while ($i < $count) {
            $word = $words[$i];
            if ($word === '--' || $word === '-') {
                $i++;

                break;
            }
            if (str_starts_with($word, '--')) {
                $i += in_array($word, ['--rcfile', '--init-file'], true) ? 2 : 1;

                continue;
            }
            if (preg_match('/^[-+][A-Za-z]+$/', $word) !== 1) {
                break;
            }
            $letters = substr($word, 1);
            if ($word[0] === '-') {
                $dashC = $dashC || str_contains($letters, 'c');
                $stdin = $stdin || str_contains($letters, 's');
            }
            $i += 1 + substr_count($letters, 'o') + substr_count($letters, 'O');
        }

        return ['dashC' => $dashC, 'stdin' => $stdin, 'script' => $i < $count ? $i : null];
    }

    /**
     * The denial for a program word that carries what `xargs -I` or
     * `find -exec` substitutes into it ($replace), or null: the text the
     * program then runs comes from stdin or the file system.
     *
     * @param list<string> $replace
     */
    private function judgeReplaced(string $program, string $text, array $replace): ?string
    {
        foreach ($replace as $token) {
            if ($token !== '' && str_contains($text, $token)) {
                return "{$program} program text filled in at run time from {$token}";
            }
        }

        return null;
    }

    /**
     * The denial for a command that reassigns or unsets a {@see TRUSTED_ENV}
     * variable, or null: an assignment before the program (`TMPDIR=/x cmd`,
     * `env TMPDIR=/x cmd`, a bare `TMPDIR=/x`), a launcher option that unsets
     * or sets one or clears the environment (`env -u TMPDIR`, `env --uns=…`,
     * `env -iuTMPDIR`, `env -i`, `strace -E TMPDIR=…`), an operand of a
     * builtin that assigns or unsets the name it is given (`export`, `unset`,
     * `read`, `for`, `printf -v`, glued as `printf -vTMPDIR` too), and a name
     * reference (`declare -n R=TMPDIR`), through which a later plain
     * assignment writes the variable.
     *
     * @param list<string> $words
     * @param list<array{0: string, 1: string, 2: ?string}> $options
     */
    private function reassignsTrustedEnv(array $words, ?int $commandAt, array $options): ?string
    {
        $names = '(?:' . implode('|', self::TRUSTED_ENV) . ')';
        $why = ' (reassigns a variable this hook trusts: $' . implode(', $', self::TRUSTED_ENV) . ')';
        foreach ($options as [$launcher, $option, $value]) {
            if (in_array($option, ['-i', '--ignore-environment'], true) && $launcher === 'env') {
                return "{$launcher} {$option} (clears the environment)" . $why;
            }
            if (in_array($option, ['-u', '--unset', '-E', '--env'], true)
                && preg_match('/^' . $names . '(?:\+?=|$)/', (string) $value) === 1) {
                return "{$launcher} {$option} {$value}" . $why;
            }
        }

        $limit = $commandAt ?? count($words);
        $builtin = $commandAt !== null ? basename($words[$commandAt]) : '';
        $assigning = preg_match(self::ASSIGNING_BUILTIN, $builtin) === 1;
        $reference = false;
        foreach ($words as $i => $word) {
            if ($i < $limit) {
                if (preg_match('/^' . $names . '\+?=/', $word) === 1) {
                    return $word . $why;
                }

                continue;
            }
            if (!$assigning || $i === $commandAt) {
                continue;
            }
            if (preg_match('/^(?:declare|typeset|local)$/', $builtin) === 1 && preg_match('/^-[A-Za-z]*n/', $word) === 1) {
                $reference = true;
            }
            if (preg_match('/^' . $names . '(?:\+?=|$)/', $word) === 1
                || preg_match('/^-[A-Za-z]+' . $names . '$/', $word) === 1
                || ($reference && preg_match('/^[A-Za-z_][A-Za-z0-9_]*=' . $names . '$/', $word) === 1)) {
                return $word . $why;
            }
        }
        if ($reference) {
            return "{$builtin} -n (a name reference this hook cannot follow)" . $why;
        }

        return null;
    }

    /**
     * Judge the environment a command sets for the programs it runs: an
     * assignment before the program, one `env` takes, one `export`-style
     * builtins make, or a bare one. A variable git (or a pager-driven tool)
     * runs as a COMMAND is judged as the command line it is
     * ({@see COMMAND_ENV}: `GIT_PAGER=cat` passes, `GIT_PAGER='sed w /x'`
     * does not); git configuration passed through the environment is denied
     * when it sets a key that runs a command ({@see GIT_EXEC_KEYS}), and so
     * is a config file or exec path git would load from it.
     *
     * @param list<string> $words
     * @param list<array{0: string, 1: string, 2: ?string}> $options
     */
    private function judgeAssignments(array $words, ?int $commandAt, array $options, int $depth): ?string
    {
        $assignments = [];
        foreach ($words as $i => $word) {
            if (($commandAt === null || $i < $commandAt) && $this->isAssignment($word)) {
                $assignments[] = $word;
            }
        }
        if ($commandAt !== null && preg_match('/^(?:export|declare|typeset|local|readonly)$/', basename($words[$commandAt])) === 1) {
            foreach (array_slice($words, $commandAt + 1) as $word) {
                if ($this->isAssignment($word)) {
                    $assignments[] = $word;
                }
            }
        }
        foreach ($options as [, $option, $value]) {
            if (in_array($option, ['-E', '--env'], true) && $value !== null && $this->isAssignment($value)) {
                $assignments[] = $value;
            }
        }

        foreach ($assignments as $assignment) {
            [$name, $value] = explode('=', $assignment, 2);
            $name = rtrim($name, '+');
            if (in_array($name, self::COMMAND_ENV, true)) {
                $offender = $this->scanLine(ltrim($value, '|'), $depth + 1);
                if ($offender !== null) {
                    return $offender;
                }

                continue;
            }
            if (preg_match('/^GIT_CONFIG_KEY_\d+$/', $name) === 1 && $this->isGitExecKey($value)) {
                return "{$assignment} (git configuration that runs a command)";
            }
            if ($name === 'GIT_CONFIG_PARAMETERS') {
                preg_match_all("/'([^'=]+)'/", $value, $keys);
                foreach ($keys[1] as $key) {
                    if ($this->isGitExecKey($key)) {
                        return "{$assignment} (git configuration that runs a command)";
                    }
                }
            }
            if (in_array($name, ['GIT_CONFIG', 'GIT_CONFIG_GLOBAL', 'GIT_CONFIG_SYSTEM', 'GIT_EXEC_PATH'], true)
                && $value !== '/dev/null') {
                return "{$assignment} (git loads configuration or programs from it, which this hook cannot read)";
            }
        }

        return null;
    }

    /** Whether git configuration key $key names a command git runs ({@see GIT_EXEC_KEYS}). */
    private function isGitExecKey(string $key): bool
    {
        return preg_match(self::GIT_EXEC_KEYS, trim($key)) === 1;
    }

    /**
     * Judge the command lines a program runs from its own options: git's
     * (`-c`/`--config-env` overrides of a key that runs a command,
     * `rebase -x`, `bisect run`, `submodule foreach`, `difftool -x`,
     * `filter-branch` filters, `--upload-pack`/`--receive-pack`/`--exec`,
     * `grep -O`, a `config` write of such a key) and `man -P`/`--pager`/
     * `--html`. Each is judged as a line of its own; the words judged are
     * added to $skip so they are not judged again as paths.
     *
     * @param list<string> $words
     * @param list<bool> $expandable
     * @param array<int, mixed> $skip
     */
    private function judgeCommandLines(string $program, array $words, array $expandable, int $commandAt, int $depth, array &$skip): ?string
    {
        $lines = [];
        if ($program === 'man') {
            $lines = $this->optionValues($words, $commandAt + 1, count($words), ['-P', '-H'], ['--pager', '--html']);
        } elseif ($program === 'git') {
            $git = $this->gitCommandLines($words, $commandAt);
            if (is_string($git)) {
                return $git;
            }
            if ($git['run'] !== null) {
                $offender = $this->scanCommand(
                    array_slice($words, $git['run']),
                    array_slice($expandable, $git['run']),
                    $depth + 1,
                    ['sole' => false, 'stdin' => true, 'inputs' => [], 'replace' => []],
                );
                if ($offender !== null) {
                    return $offender;
                }
                for ($k = $git['run']; $k < count($words); $k++) {
                    $skip[$k] = true;
                }
            }
            $lines = $git['lines'];
        }
        foreach ($lines as $at => $line) {
            $skip[$at] = true;
            $offender = $this->scanLine($line, $depth + 1);
            if ($offender !== null) {
                return $offender;
            }
        }

        return null;
    }

    /**
     * The command lines a git invocation runs (keyed by the index of the word
     * carrying each), and where a command it runs as separate words starts
     * (`bisect run CMD …`); or the denial for a configuration override that
     * runs a command.
     *
     * @param list<string> $words
     * @return string|array{lines: array<int, string>, run: ?int}
     */
    private function gitCommandLines(array $words, int $commandAt): string|array
    {
        $count = count($words);
        $i = $commandAt + 1;
        // Global options, up to the subcommand.
        while ($i < $count && str_starts_with($words[$i], '-')) {
            $word = $words[$i];
            if ($word === '-c' || $word === '--config-env' || str_starts_with($word, '--config-env=') || str_starts_with($word, '-c')) {
                $setting = match (true) {
                    $word === '-c', $word === '--config-env' => $words[$i + 1] ?? '',
                    str_starts_with($word, '--config-env=') => substr($word, strlen('--config-env=')),
                    default => substr($word, 2),
                };
                if ($this->isGitExecKey(explode('=', $setting, 2)[0])) {
                    $spelled = $word === '-c' || $word === '--config-env' ? "{$word} {$setting}" : $word;

                    return "git {$spelled} (a configuration override that runs a command)";
                }
                $i += ($word === '-c' || $word === '--config-env') ? 2 : 1;

                continue;
            }
            $takesNext = in_array($word, ['-C', '--git-dir', '--work-tree', '--namespace', '--super-prefix', '--attr-source'], true);
            $i += $takesNext ? 2 : 1;
        }
        $subcommand = $words[$i] ?? '';
        $from = $i + 1;
        $lines = [];
        $run = null;
        switch ($subcommand) {
            case 'rebase':
                $lines = $this->optionValues($words, $from, $count, ['-x'], ['--exec']);
                break;
            case 'difftool':
                $lines = $this->optionValues($words, $from, $count, ['-x'], ['--extcmd']);
                break;
            case 'bisect':
                if (($words[$from] ?? '') === 'run') {
                    $run = $from + 1 < $count ? $from + 1 : null;
                }
                break;
            case 'submodule':
                $at = array_search('foreach', array_slice($words, $from, null, true), true);
                if (is_int($at)) {
                    $rest = array_slice($words, $at + 1);
                    while ($rest !== [] && in_array($rest[0], ['--recursive', '--quiet', '-q'], true)) {
                        array_shift($rest);
                    }
                    $lines[$at] = implode(' ', $rest);
                }
                break;
            case 'filter-branch':
                $lines = $this->optionValues($words, $from, $count, [], ['--env-filter', '--tree-filter', '--index-filter',
                    '--parent-filter', '--msg-filter', '--commit-filter', '--tag-name-filter', '--setup']);
                break;
            case 'clone':
                $lines = $this->optionValues($words, $from, $count, ['-u'], ['--upload-pack']);
                break;
            case 'grep':
                $lines = $this->optionValues($words, $from, $count, [], ['--open-files-in-pager'], true);
                foreach ($words as $at => $word) {
                    if ($at >= $from && preg_match('/^-O(.+)$/s', $word, $m) === 1) {
                        $lines[$at] = $m[1];
                    }
                }
                break;
            case 'instaweb':
                $lines = $this->optionValues($words, $from, $count, ['-d', '-b'], ['--httpd', '--browser']);
                break;
            case 'send-email':
                $lines = $this->optionValues($words, $from, $count, [], ['--sendmail-cmd', '--to-cmd', '--cc-cmd',
                    '--header-cmd', '--smtp-server']);
                break;
            case 'daemon':
                $lines = $this->optionValues($words, $from, $count, [], ['--access-hook']);
                break;
            case 'config':
                $operands = [];
                $reads = false;
                for ($k = $from; $k < $count; $k++) {
                    $word = $words[$k];
                    if (in_array($word, ['-f', '--file', '--blob', '--type', '--default', '--comment', '--value'], true)) {
                        $k++;

                        continue;
                    }
                    if (str_starts_with($word, '-')) {
                        $reads = $reads || preg_match('/^(?:--get|--get-all|--get-regexp|--get-urlmatch|-l|--list|--unset|--unset-all)$/', $word) === 1;

                        continue;
                    }
                    $operands[] = $word;
                }
                $reads = $reads || in_array($operands[0] ?? '', ['get', 'list', 'unset'], true);
                foreach ($operands as $operand) {
                    if (!$reads && count($operands) >= 2 && $this->isGitExecKey($operand)) {
                        return "git config {$operand} (writes a configuration key that runs a command)";
                    }
                }
                break;
            default:
                // fetch, pull, push, ls-remote, archive and the pack plumbing
                // run their remote side through these when the remote is local.
                $lines = $this->optionValues($words, $from, $count, [], ['--upload-pack', '--receive-pack', '--exec']);
        }

        return ['lines' => $lines, 'run' => $run];
    }

    /**
     * The values of the options $short (separate or glued: `-x CMD`,
     * `-xCMD`, a cluster ending in it) and $long (`--exec CMD`,
     * `--exec=CMD`, or any unique-looking abbreviation of at least four
     * characters) among $words[$from..$to), keyed by the index of the word
     * holding each value. With $gluedOnly a long option takes no following
     * word (`--open-files-in-pager[=CMD]`).
     *
     * @param list<string> $words
     * @param list<string> $short
     * @param list<string> $long
     * @return array<int, string>
     */
    private function optionValues(array $words, int $from, int $to, array $short, array $long, bool $gluedOnly = false): array
    {
        $values = [];
        for ($i = $from; $i < $to; $i++) {
            $word = $words[$i];
            if ($word === '--') {
                break;
            }
            if (str_starts_with($word, '--')) {
                $eq = strpos($word, '=');
                $name = $eq === false ? $word : substr($word, 0, $eq);
                $matches = strlen($name) >= 4
                    && array_filter($long, static fn (string $option): bool => str_starts_with($option, $name)) !== [];
                if (!$matches) {
                    continue;
                }
                if ($eq !== false) {
                    $values[$i] = substr($word, $eq + 1);
                } elseif (!$gluedOnly && $i + 1 < $to) {
                    $values[$i + 1] = $words[$i + 1];
                    $i++;
                }

                continue;
            }
            foreach ($short as $option) {
                $letter = $option[1];
                if (preg_match('/^-[A-Za-z]*' . $letter . '(.*)$/s', $word, $m) !== 1) {
                    continue;
                }
                if ($m[1] !== '') {
                    $values[$i] = $m[1];
                } elseif ($i + 1 < $to) {
                    $values[$i + 1] = $words[$i + 1];
                    $i++;
                }

                break;
            }
        }

        return $values;
    }

    /**
     * The `[from, to)` word ranges of the commands a `find` runs with
     * `-exec`, `-execdir`, `-ok` and `-okdir`, each ending before its `;`
     * or `+` (or at the end of the words).
     *
     * @param list<string> $words
     * @return list<array{0: int, 1: int}>
     */
    private function execSlices(array $words, int $commandAt): array
    {
        $slices = [];
        $count = count($words);
        for ($j = $commandAt + 1; $j < $count; $j++) {
            if (!in_array($words[$j], ['-exec', '-execdir', '-ok', '-okdir'], true)) {
                continue;
            }
            $end = $j + 1;
            while ($end < $count && $words[$end] !== ';' && $words[$end] !== '+') {
                $end++;
            }
            $slices[] = [$j + 1, $end];
            $j = $end;
        }

        return $slices;
    }

    /**
     * Whether $program never runs one of its arguments as a command
     * ({@see INERT}, and the non-interpreter rows of {@see PROGRAM_TEXT}).
     */
    private function isInert(string $program): bool
    {
        if (in_array($program, self::INERT, true)) {
            return true;
        }
        $spec = $this->programSpec($program);

        return $spec !== null && !$spec['stopAtOperand'];
    }

    /**
     * FAIL CLOSED for a command whose program is not known to leave its
     * arguments alone: every sed or awk word from $from on may be a program
     * that command launches (`strace sed …`, `ionice -c3 awk …`), so its
     * program text and script files are judged as that program's would be —
     * without exempting the text from the path check — and so is every
     * shell's `-c` line (`runuser -u x -- sh -c '…'`), the value of a `-c`
     * or `--command` option (`su -c '…'`, `script -qc '…'`), and every word
     * that carries a shell operator or names sed, awk or a shell
     * (`watch "sed …"`, `--to-command=…`). The words from the first sed or
     * awk on are judged joined as well, the way a launcher that runs them
     * through `sh -c` would see them.
     *
     * Each program's options are read only up to the next sed, awk or shell
     * word, so the work stays linear in the words however many there are.
     *
     * @param list<string>     $words
     * @param list<bool>       $expandable
     * @param array<int, mixed> $skip word indexes judged elsewhere
     * @param list<string>     $replace what the launcher substitutes into the words
     */
    private function judgeLaunchedPrograms(array $words, array $expandable, int $from, array $skip, int $depth, array $replace): ?string
    {
        $count = count($words);
        $starts = [];
        for ($j = $from; $j < $count; $j++) {
            $name = basename($words[$j]);
            if (isset($this->programSpec($name)['judge']) || in_array($name, self::SHELLS, true)) {
                $starts[] = $j;
            }
        }
        // A launcher that substitutes into its words (`parallel`, an `xargs`
        // this hook could not read) may fill a `{}` in anywhere.
        $context = ['sole' => false, 'stdin' => true, 'inputs' => [], 'replace' => [...$replace, '{}']];
        $firstJudged = null;
        $next = 0;
        for ($j = $from; $j < $count; $j++) {
            $this->tick();
            if (isset($skip[$j])) {
                continue;
            }
            while ($next < count($starts) && $starts[$next] <= $j) {
                $next++;
            }
            $end = $starts[$next] ?? $count;
            $word = $words[$j];
            $name = basename($word);

            if (in_array($name, self::SHELLS, true)) {
                $shell = $this->shellInvocation($words, $j, $end);
                if ($shell['dashC'] && $shell['script'] === null) {
                    return "{$name} -c with no command line this hook can place";
                }
                if ($shell['dashC']) {
                    $script = $words[$shell['script']];
                    $offender = $this->judgeReplaced($name, $script, $context['replace']) ?? $this->scanLine($script, $depth + 1);
                    if ($offender !== null) {
                        return $offender;
                    }
                }

                continue;
            }

            if (isset($this->programSpec($name)['judge'])) {
                $firstJudged ??= $j;
                $offender = $this->judgeAnalysis($name, $this->programTexts($name, $words, $j, $end), $expandable, $context, $words);
                if ($offender !== null) {
                    return $offender;
                }

                continue;
            }

            // `-c` alone or ending a short cluster (`su -c`, `script -qc`); a
            // longer single-dash word is a find-style option (`-exec`).
            if (preg_match('/^(?:-[A-Za-z]{0,2}c|--command|--session-command)$/', $word) === 1 && $j + 1 < $count
                && !isset($skip[$j + 1])) {
                $offender = $this->scanLine($words[$j + 1], $depth + 1);
                if ($offender !== null) {
                    return $offender;
                }
            }
            $value = str_starts_with($word, '-') && str_contains($word, '=')
                ? substr($word, (int) strpos($word, '=') + 1)
                : $word;
            if (preg_match('/[;&|<>`\n]|\$\(/', $value) === 1
                || (preg_match('/\s/', $value) === 1 && $this->namesALaunchedProgram($value))) {
                $offender = $this->scanLine($value, $depth + 1);
                if ($offender !== null) {
                    return $offender;
                }
            }
        }

        if ($firstJudged !== null) {
            $offender = $this->scanLine(implode(' ', array_slice($words, $firstJudged)), $depth + 1);
            if ($offender !== null) {
                return $offender;
            }
        }

        return null;
    }

    /** Whether the command line $text has a sed, awk or shell word anywhere. */
    private function namesALaunchedProgram(string $text): bool
    {
        foreach (ShellWords::parse($text)->commands as $words) {
            foreach ($words as $word) {
                $name = basename($word);
                if (isset($this->programSpec($name)['judge']) || in_array($name, self::SHELLS, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** One unit of judging work, counted for the test that bounds it. */
    private function tick(): void
    {
        if ($this->workCounter !== null) {
            ($this->workCounter)();
        }
    }

    /**
     * @param array{command: int, fd: ?string, op: string, target: ?string} $redirection
     */
    private function scanRedirection(array $redirection, int $depth): ?string
    {
        $target = $redirection['target'] ?? '';
        if ($target === '') {
            return null;
        }

        switch ($redirection['op']) {
            case '<<':
            case '<<-':
                return null; // a here-doc delimiter, not a path
            case '<<<':
                // A here-string is data on stdin; only a substitution in it runs.
                foreach ($this->substitutionBodies($target) as $body) {
                    $offender = $this->scanLine($body, $depth + 1);
                    if ($offender !== null) {
                        return $offender;
                    }
                }

                return null;
            case '>&':
            case '<&':
                if (preg_match('/^(?:\d+-?|-)$/', $target) === 1) {
                    return null; // fd duplication or close
                }
                break;
        }

        foreach ($this->substitutionBodies($target) as $body) {
            $offender = $this->scanLine($body, $depth + 1);
            if ($offender !== null) {
                return $offender;
            }
        }

        // ShellWords does not record per-target expandability; a redirection
        // target is judged as expandable so `> ~/x` and `> $HOME/x` are read.
        return $this->judgeArgument($target, true);
    }

    /**
     * Judge one word bash will hand a program (or open itself): null when it
     * stays inside the root, the offending spelling otherwise.
     */
    private function judgeArgument(string $word, bool $expandable): ?string
    {
        if ($word === '') {
            return null;
        }

        foreach ($this->braceAlternatives($word, $expandable) as $candidate) {
            if ($this->judgePath($candidate, $expandable) !== null) {
                return $word;
            }
        }

        return null;
    }

    private function judgePath(string $word, bool $expandable): ?string
    {
        $path = $word;

        if (str_starts_with($path, '~')) {
            $slash = strpos($path, '/');
            $user = $slash === false ? substr($path, 1) : substr($path, 1, $slash - 1);
            if ($user !== '') {
                return $word; // `~user`: another account's home is never inside the root
            }
            $home = $this->homeDir();
            if ($home === null) {
                return $word;
            }
            $path = $home . ($slash === false ? '' : substr($path, $slash));
        }

        if ($expandable && str_contains($path, '$')) {
            if (preg_match('/\$(?:\{OLDPWD\}|OLDPWD(?![A-Za-z0-9_]))/', $path) === 1) {
                return $word; // the directory before Bash's `cd ROOT`, unknowable here
            }
            $home = $this->homeDir();
            $path = (string) preg_replace_callback(
                '/\$(?:\{(HOME|PWD)\}|(HOME|PWD)(?![A-Za-z0-9_]))/',
                function (array $m) use ($home): string {
                    $name = $m[1] !== '' ? $m[1] : $m[2];
                    // An unknown home must not expand to '' (that would
                    // judge `$HOME/.ssh` as `/.ssh`); a NUL marks the word
                    // unresolvable so the check below denies it.
                    return $name === 'PWD' ? $this->root : ($home ?? "\0");
                },
                $path,
            );
            if (str_contains($path, "\0")) {
                return $word;
            }
        }

        if (in_array($path, self::SAFE_DEVICES, true) || preg_match('#^/dev/fd/\d+$#', $path) === 1) {
            return null;
        }

        $unresolved = $expandable && (str_contains($path, '$') || str_contains($path, '`'));
        if ($unresolved && $this->hasDotDot($path)) {
            // `$(pwd)/..`, `$X/../..`: the base is unknown, so `..` beside it
            // cannot be proven to stay inside.
            return $word;
        }

        // On a Windows host, Windows spellings (`C:/x`, `C:\x`, `\x`, `..\x`)
        // leave the root without a leading `/`, and lexicalResolve() speaks
        // only `/`. A lone `\` or `\\` is a delimiter (`cut -d'\'`), not a
        // path; off Windows a backslash is never a separator.
        $windows = \DIRECTORY_SEPARATOR === '\\';
        $windowsAnchored = $windows
            && (preg_match('#^[A-Za-z]:#', $path) === 1 || preg_match('#^\\\\+[^\\\\]#', $path) === 1);
        if ($windows && !$windowsAnchored && str_contains($path, '\\')) {
            if (preg_match('#^\\\\+$#', $path) === 1) {
                return null;
            }
            // `/c/Users/me\.ssh`, `sub\..\..\x`: Git Bash opens a backslash as a
            // separator, so judge the `/` spelling through the arms below
            // rather than calling an unanchored backslash path relative.
            $path = str_replace('\\', '/', $path);
        }
        if ($windowsAnchored) {
            foreach ($this->roots() as $root) {
                if (\SugarCraft\Core\Util\WindowsPath::isAbsolute($root)
                    && \SugarCraft\Core\Util\WindowsPath::within($root, $path) !== null) {
                    return null;
                }
            }

            return $word;
        }

        if (!str_starts_with($path, '/') && !$this->hasDotDot($path)) {
            // A plain relative word stays inside the root by construction; a
            // word that STARTS with an unknown expansion cannot be judged.
            return null;
        }

        $resolved = $this->lexicalResolve($this->root, $path);
        foreach ($this->roots() as $root) {
            if ($this->within($root, $resolved)) {
                return null;
            }
        }

        return $word;
    }

    private function isAssignment(string $word): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*\+?=/', $word) === 1;
    }

    /**
     * The words of a command that are PROGRAM TEXT for the program it runs
     * ({@see PROGRAM_TEXT}), keyed by word index, with the text each carries:
     * option values like `sed -e X`, words carrying glued text (`-e'…'`,
     * `--expression=…`), and the positional program of awk/sed/grep/rg/jq.
     * Beside them, the script FILES a `-f`/`--file`/`-i` names (by the index
     * of the word carrying the name), and the reason a judged tool's command
     * line cannot be read at all.
     *
     * Two passes, on purpose. GNU tools permute their options, so whether
     * the first operand is the program is only known once every option has
     * been read: `grep /etc/x -e y` and `sed -n /etc/x -e p` take their
     * program from `-e`, and `/etc/x` is a file. A long option is matched by
     * unique GNU prefix; one the table still cannot place leaves the arity —
     * and whether it names the program — unknown, so for sed and awk that is
     * a refusal, and for the others no operand is taken as program text:
     * every operand is judged as a path.
     *
     * sed and awk with NO program in their words (`xargs sed -n`, `xargs -0
     * awk`), or with a program option missing its value (`xargs sed -n -e`,
     * `xargs sed -f`), are refused too: the program would be whatever
     * arrives after the last word, which is stdin under `xargs`.
     *
     * Words from $end on belong to another program and are not read.
     *
     * @param list<string> $words
     * @return array{texts: array<int, string>, files: list<array{0: int, 1: string, 2: bool}>, refuse: ?string}
     */
    private function programTexts(string $program, array $words, int $commandAt, int $end = PHP_INT_MAX): array
    {
        $result = ['texts' => [], 'files' => [], 'refuse' => null];
        $spec = $this->programSpec($program);
        if ($spec === null) {
            return $result;
        }

        $judged = isset($spec['judge']);
        $longs = [...array_filter(array_keys($spec['values']), static fn (string $o): bool => str_starts_with($o, '--')), ...($spec['flags'] ?? [])];
        $operands = [];
        $programGiven = false;
        $unknownOption = false;
        $endOfOptions = false;
        $informational = false;
        $count = min(count($words), $end);
        $i = $commandAt + 1;
        while ($i < $count) {
            $this->tick();
            $word = $words[$i];
            $informational = $informational || in_array($word, ['--version', '--help'], true);
            if (!$endOfOptions && $word === '--') {
                $endOfOptions = true;
                $i++;

                continue;
            }
            if (!$endOfOptions && str_starts_with($word, '-') && $word !== '-') {
                if (str_starts_with($word, '--')) {
                    $eq = strpos($word, '=');
                    $next = $this->longOption(
                        $spec,
                        $longs,
                        $eq === false ? $word : substr($word, 0, $eq),
                        $eq === false ? null : substr($word, $eq + 1),
                        $i,
                        $words,
                        $result,
                        $programGiven,
                    );
                    if ($result['refuse'] !== null) {
                        return $result;
                    }
                    if ($next === null) {
                        if ($judged) {
                            $result['refuse'] = "{$program} option {$word} it cannot read";

                            return $result;
                        }
                        $unknownOption = true;
                        $next = $i + 1;
                    }
                    $i = $next;

                    continue;
                }

                // A short cluster (`-ne`, `-lne`, `-F:`): the first
                // value-taking letter takes the rest of the word, or the
                // next word when nothing follows it.
                $letters = substr($word, 1);
                $length = strlen($letters);
                $next = $i + 1;
                for ($k = 0; $k < $length; $k++) {
                    $option = '-' . $letters[$k];
                    if (isset($spec['refuse'][$option])) {
                        $result['refuse'] = $spec['refuse'][$option];

                        return $result;
                    }
                    if (in_array($option, $spec['glued'] ?? [], true)) {
                        break;
                    }
                    $glued = $k + 1 < $length;
                    if ($option === ($spec['longVia'] ?? null)) {
                        // `awk -W source=…` / `-Wsource=…` is `--source=…`.
                        $valueAt = $glued ? $i : $i + 1;
                        $long = $glued ? substr($letters, $k + 1) : ($words[$i + 1] ?? '');
                        $eq = strpos($long, '=');
                        $next = $this->longOption(
                            $spec,
                            $longs,
                            '--' . ($eq === false ? $long : substr($long, 0, $eq)),
                            $eq === false ? null : substr($long, $eq + 1),
                            $valueAt,
                            $words,
                            $result,
                            $programGiven,
                        );
                        if ($result['refuse'] !== null) {
                            return $result;
                        }
                        if ($next === null) {
                            $result['refuse'] = "{$program} option {$option} {$long} it cannot read";

                            return $result;
                        }

                        break;
                    }
                    if (!isset($spec['values'][$option])) {
                        if ($judged && !in_array($option, $spec['shortFlags'] ?? [], true)) {
                            $result['refuse'] = "{$program} option {$option} it cannot read";

                            return $result;
                        }

                        continue;
                    }
                    $values = $spec['values'][$option] - ($glued ? 1 : 0);
                    $valueAt = $glued ? $i : $i + 1;
                    $value = $glued ? substr($letters, $k + 1) : ($words[$i + 1] ?? null);
                    $this->noteOption($spec, $option, $value, $valueAt, $result, $programGiven);
                    $next = $i + 1 + max(0, $values);

                    break;
                }
                $i = $next;

                continue;
            }

            $operands[] = $i;
            if ($spec['stopAtOperand']) {
                break;
            }
            $i++;
        }

        if ($spec['positional'] && !$programGiven && !$unknownOption && $operands !== []) {
            $result['texts'][$operands[0]] = $words[$operands[0]];
        }
        if ($judged && $result['refuse'] === null && !$programGiven && $operands === [] && !$informational) {
            $result['refuse'] = "{$program} with no program among its words (it would come from stdin or xargs)";
        }

        return $result;
    }

    /**
     * Read the long option $name (abbreviated or not) at word $at, whose
     * value is $inline when glued with `=`: notes what it carries into
     * $result and answers the index past it, or null when the option is not
     * one this row can place.
     *
     * @param ProgramSpec $spec
     * @param list<string> $longs
     * @param list<string> $words
     * @param array{texts: array<int, string>, files: list<array{0: int, 1: string, 2: bool}>, refuse: ?string} $result
     */
    private function longOption(array $spec, array $longs, string $name, ?string $inline, int $at, array $words, array &$result, bool &$programGiven): ?int
    {
        $name = CommandLaunchers::longName($name, $longs);
        if ($name === null) {
            return null;
        }
        if (isset($spec['refuse'][$name])) {
            $result['refuse'] = $spec['refuse'][$name];

            return $at + 1;
        }
        $values = $spec['values'][$name] ?? 0;
        if ($inline !== null) {
            $this->noteOption($spec, $name, $inline, $at, $result, $programGiven);

            return $at + 1 + max(0, $values - 1);
        }
        $this->noteOption($spec, $name, $values > 0 ? ($words[$at + 1] ?? null) : null, $at + 1, $result, $programGiven);

        return $at + 1 + $values;
    }

    /**
     * Record what option $option (canonical spelling) carries: program text
     * at word $valueAt, or a script file to read, or that the program is
     * given by an option at all.
     *
     * @param ProgramSpec $spec
     * @param array{texts: array<int, string>, files: list<array{0: int, 1: string, 2: bool}>, refuse: ?string} $result
     */
    private function noteOption(array $spec, string $option, ?string $value, int $valueAt, array &$result, bool &$programGiven): void
    {
        $carriesProgram = in_array($option, [...$spec['text'], ...$spec['textFile'], ...($spec['include'] ?? [])], true);
        if ($value === null && $carriesProgram && isset($spec['judge'])) {
            $result['refuse'] = ($spec['judge']) . " option {$option} with no value (its program would come from stdin or xargs)";

            return;
        }
        if (in_array($option, $spec['text'], true)) {
            $programGiven = true;
            if ($value !== null) {
                $result['texts'][$valueAt] = $value;
            }
        }
        if (in_array($option, $spec['textFile'], true)) {
            $programGiven = true;
        }
        $include = in_array($option, $spec['include'] ?? [], true);
        if ($value !== null && ($include || in_array($option, $spec['textFile'], true))) {
            $result['files'][] = [$valueAt, $value, $include];
        }
    }

    /**
     * Judge what {@see programTexts()} found for $program: the refusal, each
     * program text, and — for sed and awk — each script file. Text or a file
     * name carrying what `xargs -I` or `find -exec` substitutes is a denial:
     * the program is then filled in at run time.
     *
     * @param array{texts: array<int, string>, files: list<array{0: int, 1: string, 2: bool}>, refuse: ?string} $analysis
     * @param list<bool> $expandable
     * @param ScanContext $context
     * @param list<string> $words the command's words
     */
    private function judgeAnalysis(string $program, array $analysis, array $expandable, array $context, array $words): ?string
    {
        if ($analysis['refuse'] !== null) {
            return $analysis['refuse'];
        }
        $kind = $this->programSpec($program)['judge'] ?? null;
        if ($kind === null) {
            return null;
        }
        foreach ([...$analysis['texts'], ...array_column($analysis['files'], 1)] as $text) {
            $offender = $this->judgeReplaced($program, $text, $context['replace']);
            if ($offender !== null) {
                return $offender;
            }
        }
        foreach ($analysis['texts'] as $textAt => $text) {
            // The quoting of the word carrying the script decides whether bash
            // expanded it before the program ever saw it, so that flag belongs
            // to the paths the script names.
            $offender = $this->judgeProgramText($kind, $text, $expandable[$textAt] ?? false);
            if ($offender !== null) {
                return $offender;
            }
        }
        foreach ($analysis['files'] as [$fileAt, $file, $include]) {
            $offender = $this->judgeScriptFile($kind, $file, $include, $expandable[$fileAt] ?? false, $context['sole'], $words);
            if ($offender !== null) {
                return $offender;
            }
        }

        return null;
    }

    /**
     * Judge a sed or awk script FILE by what it holds. Its text is the
     * program as surely as an inline one, so it is read when that is sound:
     * a file inside the root that exists now, named by a sed or awk that is
     * the WHOLE command line — one simple command, no substitution, no
     * launcher that changes directory ($sole). Anything else may write the
     * file or move the directory before sed reads it (`printf 'w /x' > s.sed;
     * sed -f s.sed f`, `cd sub; sed -f s.sed f`, `bash -c 'cd sub && …'`,
     * `env -C sub sed …`), and that is decided from the parsed commands,
     * never from the raw text. Stdin, a descriptor or a substitution
     * (`-f -`, `-f /dev/stdin`, `-f <(…)`), a name built at run time, a
     * missing, unreadable or oversized file: all denials, since the program
     * is then unknown. An awk `-i` library is looked up as gawk does, `NAME`
     * then `NAME.awk`, and one that is not in the root may be a library gawk
     * itself ships ({@see GAWK_LIBRARIES}: `gawk -i inplace`).
     *
     * What this cannot see is a writer outside the call: a background job an
     * earlier Bash call left running can still rewrite the file between this
     * read and sed's.
     *
     * @param list<string> $words the command's words
     */
    private function judgeScriptFile(string $kind, string $file, bool $include, bool $expandable, bool $sole, array $words): ?string
    {
        if ($file === '' || $file === '-' || preg_match('#^/(?:dev|proc)/#', $file) === 1) {
            return "{$kind} program read from stdin or a stream ({$file})";
        }
        if (str_contains($file, '<(') || str_contains($file, '>(')
            || ($expandable && (str_contains($file, '$') || str_contains($file, '`')))) {
            return "{$kind} program file named at run time ({$file})";
        }
        $offender = $this->judgeArgument($file, $expandable);
        if ($offender !== null) {
            return $offender;
        }
        if (!$sole) {
            return "{$kind} program file read where another command, or a change of directory, may come first ({$file})";
        }
        if ($kind === 'awk' && !str_contains($file, '/')
            && (getenv('AWKPATH') !== false || preg_grep('/^AWKPATH\+?=/', $words) !== [])) {
            // gawk looks a bare name up along $AWKPATH, so the file in the
            // root may not be the one it runs.
            return "{$kind} program file looked up along \$AWKPATH ({$file})";
        }

        $path = $file;
        if (str_starts_with($path, '~')) {
            $home = $this->homeDir();
            if ($home === null || !str_starts_with($path, '~/')) {
                return "{$kind} program file it cannot read ({$file})";
            }
            $path = $home . substr($path, 1);
        } elseif (!str_starts_with($path, '/')) {
            $path = $this->root . '/' . $path;
        }
        if ($include && !is_file($path) && is_file($path . '.awk')) {
            $path .= '.awk';
        } elseif ($include && !is_file($path) && in_array($file, self::GAWK_LIBRARIES, true)) {
            return null;
        }
        // Read only through the jail: a link in the root to `/dev/stdin` or a
        // file elsewhere is not a script this judge may open, and a FIFO is
        // not a regular file (reading one would block the hook).
        $resolved = null;
        foreach ([$this->root, ...$this->extraRoots()] as $root) {
            $resolved = \SugarCraft\Core\Util\PathJail::resolve($root, $path);
            if ($resolved !== null) {
                break;
            }
        }
        $size = $resolved !== null && is_file($resolved) && is_readable($resolved) ? filesize($resolved) : false;
        $text = $resolved !== null && $size !== false && $size <= self::MAX_SCRIPT_BYTES ? file_get_contents($resolved) : false;
        if ($text === false) {
            return "{$kind} program file it cannot read ({$file})";
        }

        // A file's text is never shell-expanded: `$HOME` in it is literal.
        return $this->judgeProgramText($kind, $text, false);
    }

    /**
     * The {@see PROGRAM_TEXT} row for $program, or null.
     *
     * @return ?ProgramSpec
     */
    private function programSpec(string $program): ?array
    {
        foreach (self::PROGRAM_TEXT as $pattern => $candidate) {
            if (preg_match($pattern, $program) === 1) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Judge the files $text opens on its own as $kind (`sed` or `awk`)
     * program text: the first one outside the root, or the reason the text
     * is refused outright. $expandable says how the word carrying the text
     * was quoted: bash expanded `$HOME` inside double quotes before the
     * program saw it, while a single-quoted script really does open the
     * verbatim name (a literal `$HOME/x` is a relative file beside the root).
     */
    private function judgeProgramText(string $kind, string $text, bool $expandable): ?string
    {
        $verdict = $kind === 'sed' ? ProgramTextTargets::sed($text) : ProgramTextTargets::awk($text);
        if ($verdict['escape'] !== null) {
            return $verdict['escape'];
        }
        foreach ($verdict['paths'] as $path) {
            $offender = $this->judgeArgument($path, $expandable);
            if ($offender !== null) {
                return $offender;
            }
        }

        return null;
    }

    private function isExecutable(string $word): bool
    {
        return str_starts_with($word, '/') && is_file($word) && is_executable($word);
    }

    /**
     * The command text inside every `$(…)`, `<(…)`, `>(…)` and backtick
     * substitution in $word (outermost only; {@see scanLine()} recurses).
     *
     * @return list<string>
     */
    private function substitutionBodies(string $word): array
    {
        $bodies = [];
        $length = strlen($word);
        for ($i = 0; $i < $length; $i++) {
            $char = $word[$i];
            if ($char === '`') {
                $end = strpos($word, '`', $i + 1);
                $bodies[] = substr($word, $i + 1, $end === false ? null : $end - $i - 1);
                if ($end === false) {
                    break;
                }
                $i = $end;
                continue;
            }
            if (($char === '$' || $char === '<' || $char === '>') && ($word[$i + 1] ?? '') === '(') {
                if ($char === '$' && ($word[$i + 2] ?? '') === '(') {
                    continue; // `$((…))` is arithmetic, not a command
                }
                $level = 0;
                for ($j = $i + 1; $j < $length; $j++) {
                    if ($word[$j] === '(') {
                        $level++;
                    } elseif ($word[$j] === ')' && --$level === 0) {
                        break;
                    }
                }
                $bodies[] = substr($word, $i + 2, $j - $i - 2);
                $i = $j;
            }
        }

        return $bodies;
    }

    /**
     * One level of brace expansion: `{/etc/shadow,}` yields `/etc/shadow` and
     * the empty word. Sequences (`{1..3}`) and nested braces come back as the
     * literal word, which {@see judgePath()} then reads as written.
     *
     * @return list<string>
     */
    private function braceAlternatives(string $word, bool $expandable): array
    {
        if (!$expandable || preg_match('/^(.*?)\{([^{}]*,[^{}]*)\}(.*)$/s', $word, $m) !== 1) {
            return [$word];
        }

        $out = [];
        foreach (explode(',', $m[2]) as $alternative) {
            foreach ($this->braceAlternatives($m[1] . $alternative . $m[3], true) as $expanded) {
                $out[] = $expanded;
                if (count($out) >= self::MAX_BRACE_ALTERNATIVES) {
                    return $out;
                }
            }
        }

        return $out;
    }

    private function homeDir(): ?string
    {
        $home = $this->home ?? \SugarCraft\Code\Support\HomeDirectory::resolved();
        if ($home === null || $home === '') {
            return null;
        }
        // A Windows home (USERPROFILE, `C:\Users\me`) is judged by the
        // Windows arm of the containment check, like any drive-anchored path.
        if (\DIRECTORY_SEPARATOR === '\\' && \SugarCraft\Core\Util\WindowsPath::isAbsolute($home)) {
            return rtrim($home, '/\\');
        }
        if (!str_starts_with($home, '/')) {
            return null;
        }

        return rtrim($home, '/') ?: '/';
    }

    /**
     * The root and every extra root, each as written AND as resolved: a path
     * spelled through the symlinked form (`/home/me/proj` when `/home` links
     * to `/data/home`) is as inside as the canonical one.
     *
     * @return list<string>
     */
    private function roots(): array
    {
        $roots = [];
        foreach ([$this->root, ...$this->extraRoots()] as $root) {
            $written = $this->normalize($root);
            $real = realpath($root);
            $roots[] = $written;
            if ($real !== false && $real !== $written) {
                $roots[] = $real;
            }
        }

        return $roots;
    }

    /** @return list<string> */
    private function extraRoots(): array
    {
        return $this->extraRoots instanceof \Closure ? ($this->extraRoots)() : $this->extraRoots;
    }

    private function hasDotDot(string $path): bool
    {
        $separators = \DIRECTORY_SEPARATOR === '\\' ? '#[/\\\\]#' : '#/#';
        foreach (preg_split($separators, $path) ?: [] as $part) {
            if ($part === '..') {
                return true;
            }
        }

        return false;
    }

    /**
     * Lexically resolve a token against the root WITHOUT touching the
     * filesystem (the target may not exist yet), collapsing `.` and `..`.
     */
    private function lexicalResolve(string $root, string $token): string
    {
        $base = str_starts_with($token, '/') ? $token : $root . '/' . $token;

        return $this->normalize($base);
    }

    private function normalize(string $path): string
    {
        $isAbsolute = str_starts_with($path, '/');
        $stack = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($stack);
                continue;
            }
            $stack[] = $part;
        }

        return ($isAbsolute ? '/' : '') . implode('/', $stack);
    }

    private function within(string $root, string $path): bool
    {
        return $path === $root || str_starts_with($path, $root . '/');
    }
}
