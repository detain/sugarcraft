<?php

declare(strict_types=1);

namespace SugarCraft\Kv\Cli;

use SugarCraft\Kv\Import\ImportCommit;
use SugarCraft\Kv\Store;
use SugarCraft\Kv\Support\SizeCap;
use SugarCraft\Kv\Support\Ttl;

/**
 * Argument parser for the candy-kv CLI.
 *
 * Mirrors charmbracelet/skate argument parsing, with the option grammar
 * tightened to the documented contract: EVERY token is accounted for.
 * Unknown flags, extra positionals, and value-hungry options facing a flag
 * are usage errors — they throw `InvalidArgumentException` (which
 * `bin/candy-kv` reports on stderr with exit code 2) instead of being
 * silently dropped. Silently ignoring `--frobnicate` once let a typo'd
 * `--ttl300=60` store a "temporary" secret forever, so the parser now
 * refuses rather than guesses.
 *
 * A bare `--` ends option processing: every token after it is data,
 * flag-shaped or not, so `set backup -- --ttl=60` stores the literal
 * value `--ttl=60`.
 *
 * @internal This class is for CLI use only and is not part of the public API.
 */
final class ArgParser
{
    /**
     * Parse arguments for the `set` command.
     *
     * The --ttl option accepts both spellings: the attached form
     * `--ttl=3600` and the separated form `--ttl 3600`. A non-numeric,
     * negative, or absurdly large value is refused loudly.
     * `--binary` / `--text` force the storage encoding; when neither is
     * given `binary` stays null and the caller auto-detects. The two
     * force-flags are mutually exclusive: carrying both refuses as a usage
     * error instead of letting the later spelling silently win.
     *
     * @param list<string> $argv  Full argv array.
     * @param int         $offset Offset where set subcommand args begin.
     * @return array{key: string|null, value: string|null, ttl: int|null, binary: bool|null}
     * @throws \InvalidArgumentException on unknown flags, extra positionals,
     *         or a malformed --ttl payload.
     */
    public static function set(array $argv, int $offset): array
    {
        [$tokens, $tail] = self::splitPositional($argv, $offset);
        $ttl = null;
        $binary = null;
        $forced = null;
        $out = [];

        $count = count($tokens);
        for ($p = 0; $p < $count; $p++) {
            $arg = $tokens[$p];
            if (str_starts_with($arg, '--ttl=')) {
                $ttl = self::ttlSeconds(substr($arg, 6));
            } elseif ($arg === '--ttl') {
                $next = $tokens[$p + 1] ?? null;
                if ($next === null) {
                    throw new \InvalidArgumentException('Option --ttl requires a value.');
                }
                $p++;
                $ttl = self::ttlSeconds($next);
            } elseif ($arg === '--binary' || $arg === '--text') {
                // candy-kv-086 (gate G9, refuse default): contradictory force
                // flags do not resolve to whichever spelling walked last —
                // the parser refuses rather than guesses, the same law that
                // retired the multi-letter -dX guess. A repeated agreement
                // (--text --text) stays harmless.
                if ($forced !== null && $forced !== $arg) {
                    throw new \InvalidArgumentException('Options --binary and --text are mutually exclusive; pick one.');
                }
                $forced = $arg;
                $binary = $arg === '--binary';
            } elseif (self::isOptionLike($arg)) {
                throw self::unknownOption($arg, 'set', $argv);
            } else {
                $out[] = $arg;
            }
        }
        $out = array_merge($out, $tail);

        self::refuseSurplus($out, 2, 'set');

        return [
            'key' => $out[0] ?? null,
            'value' => $out[1] ?? null,
            'ttl' => $ttl,
            'binary' => $binary,
        ];
    }

