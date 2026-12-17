<?php

declare(strict_types=1);

namespace SugarCraft\CandyImage;

use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\Frame;
use SugarCraft\Animation\Player;
use SugarCraft\Animation\Renderer;
use SugarCraft\Cli\CommandSpec;
use SugarCraft\Cli\Option;
use SugarCraft\Cli\ParseOptions;
use SugarCraft\Cli\UsageError;
use SugarCraft\Cli\UsageErrorKind;
use SugarCraft\Cli\ValueType;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\Tty;
use SugarCraft\Core\Util\Tty\Kernel32;
use SugarCraft\Core\Util\Tty\Kernel32Interface;
use SugarCraft\Image\CellGeometry;
use SugarCraft\Image\Detect;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\Mosaic;
use SugarCraft\Image\Scale;
use SugarCraft\Image\Symbol\CanvasMode;
use SugarCraft\Image\Symbol\SymbolMap;
use SugarCraft\Image\TermDb;
use SugarCraft\Releases\PharVersion;

/**
 * Command-line entry point: parse argv, detect the terminal (or honor the
 * explicit --format), decode the image through sugar-image, and write the
 * rendered bytes to stdout.
 *
 * The chafa-independent viewer surface. This class is COMPOSITION
 * ONLY — detection lives in {@see Detect}, protocol selection in
 * {@see Mosaic}, decode/scale in {@see ImageSource}/{@see Scale}. No render
 * logic may ever land here (the façade law). The bin is a
 * two-line shim so every branch is testable in-process; the optional $play
 * seam swaps the blocking animation Program for a callback, mirroring
 * candy-gifview's harness shape.
 *
 * Chafa flag-compat vocabulary (the option table in chicle's
 * chicle-options.c) and what this viewer honors:
 * --format/--size/--scale/--dump-detect are wired; --polite is
 * an accepted no-op (this viewer always renders inline and synchronously);
 * --symbols=CLASS[+CLASS...], --canvas=MODE and --work=N thread the
 * dials the sugar-image exposes (the symbol-corpus selector grammar,
 * canvas mode, work factor) — a no-op on backends that do not
 * speak the dial. --passthrough=screen refuses with a pointer: the
 * Screen envelope is detection-chosen, never forced. --probe=off is refused
 * like any unknown flag. The probe-free seam is Mosaic::fromModeString(mode,
 * probe: false) via Detect::fromEnv, and --format validation uses it. Mapping
 * --probe=off onto it would change the auto() protocol choice (Kitty
 * unconfirmed, no DA1 sixel query), which this viewer does not take on.
 * --format=chafa is REFUSED by design: candy-image's whole point is a viewer that
 * does not shell out to chafa.
 */
final class Cli
{
    /** Last-resort answer for non-Composer runtime shapes (see runningVersion). */
    public const VERSION = '0.1.0';

    /** The tag family this app's stamps live in (shared with the phar builder). */
    public const TAG_PREFIX = 'candy-image/';

    /**
     * The version this run reports: the phar archive's build stamp when
     * executing inside one (InstalledVersions lies under the frozen
     * vendor/), else what Composer's install metadata says the package IS,
     * else the compiled-in {@see VERSION} constant. The archive is
     * identified by \Phar::running(false), which is exactly the real path the
     * \Phar constructor wants here (the class file only ever runs when
     * required from inside the archive, never as the stub itself).
     *
     * candy-image-015 (stdout carve-out, stated at the source the stdout
     * version line draws from): every answer here is either grammar-closed or
     * first-party. The archive arm passes only {@see
     * \SugarCraft\Releases\PharVersion::normalizeStamp()} survivors — bare
     * `X.Y.Z` or `dev-<7..40 hex>` / `dev-build` — junk (including forged
     * escape sequences) is dropped to the fallback, never half-parsed
     * (VersionTest's junk pin); the metadata arm answers from this package's
     * own install registry; the last resort is the compiled constant. So the
     * `--version` and usage writes in run() may emit this value on STDOUT
     * un-swept; the err() sweep law stays universal on STDERR.
     */
    public static function runningVersion(): string
    {
        return PharVersion::new(self::TAG_PREFIX, self::installedVersion())->withPharPath(\Phar::running(false))->current();
    }

    /**
     * The frozen VERSION constant rots the day a real tag ships: composer
     * installs and git clones would keep reporting 0.1.0 while Packagist
     * serves something else. InstalledVersions is derived from what actually
     * got installed, so it answers `dev-master` in a checkout (today's only
     * truth — no release exists), the real tag once one ships, and the
     * constant survives purely as the last resort for non-Composer runtime
     * shapes (preference order and dev-version honesty follow candy-top's
     * Help::versionString precedent).
     */
    private static function installedVersion(): string
    {
        // Guarded, not assumed: vendoring this package under a non-Composer
        // autoloader must make --version diagnostic, not fatal.
        if (!\class_exists(\Composer\InstalledVersions::class)) {
            return self::VERSION;
        }

        try {
            $pretty = \Composer\InstalledVersions::getPrettyVersion('sugarcraft/candy-image');
        } catch (\OutOfBoundsException) {
            return self::VERSION;
        }

        return \is_string($pretty) && $pretty !== '' ? $pretty : self::VERSION;
    }

    public const EXIT_OK = 0;
    public const EXIT_USAGE = 1;
    public const EXIT_INPUT = 2;

    /** Viewport used when STDOUT is not a tty (piped output, CI, examples). */
    public const FALLBACK_CELLS_W = 60;
    public const FALLBACK_CELLS_H = 24;

    /** Windows console codepage that decodes UTF-8 (candy-image-023). */
    private const UTF8_OUTPUT_CP = 65001;

    /**
     * Ceiling for a single --width/--height/--size leg. Arbitrary digits
     * otherwise reach the sugar-image renderers unclamped — the memory
     * fatal they raise there exits 255, breaching the documented
     * 0/1/2 exit contract — so the façade refuses oversized boxes at
     * parse time (the argv validation job lives here, not in the lib).
     */
    public const MAX_CELL_DIM = 100_000;

