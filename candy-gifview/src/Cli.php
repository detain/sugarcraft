<?php

declare(strict_types=1);

namespace SugarCraft\GifView;

use SugarCraft\Animation\Decoder;
use SugarCraft\Animation\Player;
use SugarCraft\Animation\Renderer;
use SugarCraft\Async\PollingWatcher;
use SugarCraft\Cli\CommandSpec;
use SugarCraft\Cli\Option;
use SugarCraft\Cli\ParseOptions;
use SugarCraft\Cli\ParsedArgs;
use SugarCraft\Cli\UsageError;
use SugarCraft\Cli\UsageErrorKind;
use SugarCraft\Cli\ValueType;
use SugarCraft\Core\I18n\T;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Util\Tty;
use SugarCraft\Releases\PharVersion;

/**
 * Command-line entry point: parse argv, size the decode grid to the viewport,
 * hand the frames to sugar-animation's Player, and run the SugarCraft Program.
 *
 * Front-end design antecedent: namzug16/gifterm (Go); the CLI itself was
 * extracted from sugar-animation's `bin/sugar-animation` when the viewer
 * split out into this app package. The bin stays a thin shim over
 * {@see main()} so every branch here is testable in-process.
 *
 * Playback controls: --fps=N (uniform cadence via Player::withFixedFps),
 * --speed=N|Nfps|max (multiplier onto the effective fps, mirroring chicle's
 * parser shape at chicle-options.c:1439-1473; the bare multiplier is applied
 * to the GIF's own nominal frame rate, which under the fixed-cadence model
 * means the decoded frames' average delay), and --duration=SECONDS
 * (Player::withMaxSeconds — a model-side deadline, never a wall-clock kill).
 *
 * The authored NETSCAPE loop count is honored: the audited intake answers
 * [frames, loops] from ONE walk of the bytes it just read (the
 * decodeBytesWithMeta() meta path, candy-gifview-STEP-36) — null = play
 * forever, the absent-extension answer chosen over libnsgif's gif.c:1601
 * single-play default). --watch binds chicle's run_watch rebind
 * (chafa.c:908-955) to Player::withWatch behind a host-probe seam, so CI
 * drives change tokens without a real 10 ms busy-poll.
 *
 * chicle = https://github.com/haraldschmidt/chicle (CLI viewer over chafa):
 * the flag-parser model this front end mirrors, so every chicle-options.c/
 * chafa.c line cite below refers to that project.
 */
final class Cli
{
    /** Viewport used when STDOUT is not a tty (piped output, CI, examples). */
    public const FALLBACK_CELLS_W = 60;
    public const FALLBACK_CELLS_H = 24;

    /**
     * Outer ceiling on the frames the viewer materialises at once: the whole
     * animation lives in RAM while playing (sugar-animation exposes no
     * streaming playback seam). The engine window truncates long animations
     * to its first Decoder::MAX_FRAMES frames before this ceiling can ever
     * fire, and the truncation is announced on stderr — the ceiling is
     * defence in depth for a future engine that stops capping. The live
     * memory gate is {@see MAX_RESIDENT_CELLS}. See README "Limits".
     */
    public const MAX_FRAMES = 4_096;

    /**
     * Upper bound on the bytes the intake may ever buffer: the read itself
     * is capped at this + 1 and the length actually seen decides (gifview-16
     * — no check-then-read ladder), so an open-and-quit on a huge file
     * cannot buffer it (a 64 MiB GIF is far beyond anything a terminal can
     * play).
     */
    public const MAX_INPUT_BYTES = 64 * 1024 * 1024;

    /**
     * Frame-count × viewport-cells budget for the resident frame list,
     * checked on the walk the one-pass intake returns. On well-formed input
     * this check never binds first: the engine's eager preflight —
     * Decoder::MAX_TOTAL_CELLS, 2,000,000 cells across the whole decoded
     * window, refused from the header before any frame drains — dominates
     * it, since 2,000,000 < 6,000,000. It stands as defense-in-depth for
     * the walk itself. The arithmetic is
     * illustrative, not reachable: 6 million cells cover the engine's full
     * 256-frame window only up to about 23,437 cells per frame (256 × 23,438
     * crosses the budget), and at a 60,000-cell viewport a 256-frame file
     * would trip this check on frame 101 — but such a file (256 × 60,000 =
     * 15,360,000 cells) is refused by the preflight long before any frame
     * drains.
     *
     * Decision (candy-gifview-STEP-03): lowering or re-scoping this budget so
     * its own refusal could actually win was DECLINED — that is a behaviour
     * change beyond the doc defect being fixed; the honest move is disclosure
     * here and in the README Limits.
     */
    public const MAX_RESIDENT_CELLS = 6_000_000;

    /** chicle's own ceiling (CHICLE_ANIM_FPS_MAX, chicle-options.h:60) = "--speed max". */
    private const SPEED_MAX = 'max';

    /** Compiled-in fallback the loose-file checkout (and any non-archive run) reports. */
    public const CURRENT = '0.1.0';