    /**
     * Parse arguments for the `get` command.
     *
     * `get` is byte-exact by contract — the opt-IN flag is `--sanitize`,
     * which routes the value through the same control/escape scrub `list`
     * applies. Default raw preserves the documented "get is the exact
     * read" promise (PEM keys and other multi-line text survive it).
     *
     * @param list<string> $argv  Full argv array.
     * @param int         $offset Offset where get subcommand args begin.
     * @return array{key: string|null, sanitize: bool}
     * @throws \InvalidArgumentException on unknown flags or extra positionals.
     */
    public static function get(array $argv, int $offset): array
    {
        [$tokens, $tail] = self::splitPositional($argv, $offset);
        $out = [];
        $sanitize = false;

        foreach ($tokens as $arg) {
            if ($arg === '--sanitize') {
                $sanitize = true;
            } elseif (self::isOptionLike($arg)) {
                throw self::unknownOption($arg, 'get', $argv);
            } else {
                $out[] = $arg;
            }
        }
        $out = array_merge($out, $tail);

        self::refuseSurplus($out, 1, 'get');

        return ['key' => $out[0] ?? null, 'sanitize' => $sanitize];
    }

    /**
     * Parse arguments for the `delete` command.
     *
     * `--dry-run` reports how many entries the pattern WOULD remove and
     * writes nothing.
     *
     * @param list<string> $argv  Full argv array.
     * @param int         $offset Offset where delete subcommand args begin.
     * @return array{key: string|null, dryRun: bool}
     * @throws \InvalidArgumentException on unknown flags or extra positionals.
     */
    public static function delete(array $argv, int $offset): array
    {
        [$tokens, $tail] = self::splitPositional($argv, $offset);
        $out = [];
        $dryRun = false;

        foreach ($tokens as $arg) {
            if ($arg === '--dry-run') {
                $dryRun = true;
            } elseif (self::isOptionLike($arg)) {
                throw self::unknownOption($arg, 'delete', $argv);
            } else {
                $out[] = $arg;
            }
        }
        $out = array_merge($out, $tail);

        self::refuseSurplus($out, 1, 'delete');

        return ['key' => $out[0] ?? null, 'dryRun' => $dryRun];
    }

