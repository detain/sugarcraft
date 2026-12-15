<?php

declare(strict_types=1);

namespace SugarCraft\Cli;

use SugarCraft\Cli\Internal\SafeText;
use SugarCraft\Core\Concerns\Mutable;
use SugarCraft\Core\Msg\BackgroundColorMsg;
use SugarCraft\Core\Util\Color;
use SugarCraft\Core\Util\ColorProfile;
use SugarCraft\Core\Util\Palettes;
use SugarCraft\Core\Util\Width;
use SugarCraft\Style\Style;

/**
 * Per-status palette for the presenters that take one — {@see StatusLine},
 * {@see Banner}, {@see Section}, {@see Stage} and {@see HelpText} (every one
 * of them falls back to {@see detect()} when handed no theme, per below).
 * Themes are immutable; {@see ansi()} ships the default colourful
 * palette, {@see plain()} produces a no-op palette ideal for
 * snapshot tests, and the named presets in {@see PRESET_NAMES}
 * (`charm`, `dracula`, `nord`, `catppuccin`, plus `auto`) cover the
 * most-requested branded palettes.
 *
 * Every presenter that is handed no theme falls back to {@see detect()},
 * not {@see ansi()}: the colourful palette downgraded to what the output
 * stream can show, so `myapp --help | less` or `NO_COLOR=1 myapp` gets no
 * colour bytes. Passing an explicit theme (including `ansi()`) is taken as
 * the caller's decision and is rendered as given; combine it with
 * {@see withColorProfile()} to apply the same downgrade to any preset.
 */
final class Theme
{
    use Mutable;

    /**
     * All seven slots are non-nullable: a theme without a style for a level
     * is an illegal state, so the type system enforces it at the boundary
     * (strict_types turns a null argument into a TypeError) instead of a
     * hand-rolled constructor loop.
     */
    public function __construct(
        public readonly Style $success,
        public readonly Style $error,
        public readonly Style $warn,
        public readonly Style $info,
        public readonly Style $prompt,
        public readonly Style $accent,
        public readonly Style $muted,
    ) {}

    public static function ansi(): self
    {
        return new self(
            success: Style::new()->bold()->foreground(Color::ansi(10)),  // bright green
            error:   Style::new()->bold()->foreground(Color::ansi(9)),   // bright red
            warn:    Style::new()->bold()->foreground(Color::ansi(11)),  // bright yellow
            info:    Style::new()->bold()->foreground(Color::ansi(12)),  // bright blue
            prompt:  Style::new()->bold()->foreground(Color::hex('#ff5f87')),
            accent:  Style::new()->bold()->foreground(Color::ansi(13)),  // bright magenta
            muted:   Style::new()->faint(),
        );
    }

    /**
     * The {@see ansi()} palette downgraded to the colour capability of the
     * output stream — the fallback every presenter uses when no theme is
     * passed.
     *
     * The capability comes from sugar-core's {@see ColorProfile::detectTerminal()},
     * which owns the whole convention order (non-tty output, TERM=dumb,
     * NO_COLOR, CLICOLOR_FORCE / FORCE_COLOR, COLORTERM, TERM, ...) and adds
     * the dumb-terminal veto: an unforced TERM=dumb answers NoTty, so no SGR
     * is written to it. Applied via
     * {@see withColorProfile()}. The default (no-argument) answer is memoized
     * against a fingerprint of exactly what detection consults — the
     * environment values {@see ColorProfile::detect()} reads plus the state
     * of the default output stream — so a repeat call in an unchanged
     * process returns the same instance, while a process that changes its
     * environment or output stream computes fresh: no result is ever served
     * stale.
     *
     * The operative lineage is the port's own: sugar-core's
     * {@see ColorProfile} (which, when sugar-colorprofile is installed,
     * delegates to its DetectionChain — one authority for the fleet), and
     * the Go-side ancestor charmbracelet/fang's `colorprofile.Detect(w,
     * os.Environ())` is mirrored only in spirit: the ladder order lives in
     * sugar-core and is not re-implemented here: `CLICOLOR_FORCE` /
     * `FORCE_COLOR` resolve first — explicit operator force declarations
     * (DetectionChain steps 1-2) outrank tty-ness, `TERM=dumb` and
     * `NO_COLOR` alike (a forced stream keeps full color even through a
     * pipe), while `NO_COLOR`, a passive preference, resolves to Ascii
     * only when unforced (color dropped, bold/faint kept). An unforced
     * non-tty stream resolves to NoTty (no escape bytes at all).
     *
     * @param array<string,string>|null $env    environment to inspect;
     *                                          null = the process environment
     * @param resource|null             $stream stream whose tty-ness decides
     *                                          whether colour is wanted;
     *                                          null = STDOUT (when the SAPI
     *                                          defines it); a closed STDOUT
     *                                          is treated as a non-tty
     *                                          stream, never as an error
     *
     * @throws \InvalidArgumentException when $stream is passed and is not
     *                                   an open stream resource
     */
    public static function detect(?array $env = null, mixed $stream = null): self
    {
        // Only the ambient no-argument call is memoized: an explicit $env
        // array is caller-owned data whose identity the fingerprint cannot
        // observe, and an explicit $stream skips the default-stream leg.
        if ($stream !== null) {
            if (!\is_resource($stream)) {
                throw new \InvalidArgumentException(
                    'Theme::detect() expects a stream resource or null; got ' . get_debug_type($stream) . '.'
                );
            }
            return self::ansi()->withColorProfile(ColorProfile::detectTerminal($env, $stream));
        }
        if ($env !== null) {
            return self::ansi()->withColorProfile(self::detectDefaultStream($env));
        }

        $key            = self::detectFingerprint();
        self::$detectMemo ??= [];

        return self::$detectMemo[$key] ??= self::ansi()->withColorProfile(self::detectDefaultStream(null));
    }