    /** The release-tag family this app's artifacts are stamped under. */
    public const TAG_PREFIX = 'candy-gifview/';

    /**
     * The version this run reports: the phar archive's build stamp when
     * executing inside one (InstalledVersions lies under the frozen phar
     * vendor/, so the stamp is the only truth), else the compiled-in
     * CURRENT. The archive is identified by \Phar::running(false), which
     * is exactly the path PharVersion::readMetadata() wants here (this
     * class only ever runs required from inside the archive, never as the
     * stub), and the strict stamp grammar is the shared sugar-releases
     * PharVersion contract tools/build-phar.php validates against.
     */
    public static function runningVersion(): string
    {
        // A phar-less host (`php -n` drops the shared module): absence is
        // exactly the '' non-archive answer readMetadata() already handles.
        $running = \class_exists('Phar') ? \Phar::running(false) : '';

        return PharVersion::new(self::TAG_PREFIX, self::CURRENT)
            ->withPharPath($running)
            ->current();
    }

    private function __construct()
    {
    }

    /**
     * Ordered scan of the argument slice (sugar-cli era): the first
     * DECISION token in argv order — help, version, or a positional that
     * breaks the file/preset/count ladder — carries its 0-based index so the
     * ordering contract of the old in-loop returns survives: the spec reports
     * syntax faults position-for-position with this scan.
     *
     * @param list<string> $tokens array_slice($argv, 1)
     * @return array{0: ?int, 1: ?string, 2: list<string>}
     *         [position, kind(help|version|path), positional tokens seen
     *         through the fault] or [null, null, []].
     */
    private static function decisionScan(array $tokens): array
    {
        $hatch = false;
        $positionals = [];

        foreach ($tokens as $pos => $token) {
            $isPath = true;

            if (!$hatch) {
                if ($token === '--') {
                    $hatch = true;

                    continue;
                }
                if ($token === '--help' || $token === '-h') {
                    return [$pos, 'help', $positionals];
                }
                if ($token === '--version' || $token === '-v') {
                    return [$pos, 'version', $positionals];
                }
                $isPath = !(\str_starts_with($token, '--')
                    || (\str_starts_with($token, '-') && $token !== '-'));
            }

            if (!$isPath) {
                continue;
            }

            // gifview-021: a standalone `--` ends option parsing — later
            // tokens, even flag-shaped ones, are ordinary paths. The ladder is
            // identical on both sides of the hatch, exactly like the loop this
            // scan replaces: first slot the file, second the preset seat,
            // third or later one too many.
            $slot = \count($positionals);
            $positionals[] = $token;

            if ($slot >= 2) {
                return [$pos, 'path', $positionals];
            }
            if ($slot === 1 && !\in_array($token, [Renderer::PRESET_SOLID, Renderer::PRESET_DENSITY], true)) {
                return [$pos, 'path', $positionals];
            }
        }

        return [null, null, $positionals];
    }

    /**
     * The sugar-cli spec: option NAMES and value consumption are the
     * library's; every message, exit code and ordering rule stays the app's
     * own byte-identical refusal. Values are declared raw Strings on purpose:
     * parseSecondsLike(), the speed grammar and the locale roster keep
     * validating them exactly as the old loop did (typing them Int/Float
     * would move coercion wording, a wider change than this row sanctions).
     */
    private static function gifviewSpec(): CommandSpec
    {
        return CommandSpec::new('candy-gifview')
            ->withOption(Option::value('fps')->withType(ValueType::String))
            ->withOption(Option::value('speed')->withType(ValueType::String))
            ->withOption(Option::value('duration')->withType(ValueType::String))
            ->withOption(Option::value('watch-interval')->withType(ValueType::String))
            ->withOption(Option::value('lang')->withType(ValueType::String))
            ->withOption(Option::flag('watch'))
            ->withOption(Option::flag('paused'))
            ->withOption(Option::flag('help')->withShort('h'))
            ->withOption(Option::flag('version')->withShort('v'));
    }

    private static function parseOptions(): ParseOptions
    {
        // Short grouping OFF keeps `-ab` one unknown token (the loop never
        // decomposed short forms); every other knob stays at its default so
        // dash-shaped values are NOT consumed (--fps --speed refuses with the
        // same bad_value '' line) and a bare `--` is the hatch. Verified
        // against sugar-cli in the port-time probe.
        return ParseOptions::new()->withShortGroupingOff();
    }

