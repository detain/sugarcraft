<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\Tools\Sandbox\JailPaths;

/**
 * The options {@see ReadOnlyCommands} accepts for the commands that can also
 * write a file, run a program or reach a network when told to.
 *
 * Every list says what is ALLOWED. Left out on purpose, with what it would do,
 * so nobody adds one in passing: `sort -o` (writes), `-T` (writes temporary
 * files where it is told), `--compress-program` (runs), `--files0-from` and
 * `--random-source` (read files the line does not show as operands);
 * `tree -o` / `-R` (write), `--fromfile`; `file -C` (writes), `-z` (runs a
 * decompressor), `-f` / `-m` (read other files), `-p` (sets file times);
 * `rg --pre` / `--hostname-bin` / `-z` (run); `ag --pager` (runs);
 * `git … --output` (writes), `--ext-diff`, `--textconv`, `--filters`,
 * `--show-signature` and `git grep -O` (run); `composer --working-dir`;
 * `npm --registry`, `--userconfig`, `--git`, `--script-shell` and every
 * `--@scope:registry` (reach another host, or run).
 */
final class ReadOnlyOptions
{
    /** What {@see CommandOptions::read()} is asked, by command. */
    private const SPECS = [
        'ag' => [
            'flags' => 'acHilnoQsStuUvw',
            'optional' => 'ABC',
            'valued' => 'Gm',
            'long' => 'ignore-case case-sensitive smart-case literal fixed-strings invert-match word-regexp files-with-matches files-without-matches'
                . ' count hidden all-text all-types color nocolor group nogroup heading noheading break nobreak numbers nonumbers column'
                . ' vimgrep silent stats filename nofilename only-matching unrestricted nopager',
            'longValued' => 'ignore ignore-dir depth max-count file-search-regex',
        ],
        'composer' => [
            'flags' => 'iPpstDNnqvA',
            'valued' => 'f',
            'long' => 'installed locked platform self tree direct path name-only no-dev no-interaction no-plugins no-scripts ansi no-ansi quiet'
                . ' verbose no-check-all no-check-lock no-check-publish no-check-version with-dependencies strict',
            'longValued' => 'format',
        ],
        'file' => [
            'flags' => 'bikLhNnr0',
            'valued' => 'eFP',
            'long' => 'brief mime mime-type mime-encoding extension apple keep-going dereference no-dereference no-pad no-buffer raw print0',
            'longValued' => 'exclude exclude-quiet separator parameter',
        ],
        'grep' => [
            'flags' => 'EFGPiyvwxcLloqsbHhnTaIrRUzZ',
            'valued' => 'efmABCdD',
            'digits' => true,
            'long' => 'extended-regexp fixed-strings basic-regexp perl-regexp ignore-case no-ignore-case invert-match word-regexp line-regexp count'
                . ' files-with-matches files-without-match only-matching quiet silent no-messages byte-offset with-filename no-filename'
                . ' line-number initial-tab null text recursive dereference-recursive null-data line-buffered binary no-group-separator',
            'longValued' => 'regexp file max-count after-context before-context context label binary-files devices directories include exclude'
                . ' exclude-from exclude-dir group-separator',
            'longOptional' => 'color colour',
        ],
        'npm' => [
            'flags' => 'alp',
            'long' => 'all json long parseable production prod dev link package-lock-only workspaces',
            'longOptional' => 'depth omit',
        ],
        'rg' => [
            'flags' => 'aFHIilLnNoPpqSsUuvwxc0',
            'valued' => 'ABCEefgjMmrtTd',
            'long' => 'ignore-case smart-case case-sensitive invert-match word-regexp line-regexp count count-matches files files-with-matches'
                . ' files-without-match line-number no-line-number with-filename no-filename only-matching quiet hidden no-hidden no-ignore'
                . ' no-ignore-vcs no-ignore-parent no-ignore-global no-ignore-dot no-ignore-exclude no-ignore-files no-ignore-messages'
                . ' no-messages no-config heading no-heading fixed-strings pcre2 no-pcre2 multiline multiline-dotall text binary null null-data'
                . ' json stats trim vimgrep pretty passthru column no-column byte-offset crlf line-buffered block-buffered unrestricted type-list'
                . ' no-unicode one-file-system mmap no-mmap no-require-git glob-case-insensitive max-columns-preview include-zero follow',
            'longValued' => 'regexp file glob iglob type type-not type-add type-clear after-context before-context context max-count max-columns'
                . ' max-depth maxdepth max-filesize threads replace sort sortr color colors encoding engine context-separator'
                . ' field-context-separator field-match-separator path-separator dfa-size-limit regex-size-limit ignore-file',
        ],
        'sort' => [
            'flags' => 'bdfgiMhnRrVcCmsuz',
            'valued' => 'ktS',
            'long' => 'ignore-leading-blanks dictionary-order ignore-case general-numeric-sort ignore-nonprinting month-sort human-numeric-sort'
                . ' numeric-sort random-sort reverse version-sort merge stable unique zero-terminated debug',
            'longValued' => 'key field-separator buffer-size parallel batch-size sort',
            'longOptional' => 'check',
        ],
        'tree' => [
            'flags' => 'adfxpsugDFrtcUqNQCAnivhJXS',
            // tree takes these from the next word whatever follows the letter
            // in its cluster: `-Lo 2 x` is a depth and then `-o x`.
            'next' => 'LPI',
            'long' => 'noreport du prune dirsfirst filesfirst si inodes device ignore-case matchdirs nolinks metafirst gitignore',
            'longOptional' => 'sort timefmt charset filelimit',
        ],
        'uniq' => [
            'flags' => 'cdDiuz',
            'valued' => 'fsw',
            'digits' => true,
            'long' => 'count repeated ignore-case unique zero-terminated',
            'longValued' => 'skip-fields skip-chars check-chars',
            'longOptional' => 'all-repeated group',
        ],
    ];