    /**
     * Product ceiling for the whole render box, re-derived from a
     * wall-clock budget (candy-image-002). The old 25M figure (from
     * candy-image-030) sat exactly ON the box that "measured no output
     * in 20 s" — a ceiling that itself freezes for minutes is not a
     * refusal. Measured on this host (2026-12-16, PHP 8.3.37, ext-gd,
     * `--format=ascii`, the cheapest text tier): 200x100 in 0.18 s,
     * 500x500 in 0.59 s, 1000x1000 in 1.9 s, 2000x1000 in 3.5 s — a
     * steady ~1.8 µs/cell. A 10 s interactive-patience budget at that
     * rate divides to 5,000,000 cells (≈9 s worst case on the measured
     * rate); the bound stays exclusive, so a box reaching the product
     * refuses. Dearer tiers breach sooner on their own arithmetic —
     * the Sixel pixel canvas and the animate decoder grid — and each
     * gets a protocol-aware pre-refusal at its entry, so every
     * oversized box converges on this one rc=1 wording instead of
     * leaking library exceptions at rc=2. The per-leg MAX_CELL_DIM
     * still caps each leg. (STEP-33 re-quotes the README figures.)
     */
    public const MAX_CELL_PRODUCT = 5_000_000;

    /**
     * --format vocabulary: every chicle vocabulary word mapped by
     * {@see Mosaic::fromModeString()} on this base EXCEPT 'chafa' (refused
     * separately with its own message) — and except the library's extra
     * 'ansi' alias for halfblock, deliberately off the CLI surface so the
     * documented words stay chicle's own. Text-grid tiers are spelled
     * with chicle's short names as aliases.
     *
     * Hand-copied, not derived: fromModeString() is a match with no
     * enumerable vocabulary. Accepted exception: a word added to
     * fromModeString() is rejected here with the cli.bad_format message
     * ("unknown render format") until it is also added to this list. Its
     * reason: fromModeString() exposes no list of its words to derive this from.
     */
    private const FORMATS = [
        'auto', 'sixel', 'kitty', 'iterm2',
        'half', 'halfblock', 'quarter', 'quarterblock',
        'ascii', 'ansi16', 'ansi256', 'truecolor',
        'symbols', 'symbol', 'sym',
    ];

    private function __construct()
    {
    }

    /**
     * Value-flag vocabulary the app-side semantic walk owns; the spec is
     * built from it, so parser recognition and validation can never drift
     * apart (the roster parity test derives one from the other).
     */
    private const VALUE_ROSTER = ['format', 'width', 'height', 'size', 'scale', 'passthrough', 'symbols', 'canvas', 'work'];

    /**
     * The sugar-cli spec for this viewer's argv surface (P4-3e). Values are
     * declared raw Strings on purpose: every flag's coercion (cell digits,
     * size pairs, scale names, symbol selectors, canvas modes, work
     * integers) carries its own refusal message, and typing them here would
     * move that wording into the parser — a wider change than this row
     * sanctions. --polite is the one value option whose bare spelling IS a
     * value (the empty on/off no-op), so it declares withOptionalValue().
     * -v is deliberately NOT declared: this viewer never had a --version
     * short, and inventing one here would be a behavior change.
     */
    private static function candyImageSpec(): CommandSpec
    {
        $spec = CommandSpec::new('candy-image');

        foreach (self::VALUE_ROSTER as $name) {
            $spec = $spec->withOption(Option::value($name)->withType(ValueType::String));
        }

        return $spec
            ->withOption(Option::value('polite')->withType(ValueType::String)->withOptionalValue(true))
            ->withOption(Option::flag('help')->withShort('h'))
            ->withOption(Option::flag('version'))
            ->withOption(Option::flag('dump-detect'))
            ->withOption(Option::flag('animate'));
    }

    /**
     * Every option the spec declares, in declaration order. The parity test
     * pins this against the visible flag surface; the doctrine is
     * gifview's (roster derives from the spec, never hand-maintained).
     *
     * @return list<string>
     */
    public static function optionRoster(): array
    {
        return \array_values(\array_map(static fn (Option $option): string => $option->name(), self::candyImageSpec()->options()));
    }

    /**
     * Parse knobs: short grouping stays OFF so '-vh' refuses as one unknown
     * token (this viewer spells no grouped shorts), and every other knob
     * keeps its default — dash-shaped values are NOT consumed, so
     * '--format --oops' refuses at --format, and a space-form value that
     * the parser DOES consume never reaches output because the semantic
     * walk refuses the bare spelling at its own earlier position.
     */
    private static function parseOptions(): ParseOptions
    {
        return ParseOptions::new()->withShortGroupingOff();
    }

    /**
     * Phase one: the events that end the walk immediately — help, version,
     * the bare-'--' refusal this viewer keeps, and the one-file positional
     * bound — found in raw token order. Positionals are counted over RAW
     * tokens (a parser-consumed space-form value still occupies its slot
     * here), which is exactly how the retired loop counted them.
     *
     * @param list<string> $tokens
     *
     * @return array{0: ?int, 1: string, 2: string, 3: ?string} [position, kind, arg, file]
     */
    private static function decisionScan(array $tokens): array
    {
        $file = null;

        foreach ($tokens as $index => $token) {
            if ($token === '--help' || $token === '-h') {
                return [$index, 'help', '', $file];
            }

            if ($token === '--version') {
                return [$index, 'version', '', $file];
            }

            if ($token === '--') {
                return [$index, 'dashdash', '', $file];
            }

            // Lone '-' is a real filename spelling (stdin conventions in
            // the wild); anything else starting with a dash is grammar,
            // owned by the spec/semantic phases.
            if ($token === '-' || !\str_starts_with($token, '-')) {
                if ($file === null) {
                    $file = $token;
                    continue;
                }

                return [$index, 'path', $token, $file];
            }
        }

        return [null, '', '', $file];
    }