    /**
     * Semantic pass over the value flags: re-derives each raw exactly like the
     * old loop's eq-split, validates through the untouched app-side
     * validators, and stops at the FIRST refusal in argv order — returning
     * [position, message] instead of writing, so the caller can let an
     * earlier syntax or positional fault win the ordering race. Assigns
     * $fps/$speed/$speedMax/$duration/$watchInterval by reference on the way.
     *
     * @param list<string> $tokens
     * @param ?float $fps
     * @param ?float $speed
     * @param bool $speedMax
     * @param ?float $duration
     * @param ?float $watchInterval
     * @return ?array{0: int, 1: string}
     */
    private static function semanticPass(array $tokens, ?float &$fps, ?float &$speed, bool &$speedMax, ?float &$duration, ?float &$watchInterval): ?array
    {
        $hatch = false;

        foreach ($tokens as $pos => $token) {
            if (!$hatch && $token === '--') {
                $hatch = true;

                continue;
            }
            if ($hatch) {
                continue;
            }

            foreach (['fps', 'speed', 'duration', 'watch-interval', 'lang'] as $name) {
                $prefix = '--' . $name;

                if ($token !== $prefix && !\str_starts_with($token, $prefix . '=')) {
                    continue;
                }

                if ($name === 'lang') {
                    // A bare `--lang` answers the shared bad_value '' line,
                    // byte-identical to the hand-rolled loop's value gate;
                    // `--lang=CODE` was already resolved (or refused) by the
                    // pre-scan above, which keeps owning the locale roster.
                    if ($token === $prefix) {
                        return [$pos, Lang::t('cli.bad_value', ['flag' => '--lang', 'value' => ''])];
                    }

                    continue 2;
                }

                if ($token === $prefix) {
                    // A bare value flag never received a value: sugar-cli
                    // may have eaten the next token as a space-form value,
                    // but this pass refuses the bare spelling itself, so the
                    // message names the attachment rule instead of quoting
                    // an empty value the user never gave. The genuinely
                    // empty `--fps=` below keeps the bad_value '' line.
                    return [$pos, Lang::t('cli.needs_value', ['flag' => $prefix])];
                }

                $raw = \substr($token, \strlen($prefix) + 1);

                if ($raw === '') {
                    return [$pos, Lang::t('cli.bad_value', ['flag' => $prefix, 'value' => ''])];
                }

                if ($name === 'speed') {
                    if ($raw === self::SPEED_MAX) {
                        $speedMax = true;

                        continue 2;
                    }
                    if (\substr($raw, -3) === 'fps') {
                        // chicle's Nfps spelling (chicle-options.c:1456-1458): an absolute rate.
                        $parsed = self::parseSecondsLike(\substr($raw, 0, -3));
                        if ($parsed === null) {
                            return [$pos, Lang::t('cli.bad_value', ['flag' => '--speed', 'value' => self::printable($raw)])];
                        }
                        $fps = $parsed;

                        continue 2;
                    }
                    $parsed = self::parseSecondsLike($raw);
                    if ($parsed === null) {
                        return [$pos, Lang::t('cli.bad_value', ['flag' => '--speed', 'value' => self::printable($raw)])];
                    }
                    $speed = $parsed;

                    continue 2;
                }

                $parsed = self::parseSecondsLike($raw);
                if ($parsed === null) {
                    return [$pos, Lang::t('cli.bad_value', ['flag' => '--' . $name, 'value' => self::printable($raw)])];
                }

                match ($name) {
                    'fps' => $fps = $parsed,
                    'duration' => $duration = $parsed,
                    'watch-interval' => $watchInterval = $parsed,
                    default => null,
                };

                continue 2;
            }
        }

        return null;
    }

    /**
     * The positional ladder as a refusal: the fault token is the LAST entry
     * the scan collected. bad_preset carries the usage tail, too_many does
     * not — byte-identical to the loop this replaces (gifview-020/021).
     *
     * @param list<string> $positionals
     */
    private static function positionalRefusal(array $positionals, $stderr): int
    {
        $token = \end($positionals);
        $slot = \count($positionals) - 1;

        if ($slot === 1) {
            // The preset slot accepts exactly the two documented presets;
            // anything else is a refusal, not a silent fall back to solid.
            if (!\in_array($token, [Renderer::PRESET_SOLID, Renderer::PRESET_DENSITY], true)) {
                \fwrite($stderr, Lang::t('cli.bad_preset', ['preset' => self::printable($token)]) . "\n");
                \fwrite($stderr, Lang::t('cli.usage') . "\n");

                return 1;
            }

            return 0;
        }

        \fwrite($stderr, Lang::t('cli.too_many', ['arg' => self::printable($token)]) . "\n");

        return 1;
    }