    /** `find` words that take nothing: options, tests, operators and the printing actions. */
    private const FIND_FLAGS = [
        '-depth', '-d', '-mount', '-xdev', '-noleaf', '-daystart', '-follow', '-warn', '-nowarn',
        '-ignore_readdir_race', '-noignore_readdir_race',
        '-empty', '-readable', '-writable', '-executable', '-nouser', '-nogroup', '-true', '-false',
        '-print', '-print0', '-ls', '-prune', '-quit',
        '-a', '-o', '-and', '-or', '-not', '!', '(', ')', ',',
    ];

    /** `find` words that take the next word, whatever it looks like. */
    private const FIND_VALUED = [
        '-maxdepth', '-mindepth', '-regextype',
        '-name', '-iname', '-path', '-ipath', '-wholename', '-iwholename', '-regex', '-iregex', '-lname', '-ilname',
        '-type', '-xtype', '-size', '-mtime', '-atime', '-ctime', '-mmin', '-amin', '-cmin', '-used',
        '-user', '-group', '-uid', '-gid', '-perm', '-links', '-inum', '-fstype', '-context', '-printf',
    ];

    /** `find` tests whose value names a file it looks at. */
    private const FIND_FILES = '/^-(?:newer|anewer|cnewer|samefile|newer[aBcm][aBcmt])$/';