    /**
     * Phase three: every value's meaning, validated in argv order with the
     * old loop's immediate-return cadence (the first refusal in walk order
     * is the only one the caller ever sees). The parser already proved the
     * shapes are attached-to-known-flags form; this walk never reads
     * ParsedArgs values on purpose — coercion and its wording stay app-side
     * (the gifview doctrine). State is written through by-reference so a
     * clean walk leaves main() holding exactly what the retired loop built.
     *
     * @param list<string>           $tokens
     * @param-out string             $format
     * @param-out int|null           $width
     * @param-out int|null           $height
     * @param-out bool               $sizeSeen
     * @param-out Scale|null         $scale
     * @param-out bool               $animate
     * @param-out bool               $dump
     * @param-out string             $passthrough
     * @param-out string|null        $symbols
     * @param-out CanvasMode|null    $canvas
     * @param-out float|null         $work
     * @param-out array<string,bool> $animateDials
     *
     * @return ?array{0: int, 1: string} [position, refusal message]
     */
    private static function semanticPass(array $tokens, string &$format, ?int &$width, ?int &$height, bool &$sizeSeen, ?Scale &$scale, bool &$animate, bool &$dump, string &$passthrough, ?string &$symbols, ?CanvasMode &$canvas, ?float &$work, array &$animateDials): ?array
    {
        foreach ($tokens as $index => $token) {
            if ($token === '--dump-detect') {
                $dump = true;
                continue;
            }

            if ($token === '--animate') {
                $animate = true;
                continue;
            }

            // chafa's --polite selects its async-worker render model; this
            // viewer is inline and synchronous by construction, so the flag
            // is accepted for muscle-memory and changes nothing (documented).
            // Its value slot takes the empty, on and off spellings only —
            // str_starts_with alone would otherwise swallow any junk tail.
            if ($token === '--polite') {
                continue;
            }

            if (\str_starts_with($token, '--polite=')) {
                $raw = \substr($token, \strlen('--polite='));

                if (!\in_array(strtolower($raw), ['', 'on', 'off'], true)) {
                    return [$index, Lang::t('cli.bad_value', ['flag' => '--polite', 'value' => $raw])];
                }

                continue;
            }

            if (!\str_starts_with($token, '--')) {
                continue;
            }

            $flag = \substr($token, 2);
            $raw = null;

            if (($eq = \strpos($flag, '=')) !== false) {
                $raw = \substr($flag, $eq + 1);
                $flag = \substr($flag, 0, $eq);
            }

            if (!\in_array($flag, self::VALUE_ROSTER, true)) {
                // Not this walk's problem: the spec arms map unknown
                // options and unexpected attached values onto the same
                // cli.bad_flag line the retired loop printed.
                continue;
            }

            if ($raw === null || $raw === '') {
                return [$index, Lang::t('cli.bad_value', ['flag' => '--' . $flag, 'value' => ''])];
            }

            switch ($flag) {
                case 'format':
                    if ($raw === 'chafa') {
                        return [$index, Lang::t('cli.chafa_refused')];
                    }
                    // Validation only needs the spelling, so it runs probe-free. The default
                    // auto() probe here ran before --passthrough was applied, and under tmux
                    // it could turn allow-passthrough on although the user asked for none.
                    // Behavior change: the auto() probe now runs at render, after the
                    // passthrough choice is applied. Under tmux with --passthrough=none,
                    // Kitty APC and wrapped sixel may fall back to symbols.
                    if (!\in_array(strtolower($raw), self::FORMATS, true) || Mosaic::fromModeString($raw, probe: false) === null) {
                        return [$index, Lang::t('cli.bad_format', ['value' => $raw])];
                    }
                    $format = strtolower($raw);
                    $animateDials['--format'] = true;
                    break;
                case 'width':
                    if ($sizeSeen) {
                        return [$index, Lang::t('cli.bad_value', ['flag' => '--width', 'value' => $raw])];
                    }
                    $width = self::parseCells($raw);
                    if ($width === null) {
                        return [$index, Lang::t('cli.bad_value', ['flag' => '--width', 'value' => $raw])];
                    }
                    break;
                case 'height':
                    if ($sizeSeen) {
                        return [$index, Lang::t('cli.bad_value', ['flag' => '--height', 'value' => $raw])];
                    }
                    $height = self::parseCells($raw);
                    if ($height === null) {
                        return [$index, Lang::t('cli.bad_value', ['flag' => '--height', 'value' => $raw])];
                    }
                    break;
                case 'size':
                    if ($width !== null || $height !== null) {
                        return [$index, Lang::t('cli.bad_value', ['flag' => '--size', 'value' => $raw])];
                    }
                    $box = self::parseSize($raw);
                    if ($box === null) {
                        return [$index, Lang::t('cli.bad_value', ['flag' => '--size', 'value' => $raw])];
                    }
                    [$width, $height] = $box;
                    $sizeSeen = true;
                    break;
                case 'scale':
                    $case = Scale::fromName(strtolower($raw));
                    if ($case === null) {
                        return [$index, Lang::t('cli.bad_value', ['flag' => '--scale', 'value' => $raw])];
                    }
                    $scale = $case;
                    $animateDials['--scale'] = true;
                    break;
                case 'symbols':
                    // Chafa's tag-selector grammar; the
                    // library validates (unknown class = configuration
                    // error, never a silently empty corpus).
                    try {
                        SymbolMap::new()->withSelectors($raw);
                    } catch (\InvalidArgumentException) {
                        return [$index, Lang::t('cli.bad_symbols', ['value' => $raw])];
                    }
                    $symbols = $raw;
                    $animateDials['--symbols'] = true;
                    break;
                case 'canvas':
                    $mode = CanvasMode::tryFrom(strtolower($raw));
                    if ($mode === null) {
                        return [$index, Lang::t('cli.bad_value', ['flag' => '--canvas', 'value' => $raw])];
                    }
                    $canvas = $mode;
                    $animateDials['--canvas'] = true;
                    break;
                case 'work':
                    $factor = self::workDialToFactor($raw);
                    if ($factor === null) {
                        return [$index, Lang::t('cli.bad_value', ['flag' => '--work', 'value' => $raw])];
                    }
                    $work = $factor;
                    $animateDials['--work'] = true;
                    break;
                case 'passthrough':
                    $value = strtolower($raw);
                    if ($value === 'auto' || $value === 'none') {
                        $passthrough = $value;
                        break;
                    }

                    return [$index, Lang::t('cli.passthrough_refused', ['value' => $raw])];
            }
        }

        return null;
    }

    /**
     * Map a sugar-cli UsageError onto this viewer's existing refusal
     * lines, byte-for-byte (P4-3e). The parser stops at its first error,
     * and only a few kinds can come from this spec: MissingValue (a value
     * flag with neither attached nor consumable spelling) and
     * UnknownOption / UnexpectedValue (names and shapes the retired
     * loop's flag table rejected the same way).
     *
     * @param resource $stderr
     */
    private static function usageRefusal(UsageError $error, $stderr): int
    {
        $option = (string) $error->option();

        switch ($error->kind()) {
            case UsageErrorKind::MissingValue:
            case UsageErrorKind::EmptyValue:
                self::err($stderr, Lang::t('cli.bad_value', ['flag' => $option, 'value' => '']));

                return self::EXIT_USAGE;
            case UsageErrorKind::UnknownOption:
            case UsageErrorKind::UnexpectedValue:
                self::err($stderr, Lang::t('cli.bad_flag', ['flag' => self::refusalFlagName($option)]));

                return self::EXIT_USAGE;
            default:
                // Fail loud rather than mislabel: an unhandled grammar kind
                // is parser drift, not the user's input (candy-image-028's
                // internal-fault wording; exit codes stay inside 0/1/2).
                return self::internalFault(new \RuntimeException('the argv parser produced an unhandled refusal: ' . $error->kind()->name), $stderr);
        }
    }

