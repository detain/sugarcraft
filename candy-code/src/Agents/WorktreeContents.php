<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Workspace\GitRunner;

/**
 * What the files of a worktree say about its run: everything in it that git
 * would not give back.
 *
 * Ignored files count as well as untracked ones: a run's notes under an
 * ignored directory are as much its work as a new source file, and removing
 * the tree deletes them without a word from git. Left out are only
 * directories a command rebuilds ({@see REBUILDABLE}), files the main checkout
 * holds with the same bytes at the same place (`.worktreeinclude` copies
 * those in), and this package's own bookkeeping.
 *
 * WHAT CANNOT BE TOLD IS SAID ({@see $unclear}), never guessed: a caller
 * deciding whether to delete must read it as "there is something here".
 */
final readonly class WorktreeContents
{
    /**
     * Names of ignored directories and files that hold nothing but what a
     * command makes again. Only the entry the ignore rule itself names is
     * looked up here: a `vendor` inside another ignored directory is part of
     * whatever was put there.
     */
    private const REBUILDABLE = [
        'node_modules', '__pycache__', '.phpunit.cache', '.phpunit.result.cache', '.phpstan.cache',
        '.php-cs-fixer.cache', '.pytest_cache', '.mypy_cache', '.ruff_cache', '.parcel-cache', '.turbo', '.eslintcache',
    ];

    /** This package's own files under a tree's worktree base; see {@see WorktreeManager}. */
    private const BOOKKEEPING = '#^\.candy-code/worktrees/(?:\.gitignore|\.registry\.json(?:\.lock)?|\.last-sweep|\.locks/[^/]+|\.scratch/\.sessions/[^/]+)$#';

    /** Entries looked at under one rebuildable directory, and under all other ignored ones. */
    private const MAX_ENTRIES = 300_000;

    /** Paths named per kind in {@see made()}. */
    private const NAMED = 5;

    /**
     * @param list<string> $changed    tracked files that differ from the last commit, or may
     * @param list<string> $untracked  files git neither tracks nor ignores
     * @param list<string> $ignored    ignored files that exist only here
     * @param list<string> $repositories entries that are or hold a git repository of their own
     * @param list<string> $rebuildable ignored entries a command makes again
     * @param bool         $submodules whether the tree has submodules, which git does not remove
     * @param bool         $unclear    whether something in the tree could not be read
     */
    private function __construct(
        public array $changed = [],
        public array $untracked = [],
        public array $ignored = [],
        public array $repositories = [],
        public array $rebuildable = [],
        public bool $submodules = false,
        public bool $unclear = false,
    ) {
    }

    /**
     * @param string $path     the worktree
     * @param string $checkout the main checkout
     */
    public static function of(string $path, string $checkout): self
    {
        $git = GitRunner::new($path);
        // Every option is spelled out: the repository's configuration can hide
        // untracked files, renames and submodule changes.
        $status = $git->run('status', '--porcelain=v1', '-z', '--untracked-files=all', '--ignored=matching', '--no-renames', '--ignore-submodules=none');
        $index = $git->run('ls-files', '-v', '-s', '-z');
        // A directory git may not read is only a warning to it, and what is in
        // there is missing from the answer.
        if (!$status['ok'] || !$index['ok'] || trim($status['stderr']) !== '') {
            return new self(unclear: true);
        }

        $found = ['changed' => [], 'untracked' => [], 'ignored' => [], 'repositories' => [], 'rebuildable' => [], 'submodules' => false, 'unclear' => false];
        foreach (explode("\0", $index['stdout']) as $line) {
            // `H 100644 <sha> 0<tab>name`. A lower-case tag or `S` tells git
            // not to look at the file, so its status says nothing about it.
            if ($line === '') {
                continue;
            }
            $name = (string) substr((string) strstr($line, "\t"), 1);
            $found['submodules'] = $found['submodules'] || substr($line, 2, 6) === '160000';
            if (ctype_lower($line[0]) || ($line[0] === 'S' && (file_exists($path . '/' . $name) || is_link($path . '/' . $name)))) {
                $found['changed'][] = $name;
            }
        }
        $budget = self::MAX_ENTRIES;
        foreach (explode("\0", $status['stdout']) as $entry) {
            $name = substr($entry, 3);
            if ($entry === '') {
                continue;
            }
            if (str_starts_with($entry, '!! ')) {
                self::addIgnored($found, $path, $checkout, rtrim($name, '/'), $budget);
            } elseif (!str_starts_with($entry, '?? ')) {
                $found['changed'][] = $name;
            } elseif (str_ends_with($name, '/')) {
                // git descends into every untracked directory but a repository.
                $found['repositories'][] = $name;
            } else {
                $found['untracked'][] = $name;
            }
        }

        return new self(...$found);
    }

    /** Whether nothing was made in the tree, and that is certain. */
    public function isEmpty(): bool
    {
        return $this->changed === [] && $this->untracked === [] && $this->ignored === [] && $this->repositories === [] && !$this->unclear;
    }

    /**
     * What was made in the tree, one phrase per kind, naming the first few.
     *
     * @return list<string>
     */
    public function made(): array
    {
        $made = [];
        foreach ([
            'changed tracked file' => $this->changed,
            'untracked file' => $this->untracked,
            'ignored file' => $this->ignored,
            'nested git repository' => $this->repositories,
        ] as $kind => $names) {
            if ($names !== []) {
                $made[] = sprintf('%s: %s', \count($names) === 1 ? '1 ' . $kind : \count($names) . ' ' . preg_replace('/y$/', 'ie', $kind) . 's', self::names($names));
            }
        }

        return $made;
    }

    /**
     * @param list<string> $names
     */
    public static function names(array $names): string
    {
        // A file name is somebody's data on its way into a one-line note, and
        // from there into JSON: any bytes will do for the file system.
        $shown = array_map(
            static fn (string $name): string => mb_scrub((string) preg_replace('/[[:cntrl:]]/', '?', $name), 'UTF-8'),
            \array_slice($names, 0, self::NAMED),
        );

        return implode(', ', $shown) . (\count($names) > \count($shown) ? ', …' : '');
    }

    /**
     * Sort one entry an ignore rule names into $found.
     *
     * @param array{ignored: list<string>, repositories: list<string>, rebuildable: list<string>, unclear: bool, ...} $found
     */
    private static function addIgnored(array &$found, string $path, string $checkout, string $name, int &$budget): void
    {
        if (self::isRebuildable($path . '/' . $name)) {
            $own = self::MAX_ENTRIES;
            [, $repository, $unclear] = self::walk($path, $name, $own, false);
            $found[$repository ? 'repositories' : 'rebuildable'][] = $name;
            $found['unclear'] = $found['unclear'] || $unclear;

            return;
        }

        [$files, $repository, $unclear] = self::walk($path, $name, $budget);
        if ($repository) {
            $found['repositories'][] = $name;
        }
        $found['unclear'] = $found['unclear'] || $unclear;
        foreach ($files as $file) {
            if (preg_match(self::BOOKKEEPING, $file) !== 1 && !self::sameFile($path . '/' . $file, $checkout . '/' . $file)) {
                $found['ignored'][] = $file;
            }
        }
    }

    private static function isRebuildable(string $entry): bool
    {
        $name = basename($entry);

        return \in_array($name, self::REBUILDABLE, true)
            // `vendor` is also a common name for sources somebody put there.
            || ($name === 'vendor' && (is_link($entry) || is_file($entry . '/autoload.php') || is_dir($entry . '/composer')));
    }

    /**
     * The files at and below $name, whether a repository is among them, and
     * whether something could not be read. Links are not followed.
     *
     * @param bool $collect whether the caller wants the files themselves
     * @return array{list<string>, bool, bool}
     */
    private static function walk(string $path, string $name, int &$budget, bool $collect = true): array
    {
        $files = [];
        $repository = false;
        $pending = [$name];
        while (($entry = array_pop($pending)) !== null) {
            $stat = @lstat($path . '/' . $entry);
            $type = $stat === false ? 0 : $stat['mode'] & 0o170000;
            if (--$budget < 0 || !\in_array($type, [0o040000, 0o100000, 0o120000], true)) {
                return [$files, $repository, true];
            }
            if ($type !== 0o040000) {
                if ($collect) {
                    $files[] = $entry;
                }

                continue;
            }
            $names = @scandir($path . '/' . $entry);
            if ($names === false) {
                return [$files, $repository, true];
            }
            // A `.git` of any kind, or the layout of a bare repository.
            if (\in_array('.git', $names, true) || array_diff(['HEAD', 'objects', 'refs'], $names) === []) {
                $repository = true;

                continue;
            }
            foreach ($names as $child) {
                if ($child !== '.' && $child !== '..') {
                    $pending[] = $entry . '/' . $child;
                }
            }
        }

        return [$files, $repository, false];
    }

    /** Whether $other is another file with the bytes of $one. */
    private static function sameFile(string $one, string $other): bool
    {
        [$here, $there] = [@stat($one), @stat($other)];

        // The checkout can reach this very file, through a linked directory.
        return $here !== false && $there !== false && [$here['dev'], $here['ino']] !== [$there['dev'], $there['ino']]
            && !is_link($one) && !is_link($other) && is_file($other)
            && @filesize($one) === @filesize($other)
            && ($hash = @hash_file('sha256', $one)) !== false && $hash === @hash_file('sha256', $other);
    }
}