    /** Long options of the inspecting `git` subcommands, those with a value included. */
    private const GIT_LONG = 'abbrev abbrev-commit abbrev-ref absolute-git-dir after after-context ahead-behind all all-match always'
        . ' ancestry-path anchored and author author-date-order base basic-regexp batch batch-all-objects batch-check before'
        . ' before-context binary boundary branch branches break break-rewrites broken buffer cached candidates cc check cherry'
        . ' cherry-mark cherry-pick children clear-decorations color color-moved color-moved-ws color-words column'
        . ' combined-all-paths committer compact-summary contains context count date date-order debug decorate decorate-refs'
        . ' decorate-refs-exclude deduplicate default default-prefix deleted dense diff-algorithm diff-filter diff-merges directory'
        . ' dirstat dirty disk-usage do-walk dst-prefix email encoding eol error-unmatch exact-match exclude exclude-standard'
        . ' exit-code expand-tabs extended-regexp files-with-matches files-without-match find-copies find-copies-harder find-object'
        . ' find-renames first-parent fixed-strings flags follow follow-symlinks format full-diff full-history full-index full-name'
        . ' full-tree function-context git-common-dir git-dir git-path glob graph grep group header heading histogram ignore-all-space'
        . ' ignore-blank-lines ignore-case ignore-cr-at-eol ignore-matching-lines ignore-rev ignore-space-at-eol'
        . ' ignore-space-change ignore-submodules ignored incremental indent-heuristic inter-hunk-context invert-grep invert-match'
        . ' irreversible-delete is-bare-repository is-inside-git-dir is-inside-work-tree is-shallow-repository'
        . ' ita-invisible-in-index killed left-only left-right line-number line-porcelain line-prefix log-size long mailmap match'
        . ' max-age max-count max-depth max-parents merge-base merges min-age min-parents minimal modified name-only name-status'
        . ' no-abbrev no-abbrev-commit no-ahead-behind no-color no-color-moved no-column no-decorate no-diff-merges'
        . ' no-empty-directory no-exclude-standard no-expand-tabs no-ext-diff no-flags no-indent-heuristic no-index no-mailmap'
        . ' no-max-parents no-merges no-min-parents no-notes no-object-names no-patch no-prefix no-progress no-recursive no-relative'
        . ' no-rename-empty no-renames no-revs no-textconv no-walk not notes null numbered numstat object-only objects objects-edge'
        . ' oneline only-matching or others ours parents patch patch-with-raw patch-with-stat path-format patience perl-regexp'
        . ' pickaxe-all pickaxe-regex porcelain pretty progress quiet raw recurse-submodules recursive reflog regexp-ignore-case'
        . ' relative relative-date remerge-diff remotes rename-empty renames resolve-undo reverse revs-only right-only root'
        . ' rotate-to score-debug shared-index-path short shortstat show-cdup show-email show-function show-linear-break show-name'
        . ' show-notes show-number show-object-format show-prefix show-pulls show-ref-format show-stash'
        . ' show-superproject-working-tree show-toplevel simplify-by-decoration simplify-merges since since-as-filter skip skip-to'
        . ' source sparse src-prefix stage staged stat submodule summary symbolic symbolic-full-name tags text theirs threads'
        . ' timestamp topo-order unified unmerged unordered until untracked untracked-files use-mailmap verbose verify walk-reflogs'
        . ' with-tree word-diff word-diff-regex word-regexp ws-error-highlight';

    /** `git config` options that pick a read, and those that shape one. No `--file` and no `--blob`: the files git reads anyway. */
    private const GIT_CONFIG_READS = ['--get', '--get-all', '--get-regexp', '--get-urlmatch', '--get-color', '--get-colorbool', '--list', '-l'];

    private const GIT_CONFIG_MODIFIERS = [
        '--global', '--system', '--local', '--worktree', '--show-origin', '--show-scope', '--name-only', '--null', '-z',
        '--type', '--no-type', '--bool', '--int', '--bool-or-int', '--bool-or-str', '--path', '--expiry-date',
        '--includes', '--no-includes', '--default', '--all', '--regexp', '--value', '--url',
    ];

    private function __construct()
    {
    }

    /**
     * $args as $command reads them, or null when one is not on its list.
     *
     * @param list<string> $args
     */
    public static function read(string $command, array $args): ?CommandOptions
    {
        $spec = self::SPECS[$command] ?? null;

        return $spec === null ? null : CommandOptions::read($args, $spec);
    }