    /**
     * Map a sugar-cli UsageError onto the app's refusal surface, preserving
     * every message byte for byte. token() is never populated by sugar-cli,
     * so option() carries the full token text: the single-dash shapes keep
     * the loop's old bad_flag path (this front end speaks no short forms
     * beyond -h/-v, so a short-shaped fault is an unknown option, never a
     * value complaint) and `--=x` keeps the dedicated empty_flag line.
     */
    private static function usageRefusal(UsageError $error, $stderr): int
    {
        $option = (string) $error->option();

        if ($option === '--') {
            \fwrite($stderr, Lang::t('cli.empty_flag') . "\n");
            \fwrite($stderr, Lang::t('cli.usage') . "\n");

            return 1;
        }

        if ($error->kind() === UsageErrorKind::UnknownOption
            && \str_starts_with($option, '-') && !\str_starts_with($option, '--')) {
            $body = \substr($option, 1);
            $name = \rtrim(($eq = \strpos($body, '=')) === false ? $body : \substr($body, 0, $eq), '-');
            \fwrite($stderr, Lang::t('cli.bad_flag', ['flag' => self::printable($name)]) . "\n");
            \fwrite($stderr, Lang::t('cli.usage') . "\n");

            return 1;
        }

        if ($error->kind() === UsageErrorKind::UnknownOption) {
            \fwrite($stderr, Lang::t('cli.bad_flag', ['flag' => self::printable(\substr($option, 2))]) . "\n");
            \fwrite($stderr, Lang::t('cli.usage') . "\n");

            return 1;
        }

        if ($error->kind() === UsageErrorKind::MissingValue || $error->kind() === UsageErrorKind::EmptyValue) {
            \fwrite($stderr, Lang::t('cli.bad_value', ['flag' => $option, 'value' => '']) . "\n");

            return 1;
        }

        if ($error->kind() === UsageErrorKind::UnexpectedValue) {
            // The template hardcodes the double dash and the loop passed the
            // bare name; sugar-cli hands back '--watch', so trim to match.
            \fwrite($stderr, Lang::t('cli.unexpected_value', ['flag' => \ltrim($option, '-')]) . "\n");

            return 1;
        }

        // Any other kind: fail loudly rather than mis-refuse silently.
        \fwrite($stderr, Lang::t('cli.bad_flag', ['flag' => self::printable(\ltrim($option, '-'))]) . "\n");
        \fwrite($stderr, Lang::t('cli.usage') . "\n");

        return 1;
    }