    /**
     * The flag name a parser refusal should name: full token text minus
     * its leading dashes, cut at the first '=' (so --colors=1 answers as
     * '--colors' did in the retired loop).
     */
    private static function refusalFlagName(string $option): string
    {
        $name = \ltrim($option, '-');

        if (($eq = \strpos($name, '=')) !== false) {
            $name = \substr($name, 0, $eq);
        }

        return $name;
    }

    /**
     * Run the viewer front end.
     *
     * @param list<string> $argv   full argument vector, script name at index 0
     * @param resource     $stdout stream for rendered bytes / info output
     * @param resource     $stderr stream for usage and error output
     * @param ?\Closure(Player): int $play test seam: invoked with the wired
     *        Player instead of launching the blocking Program loop; its int
     *        becomes the exit code.
     * @param ?\Closure(string, int, int): list<Frame> $decode seam (P4-3e,
     *        mirroring candy-gifview's landed idiom): replaces the blocking
     *        sugar-animation decode so a host running the viewer inside an
     *        event loop can move that work off it; null keeps the library
     *        decoder byte-for-byte.
     * @param ?\Closure(resource): ?array{cols:int,rows:int} $ttySize seam
     *        (candy-image-014): replaces the tty geometry probe behind
     *        {@see viewportCells()}, answering live winsize for the stream
     *        it is handed or null for "no tty speaks"; null keeps the
     *        sugar-core Tty facade — now built on $stdout, never on the
     *        process-global STDOUT.
     */
    public static function main(array $argv, $stdout, $stderr, ?\Closure $play = null, ?\Closure $decode = null, ?\Closure $ttySize = null): int
    {
        $file = null;
        $format = 'auto';
        $width = null;
        $height = null;
        $scale = null;
        $animate = false;
        $dump = false;
        $passthrough = 'auto';
        $symbols = null;
        $canvas = null;
        $work = null;
        $sizeSeen = false;
        /** @var array<string,true> render dials explicitly accepted this run */
        $animateDials = [];

        // P4-3e — argv recognition rides sugar-cli's CommandSpec. The
        // hand-rolled token walk is gone; its ORDERING contract is
        // re-implemented byte-for-byte on top of the parse: all three
        // phases run over the same token list, every candidate refusal
        // carries the position of the token that provoked it, and the
        // earliest fires — exactly as the old loop's immediate returns
        // did. The spec owns recognition (unknown options, attached
        // values on switches); the app-side semantic walk owns every
        // value's coercion, so no message, exit code or validation
        // cadence moved.
        $tokens = \array_slice($argv, 1);
        [$decisionPos, $decisionKind, $decisionArg, $decisionFile] = self::decisionScan($tokens);
        $parse = self::candyImageSpec()->parse($tokens, [], self::parseOptions());
        $semanticFault = self::semanticPass($tokens, $format, $width, $height, $sizeSeen, $scale, $animate, $dump, $passthrough, $symbols, $canvas, $work, $animateDials);

        /** @var list<array{int, string, mixed}> $events */
        $events = [];

        if ($decisionPos !== null) {
            $events[] = [$decisionPos, $decisionKind, $decisionArg];
        }

        if ($parse instanceof UsageError) {
            $events[] = [$parse->position() ?? 0, 'spec', $parse];
        }

        if ($semanticFault !== null) {
            $events[] = [$semanticFault[0], 'semantic', $semanticFault[1]];
        }

        if ($events !== []) {
            // Same-position ties fire the decision/spec first: when the
            // parser refused a token the old loop never reached that
            // flag's validator, so the spec's line must win the tie.
            \usort($events, static fn (array $a, array $b): int => [$a[0], $a[1] === 'semantic' ? 1 : 0] <=> [$b[0], $b[1] === 'semantic' ? 1 : 0]);
            [, $kind, $payload] = $events[0];

            switch ($kind) {
                case 'help':
                    // candy-image-015 carve-out: first-party lang static — the
                    // stdout writes in this block never carry foreign bytes.
                    \fwrite($stdout, Lang::t('cli.usage') . "\n");

                    return self::EXIT_OK;
                case 'version':
                    // candy-image-015 carve-out: runningVersion() is grammar-
                    // closed or first-party (see its docblock), so this line
                    // reaches the terminal unswept by contract, not by chance.
                    \fwrite($stdout, 'candy-image ' . self::runningVersion() . "\n");

                    return self::EXIT_OK;
                case 'dashdash':
                    // candy-image never grew the end-of-options hatch: a
                    // bare '--' keeps refusing with the empty-flag line.
                    self::err($stderr, Lang::t('cli.bad_flag', ['flag' => '']));

                    return self::EXIT_USAGE;
                case 'path':
                    self::err($stderr, Lang::t('cli.too_many', ['arg' => $payload]));

                    return self::EXIT_USAGE;
                case 'spec':
                    return self::usageRefusal($payload, $stderr);
                default:
                    self::err($stderr, (string) $payload);

                    return self::EXIT_USAGE;
            }
        }

        $file = $decisionFile;

        // m19 — the tmux/GNU-Screen transaction switch is a process-global in
        // sugar-image; a CLI run must scope it, not leave it stamped after
        // main() returns (library embedding callers share the process).
        $wasAutoPassthrough = Detect::autoPassthrough();
        Detect::setAutoPassthrough($passthrough === 'auto');

        try {
            if ($dump) {
                return self::dumpDetect($stdout, $stderr);
            }

            if ($file === null) {
                self::err($stderr, Lang::t('cli.usage'));

                return self::EXIT_USAGE;
            }

            // A directory argument is the classic first-run confusion: the
            // library's is_file() failure reports it as "File not found:
            // /tmp/dir", which reads like a typo (candy-image-031). Name the
            // real problem app-side, on both decode legs, without touching
            // sugar-image's throw roster (a lib-side split is their lane).
            if (\is_dir($file)) {
                self::err($stderr, Lang::t('cli.not_a_file', ['path' => $file]));

                return self::EXIT_INPUT;
            }

            // The animation path steers only the viewport box: --width/--height/
            // --size apply to it, while the render dials below speak only to the
            // still-image path and would be silently dropped. Refuse the
            // combination with the named list instead (M4).
            if ($animate && $animateDials !== []) {
                self::err($stderr, Lang::t('cli.animate_dials_refused', ['flags' => implode(', ', array_keys($animateDials))]));

                return self::EXIT_USAGE;
            }

            // The per-leg cap alone admits multi-minute boxes (each leg
            // up to 100,000); render time scales with the product, so a
            // box reaching MAX_CELL_PRODUCT is refused up front instead
            // of looking frozen (candy-image-030). The old seat checked
            // only explicit argv pairs and assumed "no viewport is wide
            // enough to matter" — both halves of that premise are false
            // (candy-image-001): a single leg rides the viewport on the
            // other (measured: --width=6000 burned 25 s of CPU at zero
            // output), and an unset height additionally rides the
            // library's aspect derivation, whose worst case is a 1:1
            // box. The guard therefore consults the chosen-or-env pair,
            // bounding each unset leg by the worst the active path
            // builds from it — the viewport height on the animate lane,
            // the width itself (1:1) on the still lane — refusing every
            // spelling of a ceiling-reaching box with the same named
            // usage error.
            [$viewportW, $viewportH] = self::viewportCells($stdout, $ttySize);
            $cellsW = $width ?? $viewportW;
            $cellsH = $height ?? ($animate ? $viewportH : $cellsW);
            if ($cellsW * $cellsH >= self::MAX_CELL_PRODUCT) {
                self::err($stderr, Lang::t('cli.box_too_large', [
                    'cells' => number_format($cellsW * $cellsH),
                    'limit' => number_format(self::MAX_CELL_PRODUCT),
                ]));

                return self::EXIT_USAGE;
            }

            if ($animate) {
                // --animate enters the blocking interactive Program loop; with
                // neither standard stream attached to a terminal there is no
                // one to steer the player and the pump spins CPU forever
                // (candy-image-004). Refuse loudly, same lane as every other
                // usage error. The $play seam is exempt: it replaces exactly
                // that loop, so Program->run() is never reached. This is a bare
                // presence check, not protocol detection, so it stays on core
                // stream_isatty() and is not migrated to the sugar-image presenter.
                if ($play === null && !\stream_isatty(STDIN) && !\stream_isatty(STDOUT)) {
                    self::err($stderr, Lang::t('cli.animate_requires_terminal'));

                    return self::EXIT_USAGE;
                }

                // The decoder holds its own, far smaller grid ceiling
                // (100,000 cells) and answers a box over it with a
                // library RuntimeException — which the rc=2 catch inside
                // animate() re-emitted as decoder wording (candy-image-
                // 002). Refuse app-side first on the single
                // cli.box_too_large line at rc=1; the strict comparison
                // mirrors the decoder's own boundary, so a box it would
                // decode is never refused here. The $decode seam is
                // exempt: it replaces exactly that decoder, so its
                // ceiling cannot apply (same doctrine as the $play
                // exemption above).
                if ($decode === null && $cellsW * $cellsH > Decoder::MAX_CELLS) {
                    self::err($stderr, Lang::t('cli.box_too_large', [
                        'cells' => number_format($cellsW * $cellsH),
                        'limit' => number_format(Decoder::MAX_CELLS),
                    ]));

                    return self::EXIT_USAGE;
                }

                return self::animate($file, $cellsW, $cellsH, $stdout, $stderr, $play, $decode);
            }

            try {
                $image = ImageSource::fromFile($file);
            } catch (\InvalidArgumentException | \RuntimeException $e) {
                self::err($stderr, $e->getMessage());

                return self::EXIT_INPUT;
            }

            try {
                // The auto ladder's Kitty/sixel confirmation legs are live
                // tty exchanges (APC query, DA1 reply): with a redirected
                // output stream no terminal can answer them, yet the probe
                // still ran and the protocol choice came out as luck — a
                // sixel/kitty envelope could land in a file or pipe
                // (candy-image-007). With a non-tty $stdout, auto now
                // resolves to the text tier WITHOUT probing at all: the
                // README's "gets symbols text, not Kitty bytes" promise,
                // enforced instead of emergent. The is_resource() leg
                // mirrors the codepage arming gate below — a closed handle
                // is not a tty either. Explicit --format values are
                // untouched: forcing kitty bytes into a file stays the
                // documented escape hatch.
                $mosaic = $format === 'auto' && !(\is_resource($stdout) && \stream_isatty($stdout))
                    ? Mosaic::symbols()
                    : (Mosaic::fromModeString($format) ?? Mosaic::auto());
                if ($symbols !== null) {
                    $mosaic = $mosaic->withSymbolSelectors($symbols);
                }
                if ($canvas !== null) {
                    $mosaic = $mosaic->withCanvasMode($canvas);
                }
                if ($work !== null) {
                    $mosaic = $mosaic->withWorkFactor($work);
                }
                if ($scale !== null) {
                    $mosaic = $mosaic->withScale($scale);
                }
                // Sixel paints a PIXEL canvas (cells × terminal font
                // size), so a box that rides under the cell-product
                // ceiling can still blow the source's pixel budget
                // inside the renderer — which answered with a library
                // InvalidArgumentException (sixel.canvas_too_large) that
                // the rc=2 catch below re-emitted as library wording
                // (candy-image-002). Recompute the same canvas the
                // renderer will (protocol() names the inner behind a
                // tmux/screen decorator, so detection is not shadowed
                // by passthrough) and refuse app-side on the single
                // rc=1 box_too_large line when it reaches maxPixels.
                // The comparison mirrors SixelRenderer::encodeInto()
                // byte-for-byte, so a canvas it would render is never
                // refused here and one it would throw on is refused
                // first.
                if (str_contains($mosaic->protocol(), 'sixel')) {
                    $cellPx = 10 * 20;
                    $font = $mosaic->fontSize();
                    if ($font !== null) {
                        $cellPx = $font['cellWidth'] * $font['cellHeight'];
                    }
                    $renderH = $height ?? CellGeometry::heightCells($cellsW, $image->aspectRatio());
                    if ($image->maxPixels > 0 && $cellsW * $renderH * $cellPx > $image->maxPixels) {
                        self::err($stderr, Lang::t('cli.box_too_large', [
                            'cells' => number_format($cellsW * $renderH),
                            'limit' => number_format(intdiv($image->maxPixels, $cellPx)),
                        ]));

                        return self::EXIT_USAGE;
                    }
                }
                $bytes = $mosaic->render($image, $cellsW, $height);
            } catch (\InvalidArgumentException | \RuntimeException $e) {
                // The decoder/validator vocabulary sugar-image actually
                // declares — a real problem with the caller's combination
                // of file and flags.
                self::err($stderr, $e->getMessage());

                return self::EXIT_INPUT;
            } catch (\Throwable $e) {
                // \Error/TypeError territory: programmer error or library
                // drift, NOT the user's input — naming the class tells the
                // truth instead of blaming the file (candy-image-028). No
                // in-process trigger is known against the narrowed
                // vocabulary today (sugar-image throws only the two classes
                // above); this arm is the documented safety net keeping the
                // 0/1/2 contract whole should that change.
                return self::internalFault($e, $stderr);
            }

            // Windows console decodes bytes by the current OUTPUT codepage,
            // which is an OEM page (CP437/850/936…) by default; the text
            // tiers print UTF-8 multibyte glyphs, so an unarmed console
            // would mojibake the still render (candy-image-023). The arm
            // restores the previous page before the exit code is returned;
            // off Windows (or without the FFI seam) it is a no-op.
            $restoreCodepage = self::armWindowsOutputCodepage($stdout);
            try {
                $delivery = self::writePayload($stdout, $bytes);
                if ($delivery === null && !str_ends_with($bytes, "\n")) {
                    $delivery = self::writePayload($stdout, "\n");
                }
            } finally {
                if ($restoreCodepage !== null) {
                    $restoreCodepage();
                }
            }

            if ($delivery !== null) {
                self::err($stderr, $delivery);

                return self::EXIT_INPUT;
            }

            return self::EXIT_OK;
        } finally {
            Detect::setAutoPassthrough($wasAutoPassthrough);
        }
    }