    /**
     * The environment values {@see ColorProfile::detect()} consults when it
     * snapshots the process itself (its private `defaultEnv()` roster).
     * Pinned against sugar-core by ThemeTest's fingerprint-drift guard — if
     * the upstream roster changes without this list, that test goes red
     * instead of the memo silently serving a stale answer.
     *
     * @var list<string>
     */
    private const DETECT_ENV_KEYS = [
        'NO_COLOR', 'CLICOLOR', 'CLICOLOR_FORCE', 'FORCE_COLOR',
        'TERM', 'COLORTERM', 'TERM_PROGRAM',
        'WT_SESSION', 'TMUX', 'STY', 'GOOGLE_CLOUD_SHELL',
        'CI', 'GITHUB_ACTIONS', 'GITLAB_CI', 'BUILDKITE',
    ];

    /** @var array<string, self>|null */
    private static ?array $detectMemo = null;

    /**
     * Fingerprint of everything the default-stream detect path reads: the
     * roster values and the state of STDOUT as sugar-core will see it
     * (defined / open / tty-ness — the three facts detectDefaultStream()
     * branches on). Two calls share a key exactly when both inputs are
     * byte-identical, which is precisely the never-stale condition.
     */
    private static function detectFingerprint(): string
    {
        $parts = [];
        foreach (self::DETECT_ENV_KEYS as $k) {
            $v       = \getenv($k);
            $parts[] = $k . '=' . ($v === false ? "\x00unset" : $v);
        }
        $stream = !\defined('STDOUT')
            ? 'none'
            : (!\is_resource(\STDOUT)
                ? 'closed'
                : (\stream_isatty(\STDOUT) ? 'tty' : 'pipe'));

        return $stream . "\x1f" . implode("\x1f", $parts);
    }

    /**
     * Profile for the default output when the caller named no stream.
     *
     * The bad-argument guard in {@see detect()} is for a stream the caller
     * passed; STDOUT is substituted here, so its state must never surface
     * as the caller's error. A process that `fclose(STDOUT)`s (daemons and
     * workers that log elsewhere) still has the constant defined but no
     * terminal behind it — that is "output is not a tty", so it is detected
     * exactly as any non-tty stream would be, against a throwaway in-memory
     * stream. That keeps sugar-core the sole owner of the convention order
     * (CLICOLOR_FORCE / FORCE_COLOR first, then tty-ness, TERM=dumb,
     * NO_COLOR, ...)
     * instead of copying it.
     *
     * With no STDOUT constant at all (non-CLI SAPI) there is no stream to
     * ask, so tty detection is skipped and the environment decides.
     *
     * @param array<string,string>|null $env
     */
    private static function detectDefaultStream(?array $env): ColorProfile
    {
        if (!\defined('STDOUT')) {
            return ColorProfile::detectTerminal($env, null);
        }
        if (\is_resource(\STDOUT)) {
            return ColorProfile::detectTerminal($env, \STDOUT);
        }

        $notATty = fopen('php://memory', 'r');
        if ($notATty === false) {
            // Unreachable in practice; a closed STDOUT is not a terminal.
            return ColorProfile::NoTty;
        }
        try {
            return ColorProfile::detectTerminal($env, $notATty);
        } finally {
            fclose($notATty);
        }
    }