    /**
     * Run the viewer front end.
     *
     * @param list<string> $argv full argument vector, script name at index 0
     * @param resource $stdout stream for usage/help output
     * @param resource $stderr stream for usage/error output
     * @param ?\Closure(Player): int $play test seam: invoked with the wired
     *        Player instead of launching the blocking Program loop; its int
     *        becomes the exit code.
     * @param ?\Closure(string, int, int): array{list<\SugarCraft\Animation\Frame>, ?int} $decode
     *        test seam for the intake: answers [frames, loops] for a path and
     *        grid — the loop-count audit is part of the intake, so a pin's
     *        garbage-bytes stand-in throws inside the rescue, never past it;
     *        null falls back to {@see decodeFrames()}. Pins can drive a
     *        raw \Error out of the walk to prove the rescue catches absorb it.
     */
    public static function main(array $argv, $stdout, $stderr, ?\Closure $play = null, ?\Closure $decode = null): int
    {
        $decode ??= static fn (string $p, int $w, int $h): array => self::decodeFrames($p, $w, $h);

        // gifview-23: `--lang=CODE` is resolved BEFORE anything prints —
        // the locale must be decided before the first message formats. The
        // unknown-code refusal is a plain English literal on purpose: a
        // localized "unknown locale" would need a locale the user never got
        // to choose (chicken-and-egg, documented in README). A standalone
        // `--` ends the pre-scan exactly like the main loop's hatch, so
        // `--lang=...` after it stays an ordinary path.
        foreach (\array_slice($argv, 1) as $token) {
            if ($token === '--') {
                break;
            }
            if (!\str_starts_with($token, '--lang=')) {
                continue;
            }
            $code = \substr($token, \strlen('--lang='));
            if (!\in_array($code, self::localeCodes(), true)) {
                \fwrite($stderr, 'candy-gifview: unknown locale \'' . self::printable($code) . "' (available: " . \implode(' ', self::localeCodes()) . ")\n");

                return 1;
            }
            // Repeats are allowed; the last valid code wins, mirroring the
            // rate slot's last-write law.
            T::setLocale($code);
        }

        $path = null;
        $presetToken = null;
        $fps = null;
        $speed = 1.0;
        $speedMax = false;
        $duration = null;
        $watch = false;
        $watchInterval = null;
        $paused = false;

        // Option recognition and value consumption moved to sugar-cli
        // (gifviewSpec); the ORDERING contract, every refusal message and
        // every exit code are re-implemented byte-for-byte on top of the
        // parse. Five ordered event candidates compete — help, version,
        // positional fault (decisionScan), syntax fault (UsageError
        // position), semantic fault (semanticPass) — and the earliest wins,
        // exactly as the old loop's immediate returns did.
        $tokens = \array_slice($argv, 1);
        [$decisionPos, $decisionKind, $positionals] = self::decisionScan($tokens);
        $result = self::gifviewSpec()->parse($tokens, [], self::parseOptions());

        $semanticFault = self::semanticPass($tokens, $fps, $speed, $speedMax, $duration, $watchInterval);

        $events = [];

        if ($decisionKind === 'help' || $decisionKind === 'version' || $decisionKind === 'path') {
            $events[] = [$decisionPos, $decisionKind];
        }
        if ($result instanceof UsageError) {
            $events[] = [$result->position(), 'spec'];
        }
        if ($semanticFault !== null) {
            $events[] = [$semanticFault[0], 'semantic'];
        }

        if ($events !== []) {
            \usort($events, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

            $winner = $events[0][1];

            if ($winner === 'help') {
                \fwrite($stdout, Lang::t('cli.usage') . "\n");

                return 0;
            }

            if ($winner === 'version') {
                \fwrite($stdout, 'candy-gifview ' . self::runningVersion() . "\n");

                return 0;
            }

            if ($winner === 'path') {
                return self::positionalRefusal($positionals, $stderr);
            }

            if ($winner === 'spec') {
                return self::usageRefusal($result, $stderr);
            }

            \fwrite($stderr, $semanticFault[1] . "\n");

            return 1;
        }

        // Clean parse: read the wired state. Values that sugar-cli accepted
        // but the app must still validate (empty strings included) were
        // already refused by the semantic pass; anything it answered with a
        // raw string was validated by that same pass on its own token text,
        // preserving last-write-wins.
        $args = $result;
        $watch = $args->has('watch');
        $paused = $args->has('paused');

        // Locale ownership is UNCHANGED from the hand-rolled
        // loop — the pre-scan above resolves every `--lang=CODE` before the
        // first message prints, and a bare `--lang` is refused by the
        // semantic pass with the shared bad_value '' line. sugar-cli's
        // space-form consumption therefore never reaches a locale here; the
        // spec declares lang so `--lang=de`-shaped tokens are recognized
        // syntax, and the parse's ParsedArgs lang value is intentionally
        // ignored (the eq form was already applied or refused upstream).
        if (\count($positionals) >= 1) {
            $path = $positionals[0];
        }
        if (\count($positionals) >= 2) {
            $presetToken = $positionals[1];
        }

        if ($path === null) {
            \fwrite($stderr, Lang::t('cli.usage') . "\n");

            return 1;
        }

        // A cadence with no watcher is a contract slip — refuse loudly.
        if ($watchInterval !== null && !$watch) {
            \fwrite($stderr, Lang::t('cli.interval_without_watch') . "\n");

            return 1;
        }

        // Fail before the viewport probe and the intake: every byte of this
        // app needs GD to walk a GIF at all.
        if (!\extension_loaded('gd')) {
            \fwrite($stderr, Lang::t('cli.need_gd') . "\n");

            return 1;
        }

        $preset = $presetToken ?? Renderer::PRESET_SOLID;

        [$cellsW, $cellsH] = self::viewportCells();

        if ($play === null) {
            // The real launch path is silent between exec and the first
            // frame; say what the pause is for. Seam-driven tests skip it.
            \fwrite($stderr, Lang::t('cli.decoding', ['path' => self::printable($path)]) . "\n");
        }

        try {
            // Read once, then decode and audit the SAME bytes — the authored
            // loop count rides the same intake as the frames, so nothing
            // re-opens the file behind the capture, and every engine throw
            // (decode AND audit) lands inside this rescue.
            [$frames, $loops] = $decode($path, $cellsW, $cellsH);
        } catch (\Throwable $e) {
            // \Throwable, not just the Decoder's documented RuntimeExceptions:
            // the GIF walk is hand-rolled, and a latent \Error (ValueError/
            // TypeError) from hostile bytes must exit 1 loudly here rather
            // than fatal mid-launch. Wrap the reason in the app's own brand
            // so a terminal never sees a bare library string as the CLI's
            // final word. The engine interpolates the RAW path into its own
            // messages (decoder.no_file), so the relayed reason passes the
            // same printable() choke as every other echo — wording survives,
            // control bytes do not.
            $reason = \preg_replace('/^sugar-animation: /', '', $e->getMessage()) ?? $e->getMessage();
            \fwrite($stderr, Lang::t('cli.cannot_play', [
                'path' => self::printable($path),
                'reason' => self::printable($reason),
            ]) . "\n");

            return 1;
        }

        if ($frames === []) {
            \fwrite($stderr, Lang::t('cli.no_frames', ['path' => self::printable($path)]) . "\n");

            return 1;
        }

        if (\count($frames) >= Decoder::MAX_FRAMES) {
            // Honest disclosure of the engine window: what plays is the
            // first Decoder::MAX_FRAMES frames, whatever the file holds.
            // The notice fires when the decoded list FILLS the window: a
            // genuinely 256-frame file is indistinguishable from a longer
            // one truncated to 256 until the engine exposes totalFramesSeen
            // (documented seam), so we deliberately over-disclose at the
            // exact boundary rather than silently under-claim.
            \fwrite($stderr, Lang::t('cli.truncated', ['max' => (string) Decoder::MAX_FRAMES]) . "\n");
        }

        if ($duration !== null && \count($frames) < 2) {
            // The Player re-anchors its deadline on every early-fire tick,
            // so --duration can never elapse on a single-frame animation —
            // refuse loudly instead of hanging (sugar-animation engine seam).
            \fwrite($stderr, Lang::t('cli.duration_static', ['count' => (string) \count($frames)]) . "\n");

            return 1;
        }

        // sugar-animation-STEP-02 rider: the public sizing route — the old
        // Renderer::withConstraints() was @internal-labelled yet the only way
        // to a fixed grid (sugar-animation-002); withSize() is its public
        // instance-setter replacement.
        $renderer = Renderer::new()->withSize($cellsH, $cellsW);
        $player = Player::new(frames: $frames, paused: $paused, preset: $preset, renderer: $renderer);

        // Honor the file: null (unauthored or raw 0) keeps the Player's
        // infinite default; N >= 2 stops the schedule after N complete
        // playthroughs, matching chicle's intent exactly. The audit rode the
        // intake, so no raw bytes survive this point (gifview-007).
        $player = $player->withLoops($loops);

        // --fps / --speed both land on the SAME fixed-cadence seam
        // (sugar-animation exposes no per-frame multiplier; applying the
        // multiplier to the nominal rate derived from the decoded frames is
        // the honest mapping and it trades per-frame timing for smoothness —
        // recorded as a deviation). --duration is a model deadline.
        if ($fps !== null || $speed !== 1.0 || $speedMax) {
            $target = $speedMax
                ? Player::MAX_FPS
                : \min(($fps ?? self::nominalFps($frames)) * $speed, Player::MAX_FPS);
            $player = $player->withFixedFps($target);
        }
        if ($duration !== null) {
            $player = $player->withMaxSeconds($duration);
        }

        // Arm the change watcher: the sugar-async PollingWatcher
        // owns the stat signature and its per-poll stat-cache clear — the
        // cure the old in-house changeToken carried, now as a shared
        // primitive. --watch-interval is the backoff FLOOR, not a fixed
        // poll: a quiet file doubles toward the one-second ceiling and a
        // real change snaps back. The Player drives the cadence through
        // the delay closure (the C1 withWatch seam), so the watcher's
        // own loop timer is never armed; the registration callback is
        // inert because tick()'s return count IS the event for this
        // single watched path. The wiring-time tick below establishes the
        // baseline — the first poll must not reload what we just decoded.
        if ($watch) {
            $floor = $watchInterval ?? Player::WATCH_POLL_SECONDS;
            $watcher = PollingWatcher::new($floor, \max($floor, 1.0), 2.0);
            $watcher->on($path, static function (): void {});
            $watcher->tick();
            $player = $player->withWatch(
                self::watchProbe($watcher, $path, $cellsW, $cellsH, $decode),
                static fn (): float => $watcher->currentDelaySeconds(),
            );
        }

        if ($play !== null) {
            return $play($player);
        }

        $program = new Program($player, new ProgramOptions(useAltScreen: true));
        $program->run();

        // A signal-stopped loop exits 0 by the Program contract; re-encode
        // the signal as the shell idiom 128+N so scripts can tell a kill
        // from a clean quit (stopSignal() stays null on every clean path).
        $signal = $program->stopSignal();

        return $signal !== null ? 128 + $signal : 0;
    }

    /**
     * Parse a positive finite number for --fps/--speed/--duration; anything
     * else (non-numeric, zero, negative, INF, NAN) refuses with null.
     */
    private static function parseSecondsLike(string $raw): ?float
    {
        if (!\is_numeric($raw)) {
            return null;
        }
        $value = (float) $raw;
        if (!\is_finite($value) || $value <= 0.0) {
            return null;
        }

        return $value;
    }

    /**
     * Default intake: read the file ONCE with a bounded read — never more
     * than {@see MAX_INPUT_BYTES} + 1 bytes are pulled, and the length
     * actually seen decides the refusal — then answer the frames AND the
     * authored loop count from ONE walk of those bytes
     * ({@see Decoder::decodeBytesWithMeta}, candy-gifview-STEP-36),
     * refused fail-loud against {@see MAX_FRAMES} and
     * {@see MAX_RESIDENT_CELLS} on the materialised list.
     *
     * @return array{list<\SugarCraft\Animation\Frame>, ?int} [frames, loops]
     *         — the loop count is the same walk's byproduct, so the raw
     *         bytes never leave the scope (gifview-006/007).
     */
    private static function decodeFrames(string $path, int $cellsW, int $cellsH): array
    {
        // The gate is the read, not a promise made one syscall earlier.
        // The old ladder (a stat look, then the engine's whole-file slurp)
        // failed both census halves: a file that grew between the two looks
        // slipped past the cap, and on hosts whose stat cannot express the
        // size (32-bit over 2 GiB — false or float answers) the is_int()
        // skip let the gate fail OPEN. Here a growing file simply reads its
        // cap + 1 bytes and refuses on length, and the refusal is the same
        // cli.reason_bytes_over the rescue relays. Non-regular paths (FIFOs,
        // devices, missing files) keep the engine's own is_file() refusal —
        // same key, same brand the main()/watchProbe() rescue already strips.
        if (!\is_file($path)) {
            throw new \RuntimeException(\SugarCraft\Animation\Lang::t('decoder.no_file', ['path' => $path]));
        }
        $handle = @\fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException(\SugarCraft\Animation\Lang::t('decoder.unreadable', ['path' => $path]));
        }
        // + 1 byte of headroom is the whole point: reading AT the cap could
        // not tell "exactly at the cap" from "grew past it mid-read".
        $bytes = \stream_get_contents($handle, self::MAX_INPUT_BYTES + 1);
        \fclose($handle);
        if ($bytes === false) {
            throw new \RuntimeException(\SugarCraft\Animation\Lang::t('decoder.unreadable', ['path' => $path]));
        }
        if (\strlen($bytes) > self::MAX_INPUT_BYTES) {
            throw new \RuntimeException(Lang::t('cli.reason_bytes_over', [
                'max' => (string) \intdiv(self::MAX_INPUT_BYTES, 1_048_576),
            ]));
        }

        // The loop-count audit still runs HERE, inside the intake, not in
        // the caller — but on the SAME walk as the frames: the meta decode
        // captures the NETSCAPE count as a byproduct of the header pass
        // that builds the list (candy-gifview-STEP-36, the undelivered
        // rider leg of sugar-animation-STEP-08). A 'not a GIF' throw rides
        // the identical gate, so it is still absorbed by main()/watchProbe()'s
        // rescue catches through the single exit-1 channel instead of
        // fataling past them, and the raw bytes die at this return — a
        // forever-looping animation no longer carries up to MAX_INPUT_BYTES
        // of dead RAM.
        $animation = Decoder::decodeBytesWithMeta($bytes, $cellsW, $cellsH);

        return [
            self::refuseOverCaps($animation->frames(), self::MAX_FRAMES, $cellsW * $cellsH),
            $animation->loopPlays(),
        ];
    }