    /**
     * Single stderr choke point: every message this class prints can
     * carry foreign bytes (argv values, exception text), so they pass
     * through the repo-wide untrusted sweep before reaching the
     * terminal — a forged escape sequence must never be emitted raw.
     *
     * @param resource $stderr
     */
    private static function err($stderr, string $message): void
    {
        // Best-effort by construction: stderr IS the last channel, so a
        // failed write here has nowhere left to report itself — the
        // accounting lives in writePayload's return for the payload lanes.
        self::writePayload($stderr, Sanitize::untrusted($message) . "\n");
    }

    /**
     * Delivery-accounted payload write. PHP ignores SIGPIPE, so a render
     * truncated by an early-closed reader (`… | head -c10`) would
     * otherwise exit 0 with half its bytes delivered: every payload
     * fwrite's return must agree with strlen, or the caller reports the
     * shortfall and exits 2 (the delivery-failure class — a new code
     * would breach the documented 0/1/2 contract). Help and version
     * writes stay unguarded on purpose: one cosmetic line into a closed
     * pager is not worth a branch. Returns null when the whole payload
     * landed, the human-readable failure otherwise.
     *
     * @param resource $stream
     */
    private static function writePayload($stream, string $bytes): ?string
    {
        $written = @\fwrite($stream, $bytes);

        return $written === \strlen($bytes)
            ? null
            : 'write failed: ' . ($written === false ? 0 : $written) . '/' . \strlen($bytes) . ' bytes delivered';
    }