    /**
     * Parse arguments for the `list` command.
     *
     * The -d option accepts both spellings: the attached form `-d:` (or
     * `-d|`) and the separated form `-d :`. Both clear ONE gate
     * (refuseInvalidDelimiter, candy-kv-047): the delimiter must be exactly
     * one visible character — multi-character, control-byte and invalid
     * UTF-8 tokens refuse at either door, so the two spellings can no
     * longer disagree on what is a delimiter. A -d whose next token is
     * another flag refuses, and a -d at the very end refuses too (kv-100) —
     * silently keeping the tab default on a half-typed command is the guess
     * the parser's refuse-rather-than-guess law forbids, while plain
     * omission of -d remains the one legitimate route to tab. A bare `-` IS
     * a visible delimiter (kv-036): the single-dash exemption is the
     * parser-wide isOptionLike law, so `list -d -` and `list -d-` answer
     * alike.
     *
     * @param list<string> $argv  Full argv array.
     * @param int         $offset Offset where list subcommand args begin.
     * @return array{mode: 'all'|'keys'|'values', reverse: bool, delimiter: string, pattern: string|null, db: string|null}
     * @throws \InvalidArgumentException on unknown flags, extra positionals,
     *         or a -d facing a flag-shaped token.
     */
    public static function list(array $argv, int $offset): array
    {
        $mode = 'all';
        $reverse = false;
        $delimiter = "\t";
        [$tokens, $tail] = self::splitPositional($argv, $offset);
        $out = [];

        $count = count($tokens);
        for ($p = 0; $p < $count; $p++) {
            $arg = $tokens[$p];
            if ($arg === '-k') {
                $mode = 'keys';
            } elseif ($arg === '-v') {
                $mode = 'values';
            } elseif ($arg === '-r') {
                $reverse = true;
            } elseif (str_starts_with($arg, '-d')) {
                $attached = substr($arg, 2);
                if ($attached !== '') {
                    // Gate G2 / kv-003: an attached tail of two or more characters is
                    // indistinguishable from a typo'd flag — `list -debug pat` silently
                    // became a "|" tabular run with delimiter "ebug". The parser refuses
                    // rather than guesses: an attached delimiter must be exactly one
                    // character (the bare dash of `-d-` included). candy-kv-047: the
                    // separated arm below now clears the SAME single-visible-character
                    // gate, so `-d ', '` no longer rides through unchecked either.
                    $attachedChars = \preg_split('//u', $attached, -1, PREG_SPLIT_NO_EMPTY);
                    if (\strlen($attached) > 1 && ($attachedChars === false || \count($attachedChars) > 1)) {
                        throw self::unknownOption($arg, 'list', $argv);
                    }
                    self::refuseInvalidDelimiter($attached);
                    $delimiter = $attached;
                } else {
                    $next = $tokens[$p + 1] ?? null;
                    if ($next === null) {
                        // kv-100: a trailing -d lost its value to bad quoting
                        // or an editor trip; answering with the tab default it
                        // never asked for would hide the mistake. Omitting -d
                        // entirely is the documented route to tab.
                        throw new \InvalidArgumentException('Option -d requires a delimiter value.');
                    }
                    if (self::isOptionLike($next)) {
                        // kv-004 law on the echoed token: it is argv bytes.
                        throw new \InvalidArgumentException(
                            'Option -d requires a delimiter value, got flag-like "' . Store::sanitizeForTty($next) . '".'
                        );
                    }
                    if ($next === '') {
                        // candy-kv-087: an empty argv token was never
                        // "flag-like" — the old echo named an empty string as
                        // if it were an option. The honest cause: '' is no
                        // delimiter at all, it would glue the columns
                        // together and read as output corruption.
                        throw new \InvalidArgumentException('Option -d requires a delimiter value; the empty string is not one.');
                    }
                    // kv-036: a bare '-' fails isOptionLike (the exemption is
                    // parser-wide, not per-flag), so it lands here as the
                    // visible delimiter it is — same answer as the attached
                    // `-d-` spelling. candy-kv-047: the SAME gate the
                    // attached arm applies — multi-char and control-byte
                    // tokens (ESC, BEL, NUL, newline, invalid UTF-8) refuse
                    // here at exit 2 instead of reaching the printed rows,
                    // which help promises to emit untouched.
                    self::refuseInvalidDelimiter($next);
                    $delimiter = $next;
                    $p++;
                }
            } elseif (self::isOptionLike($arg)) {
                throw self::unknownOption($arg, 'list', $argv);
            } else {
                $out[] = $arg;
            }
        }
        $out = array_merge($out, $tail);

        self::refuseSurplus($out, 1, 'list');

        $pattern = $out[0] ?? null;
        $db = null;
        if ($pattern !== null && \preg_match('/^@([A-Za-z0-9_-]+)$/', $pattern, $at) === 1) {
            // kv-047: a leading '@' wrapping a bare database name is a
            // SCOPE, not a pattern — the db-name grammar (letters, digits,
            // '-', '_') can never appear inside a real key@db pattern, so
            // `list '@notes'` lists notes.db unambiguously. Anything else
            // — '@', 'a@b', '@no@tes' — keeps its old pattern meaning.
            $db = $at[1];
            $pattern = null;
        }

        return [
            'mode' => $mode,
            'reverse' => $reverse,
            'delimiter' => $delimiter,
            'pattern' => $pattern,
            'db' => $db,
        ];
    }

    /**
     * Parse arguments for the `delete-db` verb (kv-046): exactly one
     * positional, no flags. The NAME is validated downstream by the same
     * dbPath grammar every other database door routes through — the parser
     * does not grow a second, drift-prone copy of it.
     *
     * @param list<string> $argv  Full argv array.
     * @param int         $offset Offset where delete-db args begin.
     * @throws \InvalidArgumentException on missing/surplus positionals or
     *         any option token.
     */
    public static function deleteDb(array $argv, int $offset): string
    {
        [$tokens, $tail] = self::splitPositional($argv, $offset);
        foreach ($tokens as $arg) {
            if (self::isOptionLike($arg)) {
                throw self::unknownOption($arg, 'delete-db', $argv);
            }
        }
        $out = array_merge($tokens, $tail);

        self::refuseSurplus($out, 1, 'delete-db');
        if ($out === []) {
            throw new \InvalidArgumentException('delete-db requires a database name.');
        }

        return $out[0];
    }