    /**
     * Refuse a materialised walk longer than $max frames or whose
     * $cells-tall footprint passes MAX_RESIDENT_CELLS, and hand back the
     * list unchanged. Both ceilings are defense-in-depth behind the
     * engine's eager preflight (see the constants' docblocks): the meta
     * path materialises the whole walk in one pass, so they check the
     * returned list rather than a live drain. Throws RuntimeExceptions
     * (not Errors) so both rescue catches report them through the normal
     * exit-1 / keep-stale channels.
     *
     * @param list<\SugarCraft\Animation\Frame> $frames
     *
     * @return list<\SugarCraft\Animation\Frame>
     */
    private static function refuseOverCaps(array $frames, int $max, int $cells): array
    {
        $count = \count($frames);
        if ($count > $max) {
            throw new \RuntimeException(Lang::t('cli.reason_frames_over', ['max' => (string) $max]));
        }
        if ($cells > 0 && $count * $cells > self::MAX_RESIDENT_CELLS) {
            throw new \RuntimeException(Lang::t('cli.reason_cells_over', [
                'max' => (string) self::MAX_RESIDENT_CELLS,
            ]));
        }

        return $frames;
    }

    /**
     * Any text echoed into a terminal must not smuggle control bytes: a
     * filename or argv token can carry C0 controls (the OSC introducer
     * ESC is one of them), so EVERY interpolated echo (paths, argv
     * tokens, and the relayed engine reason) funnels through this single
     * choke. Replacement keeps the echo readable without ever letting a
     * quoted token redraw the screen. The sweep is C0 + DEL only: C1
     * bytes and bidi overrides such as U+202E ride through as ordinary
     * printable text, a scope the app's surfaces were verified against.
     */
    private static function printable(string $text): string
    {
        return \preg_replace('/[\x00-\x1F\x7F]/', '?', $text) ?? $text;
    }