    /**
     * The files and directories a `find` line looks at — its starting points
     * and the files its tests compare with — or null when it holds a word that
     * is not on the lists.
     *
     * @param list<string> $args
     *
     * @return list<string>|null
     */
    public static function findPaths(array $args): ?array
    {
        $paths = [];
        $count = \count($args);
        $i = 0;
        while ($i < $count && preg_match('/^-(?:[HLP]|O\d)$/', $args[$i]) === 1) {
            ++$i;
        }
        for (; $i < $count; ++$i) {
            $arg = $args[$i];
            if (in_array($arg, self::FIND_FLAGS, true)) {
                continue;
            }
            $isFile = preg_match(self::FIND_FILES, $arg) === 1;
            if ($isFile || in_array($arg, self::FIND_VALUED, true)) {
                if (++$i >= $count) {
                    return null;
                }
                if ($isFile) {
                    $paths[] = $args[$i];
                }
                continue;
            }
            if (str_starts_with($arg, '-')) {
                return null;
            }
            $paths[] = $arg;
        }

        return $paths;
    }

    /** Is the word after $primary its value, whatever it looks like? */
    public static function findTakesValue(string $primary): bool
    {
        return in_array($primary, self::FIND_VALUED, true) || preg_match(self::FIND_FILES, $primary) === 1;
    }

    /**
     * `composer show|info|validate …`: options from the list, and package
     * names, versions or one manifest file — never a URL.
     *
     * @param list<string> $args
     */
    public static function composerReads(array $args): bool
    {
        $read = self::subcommand('composer', $args, ReadOnlyCommands::COMPOSER_SUBCOMMANDS);

        return $read !== null && preg_grep('/:/', $read->operands) === [];
    }

    /**
     * `npm ls|view …`: options from the list. What `npm view` is asked about
     * must be a package of the configured registry, `name` or `@scope/name`
     * with a version or tag: npm also takes a URL, a `user/repo`, a tarball and
     * a directory there, and fetches the first two with git or over HTTP.
     *
     * @param list<string> $args
     */
    public static function npmReads(array $args): bool
    {
        $read = self::subcommand('npm', $args, ReadOnlyCommands::NPM_SUBCOMMANDS);
        if ($read === null) {
            return false;
        }
        $isView = in_array($args[0], ['view', 'info', 'show', 'v'], true);
        foreach ($read->operands as $index => $operand) {
            $isSpec = preg_match('#^(?:@[A-Za-z0-9][\w.-]*/)?[A-Za-z0-9][\w.-]*(?:@[\w^~<>=*|+ -][\w.^~<>=*|+ -]*)?$#D', $operand) === 1
                && preg_match('/\.(?:tgz|tar|tar\.gz)$/i', $operand) !== 1;
            $isField = $isView && $index > 0 && preg_match('/^[\w.\[\]-]+$/D', $operand) === 1;
            if (!$isSpec && !$isField) {
                return false;
            }
        }

        return true;
    }

    /**
     * The inspecting subcommands of `git` (`log`, `diff`, `show`, `blame`,
     * `grep` and the plumbing readers). git accepts an abbreviated long option;
     * here it is refused, so `--out=f` needs no rule of its own.
     *
     * Short options are letters git gives no write to in any of them, except
     * `-O`, which runs a pager program for `git grep` and reads an order file
     * for a diff, and `-X`, which reads an exclude file. A `%G…` placeholder
     * runs the signature program. Words after `--` are paths.
     *
     * @param list<string> $args
     */
    public static function gitInspects(array $args): bool
    {
        $long = explode(' ', self::GIT_LONG);
        foreach ($args as $arg) {
            if ($arg === '--') {
                return true;
            }
            if (preg_match('/%[-+ ]?G|%\(signature/', $arg) === 1) {
                return false;
            }
            if ($arg === '-' || !str_starts_with($arg, '-')) {
                continue;
            }
            $known = str_starts_with($arg, '--')
                ? in_array(explode('=', substr($arg, 2), 2)[0], $long, true)
                : preg_match('/^-(?:[SGL].*|\d+|[A-NP-WYZa-z][A-NP-WYZa-z0-9%,:]*)$/sD', $arg) === 1;
            if (!$known) {
                return false;
            }
        }

        return true;
    }