    /**
     * Parse arguments for the `import` command.
     *
     * @param list<string> $argv  Full argv array.
     * @param int         $offset Offset where import subcommand args begin.
     * @return array{format: string|null, path: string|null, atomic: bool, ifExists: string}
     * @throws \InvalidArgumentException on unknown flags or extra positionals.
     */
    public static function import(array $argv, int $offset): array
    {
        [$tokens, $tail] = self::splitPositional($argv, $offset);
        $atomic = true;
        $ifExists = 'replace';
        $maxBytes = SizeCap::DEFAULT_MAX_BYTES;
        $out = [];

        $count = count($tokens);
        for ($p = 0; $p < $count; $p++) {
            $arg = $tokens[$p];
            if ($arg === '--no-atomic') {
                $atomic = false;
            } elseif (\str_starts_with($arg, '--if-exists=')) {
                // kv-051: clobber policy. Grammar lives here, the policy
                // itself in ImportCommit — an unknown MODE is a usage-class
                // refusal (exit 2 with the import usage line), the same
                // class as an unknown option.
                $mode = substr($arg, strlen('--if-exists='));
                if (!in_array($mode, ImportCommit::POLICIES, true)) {
                    // Unlike unknownOption's withheld payload, the MODE is
                    // the information the operator needs — sanitize instead
                    // of hiding (kv-004 law still holds on egress bytes).
                    throw new \InvalidArgumentException(
                        \sprintf('Unknown --if-exists mode "%s". Use skip, fail or replace.', Store::sanitizeForTty($mode))
                    );
                }
                $ifExists = $mode;
            } elseif (\str_starts_with($arg, '--max-bytes=')) {
                // candy-kv-073: admission ceiling override, both spellings
                // like --ttl. 0 lifts the cap entirely (the documented
                // uncapped door); anything negative or fractional is the
                // same usage-class refusal --ttl answers.
                $maxBytes = self::maxBytes(substr($arg, strlen('--max-bytes=')));
            } elseif ($arg === '--max-bytes') {
                $next = $tokens[$p + 1] ?? null;
                if ($next === null) {
                    throw new \InvalidArgumentException('Option --max-bytes requires a value.');
                }
                $p++;
                $maxBytes = self::maxBytes($next);
            } elseif (self::isOptionLike($arg)) {
                throw self::unknownOption($arg, 'import', $argv);
            } else {
                $out[] = $arg;
            }
        }
        $out = array_merge($out, $tail);

        self::refuseSurplus($out, 2, 'import');

        return [
            'format' => $out[0] ?? null,
            'path' => $out[1] ?? null,
            'atomic' => $atomic,
            'ifExists' => $ifExists,
            'maxBytes' => $maxBytes,
        ];
    }

    /**
     * Validate a --max-bytes payload: a whole number of bytes, 0 allowed
     * (uncapped). Mirrors the --ttl guard law — reject the shape, echo the
     * offending argv bytes sanitized (kv-004).
     */
    private static function maxBytes(string $raw): int
    {
        if (preg_match('/^\d+$/', $raw) !== 1) {
            throw new \InvalidArgumentException(
                \sprintf(
                    'Option --max-bytes expects a whole number of bytes (0 removes the ceiling), got "%s".',
                    Store::sanitizeForTty($raw),
                )
            );
        }

        return (int) $raw;
    }

    /**
     * Parse arguments for the `export` command.
     *
     * @param list<string> $argv  Full argv array.
     * @param int         $offset Offset where export subcommand args begin.
     * @return array{format: string|null, db: string|null, pattern: string|null}
     * @throws \InvalidArgumentException on unknown flags or extra positionals.
     */
    public static function export(array $argv, int $offset): array
    {
        [$tokens, $tail] = self::splitPositional($argv, $offset);
        $out = [];

        foreach ($tokens as $arg) {
            if (self::isOptionLike($arg)) {
                throw self::unknownOption($arg, 'export', $argv);
            }
            $out[] = $arg;
        }
        $out = array_merge($out, $tail);

        self::refuseSurplus($out, 3, 'export');

        return ['format' => $out[0] ?? null, 'db' => $out[1] ?? null, 'pattern' => $out[2] ?? null];
    }