    /**
     * Downgrade every style in this theme to $profile.
     *
     * - `TrueColor` / `Ansi256` / `Ansi`: colours are re-quantised to the
     *   tier the terminal supports; text attributes (bold, faint, ...) stay.
     * - `Ascii` (e.g. NO_COLOR): colours are dropped, text attributes stay —
     *   NO_COLOR forbids colour, not emphasis.
     * - `NoTty` (output is not a terminal): colours AND every SGR text
     *   attribute plus OSC 8 hyperlinks are dropped, so the theme emits no
     *   escape sequence at all. Layout properties (padding, borders, width)
     *   are kept, so the plain text lines up exactly as the styled one did.
     *
     * The downgrade is one-way: attributes removed for `NoTty` are not
     * restored by a later call with a richer profile.
     */
    public function withColorProfile(ColorProfile $profile): self
    {
        // Why the NoTty branch still unsets every attribute by hand, now that
        // sugar-style strips every escape under NoTty itself:
        // for a direct `render()` the two are byte-identical at every profile
        // (pinned by DefaultThemeTest), but sugar-style's stripping keys off the
        // style's *current* profile, while these unsets change the style's
        // *state*. Only the state survives what callers do with a detected
        // theme's style afterwards:
        //   - re-profiling it (`->colorProfile(TrueColor)`, or this method
        //     again with a richer profile) would bring bold/faint/OSC 8 back,
        //     breaking the one-way contract documented above;
        //   - `inherit()`-ing it into a child that pins its own profile copies
        //     the attribute flags but not the NoTty profile, so a pipe would
        //     get `\e[1m` again.
        // Colours need no such treatment: they are re-quantised from the
        // profile at render time on every path, and a child that pins a
        // profile has opted into that tier's colour.
        $fit = $profile === ColorProfile::NoTty
            ? static fn (Style $s): Style => $s->colorProfile($profile)
                ->unsetBold()->unsetItalic()->unsetUnderline()->unsetStrikethrough()
                ->unsetFaint()->unsetBlink()->rapidBlink(false)->unsetReverse()
                ->unsetOverline()->unsetInvisible()->unsetHyperlink()
            : static fn (Style $s): Style => $s->colorProfile($profile);

        return $this->mutate([
            'success' => $fit($this->success),
            'error'   => $fit($this->error),
            'warn'    => $fit($this->warn),
            'info'    => $fit($this->info),
            'prompt'  => $fit($this->prompt),
            'accent'  => $fit($this->accent),
            'muted'   => $fit($this->muted),
        ]);
    }

    public static function plain(): self
    {
        $s = Style::new();
        return new self($s, $s, $s, $s, $s, $s, $s);
    }

    /**
     * Terminal-adaptive factory — picks a dark or light theme by checking
     * the terminal background colour.
     *
     * The TEA program sends {@see \SugarCraft\Core\Cmd::requestBackgroundColor()}
     * during init, receives a {@see BackgroundColorMsg} in its update loop, and
     * passes it here to select the appropriate palette. Theme itself keeps no
     * state — the program owns the detection — so calling this with no msg
     * simply returns the {@see ansi()} fallback.
     *
     * Dark terminals get the {@see nord()} palette; light terminals get
     * {@see catppuccin()}.
     *
     * @param BackgroundColorMsg|null $bg  parsed OSC-11 reply; null (or a
     *                                     reply that never arrived) falls back
     *                                     to {@see ansi()}
     */
    public static function auto(?BackgroundColorMsg $bg = null): self
    {
        if ($bg !== null) {
            return $bg->isDark() ? self::nord() : self::catppuccin();
        }
        // Stateless: without a msg in hand there is nothing to detect from.
        return self::ansi();
    }

    /**
     * Begin building a custom theme with a fluent interface.
     *
     * All seven slots (success/error/warn/info/prompt/accent/muted) must be
     * set before {@see ThemeBuilder::build()} succeeds — the builder has no
     * partial default, so an incomplete chain throws rather than returning a
     * half-styled theme.
     *
     * @example $theme = Theme::build()->success($s)->error($e)->warn($w)->info($i)->prompt($p)->accent($a)->muted($m)->build()
     */
    public static function build(): ThemeBuilder
    {
        return new ThemeBuilder();
    }

    /** Charm-brand pink + cyan accent set. */
    public static function charm(): self
    {
        $pink = Color::hex('#ff5fd2');
        $cyan = Color::hex('#5fafff');
        return new self(
            success: Style::new()->bold()->foreground(Color::hex('#5fff87')),
            error:   Style::new()->bold()->foreground(Color::hex('#ff5f5f')),
            warn:    Style::new()->bold()->foreground(Color::hex('#ffd75f')),
            info:    Style::new()->bold()->foreground($cyan),
            prompt:  Style::new()->bold()->foreground($pink),
            accent:  Style::new()->bold()->foreground($pink),
            muted:   Style::new()->foreground(Color::hex('#888888')),
        );
    }