    /**
     * Test seams for the three --dump-detect detection legs
     * (candy-image-006/012): when non-null the leg calls the seam instead
     * of the real layer, so a refusal arm can make exactly one leg throw
     * and pin that its guard — not a 255 exit — answers. A test seam, not
     * a knob: null is the production shape, set only by tests through
     * Reflection (the Detect::lastDa1Reply / Mosaic::autoMemo idiom).
     *
     * @var ?\Closure(array): mixed
     */
    private static ?\Closure $termDbLegSeam = null;
    /** @var ?\Closure(): mixed */
    private static ?\Closure $probeLegSeam = null;
    /** @var ?\Closure(): mixed */
    private static ?\Closure $autoLegSeam = null;

    /**
     * Print the resolved terminal detection state — the chafa
     * --dump-detect surface that answers "why is my image blank in this
     * terminal". Read-only: env table, TermDb match,
     * Detect capability, DA1 reply, auto() selection, palette report.
     *
     * @param resource $stdout
     * @param resource $stderr
     */
    private static function dumpDetect($stdout, $stderr): int
    {
        $failure = null;
        $write = static function (string $line) use ($stdout, &$failure): void {
            if ($failure !== null) {
                return; // the reader is gone; every later line would just stack shortfalls
            }
            $failure = self::writePayload($stdout, Sanitize::untrusted($line) . "\n");
        };

        $write('candy-image ' . self::runningVersion() . ' — terminal detection dump');
        // The whole evidence roster the detection chain consults, not the
        // old hand-picked TERM/COLORTERM pair: on cmd/PowerShell hosts TERM
        // is absent, under tmux the inner TERM lies, and the emulator
        // families that actually need this diagnostic (kitty, WezTerm, VTE,
        // Ghostty…) signal through their own variables (candy-image-025).
        // Absent-versus-empty is kept distinct — `(empty)` is itself a
        // finding (some wrappers blank TERM rather than unset it).
        // One snapshot serves both the table and the chain match, so the
        // printed evidence is exactly what the chain consumed (P1-13c-image).
        $env = TermDb::snapshotEnv();
        $envParts = [];
        foreach (TermDb::ENV_KEYS as $envKey) {
            $envValue = $env[$envKey] ?? false;
            $envParts[] = $envKey . '=' . ($envValue === false ? '(unset)' : ($envValue === '' ? '(empty)' : $envValue));
        }
        $write('env: ' . implode('  ', $envParts));

        try {
            $termDb = self::$termDbLegSeam;
            $info = $termDb === null ? TermDb::matchChain($env) : $termDb($env);
            $passthrough = [];
            foreach ($info->passthrough as $protocol => $needed) {
                $passthrough[] = $protocol . ($needed ? '=needs' : '=direct');
            }
            $write('term-db: chain=' . $info->chain
                . '  claims=' . ($info->claims === [] ? '(none)' : implode(',', $info->claims))
                . '  passthrough=' . ($passthrough === [] ? '(none)' : implode(',', $passthrough))
                . '  mux=' . ($info->mux ?? '(none)'));
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            // The detection layers' declared input vocabulary: name it on
            // stderr and exit 2, exactly as the still-render lane does. An
            // escaping throw here exited 255 — a code the 0/1/2 table does
            // not promise (candy-image-006/012).
            self::err($stderr, $e->getMessage());

            return self::EXIT_INPUT;
        } catch (\Throwable $e) {
            return self::internalFault($e, $stderr);
        }

        try {
            $probe = self::$probeLegSeam;
            $cap = $probe === null ? Detect::probe() : $probe();
            $write('detect: sixel=' . ($cap->sixel ? 'yes' : 'no')
                . '  kitty=' . ($cap->kitty ? 'yes' : 'no')
                . '  iterm2=' . ($cap->iterm2 ? 'yes' : 'no')
                . '  halfblock=' . ($cap->halfblock ? 'yes' : 'no')
                . '  chafa=' . ($cap->chafa ? 'yes' : 'no')
                . '  tmux=' . ($cap->inTmux ? 'yes' : 'no'));
            $write('detect: summary=' . $cap->detectSummary());
            $write('cell-px: ' . ($cap->cellSize === null
                ? '(not probed)'
                : $cap->cellSize->cellWidth . 'x' . $cap->cellSize->cellHeight));
            $write('default-fg: ' . ($cap->defaultFg ?? '(unknown)') . '  default-bg: ' . ($cap->defaultBg ?? '(unknown)'));
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            // Same contract shape as the term-db guard above.
            self::err($stderr, $e->getMessage());

            return self::EXIT_INPUT;
        } catch (\Throwable $e) {
            return self::internalFault($e, $stderr);
        }

        $da1 = Detect::lastDa1Reply();
        // A silently-echoing terminal leaves '' here — not null — and a
        // bare `da1-reply:` would read as "answered" while nothing was
        // (candy-image-032). The empty string joins the null arm's '(none)'.
        $write('da1-reply: ' . ($da1 === null || $da1 === '' ? '(none)' : str_replace("\x1b", 'ESC', $da1)));

        try {
            $auto = self::$autoLegSeam;
            $mosaic = $auto === null ? Mosaic::auto() : $auto();
            $write('auto: protocol=' . $mosaic->protocol() . '  mode=' . ($mosaic->modeDetail() ?? '-'));
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            // Same contract shape as the term-db guard above.
            self::err($stderr, $e->getMessage());

            return self::EXIT_INPUT;
        } catch (\Throwable $e) {
            return self::internalFault($e, $stderr);
        }
        $write('tmux-transaction: ' . (Detect::autoPassthrough() ? 'enabled' : 'disabled'));

        try {
            $report = Mosaic::diagnose();
            $lines = [];
            foreach ($report->allWithSource() as $capability => $source) {
                $lines[] = $capability . ' (' . $source . ')';
            }
            $write('palette: ' . ($lines === [] ? '(no capabilities)' : implode(', ', $lines)));
        } catch (\Throwable) {
            $write('palette: (probe failed)');
        }

        if ($failure !== null) {
            self::err($stderr, $failure);

            return self::EXIT_INPUT;
        }

        return self::EXIT_OK;
    }