    /**
     * Parse arguments for the `prune` command: it takes none.
     *
     * @param list<string> $argv  Full argv array.
     * @param int         $offset Offset where prune subcommand args begin.
     * @throws \InvalidArgumentException on any extra token.
     */
    /**
     * Parse arguments for the `prune` verb (candy-kv-025/085).
     *
     * `prune` takes a scope, not nothing: the default database, one named
     * database (`--db NAME`, `--db=NAME`, or the `key@db` spelling the rest
     * of the CLI routes by), or every database (`--all`). The three scope
     * forms are mutually exclusive — answering a contradiction by guessing
     * one of them is the refuse-rather-than-guess law this parser carries.
     *
     * @param list<string> $argv  Full argv array.
     * @param int         $offset Offset where prune subcommand args begin.
     * @return array{db: string|null, all: bool} db=null means the default.
     * @throws \InvalidArgumentException on unknown flags, both-forms scope,
     *         or surplus positionals.
     */
    public static function prune(array $argv, int $offset): array
    {
        [$tokens, $tail] = self::splitPositional($argv, $offset);
        $db = null;
        $all = false;
        $out = [];

        $p = 0;
        $count = count($tokens);
        while ($p < $count) {
            $arg = $tokens[$p];
            if ($arg === '--all') {
                $all = true;
            } elseif (str_starts_with($arg, '--db=')) {
                $db = substr($arg, strlen('--db='));
            } elseif ($arg === '--db') {
                $next = $tokens[$p + 1] ?? null;
                if ($next === null) {
                    throw new \InvalidArgumentException('Option --db requires a value.');
                }
                $p++;
                $db = $next;
            } elseif (self::isOptionLike($arg)) {
                throw self::unknownOption($arg, 'prune', $argv);
            } else {
                $out[] = $arg;
            }
            $p++;
        }
        $out = array_merge($out, $tail);

        self::refuseSurplus($out, 1, 'prune');

        // A lone positional routes through the SAME escape-aware '@' law
        // Store::set writes by: `prune cache@notes` prunes notes.db, the
        // key part is documentation of intent only. A key with no '@'
        // splits to the empty fallback — that scopes to the default, it
        // is not a named database.
        $fromPositional = null;
        if (count($out) === 1) {
            $routed = Store::splitKey($out[0], '')[0];
            if ($routed === '') {
                // `prune junk` used to be refused outright (the verb took no
                // arguments); a bare key must not come back as a silent
                // scope-to-default. Only the qualified key@db spelling
                // names a database here.
                throw new \InvalidArgumentException(
                    'prune positional must name a database (key@db); use plain "prune" for the default database.'
                );
            }
            $fromPositional = $routed;
        }

        if ($fromPositional !== null && $db !== null) {
            throw new \InvalidArgumentException(
                'prune names its database twice: a --db option and a key@db positional.'
            );
        }
        if ($all && ($db !== null || $fromPositional !== null)) {
            throw new \InvalidArgumentException('prune takes either --all or one named database, not both.');
        }

        return ['db' => $db ?? $fromPositional, 'all' => $all];
    }

