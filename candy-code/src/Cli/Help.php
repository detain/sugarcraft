<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

use Composer\InstalledVersions;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Support\GitHead;
use SugarCraft\Code\Support\Version;
use SugarCraft\Code\Workspace\GitRunner;
use SugarCraft\Cli\HelpText;
use SugarCraft\Core\Util\Tty;

/**
 * Static factory for the one-shot (non-interactive) CLI's --help and
 * --version output.
 *
 * Mirrors the plain-text help pattern from candy-mail/bin/candy-mail's help().
 *
 * `--version` lives here rather than in a class of its own because it is the
 * same kind of thing as `--help`: a plain string the binary writes straight to
 * STDOUT before any TUI or backend wiring exists, produced by no state.
 *
 * Production reachability: wired in W1.E3 via ArgvParser::parse() →
 *   if $args->help { fwrite(STDOUT, Help::screen()); exit(0); }
 *   if $args->version { fwrite(STDOUT, Help::version()); exit(0); }
 */
final class Help
{
    /**
     * The Composer package whose installed version IS candy-code's version.
     */
    private const PACKAGE = 'sugarcraft/candy-code';

    /**
     * The authored budget of the help page: translators align its columns to
     * 80 cells, so a terminal at or below that width must see the page
     * verbatim — and a probed value that is absent or not credible resolves
     * here rather than guessing. One source with the reflow engine's own
     * guard: {@see HelpPageReflow::MIN_WIDTH}.
     */
    private const HELP_MIN_WIDTH = HelpPageReflow::MIN_WIDTH;

    /**
     * Upper clamp of the render width: past it the key and description
     * columns of a table row drift so far apart the block stops reading as
     * a table, so the probed width is honoured up to here and capped at it
     * above. {@see HelpPageReflow::MAX_WIDTH}.
     */
    private const HELP_MAX_WIDTH = HelpPageReflow::MAX_WIDTH;

    /**
     * Resolve the width the help screen renders at. Two probes, exported
     * first: `COLUMNS` as the environment carries it
     * ({@see envColumns()}), and — only when nothing credible was exported —
     * the live window of a terminal STDOUT ({@see terminalColumns()}).
     * Absent or junk on both arms resolves to the authored budget; a
     * credible probe is clamped into [HELP_MIN_WIDTH, HELP_MAX_WIDTH].
     */
    private static function helpRenderWidth(): int
    {
        $columns = self::envColumns();
        if ($columns === false) {
            $columns = self::terminalColumns();
        }
        if ($columns === false) {
            return self::HELP_MIN_WIDTH;
        }

        return max(self::HELP_MIN_WIDTH, min(self::HELP_MAX_WIDTH, $columns));
    }