    /**
     * Animation pass-through: decode via sugar-animation and hand the
     * frames to its Player inside a Program — the sugar-animation seam
     * sugar-video's Player-side playback uses. Pause, frame-stepping and
     * the solid/density preset toggle ride the Player wired here (see the
     * README Keys table); frame-rate, speed and watch-mode controls
     * (--fps/--speed/--duration/--watch) live in candy-gifview.
     *
     * @param resource $stdout
     * @param resource $stderr
     * @param ?\Closure(Player): int $play
     * @param ?\Closure(string, int, int): list<Frame> $decode
     */
    private static function animate(string $file, int $cellsW, int $cellsH, $stdout, $stderr, ?\Closure $play, ?\Closure $decode = null): int
    {
        $decode ??= static fn (string $path, int $cellsW, int $cellsH): array => Decoder::decode($path, $cellsW, $cellsH);

        try {
            $frames = $decode($file, $cellsW, $cellsH);

            if ($frames === []) {
                self::err($stderr, Lang::t('cli.no_frames', ['path' => $file]));

                return self::EXIT_INPUT;
            }

            $renderer = Renderer::withConstraints($cellsH, $cellsW);
            $player = Player::new(frames: $frames, renderer: $renderer);

            if ($play !== null) {
                return $play($player);
            }

            (new Program($player, new ProgramOptions(useAltScreen: true)))->run();

            return self::EXIT_OK;
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            // Decoder vocabulary, widened from the RuntimeException-only
            // catch: Player/Renderer constructors also speak
            // InvalidArgumentException, and between the old narrow try
            // ending after decode() and these bare constructor calls, any
            // of them was a road to an uncaught fatal outside 0/1/2.
            self::err($stderr, $e->getMessage());

            return self::EXIT_INPUT;
        } catch (\Throwable $e) {
            return self::internalFault($e, $stderr);
        }
    }

    /**
     * Internal-fault wording for exceptions that are not the library's
     * declared input vocabulary (candy-image-028): a programmer error or
     * library drift must name its class — 'TypeError: …' style — instead
     * of letting the user believe their file was bad. The exit code stays
     * EXIT_INPUT: the documented contract carries no fourth value, and
     * the distinct wording is enough for triage.
     *
     * @param resource $stderr
     */
    private static function internalFault(\Throwable $e, $stderr): int
    {
        self::err($stderr, 'internal fault — ' . \get_class($e) . ': ' . $e->getMessage());

        return self::EXIT_INPUT;
    }

    /**
     * chafa's --work normalization. The option
     * is an INTeger 1..9 (G_OPTION_ARG_INT at tools/chafa/
     * chicle-options.c:1989, range check :2420) mapped onto the config
     * float `(N−1)/8` (tools/chafa/chafa.c:570): `--work=1` is the
     * CHEAPEST render (0.0 → chafa's 1-candidate window), `--work=9` the
     * most exhaustive (1.0 → the >= 8 slow path). Decimals, 0, 10+ and
     * junk all return null — the caller reports the usage error, exactly
     * where chafa's own parser bails.
     *
     * @return ?float the config work factor, null when invalid
     */
    public static function workDialToFactor(string $raw): ?float
    {
        // \z keeps a newline-tailed value out of the dial (candy-image-034).
        if (preg_match('/\A\d+\z/', $raw) !== 1) {
            return null;
        }
        $step = (int) $raw;
        if ($step < 1 || $step > 9) {
            return null;
        }

        return ($step - 1) / 8.0;
    }

    /**
     * Parse a positive cell count for --width/--height; anything else
     * (non-numeric, zero, negative, fractional, beyond MAX_CELL_DIM)
     * refuses with null. \z (not $) ends the match: a trailing newline
     * would otherwise sail through the $ anchor (candy-image-034).
     */
    private static function parseCells(string $raw): ?int
    {
        if (preg_match('/\A\d+\z/', $raw) !== 1) {
            return null;
        }
        $value = (int) $raw;

        return $value >= 1 && $value <= self::MAX_CELL_DIM ? $value : null;
    }

    /**
     * Parse chafa's --size=WxH box spelling into [width, height]; a
     * missing or non-positive leg refuses with null.
     *
     * @return array{int, int}|null
     */
    private static function parseSize(string $raw): ?array
    {
        if (preg_match('/\A(\d+)x(\d+)\z/', $raw, $m) !== 1) {
            return null;
        }
        $w = (int) $m[1];
        $h = (int) $m[2];
        if ($w < 1 || $h < 1 || $w > self::MAX_CELL_DIM || $h > self::MAX_CELL_DIM) {
            return null;
        }

        return [$w, $h];
    }