    /**
     * Options for `encrypt`, the loud opt-in migration verb.
     *
     * Bare `encrypt` (or an explicit --dry-run) only reports what would be
     * sealed; --yes is the only spelling that rewrites anything. The two
     * doors are mutually exclusive so a scripted `--dry-run --yes` can
     * never silently pick a side.
     *
     * @return array{db: string|null, all: bool, dryRun: bool, confirmed: bool}
     * @throws \InvalidArgumentException on unknown flags, both-forms scope,
     *         --dry-run with --yes, or surplus positionals.
     */
    public static function encrypt(array $argv, int $offset): array
    {
        [$tokens, $tail] = self::splitPositional($argv, $offset);
        $db = null;
        $all = false;
        $dryRun = false;
        $confirmed = false;
        $out = [];

        $p = 0;
        $count = count($tokens);
        while ($p < $count) {
            $arg = $tokens[$p];
            if ($arg === '--all') {
                $all = true;
            } elseif ($arg === '--dry-run') {
                $dryRun = true;
            } elseif ($arg === '--yes') {
                $confirmed = true;
            } elseif (str_starts_with($arg, '--db=')) {
                $db = substr($arg, strlen('--db='));
            } elseif ($arg === '--db') {
                $next = $tokens[$p + 1] ?? null;
                if ($next === null) {
                    throw new \InvalidArgumentException('Option --db requires a value.');
                }
                $p++;
                $db = $next;
            } elseif (self::isOptionLike($arg)) {
                throw self::unknownOption($arg, 'encrypt', $argv);
            } else {
                $out[] = $arg;
            }
            $p++;
        }
        $out = array_merge($out, $tail);

        self::refuseSurplus($out, 1, 'encrypt');

        // The lone positional names its database with the SAME escape-aware
        // '@' law prune() routes by; a bare key is not a database name.
        $fromPositional = null;
        if (count($out) === 1) {
            $routed = Store::splitKey($out[0], '')[0];
            if ($routed === '') {
                throw new \InvalidArgumentException(
                    'encrypt positional must name a database (key@db); use plain "encrypt" for the default database.'
                );
            }
            $fromPositional = $routed;
        }

        if ($fromPositional !== null && $db !== null) {
            throw new \InvalidArgumentException(
                'encrypt names its database twice: a --db option and a key@db positional.'
            );
        }
        if ($all && ($db !== null || $fromPositional !== null)) {
            throw new \InvalidArgumentException('encrypt takes either --all or one named database, not both.');
        }
        if ($dryRun && $confirmed) {
            throw new \InvalidArgumentException('encrypt takes either --dry-run or --yes, not both.');
        }

        return [
            'db' => $db ?? $fromPositional,
            'all' => $all,
            'dryRun' => !$confirmed,
            'confirmed' => $confirmed,
        ];
    }

    /**
     * Refuse every token following a verb that takes no options and no
     * positionals (`list-dbs`, the `--version` diagnostic).
     *
     * One shared walk for the whole no-argument family: the usage contract
     * promises surplus positionals and unknown options fold into exit 2,
     * so a verb that ignores the parser entirely breaks that promise by
     * exiting 0 on garbage it never looked at.
     *
     * @param list<string> $argv    Full argv array.
     * @param int          $offset  Offset where the verb's args begin.
     * @param string       $command Verb named in the refusal.
     * @throws \InvalidArgumentException naming the first extra token.
     */
    public static function noArguments(array $argv, int $offset, string $command): void
    {
        [$tokens, $tail] = self::splitPositional($argv, $offset);
        if ($tokens !== [] || $tail !== []) {
            $extra = $tokens[0] ?? $tail[0];
            throw new \InvalidArgumentException(
                $command . ' takes no arguments, got "' . $extra . '".'
            );
        }
    }

    /**
     * Validate a TTL option payload as a bounded POSITIVE integer.
     *
     * Two refusals, both load-bearing:
     *  - Zero: `--ttl 0` used to mean "forever" (the writer drops any
     *    non-positive TTL), the exact opposite of what an expiry flag
     *    spells. A forever entry is made by OMITTING --ttl, so 0 is a
     *    usage error, not a silent inversion.
     *  - Oversized: an unbounded token like 99999999999999999999
     *    overflows int arithmetic downstream and mints an un-expirable
     *    zombie row — exactly the silent failure a TTL flag exists to avoid.
     *
     * @throws \InvalidArgumentException naming the offending value.
     */
    private static function ttlSeconds(string $raw): int
    {
        if (preg_match('/^[0-9]{1,9}$/', $raw) !== 1) {
            throw new \InvalidArgumentException(
                sprintf(
                    'Option --ttl expects an integer number of seconds from 1 to %d, got "%s".',
                    Ttl::MAX_SECONDS,
                    // kv-004: --ttl's value is raw argv bytes; the refusal echoes them.
                    Store::sanitizeForTty($raw)
                )
            );
        }
        // The 9-digit regex ceiling IS Ttl::MAX_SECONDS (999999999), so no
        // second upper comparison is needed here — keep the shared const as
        // the single documented bound (candy-kv-001: it was private to this
        // class while Store/Database/importers accepted any int).
        $seconds = (int) $raw;
        if ($seconds < 1) {
            throw new \InvalidArgumentException(
                'Option --ttl must be at least 1 second; omit --ttl for a forever entry.'
            );
        }

        return $seconds;
    }