    /**
     * The exported arm: COLUMNS through getenv first, then the superglobal
     * spellings, accepting only a credible integer in 1..10_000 — the parity
     * range of sugar-cli's internal WidthProbe, whose read this replicates
     * because that class is `@internal` and candy-code must not depend on
     * it. Returns false when nothing credible was exported.
     *
     * It is probed before the live window deliberately: when a harness or an
     * operator exports a width, that IS the answer they asked for, and every
     * shape that works today keeps working byte-identically. What this arm
     * cannot see is the window itself — bash refreshes COLUMNS for its own
     * prompt without exporting it, so a plain interactive terminal usually
     * carries no COLUMNS at all, which is exactly the hole
     * {@see terminalColumns()} now fills.
     */
    private static function envColumns(): int|false
    {
        $raw = getenv('COLUMNS');
        if ($raw === false || $raw === '') {
            $raw = $_ENV['COLUMNS'] ?? $_SERVER['COLUMNS'] ?? false;
        }
        if (!is_string($raw) && !is_int($raw)) {
            $raw = false;
        }

        return filter_var(
            $raw,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => 10_000]],
        );
    }

    /**
     * The live arm: the kernel window size of STDOUT through the house probe
     * — {@see Tty}, whose first arm is the TIOCGWINSZ ioctl, the ground
     * truth an exported COLUMNS so often fails to carry. Returns false when
     * the probe cannot answer: STDOUT is not a terminal at all (CI, pipes,
     * redirected output), the probe threw, or the window reports no columns.
     *
     * The terminality guard ahead of the probe is the contract, not
     * defensive noise: sugar-core's probe falls through to opening
     * /dev/tty, which would let a process with a controlling terminal
     * re-flow the output of a PIPE behind its consumer's back — while every
     * byte-identity pin on the non-terminal shapes (CI, the spawned binary)
     * requires the authored page verbatim there.
     */
    private static function terminalColumns(): int|false
    {
        if (self::$terminalColumnsOverride !== null) {
            return self::$terminalColumnsOverride;
        }
        if (!stream_isatty(STDOUT)) {
            return false;
        }

        try {
            $size = (new Tty(STDOUT))->size();
        } catch (\Throwable) {
            return false;
        }

        $columns = (int) ($size['cols'] ?? 0);

        return $columns > 0 ? $columns : false;
    }

    /**
     * Test seam for the live arm: an int arms a pretend window, false pins
     * the "cannot answer" verdict, null restores real probing. The suite
     * pins false for the same reason the renderer cache is pinned there —
     * a byte-identity pin must not inherit the width of whatever terminal
     * happens to run phpunit. Mirrors
     * {@see pretendHostArchiveForTesting()}.
     */
    public static function pretendTerminalColumnsForTesting(int|false|null $columns): void
    {
        self::$terminalColumnsOverride = $columns;
    }

    private static int|false|null $terminalColumnsOverride = null;

    /**
     * Return the --help text for the candy-code binary.
     *
     * This is the plain-text help screen for the one-shot / scripted /
     * CI-friendly invocation mode. It is NOT a TUI component — it is a plain
     * string that gets written directly to STDOUT.
     *
     * The text is ONE catalogue entry, `cli.help.screen` in `lang/en.php`
     * (audit 15b-14): a help screen is translated as a page, column layout
     * included, so it is not split into per-row keys a translator would have
     * to re-align. English is the source of truth; another locale's
     * `lang/<code>.php` replaces the whole page.
     *
     * The page is passed through {@see HelpText::renderPage()} (E453,
     * campaign rerun lane A6): catalogue text is caller-supplied display
     * data, so escapes and stray control bytes are stripped before it
     * reaches a terminal — while renderPage's page variant keeps the
     * embedded newlines that ARE the layout above (the single-line
     * flattening in render() would collapse the whole screen onto one row).
     *
     * The width is then probed ({@see helpRenderWidth()}): the exported
     * COLUMNS first, then the live terminal window. A non-terminal STDOUT —
     * CI, pipes, redirected output — and any probed width at or below the
     * 80-column authored budget see the page BYTE-IDENTICAL, verified by
     * HelpTest. Above
     * the budget, {@see HelpPageReflow::reflow()} re-wraps the aligned
     * columns into the wider window without moving a word: the translators'
     * layout is the budget's layout, and honoring a bigger terminal means
     * giving that layout more room, not a different document.
     */
    public static function screen(): string
    {
        return HelpPageReflow::reflow(
            HelpText::renderPage(Lang::t('cli.help.screen', ['stdin-cap' => NonInteractive::STDIN_CAP_LABEL])),
            self::helpRenderWidth(),
        );
    }

    /**
     * Return the --version line for the candy-code binary, newline-terminated.
     *
     * Plain text on STDOUT, exactly like {@see screen()}: `--version` is the
     * flag a packaging script or a bug report runs first, so it must work on a
     * machine with no provider, no config and no TTY.
     */
    public static function version(): string
    {
        return 'candy-code ' . self::versionString() . "\n";
    }

    /**
     * The installed version of this package, e.g. `v1.2.0`, or
     * `dev-master (3f9eac2)` for a source checkout.
     *
     * Read from Composer's install metadata rather than declared as a literal
     * anywhere in this repo, because a literal is exactly the thing that rots:
     * candy-code ships from a monorepo whose per-lib package is split out and
     * tagged downstream, so nothing in this directory ever learns its own
     * release number — a hardcoded `const VERSION = '0.1.0'` would still say
     * 0.1.0 three tags later, and the bug reports quoting it would be wrong.
     * `InstalledVersions` is derived from whatever actually got installed, so
     * it reports the real tag the moment there is one and stays honest until
     * then. It is also always present: `bin/candy-code` cannot start without
     * the Composer autoloader that defines it.
     *
     * The commit reference is appended for dev versions only. On a dev
     * checkout `dev-master` alone identifies nothing — every checkout since
     * the branch existed says `dev-master` — whereas a tag is already exact
     * and does not need decorating.
     *
     * ISS-082: on a dev version the reference comes from the CHECKOUT when
     * there is one. Composer's install metadata freezes the commit as of the
     * last `composer install`, which in a git checkout rots one commit per
     * pull — bug reports from a monorepo quoted `dev-master (d2f2a58)` while
     * HEAD had moved 115 commits on. A bounded `git rev-parse --short HEAD`
     * under the package's own install path reports what actually runs, with
     * `+dirty` when tracked files differ from it. Installs that are not a
     * checkout (a dist copy under some consumer's `vendor/`, where any git
     * answer would describe the CONSUMER's repository) keep the Composer
     * reference, and tagged versions are untouched by all of this.
     *
     * DST-1/DST-3: inside a phar the archive's own build manifest is the
     * authority, consulted BEFORE `InstalledVersions`. The frozen `vendor/`
     * baked into a release archive carries the ROOT package's dev guess —
     * `dev-master (311f572)` was what the shipped 0.1.0 phar reported — so
     * the Composer metadata cannot answer for an artifact whose version was
     * stamped at build time. When the manifest names a version this class
     * can order — a `v?X.Y.Z` release stamp or a canonical `dev-<shortsha>`
     * dev stamp — that is the answer. A working-tree build (whose fallback
     * stamp is `dev-build`) falls through to every arm below unchanged,
     * which is the honest report for a build that was never named.
     *
     * @param bool $askGit false starts no git process, for a caller on the UI
     *                     thread: a checkout's commit is then read from git's
     *                     files, and `+dirty` is left out
     */
    public static function versionString(bool $askGit = true): string
    {
        $archive = self::hostArchive();
        if ($archive !== '') {
            $stamped = Version::fromPharMetadata($archive);
            if ($stamped !== null) {
                return $stamped;
            }
        }

        // Guarded rather than assumed: a consumer vendoring this package under
        // a non-Composer autoloader (PSR-4 map, phar) gets "unknown" instead of
        // a fatal error on the one command that exists to be diagnostic.
        if (!\class_exists(InstalledVersions::class)) {
            return 'unknown';
        }

        try {
            $pretty = InstalledVersions::getPrettyVersion(self::PACKAGE);
            $reference = InstalledVersions::getReference(self::PACKAGE);
        } catch (\OutOfBoundsException) {
            return 'unknown';
        }

        if ($pretty !== null && \str_contains($pretty, 'dev')) {
            $checkout = $askGit ? self::checkoutReference() : self::checkoutHead();
            if ($checkout !== null) {
                return self::versionStringFor($pretty, $checkout['sha'], $checkout['dirty']);
            }
        }

        return self::versionStringFor($pretty, $reference);
    }

    /**
     * Test seam only (house shape: `SelfUpdate::useErrorStreamForTesting`).
     * Pretends the process was launched from the phar at $path — pass null
     * to restore auto-detection. Without it the DST-1 metadata arm of
     * {@see versionString()} is unreachable from the suite, because a
     * phpunit process never lives inside an archive; the non-injected
     * self-update pin drives the real resolution path through here.
     */
    public static function pretendHostArchiveForTesting(?string $path): void
    {
        self::$hostArchiveOverride = $path;
    }

    private static ?string $hostArchiveOverride = null;

    /**
     * The filesystem path of the phar this process was launched from, or ''
     * when it was not launched from one.
     *
     * TWO shapes, both measured on real builds (the same pair
     * `bin/candy-code`'s autoload guard addresses): `\Phar::running(false)`
     * answers the archive while code runs from inside it, and answers '' in
     * the STUB context — where the process IS the archive. In the stub
     * context this file's `__DIR__` is the archive root itself, so a
     * `.phar`-suffixed `__DIR__` is the archive path (a `.phar`-suffixed
     * `__FILE__` would name a FILE ending in .phar, never the enclosing
     * archive — a one-token bug that reads as working). The suffix gate
     * keeps a stray `.phar`-named plain file from being parsed, and a
     * non-phar install (composer, monorepo checkout, this suite) pays two
     * string checks and answers '' every time.
     */
    private static function hostArchive(): string
    {
        if (self::$hostArchiveOverride !== null) {
            return self::$hostArchiveOverride;
        }

        $running = \Phar::running(false);
        if ($running !== '') {
            return $running;
        }

        $file = __DIR__;

        return \str_ends_with($file, '.phar') ? $file : '';
    }

    /**
     * The commit this checkout is built from, and whether its tracked files
     * differ from it — or null when this install is not a git checkout.
     *
     * Two guards decide "checkout vs vendored copy", because running git in
     * the wrong directory answers a different question than the one asked:
     * the install path must resolve (phars and non-Composer autoloaders have
     * no path to walk from) and must not sit under a `vendor/` directory (a
     * dist-installed copy would otherwise report its CONSUMER's HEAD). The
     * two git calls are bounded ({@see GIT_PROBE_TIMEOUT_SECONDS}) and every
     * refusal — no git binary, no repository, a timeout, output that is not
     * a hex object id — falls back to the Composer reference rather than
     * hiding the version. A dirty read that fails is reported CLEAN: the
     * commit itself was answered honestly, and `--version` must work on a
     * machine where `git status` cannot.
     *
     * Untracked files do NOT set `+dirty` (`status -uno`): the marker answers
     * "is the code that runs what this commit is?", and an untracked note
     * changes nothing that gets built.
     *
     * @return ?array{sha: string, dirty: bool}
     */
    private static function checkoutReference(): ?array
    {
        $real = self::checkoutPath();
        if ($real === null || !GitRunner::available()) {
            return null;
        }

        $git = GitRunner::new($real)->withTimeout(self::GIT_PROBE_TIMEOUT_SECONDS);

        $head = $git->capture(self::GIT_PROBE_MAX_BYTES, 'rev-parse', '--short', 'HEAD');
        $sha = \trim($head['stdout']);
        if ($head['exitCode'] !== 0 || $head['timedOut'] || \preg_match('/^[0-9a-f]{7,40}$/', $sha) !== 1) {
            return null;
        }

        $status = $git->capture(64, 'status', '--porcelain', '-uno');

        return [
            'sha' => $sha,
            'dirty' => $status['exitCode'] === 0 && !$status['timedOut'] && \trim($status['stdout']) !== '',
        ];
    }

    /**
     * {@see checkoutReference()} without a process. The package's own `.git`
     * is a checkout of the split repository; one directory up is the monorepo.
     *
     * @return ?array{sha: string, dirty: bool}
     */
    private static function checkoutHead(): ?array
    {
        $path = self::checkoutPath();
        $sha = $path === null ? null : (GitHead::of($path) ?? GitHead::of(\dirname($path)));

        return $sha === null ? null : ['sha' => $sha, 'dirty' => false];
    }

    /** Where this package runs from, or null for a copy under some `vendor/` or without a path. */
    private static function checkoutPath(): ?string
    {
        $real = \realpath((string) (InstalledVersions::getInstallPath(self::PACKAGE) ?? "\0"));

        return $real === false || \preg_match('#(?:^|/)vendor/#', $real) === 1 ? null : $real;
    }

    /** Wall-clock bound on each of the two ISS-082 probes. */
    private const GIT_PROBE_TIMEOUT_SECONDS = 2.0;

    /** A short object id is 41 bytes; anything bigger is not an id. */
    private const GIT_PROBE_MAX_BYTES = 64;

    /**
     * The decoration rule on its own, given metadata rather than reading it.
     *
     * Split out because the rule has two arms and no single environment can run
     * both: Composer guesses the root package's reference from VCS only when
     * `COMPOSER_ROOT_VERSION` is unset, so a developer checkout ALWAYS has one
     * and CI — which sets that variable workflow-wide — NEVER does. Measured
     * with `composer show --self`: without the variable the source reference is
     * the real commit, with it the reference is empty. A test calling
     * {@see versionString()} therefore only ever exercises whichever arm its own
     * environment permits, which is how a bare `dev-master` reached CI while
     * every local run stayed green.
     *
     * @param ?string $pretty    Composer's pretty version, or null when absent.
     * @param ?string $reference The install's commit, or null when Composer did
     *                           not resolve one.
     * @param bool $dirty        ISS-082: appends `+dirty` to the dev decoration;
     *                           has no effect on a tagged version, which carries
     *                           no decoration to dirty.
     */
    public static function versionStringFor(?string $pretty, ?string $reference, bool $dirty = false): string
    {
        if ($pretty === null || $pretty === '') {
            return 'unknown';
        }

        if ($reference !== null && \str_contains($pretty, 'dev')) {
            return $pretty . ' (' . \substr($reference, 0, 7) . ($dirty ? '+dirty' : '') . ')';
        }

        return $pretty;
    }
}