    /**
     * `git config` READS only with an explicit read action — `--get`,
     * `--list` … or the `get` / `list` subcommands of git 2.46. The old-style
     * `git config KEY` also reads, but `git config KEY VALUE` writes, and
     * telling them apart by operand count is the kind of judgement this class
     * does not make.
     *
     * @param list<string> $args
     */
    public static function gitConfigReads(array $args): bool
    {
        $reads = in_array($args[0] ?? '', ['get', 'list'], true);
        foreach ($args as $arg) {
            if (!str_starts_with($arg, '-')) {
                continue;
            }
            $name = str_starts_with($arg, '--') ? explode('=', $arg, 2)[0] : $arg;
            if (in_array($name, self::GIT_CONFIG_READS, true)) {
                $reads = true;
            } elseif (!in_array($name, self::GIT_CONFIG_MODIFIERS, true)) {
                return false;
            }
        }

        return $reads;
    }

    /**
     * `git remote`, `git remote -v`, `git remote get-url NAME` and
     * `git remote show NAME` read; `add`, `remove`, `rename`, `set-url` and
     * `prune` write. NAME is a name: `show` connects to whatever it is given,
     * and takes a URL too.
     *
     * @param list<string> $args the words after `remote`
     */
    public static function gitRemoteReads(array $args): bool
    {
        while ($args !== [] && in_array($args[0], ['-v', '--verbose'], true)) {
            array_shift($args);
        }
        if ($args === []) {
            return true;
        }
        $options = match (array_shift($args)) {
            'get-url' => ['--push', '--all'],
            'show' => ['-n'],
            default => null,
        };
        if ($options === null) {
            return false;
        }
        foreach ($args as $arg) {
            if (!in_array($arg, $options, true) && preg_match('/^[A-Za-z0-9_][\w.-]*$/D', $arg) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Does a `git remote show NAME` line only connect to remotes the project's
     * repository has configured? True for every other `git` line: this is the
     * one that connects. An unknown project has no configured remote.
     *
     * @param list<string> $args the words after `git`
     */
    public static function connectsOnlyToConfiguredRemotes(array $args, ?string $projectRoot): bool
    {
        $at = array_search('remote', $args, true);
        if ($at === false || preg_grep('/^(?!--no-pager$|-P$)/', array_slice($args, 0, $at)) !== []) {
            return true;
        }
        $rest = array_values(array_diff(array_slice($args, $at + 1), ['-v', '--verbose']));
        if (($rest[0] ?? '') !== 'show' || in_array('-n', $rest, true)) {
            return true;
        }
        $names = array_slice($rest, 1);

        return $names === [] || ($projectRoot !== null && array_diff($names, self::configuredRemotes($projectRoot)) === []);
    }

    /**
     * The remotes in the configuration of the repository $projectRoot is in.
     *
     * @return list<string>
     */
    private static function configuredRemotes(string $projectRoot): array
    {
        $directory = rtrim($projectRoot, '/');
        while ($directory !== '' && ($gitDirs = JailPaths::gitDirs($directory)) === []) {
            $parent = \dirname($directory);
            if ($parent === $directory) {
                return [];
            }
            $directory = $parent;
        }
        $names = [];
        foreach (array_keys($gitDirs ?? []) as $gitDir) {
            $config = is_file($gitDir . '/config') ? @file_get_contents($gitDir . '/config', length: 1 << 20) : false;
            if ($config !== false && preg_match_all('/^\s*\[remote "([^"\\\\]+)"\]/m', $config, $matches) > 0) {
                array_push($names, ...$matches[1]);
            }
        }

        return $names;
    }

    /**
     * @param list<string> $args
     * @param list<string> $subcommands
     */
    private static function subcommand(string $command, array $args, array $subcommands): ?CommandOptions
    {
        return in_array($args[0] ?? '', $subcommands, true) ? self::read($command, array_slice($args, 1)) : null;
    }
}