    /**
     * Split argv at $offset around a `--` end-of-options sentinel.
     * Everything after the sentinel is data and never option-parsed.
     *
     * @param list<string> $argv
     * @return array{0: list<string>, 1: list<string>} tokens subject to
     *         option parsing, and the pure-positional tokens that followed
     *         a `--` sentinel (empty list when there was none)
     */
    private static function splitPositional(array $argv, int $offset): array
    {
        $tokens = array_slice($argv, $offset);
        $stop = array_search('--', $tokens, true);
        if ($stop === false) {
            return [$tokens, []];
        }

        return [array_slice($tokens, 0, $stop), array_slice($tokens, $stop + 1)];
    }

    /**
     * True for anything flag-shaped, except the bare "-" STDIN convention
     * (documented on import and honored by every subcommand as a positional).
     */
    private static function isOptionLike(string $token): bool
    {
        return $token !== '-' && \str_starts_with($token, '-');
    }

    /**
     * The one delimiter rule both `-d` spellings clear (candy-kv-047): a
     * delimiter must be exactly one VISIBLE character. The separated arm
     * used to skip this check entirely, so `-d $'\e[31m'` smuggled raw
     * control bytes into the printed rows — the delimiter is the one
     * column the printer never scrubs (help: "Printed untouched"). The
     * answer is the refuse, not a silent sanitize: rewriting an
     * operator's field separator is its own defect class, and the
     * no-silent-failures law answers a bad value with exit 2.
     */
    private static function refuseInvalidDelimiter(string $delimiter): void
    {
        $chars = \preg_split('//u', $delimiter, -1, PREG_SPLIT_NO_EMPTY);
        // Invalid UTF-8 (preg_split false) and multi-code-point tokens share
        // this refusal with the control-byte class, which is exactly the
        // byte pattern Store::sanitizeForTty declares invisible (C0, DEL, C1).
        if ($chars === false || \count($chars) !== 1 || \preg_match('/[\x00-\x1f\x7f]|\xC2[\x80-\x9F]/', $delimiter) === 1) {
            throw new \InvalidArgumentException(
                'Option -d requires a single visible character as delimiter, got "' . Store::sanitizeForTty($delimiter) . '". Omit -d for the tab default.'
            );
        }
    }

    /**
     * Refuse more positionals than the subcommand can use, naming the first
     * dropped token so scripts see the same class of error they'd get from
     * a bad flag.
     *
     * @param list<string> $positional
     */
    private static function refuseSurplus(array $positional, int $max, string $command): void
    {
        if (count($positional) > $max) {
            throw new \InvalidArgumentException(
                sprintf(
                    '%s takes at most %d argument(s), got extra "%s".',
                    $command,
                    $max,
                    // kv-004: surplus positionals are raw argv bytes echoed back.
                    Store::sanitizeForTty($positional[$max]),
                )
            );
        }
    }

    private static function unknownOption(string $token, string $command, array $argv): \InvalidArgumentException
    {
        // Report the flag NAME, not any =payload: a typo'd flag may carry
        // secret material, and usage errors echo into terminals, logs,
        // and shell history.
        // kv-004: the flag name is attacker-chosen argv bytes echoed into the
        // refusal — scrub before interpolation (the =payload stays withheld).
        $name = Store::sanitizeForTty((string) \strtok($token, '='));

        // candy-kv-087: the help hint must name the binary the operator is
        // actually holding — renamed copies and phar launches carry their own
        // argv[0], exactly the convention bin/candy-kv:86 and the {bin}
        // parameterization of every catalogued usage line already follow.
        $bin = Store::sanitizeForTty(\basename((string) ($argv[0] ?? 'candy-kv')));

        return new \InvalidArgumentException(
            sprintf('Unknown option "%s" for %s. Run "%s --help" for usage.', $name, $command, $bin)
        );
    }
}