    /**
     * Dracula palette — hex literals re-sourced from sugar-core's
     * {@see Palettes::DRACULA} single-source-of-truth so they no longer
     * drift as they are hand-copied around the monorepo.
     *
     * `accent` binds Dracula's `pink` (matching sugar-style's accent
     * slot), not `purple`; an earlier revision had diverged to `purple`
     * #bd93f9.
     */
    public static function dracula(): self
    {
        $p = Palettes::DRACULA;
        return new self(
            success: Style::new()->bold()->foreground(Color::hex($p['green'])),
            error:   Style::new()->bold()->foreground(Color::hex($p['red'])),
            warn:    Style::new()->bold()->foreground(Color::hex($p['yellow'])),
            info:    Style::new()->bold()->foreground(Color::hex($p['cyan'])),
            prompt:  Style::new()->bold()->foreground(Color::hex($p['pink'])),
            accent:  Style::new()->bold()->foreground(Color::hex($p['pink'])),
            muted:   Style::new()->foreground(Color::hex($p['comment'])),
        );
    }

    /** Nord palette — cool blues and frost tones. */
    public static function nord(): self
    {
        return new self(
            success: Style::new()->bold()->foreground(Color::hex('#a3be8c')),
            error:   Style::new()->bold()->foreground(Color::hex('#bf616a')),
            warn:    Style::new()->bold()->foreground(Color::hex('#ebcb8b')),
            info:    Style::new()->bold()->foreground(Color::hex('#88c0d0')),
            prompt:  Style::new()->bold()->foreground(Color::hex('#5e81ac')),
            accent:  Style::new()->bold()->foreground(Color::hex('#88c0d0')),
            muted:   Style::new()->foreground(Color::hex('#4c566a')),
        );
    }

    /** Catppuccin Mocha — pastel set. */
    public static function catppuccin(): self
    {
        return new self(
            success: Style::new()->bold()->foreground(Color::hex('#a6e3a1')),
            error:   Style::new()->bold()->foreground(Color::hex('#f38ba8')),
            warn:    Style::new()->bold()->foreground(Color::hex('#f9e2af')),
            info:    Style::new()->bold()->foreground(Color::hex('#94e2d5')),
            prompt:  Style::new()->bold()->foreground(Color::hex('#cba6f7')),
            accent:  Style::new()->bold()->foreground(Color::hex('#cba6f7')),
            muted:   Style::new()->foreground(Color::hex('#a6adc8')),
        );
    }

    /** Preset names accepted by {@see byName()}, in listing order. */
    public const array PRESET_NAMES = ['ansi', 'plain', 'charm', 'dracula', 'nord', 'catppuccin', 'auto'];

    /**
     * Resolve a theme by name. Presets: `'ansi'`, `'plain'`, `'charm'`,
     * `'dracula'`, `'nord'`, `'catppuccin'`, and `'auto'` (the adaptive
     * factory with no background msg — the {@see ansi()} fallback).
     * Case-insensitive.
     *
     * @throws \InvalidArgumentException if the name is not a recognised
     *         preset; the offending value is sanitised and clipped so a
     *         hostile config string cannot inject escape sequences through
     *         the error message, and the accepted preset names are listed.
     */
    public static function byName(string $name): self
    {
        switch (strtolower($name)) {
            case 'ansi':       return self::ansi();
            case 'plain':      return self::plain();
            case 'charm':      return self::charm();
            case 'dracula':    return self::dracula();
            case 'nord':       return self::nord();
            case 'catppuccin': return self::catppuccin();
            case 'auto':       return self::auto();
        }

        // Neutralise the caller value (it may carry escapes / control bytes
        // / a huge payload) before echoing it back, and name the presets.
        $safe = SafeText::line($name);
        if (Width::string($safe) > 40) {
            $safe = Width::truncate($safe, 39) . '…';
        }
        throw new \InvalidArgumentException(sprintf(
            'Theme::byName(): unknown preset "%s" (expected one of: %s).',
            $safe,
            implode(', ', self::PRESET_NAMES),
        ));
    }

    /**
     * Detect for one named stream — the entry point for callers that
     * already know their destination (a file handle, a pty master) and
     * want the {@see detect()} downgrade without going through the
     * default-stream substitution.
     *
     * @param mixed $stream open stream resource to query for tty-ness
     *
     * @throws \InvalidArgumentException when $stream is not an open
     *                                   stream resource
     */
    public static function detectFor(mixed $stream): self
    {
        if (!\is_resource($stream)) {
            throw new \InvalidArgumentException(
                'Theme::detectFor(): $stream must be an open stream resource; got ' . get_debug_type($stream) . '.'
            );
        }
        return self::ansi()->withColorProfile(ColorProfile::detectTerminal(null, $stream));
    }
}