    /**
     * Size the render box to the terminal viewport (cols, rows-1 status
     * allowance for the animate path). The ladder rides the never-throwing
     * sugar-core Tty facade on the CALLER'S output stream: a live tty size,
     * then COLUMNS/LINES, then the fixed 60x24 fallback (piped/CI carries no
     * signal).
     *
     * candy-image-014: the probe used to stand on the process-global STDOUT
     * even though main() takes an injected $stdout for embeddable hosts (the
     * m19 doctrine two methods up). An embedded host whose real STDOUT is
     * redirected (candy-code pane, tests) — or a tty the host never chose to
     * size for — got the wrong rung; the ladder now consults the stream the
     * bytes will actually travel on, defaulting to STDOUT for the bin's
     * direct call. The optional $ttySize seam replaces exactly the tty rung
     * (isTty + size) so the coupling is pinned in-process without a real
     * console: it is handed $stream and answers a size or null for "no tty
     * speaks here", and null falls through to the env rung like any cold
     * probe would.
     *
     * The old seat read descriptor 1 through the core posix backend's raw
     * winsize query behind its own stream_isatty() gate. That call throws
     * by contract
     * (fd-not-tty, rc!=0/EBADF race), and Libc::lib() throws before it ever
     * reaches the kernel on Windows and on PHP builds without ext-ffi;
     * unguarded, every one of those exited 255 through this frame and
     * breached the documented 0/1/2 contract (IMG-01/IMG-12 family). The
     * facade answers without throwing and owns the descriptor discipline
     * internally — that law is pinned sugar-core-side, so the app no longer
     * spells the ioctl literal or its fd trap here. The try/catch stays as a
     * belt: a probe death must never reach 255 from this rung either.
     *
     * @param resource|null            $stream   output stream the box sizes for
     * @param ?\Closure(resource): ?array{cols:int,rows:int} $ttySize seam (candy-image-014):
     *        fake tty geometry source for tests; null keeps the Tty facade
     * @return array{int, int} [cellsW, cellsH]
     */
    public static function viewportCells($stream = \STDOUT, ?\Closure $ttySize = null): array
    {
        if ($ttySize !== null) {
            $size = $ttySize($stream);
            if ($size !== null && $size['cols'] > 0 && $size['rows'] > 0) {
                return [$size['cols'], max(1, $size['rows'] - 1)];
            }
        } elseif (\is_resource($stream)) {
            try {
                $tty = new Tty($stream);
                if ($tty->isTty()) {
                    $size = $tty->size();
                    if ($size['cols'] > 0 && $size['rows'] > 0) {
                        return [$size['cols'], max(1, $size['rows'] - 1)];
                    }
                }
            } catch (\Throwable) {
                // Belt: the facade answers without throwing; a probe death
                // here must still fall through the ladder, never reach 255.
            }
        }

        $cols = self::envPositiveInt('COLUMNS');
        $rows = self::envPositiveInt('LINES');
        if ($cols !== null && $rows !== null) {
            return [$cols, max(1, $rows - 1)];
        }

        return [self::FALLBACK_CELLS_W, self::FALLBACK_CELLS_H];
    }

    /**
     * A positive integer from the environment, null when the variable is
     * absent, empty, non-numeric or non-positive. The old rung accepted the
     * (int) cast of junk — '12abc' read as 12 — and sized a render from it;
     * strict digits refuse such lies and fall through to the next rung.
     *
     * candy-image-001: the rung also accepted ANY positive digit run, so
     * COLUMNS=99999999999999999999 saturated to PHP_INT_MAX straight into
     * the box. An over-cap leg now answers null like a junk one, falling
     * to the next rung — the same MAX_CELL_DIM ceiling the argv legs ride.
     */
    private static function envPositiveInt(string $name): ?int
    {
        $raw = \getenv($name);
        if (!\is_string($raw) || $raw === '' || !\ctype_digit($raw)) {
            return null;
        }

        $value = (int) $raw;

        return $value >= 1 && $value <= self::MAX_CELL_DIM ? $value : null;
    }

    /**
     * Arm-selection predicate for the Windows console codepage fix
     * (candy-image-023): the output page only needs arming to UTF-8 when
     * the process actually runs on Windows AND is writing to a console.
     * A piped redirected file has no console codepage to speak of, so a
     * tty is part of the contract. Public so the truth table is pinned
     * in-process on every platform, not only on the Windows runner.
     *
     * candy-image-014: the gate consults the caller's $stdout (the stream
     * the payload will be written to), not the process-global STDOUT, so an
     * embedded host arms the console of the terminal it is actually drawing
     * into — or, with a redirected injected stream, correctly does not arm.
     */
    public static function shouldArmConsoleCodepage(bool $isWindows, bool $isTty): bool
    {
        return $isWindows && $isTty;
    }

    /**
     * Gate + resolution around the codepage arm: consults the predicate
     * first (Linux/macOS never touch the seam), then resolves sugar-core's
     * Kernel32 lazily inside a catch — an FFI-less or non-Windows failure
     * degrades to shipping the render in the console's own page rather
     * than crashing, mirroring the viewportCells ladder's philosophy.
     *
     * candy-image-014: the tty leg asks the caller's $stdout — the stream
     * the payload will actually be written to — not the process-global
     * STDOUT, so an embedded host arms the console it is drawing into and
     * a redirected injected stream correctly stays unarmed. The default
     * keeps the bin/direct-call shape byte-identical.
     *
     * @param resource $stdout
     * @return null|callable():void restore closure, or null when unarmed
     */
    private static function armWindowsOutputCodepage($stdout = \STDOUT): ?callable
    {
        if (!self::shouldArmConsoleCodepage(\PHP_OS_FAMILY === 'Windows', \is_resource($stdout) && \stream_isatty($stdout))) {
            return null;
        }

        try {
            return self::armConsoleCodepage(Kernel32::self());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Capture-previous / arm-UTF-8 / restore sequence, split out so a
     * fake seam can drive it byte-for-byte off Windows (the same
     * injection style sugar-core's WindowsBackend uses for its own
     * tests). Returns null — and changes nothing — when the arm call
     * itself fails, because there is then no responsibility to undo.
     *
     * @return null|callable():void
     */
    private static function armConsoleCodepage(Kernel32Interface $kernel32): ?callable
    {
        $previous = $kernel32->getConsoleOutputCP();

        if (!$kernel32->setConsoleOutputCP(self::UTF8_OUTPUT_CP)) {
            return null;
        }

        return static function () use ($kernel32, $previous): void {
            $kernel32->setConsoleOutputCP($previous);
        };
    }
}