    /**
     * Build the Player's watch probe for --watch.
     *
     * chicle's run_watch (chafa.c:908-955) destroys and recreates the
     * animation whenever the file's change counter moves; we keep the
     * re-read-on-change shape but hand the detection to the sugar-async
     * PollingWatcher: its signature folds dev+ino+mtime+size, so
     * a replace-by-rename is caught by the inode leg even inside one
     * clock second, while a same-second same-size IN-PLACE edit is not —
     * mtime is second-granular, a disclosed narrowing carried over from
     * the old in-house token. Where stat does not report distinct dev+ino
     * (Windows, or FAT-family volumes whose mtimes advance in two-second
     * steps), a same-window same-size rename is caught only at the next
     * mtime tick. The wiring-time tick already consumed the
     * first scan as a baseline; every later generation either reports no
     * change (the probe stays silent) or fires here. A decode failure
     * keeps playing stale frames and the watcher adopts the new signature
     * regardless — a half-written file is never re-decoded until its next
     * real change — exactly chicle's if (media_loader) guard shape.
     *
     * @param ?\Closure(string, int, int): array{list<\SugarCraft\Animation\Frame>, ?int} $decode
     *
     * @return \Closure(): ?array{frames: list<\SugarCraft\Animation\Frame>, loops: ?int}
     */
    private static function watchProbe(PollingWatcher $watcher, string $path, int $cellsW, int $cellsH, ?\Closure $decode): \Closure
    {
        $decode ??= static fn (string $p, int $w, int $h): array => self::decodeFrames($p, $w, $h);

        return static function () use ($watcher, $path, $cellsW, $cellsH, $decode): ?array {
            if ($watcher->tick() === 0) {
                return null;
            }

            try {
                // The audited tuple: the intake itself carries the loop
                // count, so a reload-time 'not a GIF' is rescued right here
                // exactly like a decode failure — stale frames keep playing.
                [$frames, $loops] = $decode($path, $cellsW, $cellsH);
            } catch (\Throwable) {
                // \Throwable, not just RuntimeException: a raw \Error escaping
                // the reload walk must not kill the watch loop — stale frames
                // keep playing and the poll stays armed (same guard shape).
                return null;
            }

            if ($frames === []) {
                return null;
            }

            return ['frames' => $frames, 'loops' => $loops];
        };
    }

