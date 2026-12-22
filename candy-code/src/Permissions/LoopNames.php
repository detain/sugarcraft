<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Support\ProcessContainment;

/**
 * Which names a loop, or anything else that sets a variable
 * ({@see ShellAssignments}), may have when the line runs unasked.
 *
 * `for f in …` sets a variable, and some variables steer bash or the programs
 * it starts: `for PATH in ./tools; do ls; done` runs the project's own `ls`, a
 * loop named `IFS` splits every later word at other places, and one named
 * `HOME` hands git another configuration. A name that is in the environment of
 * the shell is passed on to every program, whatever it is called. That
 * environment is not candy-code's own: the shell also gets
 * {@see ProcessContainment::NONINTERACTIVE_ENV}, so a loop named `GIT_PAGER`
 * hands git a command to run.
 */
final class LoopNames
{
    /**
     * Holds the last word of the command that ran before, whatever the loop put
     * there. A loop that only counts is often called that (`for _ in 1 2 3`), so
     * it is allowed, and `$_` can be anything.
     */
    public const LAST_WORD = '_';

    /** What bash reads or sets by itself, or evaluates when it is set (`SECONDS`). */
    private const SPECIAL = '/^(?:BASH.*|COMP_.*|LC_.*|READLINE_.*|PROMPT_.*|EPOCH.*|PS[0-9]'
        . '|CDPATH|CHILD_MAX|COLUMNS|COMPREPLY|COPROC.*|DIRSTACK|EMACS|ENV|EUID|EXECIGNORE|FCEDIT|FIGNORE|FUNCNAME|FUNCNEST'
        . '|GLOBIGNORE|GLOBSORT|GROUPS|HISTCMD|HISTCONTROL|HISTFILE|HISTFILESIZE|HISTIGNORE|HISTSIZE|HISTTIMEFORMAT'
        . '|HOME|HOSTFILE|HOSTNAME|HOSTTYPE|IFS|IGNOREEOF|INPUTRC|INSIDE_EMACS|LANG|LANGUAGE|LINENO|LINES'
        . '|MACHTYPE|MAIL|MAILCHECK|MAILPATH|MAPFILE|OLDPWD|OPTARG|OPTERR|OPTIND|OSTYPE|PATH|PIPESTATUS|POSIXLY_CORRECT|PPID|PWD'
        . '|RANDOM|REPLY|SECONDS|SHELL|SHELLOPTS|SHLVL|SRANDOM|TERM|TERMCAP|TERMINFO|TEXTDOMAIN|TEXTDOMAINDIR|TIMEFORMAT|TMOUT|TMPDIR|TZ'
        . '|UID|USERPROFILE|auto_resume|histchars|ignoreeof)$/D';

    /**
     * What programs read, dynamic loader and language runtimes included. Nobody
     * may have exported these yet, but a startup file of the shell can.
     */
    private const OBEYED = '/^(?:GIT_.*|SSH_.*|GPG_.*|LD_.*|DYLD_.*|GCONV_PATH|LOCPATH|NLSPATH|MALLOC_.*|GLIBC_.*|TZDIR'
        . '|(?:.*_)?(?:PAGER|ASKPASS|EDITOR|PROXY)|VISUAL|BROWSER|LESS.*|MANPATH|LS_.*|GREP_.*|RIPGREP_.*|AWKPATH|AWKLIBPATH|GAWK_.*'
        . '|XDG_.*|PYTHON.+|PERL.+|RUBY.+|NODE_.*|NPM_.*|COMPOSER_.*|PHPRC|PHP_INI_SCAN_DIR|JAVA_.*|DEBIAN_.*|SYSTEMD_.*|SHELL_.*|SUGAR_PTY_.*)$/iD';

    private function __construct()
    {
    }

    /** Is $name an identifier that means nothing to bash or to a program it starts? */
    public static function isPlain(string $name): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $name) === 1
            && ($name === self::LAST_WORD || (preg_match(self::SPECIAL, $name) !== 1
                && preg_match(self::OBEYED, $name) !== 1 && !self::isExported($name)));
    }

    /** Does the shell get $name from candy-code, or export every variable it sets? */
    private static function isExported(string $name): bool
    {
        // The environment every shape of the Bash tool starts its shell with.
        $child = ProcessContainment::scrubbedEnv();

        return getenv($name) !== false || \array_key_exists($name, $child)
            || \in_array('allexport', explode(':', $child['SHELLOPTS'] ?? ''), true);
    }
}