    /**
     * Average frames-per-second of the decoded sequence, GIF delays floored
     * at 1 cs (matching sugar-animation's scheduling floor).
     *
     * @param list<\SugarCraft\Animation\Frame> $frames
     */
    private static function nominalFps(array $frames): float
    {
        $n = \count($frames);
        if ($n === 0) {
            return 100.0;
        }
        $total = \array_sum(\array_map(
            static fn ($f): int => \max(1, $f->delay),
            $frames,
        )) / 100.0;

        return $n / $total;
    }

    /**
     * Size the decode grid to the terminal viewport: rows-2, one row for the
     * Player's status line and one for the trailing newline its view()
     * emits — an over-tall final line scrolls the alt screen by one. The
     * COLUMNS/LINES environment pair wins first (bare positive integers —
     * the universal CLI escape hatch for hosts the probe cannot answer);
     * otherwise the never-throwing sugar-core Tty facade probes STDOUT. Off
     * a terminal (piped output, CI) the grid is the deterministic 60x24
     * fallback. On resize the engine re-clamps to rows-1 itself
     * (sugar-animation Player; engine seam), so the reserve is exact for
     * the initial paint.
     *
     * The probe delegates to the facade rather than querying the raw ioctl:
     * the old seat read descriptor 1 behind a core stream_isatty gate and
     * every FFI/ioctl failure surfaced as an uncaught exception with exit
     * 255. Tty answers isTty() and size() without throwing, and the
     * catch-all belt below turns even a hypothetical facade failure into
     * the fallback grid. Descriptor discipline — `(int) STDOUT` is the
     * RESOURCE ID, not the descriptor, the defect fixed in
     * Renderer::adaptiveSize() (then named withAdaptiveSize()) — now belongs
     * to the facade's own
     * seats, pinned in sugar-core; BinSizeQueryPolarityTest pins this
     * file's delegation.
     *
     * @return array{int, int} [cellsW, cellsH]
     */
    public static function viewportCells(): array
    {
        $columns = self::envPositiveInt('COLUMNS');
        $lines = self::envPositiveInt('LINES');

        if (($columns === null || $lines === null) && \is_resource(\STDOUT)) {
            try {
                $tty = new Tty(\STDOUT);

                if ($tty->isTty()) {
                    $size = $tty->size();
                    $columns ??= $size['cols'];
                    $lines ??= $size['rows'];
                }
            } catch (\Throwable) {
                // Belt: Tty is documented never to throw, but the viewer's
                // outcome must stay a clean frame (or exit 1 with one
                // localized line) — a failed probe degrades to the fallback
                // axes below, never an escaping exception.
            }
        }

        if ($columns !== null && $lines !== null) {
            return [$columns, \max(1, $lines - 2)];
        }

        return [$columns ?? self::FALLBACK_CELLS_W, $lines ?? self::FALLBACK_CELLS_H];
    }

    /**
     * A bare positive integer read from the environment, or null when the
     * name is unset or not one (junk like "0", "-5" or "12.5" is ignored,
     * not honored).
     */
    private static function envPositiveInt(string $name): ?int
    {
        $raw = \getenv($name);

        if (!\is_string($raw) || $raw === '' || !\ctype_digit($raw)) {
            return null;
        }

        $value = (int) $raw;

        return $value > 0 ? $value : null;
    }

    /**
     * The locale codes this app ships, derived from the bundled lang/ roster
     * (gifview-23 — a hardcoded list here would drift the moment the fleet's
     * add-a-locale step lands another file). The glob is phar-safe: the
     * archive ships lang/ beside src/, which is exactly the layout
     * src/Lang.php already resolves for translation lookups.
     *
     * @return list<string>
     */
    private static function localeCodes(): array
    {
        static $codes = null;

        if ($codes === null) {
            $files = \glob(__DIR__ . '/../lang/*.php') ?: [];
            $codes = \array_values(\array_map(
                static fn (string $file): string => \basename($file, '.php'),
                $files,
            ));
            \sort($codes);
        }

        return $codes;
    }
}
