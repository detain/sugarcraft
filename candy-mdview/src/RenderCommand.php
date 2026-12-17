<?php

declare(strict_types=1);

namespace SugarCraft\MdView;

use React\EventLoop\Loop;
use SugarCraft\Async\Await;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Core\Util\TtyDetect;
use SugarCraft\MdView\Lang;
use SugarCraft\Core\MouseMode;
use SugarCraft\Core\Program;
use SugarCraft\Core\ProgramOptions;
use SugarCraft\Core\Util\Tty;
use SugarCraft\ColorProfile\AsyncProbe;
use SugarCraft\ColorProfile\Probe\Capability;
use SugarCraft\ColorProfile\Probe\ProbeReport;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\StyleGuide;
use SugarCraft\Markdown\Theme;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Default `candy-mdview` command. Reads Markdown from a file argument or
 * stdin, renders it via {@see Renderer}, and either prints it to the
 * terminal (default) or opens a fullscreen pager via {@see MdViewModel}
 * when `-p` / `--pager` is set.
 *
 * Failure contract: usage faults (bad flag value, unreadable/directory/
 * binary/oversized input, unknown theme) exit {@see Command::INVALID} (2)
 * with a named message on STDERR; the process never writes an error into
 * a document stream. A successfully read document goes to STDOUT raw.
 *
 * Mirrors charmbracelet/glow's render path: document through glamour to
 * styled ANSI, printed directly or handed to the pager.
 */
#[AsCommand(name: 'render', description: 'Render Markdown and print or page it.')]
final class RenderCommand extends Command
{
    /**
     * Hard cap on `--theme-config` bytes read before the JSON decode. A
     * theme config is a few KB in practice; this ceiling stops a malicious
     * or runaway file (or an attacker-controlled path) from being slurped
     * whole into memory. Mirrors sugar-markdown's MAX_HIGHLIGHT_BYTES.
     */
    private const MAX_THEME_CONFIG_BYTES = StyleGuide::MAX_CONFIG_BYTES;

    /**
     * Hard cap on `--theme-config` JSON nesting depth, measured over the read
     * bytes before the decode. The byte ceiling bounds payload size, not
     * structure: a 16 KB file can still stack hundreds of levels. Both
     * accepted schemas are shallow by construction — the flat shape is
     * slot → style (depth 2), and every shipped theme JSON measures depth 2 —
     * so anything past this ceiling matches neither schema however it is
     * spelled, and 32 leaves an order of magnitude of headroom for a real
     * glamour file. Finding 006: FUZZ-4 drove a 200-level, under-cap document
     * through the door that today only bounds bytes.
     */
    private const MAX_THEME_CONFIG_DEPTH = 32;

    /**
     * Ceiling on the rendered bytes one run may emit, the SECOND door under
     * {@see DocumentGate::MAX_INPUT_BYTES}: the input cap bounds what is
     * parsed, this bounds what comes out. Parsing amplifies unboundedly —
     * measured at the gate's own tip: 1,048,576×'![a](b' (a VALID autolink,
     * not an unparseable image — the cost is legitimate delimiter/link
     * machinery, so no parse short-circuit is the cure) renders ~26.7 MiB in
     * 25 s ≈ 27×, 500k×'[](u)' renders 6.9 MiB, and a 1 MiB asterisk run
     * rendered 2,183,881 B in 5.85 s before STEP-01's delimiter refusal
     * closed that class at the door. 16 MiB sits six times above the largest
     * legitimate render measured over this repo's own Markdown corpus (the
     * 1.6 MB backlog plan document renders 2,741,513 B) while keeping a
     * hostile run's stdout finite.
     * Past the ceiling the render is truncated AT the boundary and one
     * localized announcement line names the limit and what was dropped —
     * house truncation-announce law: never truncate silently.
     */
    private const MAX_OUTPUT_BYTES = 16_777_216; // 16 MiB

    /**
     * Bound on the whole-document render memo (see
     * {@see self::memoizedRender()}): the LRU holds at most this many
     * rendered documents, oldest-first eviction on overflow, and a memo
     * hit refreshes its entry's recency — the same discipline
     * sugar-markdown's {@see Renderer::cached()} cache keeps over its
     * renderer instances, mirrored onto render results. Upstream caps at
     * 32; this one holds final rendered STRINGS, so the bound is smaller:
     * measured at this tip, a 1 MiB GFM-table input renders ≈2 MiB of
     * ANSI, and a resize oscillation touches a handful of widths, so 8
     * entries keep the realistic working set of one long-lived pager
     * session under ~16 MiB retained. The adversarial worst case is
     * bounded twice over: each entry is already capped at
     * {@see self::MAX_OUTPUT_BYTES} because the memo stores the bounded
     * seam's bytes, so even a session whose every key crosses the ceiling
     * retains at most 8 × 16 MiB.
     */
    private const RENDER_MEMO_LIMIT = 8;

    /**
     * The render memo {@see self::memoizedRender()} reads and writes,
     * keyed `renderer-object-id:width:sha256(raw)` →
     * `['rendered' => bounded bytes, 'renderer' => the base instance]`,
     * oldest first. Process-wide like upstream's static caches but
     * explicitly SCOPED by renderer identity: the base renderer's object
     * id carries every flag dimension the render consults (theme,
     * hyperlinks, control-char policy), so the three key components are
     * exactly the seat's content + width + theme triple, and two documents
     * rendered by two fresh execute() calls in one process can never share
     * an entry. Each entry holds a strong reference to its renderer so the
     * object id in its key can never be recycled behind the entry's back
     * (the same hazard note {@see Renderer::cached()} carries).
     *
     * @var array<string, array{rendered: string, renderer: Renderer}>
     */
    private static array $renderMemo = [];

    /** glow's own default document width — the ceiling of the auto ladder. */
    public const AUTO_WIDTH_MAX = 80;

    /**
     * Seconds the color report may take before the await gives up. Sits above
     * AsyncProbe's 5 s TERM + 1 s KILL ladder, so a stalled infocmp replays as
     * "no dump" inside the budget rather than tripping it.
     */
    private const COLOR_PROBE_BUDGET_SECONDS = 10.0;

    /** @var callable|null */
    private static $colorProbeCallback = null;

    /** @var callable|null */
    private static $terminalCheckCallback = null;

    /** @var callable|null */
    private static $stdinTtyCallback = null;

    /**
     * @deprecated test seam only — see the note at setStdinTtyCallback().
     *
     * @var callable|null
     */
    private static $pagerDevTtyCallback = null;

    /** @deprecated test seam only */
    public static function setColorProbeCallback(?callable $callback): void
    {
        self::$colorProbeCallback = $callback;
    }

    /**
     * @deprecated test seam only — the terminal check is the other half of
     * the auto-theme decision and was previously unpinable.
     */
    public static function setTerminalCheckCallback(?callable $callback): void
    {
        self::$terminalCheckCallback = $callback;
    }

    /**
     * @deprecated test seam only — decides whether STDIN is an interactive
     * terminal, the branch between "no input" messages.
     */
    public static function setStdinTtyCallback(?callable $callback): void
    {
        self::$stdinTtyCallback = $callback;
    }

    /**
     * @deprecated test seam only — decides the /dev/tty fallback of the
     * pager-surface guard without probing the real controlling terminal.
     */
    public static function setPagerDevTtyCallback(?callable $callback): void
    {
        self::$pagerDevTtyCallback = $callback;
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file',     InputArgument::OPTIONAL, 'Markdown file, a directory containing one (README.md > README.markdown > index.md > a single *.md), or an http(s):// URL. Default: stdin.')
            ->addOption('pager',         'p', InputOption::VALUE_NONE,     'Open the rendered output in a fullscreen pager.')
            ->addOption('theme',         null, InputOption::VALUE_REQUIRED, 'ansi | ascii | plain | dark | light | notty | dracula | tokyo-night | pink | solarized | monokai | github | auto. Aliases: no, auto-no, tokyonight. Names match case-insensitively and _ is accepted in place of -; auto reruns the implicit ladder. Default (omitted): ansi on a color-capable terminal, ascii when color is off, plain when the stream is undecorated (--no-ansi, or a non-terminal without forced decoration).', null)
            ->addOption('style',         's',  InputOption::VALUE_REQUIRED, 'Glamour-compatible alias for --theme: a theme NAME, not a style file (JSON themes load through --theme-config). Overrides --theme when both are given, and a note on stderr names the override.', null)
            ->addOption('theme-config',  null, InputOption::VALUE_REQUIRED, 'Load a custom JSON theme file (overrides --theme).', '')
            ->addOption('width',         'w',  InputOption::VALUE_REQUIRED, 'Wrap text at this column count (1-9999). 0 = no wrap: longer lines are truncated by the pager, not wrapped. Omitted = auto: stdout wraps at the terminal width minus two (capped at 80), the pager wraps at the live width and reflows on resize.', null)
            ->addOption('no-hyperlinks', null, InputOption::VALUE_NONE,    'Disable OSC 8 hyperlinks; render links as text + (url) instead.')
            ->addOption('show-front-matter', null, InputOption::VALUE_NONE, 'Print the leading YAML front-matter block (--- fenced) verbatim before the rendered document; it is stripped from rendering either way.')
            ->addOption('adaptive-watch', null, InputOption::VALUE_NONE, 'Auto-reload in the pager on a bounded backoff cadence (SugarCraft\\Async\\PollingWatcher): sweeps start at one second, double while the file stays quiet up to a sixty-second ceiling, and reset the moment it changes. Needs a file argument in pager mode; the fixed half-second pump is the default.')
            ->setHelp(<<<'TXT'
                Pager keys (-p / --pager):
                  j / Down, k / Up        scroll one line
                  space, f / PageDown     scroll one page    b / PageUp   back a page
                  g / Home, G / End       jump to top / bottom
                  Ctrl+U / Ctrl+D         half page up / down
                  mouse wheel             3 lines per notch, either direction
                  h / Left, l / Right     scroll long lines sideways
                  r                       force a reload of the watched file
                  q, Esc, Ctrl+C          quit (q only unmodified)

                Exit codes:
                  0   rendered successfully
                  1   console-layer input faults (unknown option, too many
                      arguments) and runtime failures, with the usage dump
                  2   named refusals (bad theme value, missing/unreadable/
                      directory/binary/oversized input, no input)

                Environment:
                  NO_COLOR           any non-empty value selects the colorless
                      tier: ASCII keeps bold, plain drops it (on a terminal
                      OSC 8 links still flow — use --no-hyperlinks to drop
                      those too)
                  CLICOLOR=0         selects the colorless tier (BSD convention)
                  CLICOLOR_FORCE     any non-empty value other than 0 forces color on (pipes included)
                  FORCE_COLOR        any non-empty value other than 0 forces color on (pipes included)
                  TERM=dumb          treated as colorless
                TXT);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $fileArg = (string) ($input->getArgument('file') ?? '');

        // Usage faults are decided BEFORE anything is rendered and leave via
        // STDERR with Command::INVALID: `--theme=ZORG missingfile.md` names
        // the theme (the flag was the first thing wrong), and an error never
        // lands inside a redirected document stream.
        $dirNotice   = '';
        $themeNote   = '';
        try {
            // Persisted preferences load first: every later resolution sees
            // flag > environment > file > default (finding 036). A broken
            // file refuses by name in the same usage lane as every other
            // ambiguous input — a silently ignored preference file is the
            // exact failure this door exists to close.
            $config     = Config::load();
            $width      = self::resolveWidth($input, $config);
            $onTerminal = self::decoratedOutput($input, $output);
            $theme      = self::resolveTheme($input, $onTerminal, $themeNote, $config);
            $pager      = self::resolvePagerFlag($input, $config);
            // glow's second invocation form (finding 037): a directory
            // argument renders its README instead of refusing. Resolution
            // runs BEFORE the read so every later door (header name, watch
            // arming, exit contract) sees a plain file path.
            $fileArg    = self::resolveDirectoryArgument($fileArg, $dirNotice);
            $raw        = self::readDocument($fileArg);
            if ($pager === true) {
                // Refuse before any painting: the escape-soup capture and
                // the no-terminal hang both happen INSIDE the Program, so
                // the surface question is answered up front like every
                // mainstream pager answers it.
                self::requirePagerSurface();
            }
        } catch (\InvalidArgumentException $usage) {
            self::writeError($output, $usage->getMessage());
            return Command::INVALID;
        }

        if ($themeNote !== '') {
            // Like the directory announce, this rides the error stream:
            // stdout may be a redirected document channel.
            self::writeNote($output, $themeNote);
        }

        if ($dirNotice !== '') {
            // The directory announce rides the error stream: stdout may be
            // a redirected document channel, and WHICH file was chosen is
            // metadata about the run, not the document.
            self::writeNote($output, $dirNotice);
        }

        // glow parity (finding 007): a leading YAML front-matter fence is
        // metadata, not prose — rendered as Markdown the closing `---` turns
        // the last metadata line into a setext heading, so the block never
        // reaches the renderer, on any door. --show-front-matter prints the
        // verbatim fenced block first (raw bytes, same discipline as the
        // document output below).
        [$raw, $frontMatter] = FrontMatter::split($raw);
        if ($frontMatter !== null && $input->getOption('show-front-matter') === true) {
            $output->write($frontMatter, false, OutputInterface::OUTPUT_RAW);
        }

        // glow parity (findings 013/090): an omitted --width is AUTO, not
        // no-wrap. Stdout mode wraps at min(terminal cols − 2, 80) — glow's
        // own non-tty discipline — and the pager wraps at the live column
        // count. An explicit 0 still means exactly one thing: no wrap.
        $ttySize  = null;
        $docWidth = $width;
        if ($width === null) {
            $ttySize  = (new Tty())->size();
            $docWidth = $pager === true
                ? $ttySize['cols']
                : max(1, min($ttySize['cols'] - 2, self::AUTO_WIDTH_MAX));
        }

        $renderer = (new Renderer($theme))
            ->withWordWrap($docWidth > 0 ? $docWidth : null)
            // The sanitizer is pinned ON at the construction site (the
            // explicit opposite of the opt-out switch) instead of riding the
            // constructor default: stripControls is the render-safety NET
            // under the DocumentGate's contract, and that dependency must
            // not hinge on a default a future release could flip. The gate
            // already refused the bytes that matter.
            ->withRawControlChars(false)
            // OSC 8 envelopes ride the decoration decision: skipped on an
            // undecorated stream and over an explicit --no-hyperlinks, but
            // forced decoration (--ansi / CLICOLOR_FORCE / FORCE_COLOR) emits
            // them even into a pipe or file — forcing decoration is forcing
            // all of it.
            ->withHyperlinks($onTerminal && $input->getOption('no-hyperlinks') === false);
        // STEP-03: every whole-document arm funnels through the memo, which
        // sits ON TOP of the STEP-02 budget seam — boundedOutput runs INSIDE
        // memoizedRender, so the cached bytes ARE the bounded bytes: a hit
        // costs neither a parse nor a re-gate, and no cached render is ever
        // re-truncated or keyed as if raw.
        $rendered = self::memoizedRender($renderer, $renderer->wrapWidth, $raw);

        if ($pager === false) {
            // OUTPUT_RAW: the rendered document is DATA, never markup. Passing
            // it through the formatter would EAT <info>/<href=…> tags —
            // corrupting the displayed text and letting hostile inline HTML in
            // a document smuggle live OSC 8 links past sugar-markdown's
            // refused-scheme gate. The newline is appended only when the
            // render lacks one, so redirection never gains a stray blank line.
            $output->write($rendered, str_ends_with($rendered, "\n") === false, OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        }

        // Pager mode: drop into a Program with a Viewport-backed Model.
        // A file argument also arms auto-reload AND a status header: the
        // pager re-reads and re-renders the SAME file through the SAME
        // renderer — theme, width and hyperlink choices survive every
        // reload frame. Stdin input has nothing to watch and never arms
        // the pump. openTty re-opens /dev/tty when STDIN was a pipe, so
        // the keyboard lives even for `git log | candy-mdview -p`.
        $size    = $ttySize ?? (new Tty())->size();
        // A remote document has nothing to watch and no stable name worth a
        // status header (finding 008): the URL argument never reaches
        // basename()/armPagerWatch — a "reload" of a fetched URL would
        // silently re-pay (or fail) a network fetch the user did not ask
        // to repeat.
        $isLocal = $fileArg !== '' && HttpFetch::isRemote($fileArg) === false;
        // Finding 014: only an UNPINNED width reflows on resize; with an
        // explicit --width the user chose the column count and resizing
        // moves the clip window, nothing else.
        $reflowAt = $width === null
            ? static fn (int $cols): string => self::memoizedRender($renderer, max(1, $cols), $raw)
            : null;
        $model   = self::buildPagerModel($rendered, $size['cols'], $size['rows'], $isLocal ? basename($fileArg) : '', $reflowAt);
        if ($config->keymap !== []) {
            // The persisted keymap replaces this model's own chords only;
            // navigation keys belong to the Viewport and Esc/Ctrl+C are
            // structural — never remappable.
            $model = $model->withKeymap($config->keymap);
        }
        if ($isLocal) {
            $model = self::armPagerWatch($model, $fileArg, $renderer, $input->getOption('adaptive-watch') === true);
        }
        $program = new Program($model, new ProgramOptions(
            useAltScreen:    true,
            hideCursor:      true,
            catchInterrupts: true,
            mouseMode:       MouseMode::CellMotion,
            openTty:         true,
        ));
        $program->run();
        return Command::SUCCESS;
    }

    /**
     * Cap rendered bytes at {@see self::MAX_OUTPUT_BYTES}, the host's second
     * door under {@see DocumentGate::MAX_INPUT_BYTES}: the input cap bounds
     * what is parsed, this bounds what a parse may EMIT. A render that
     * crosses the ceiling is truncated exactly at it and one localized
     * announcement line names the limit and the dropped count — house
     * truncation-announce law: never truncate silently. At or below the
     * ceiling the bytes pass through untouched, so normal renders stay
     * byte-identical and every existing golden stays frozen.
     *
     * The seam sits on the render RESULT, not the write call: every arm
     * that produces whole-document bytes (initial print, resize reflow,
     * watch re-render) shares one ceiling, and a later memo cache can store
     * the bounded output without re-gating it.
     */
    private static function boundedOutput(string $rendered): string
    {
        if (strlen($rendered) <= self::MAX_OUTPUT_BYTES) {
            return $rendered;
        }

        $head    = substr($rendered, 0, self::MAX_OUTPUT_BYTES);
        $dropped = strlen($rendered) - self::MAX_OUTPUT_BYTES;
        $notice  = Lang::t('render.output_truncated', [
            'limit'   => self::MAX_OUTPUT_BYTES,
            'dropped' => $dropped,
        ]);

        return (str_ends_with($head, "\n") ? $head : $head . "\n") . $notice . "\n";
    }

    /**
     * Whole-document render through the memo of {@see self::$renderMemo}:
     * a second render of the identical (renderer, width, content) triple
     * returns the cached bytes WITHOUT re-invoking the parse, and a change
     * in ANY key component misses and re-renders. Finding 003: the pager
     * reflowed and re-rendered the whole document on every resize tick and
     * every watch sweep, with zero memo.
     *
     * Probe result (STEP-03): sugar-markdown's {@see Renderer::cached()}
     * does exist — but it memoises RENDERER INSTANCES (parser reuse), not
     * render results, so a cached() hit still re-parses the document on
     * every call and cannot carry the content dimension cleanly. The seat
     * sanctions exactly this fallback: a host-side LRU keyed on
     * (renderer identity, width, sha256(content)) over the final rendered
     * strings, mirroring the shape of charmbracelet/markdown's
     * `Renderer::cached()` recency discipline. The renderer identity is
     * the theme dimension plus every construction flag (hyperlinks,
     * control-char policy), because those ride the instance.
     *
     * The budget seam sits INSIDE the memo: misses run
     * boundedOutput(render(...)) and the cache stores THOSE bytes, so a hit
     * re-gates nothing (a cached truncated render can never gain a second
     * announcement) and no cached render is ever keyed as if raw.
     *
     * @param int|null $width the wrap column this render uses; null means
     *                        no wrap. When it equals the base renderer's
     *                        own width the base renders directly; otherwise
     *                        a derived instance is rendered and discarded —
     *                        only the base is retained, so the key can
     *                        never name a recycled object id.
     */
    private static function memoizedRender(Renderer $renderer, ?int $width, string $raw): string
    {
        $key = spl_object_id($renderer) . ':' . ($width ?? 'off') . ':' . hash('sha256', $raw);
        if (isset(self::$renderMemo[$key])) {
            // Refresh recency: move the entry to the end of the array, the
            // same rule Renderer::cached() applies to its renderer cache.
            $entry = self::$renderMemo[$key];
            unset(self::$renderMemo[$key]);
            self::$renderMemo[$key] = $entry;

            return $entry['rendered'];
        }

        $rendered = self::boundedOutput(
            $width === $renderer->wrapWidth
                ? $renderer->render($raw)
                : $renderer->withWordWrap($width)->render($raw)
        );

        self::$renderMemo[$key] = ['rendered' => $rendered, 'renderer' => $renderer];
        if (count(self::$renderMemo) > self::RENDER_MEMO_LIMIT) {
            array_shift(self::$renderMemo);
        }

        return $rendered;
    }

    /**
     * `--width` must be a non-negative integer up to four digits. The old
     * `(int)` cast turned `--width=abc` and negatives into a silent 0
     * (= no wrap), so a typo quietly changed layout instead of refusing.
     *
     * Three states (finding 090): a positive N pins the wrap column, 0
     * pins NO wrap — and only 0 does — while an omitted --width returns
     * null so the caller can apply the terminal-derived default
     * (finding 013). The Symfony default is null precisely to keep the
     * unset case distinguishable from an explicit zero.
     */
    private static function resolveWidth(InputInterface $input, Config $config): ?int
    {
        $raw = $input->getOption('width');
        if ($raw === null) {
            $env = self::settingFromEnvironment('MDVIEW_WIDTH');
            if ($env !== null && $env !== '') {
                if (preg_match('/^\d{1,4}$/', $env) !== 1) {
                    throw new \InvalidArgumentException(Lang::t('render.config_bad_value', [
                        'key'      => 'width',
                        'expected' => Lang::t('render.expected_width_range'),
                        'path'     => 'MDVIEW_WIDTH',
                    ]));
                }
                return (int) $env;
            }
            // Config width keeps the flag's three-state contract: 0 is the
            // explicit no-wrap opt-out, a positive value pins, absence (or
            // no file) is auto.
            return $config->width;
        }
        $value = (string) $raw;
        if (preg_match('/^\d{1,4}$/', $value) !== 1) {
            throw new \InvalidArgumentException(Lang::t('render.width_invalid', ['value' => $value]));
        }
        return (int) $value;
    }

    /**
     * A setting contributed by the environment layer. `$_SERVER` first, then
     * the process environment — the same chain T::charset() walks.
     */
    private static function settingFromEnvironment(string $var): ?string
    {
        $value = $_SERVER[$var] ?? getenv($var);
        return is_string($value) ? $value : null;
    }

    /**
     * Pager mode is on when the flag says so, else when MDVIEW_PAGER does,
     * else when the config file does — default off. The flag can only
     * assert (there is no --no-pager); turning a file-configured pager OFF
     * for one run means editing nothing and piping the output... which
     * `-p` refuses without a terminal anyway.
     */
    private static function resolvePagerFlag(InputInterface $input, Config $config): bool
    {
        if ($input->getOption('pager') === true) {
            return true;
        }
        $env = self::settingFromEnvironment('MDVIEW_PAGER');
        if ($env !== null && $env !== '') {
            return match (strtolower($env)) {
                '1', 'true', 'yes'   => true,
                '0', 'false', 'no'   => false,
                default              => throw new \InvalidArgumentException(Lang::t('render.config_bad_value', [
                    'key'      => 'pager',
                    'expected' => '1/0, true/false or yes/no',
                    'path'     => 'MDVIEW_PAGER',
                ])),
            };
        }
        return $config->pager === true;
    }

    /**
     * Theme selection: --theme-config (JSON) wins over --theme/--style.
     *
     * An explicit choice means the user NAMED a theme. The --theme default
     * is null precisely so that `--theme ansi` counts as a choice: 'ansi'
     * names a real theme and must render its SGR even where the implicit
     * default would downgrade.
     */
    private static function resolveTheme(InputInterface $input, bool $onTerminal, string &$themeNote, Config $config): Theme
    {
        $configPath = (string) $input->getOption('theme-config');
        $style      = $input->getOption('style');
        $theme      = $input->getOption('theme');

        if ($configPath !== '') {
            if (is_readable($configPath) === false) {
                throw new \InvalidArgumentException(Lang::t('render.theme_config_unreadable', ['path' => $configPath]));
            }
            return self::loadThemeConfig($configPath);
        }

        $explicitTheme = $style !== null || $theme !== null;
        if ($explicitTheme === false) {
            // Layers below the flags: MDVIEW_THEME first, then the file's
            // style/theme pair (style wins inside the file exactly as it
            // wins between flags — one rule, every layer).
            $fromEnv = self::settingFromEnvironment('MDVIEW_THEME');
            if ($fromEnv !== null && $fromEnv !== '') {
                return self::themeNamed($fromEnv, $onTerminal);
            }
            if ($config->theme !== null || $config->style !== null) {
                if ($config->style !== null && $config->theme !== null
                    && strtolower(str_replace('_', '-', $config->style)) !== strtolower(str_replace('_', '-', $config->theme))) {
                    $themeNote = Lang::t('render.style_overrides_theme', ['style' => $config->style, 'theme' => $config->theme]);
                }
                return self::themeNamed((string) ($config->style ?? $config->theme), $onTerminal);
            }
            return self::implicitTheme($onTerminal);
        }

        $name = (string) ($style ?? $theme);
        if ($style !== null && $theme !== null
            && strtolower(str_replace('_', '-', $style)) !== strtolower(str_replace('_', '-', $theme))) {
            // The override is real (--style wins), but silent victory over an
            // explicit --theme is the one ambiguity this CLI used to hide; the
            // house answers every other one loudly on stderr.
            $themeNote = Lang::t('render.style_overrides_theme', ['style' => $style, 'theme' => $theme]);
        }

        return self::themeNamed($name, $onTerminal);
    }

    /** Resolve one theme NAME (any layer) — `auto` promotes the implicit ladder. */
    private static function themeNamed(string $name, bool $onTerminal): Theme
    {
        $canonical = strtolower(str_replace('_', '-', $name));
        if ($canonical === 'auto') {
            // glow parity: `auto` promotes the implicit ladder to an explicit
            // choice, so tier behavior can be pinned without omitting flags.
            return self::implicitTheme($onTerminal);
        }
        return self::pickTheme($name);
    }

    /**
     * The three-tier color ladder used when no theme name is given — and,
     * by request, behind the explicit `auto` name (finding 084).
     */
    private static function implicitTheme(bool $onTerminal): Theme
    {
        // Implicit choice, three tiers: a pipe/--no-ansi stream gets raw
        // bytes (plain); a real terminal that cannot color gets the ASCII
        // theme (bold/underline survive, hue does not — fleet convention
        // maps color-off to the ASCII tier); otherwise ansi.
        return match (true) {
            $onTerminal === false => Theme::plain(),
            self::terminalSupportsColor() => Theme::ansi(),
            default => Theme::ascii(),
        };
    }

    /**
     * Read the document for this run, naming every failure. A directory or
     * missing path used to collapse into the same one-word "no input" (and
     * a directory once rendered as an empty document with a SUCCESS code —
     * an exit-code lie); binary payloads used to vomit raw control bytes
     * onto the terminal.
     *
     * @param resource|null $pipedStream test seam: when given, this stream
     *        IS the piped input (the STDIN terminal question is skipped), so
     *        the empty/binary stdin lanes stay hermetic on any runner.
     */
    private static function readDocument(string $fileArg, mixed $pipedStream = null): string
    {
        if ($fileArg !== '') {
            // glow's second documented door: an http(s):// argument is
            // FETCHED (finding 008) and the bytes face the same document
            // gate as every local door — see HttpFetch.
            return HttpFetch::isRemote($fileArg)
                ? HttpFetch::fetch($fileArg)
                : self::readDocumentFile($fileArg);
        }

        if ($pipedStream === null && (self::stdinIsTerminal() === true || defined('STDIN') === false)) {
            throw new \InvalidArgumentException(Lang::t('render.no_input_tty'));
        }

        $stream = $pipedStream ?? STDIN;

        return DocumentGate::readStream($stream, Lang::t('render.stdin_label'));
    }

    private static function readDocumentFile(string $path): string
    {
        return DocumentGate::readFile($path);
    }

    /** Whether STDIN is an interactive terminal (no document was piped). */
    private static function stdinIsTerminal(): bool
    {
        if (self::$stdinTtyCallback !== null) {
            return (bool) (self::$stdinTtyCallback)();
        }
        return defined('STDIN') === true && TtyDetect::isAtty(STDIN) === true;
    }

    /**
     * `-p` requires an interactive surface. The Program arms the alt-screen,
     * hides the cursor and enables mouse tracking unconditionally, so a run
     * with neither a tty STDOUT nor an openable /dev/tty writes escape-sequence
     * soup into whatever stdout points at (measured: 2,320 bytes beginning
     * ^[[?1049h captured into the user's redirect target — anyone later
     * cat-ing that file gets a hijacked terminal) and starves the input pump
     * forever (observed rc=124 twice, zero stderr, no refusal). STDOUT tty
     * first: the plain interactive run. Else /dev/tty: the documented
     * `cmd | candy-mdview -p` lane, where the keyboard lives on the real
     * terminal even though stdin carries the pipe.
     *
     * @throws \InvalidArgumentException naming the replacement workflow
     */
    private static function requirePagerSurface(): void
    {
        if (self::stdoutIsTerminal() === true) {
            return;
        }

        $devTtyReachable = self::$pagerDevTtyCallback !== null
            ? (bool) (self::$pagerDevTtyCallback)()
            : self::devTtyOpenable();

        if ($devTtyReachable === true) {
            return;
        }

        throw new \InvalidArgumentException(Lang::t('render.pager_needs_tty'));
    }

    /** Whether a controlling terminal can be opened for the pager keyboard. */
    private static function devTtyOpenable(): bool
    {
        $tty = @fopen('/dev/tty', 'r+b');
        if ($tty === false) {
            return false;
        }
        fclose($tty);

        return true;
    }

    /**
     * One-line usage refusal on STDERR. Two hostile channels are closed at
     * this choke: control bytes from argv ({@see Sanitize::cellValue()}
     * flattens every remaining escape to a middle dot, so a crafted
     * `--theme=$'\e[31mB'` cannot restyle the terminal from inside the
     * error box) and formatter tags ({@see OutputFormatter::escape()}
     * backslash-neutralises `<…>` so a path containing `<info>` cannot
     * restyle or fake a block of its own).
     */
    private static function writeError(OutputInterface $output, string $message): void
    {
        $target = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $target->writeln('<error>' . OutputFormatter::escape(Sanitize::cellValue($message)) . '</error>');
    }

    /**
     * Informational line on the same STDERR channel, without the error tag
     * — sanitized like writeError, because the payload interpolates
     * user-supplied names (a crafted file name must not restyle the note
     * or inject escape sequences).
     */
    private static function writeNote(OutputInterface $output, string $message): void
    {
        $target = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $target->writeln(OutputFormatter::escape(Sanitize::cellValue($message)));
    }

    /**
     * Directory argument (finding 037, glow's second invocation form):
     * `glow docs/` renders docs/README.md. Search order README.md →
     * README.markdown → index.md → a SINGLE unambiguous *.md; the chosen
     * file is announced via $dirNotice, and every miss refuses by naming
     * what was searched. Recursive trees are NOT walked — that stays the
     * disclosed gap. A non-directory argument passes through untouched.
     */
    private static function resolveDirectoryArgument(string $arg, string &$dirNotice): string
    {
        if ($arg === '' || is_dir($arg) === false) {
            return $arg;
        }

        $root = rtrim($arg, '/\\');
        foreach (['README.md', 'README.markdown', 'index.md'] as $name) {
            $candidate = $root . '/' . $name;
            if (is_file($candidate)) {
                $dirNotice = Lang::t('render.directory_chosen', ['chosen' => $name, 'path' => $arg]);

                return $candidate;
            }
        }

        $found = glob($root . '/*.md');
        if (is_array($found) && count($found) === 1) {
            $dirNotice = Lang::t('render.directory_chosen', ['chosen' => basename($found[0]), 'path' => $arg]);

            return $found[0];
        }

        if (is_array($found) && count($found) > 1) {
            sort($found);
            throw new \InvalidArgumentException(Lang::t('render.directory_ambiguous', [
                'path'  => $arg,
                'found' => implode(', ', array_map('basename', $found)),
            ]));
        }

        throw new \InvalidArgumentException(Lang::t('render.directory_empty', ['path' => $arg]));
    }

    /**
     * Spellings this CLI has always answered, after `_` becomes `-` and the
     * name is lowercased. The shared catalog's loose matching would also take
     * `Tokyo Night`; pickTheme keeps refusing that, so the roster stays here.
     */
    private const THEME_NAMES = [
        'ansi', 'ascii', 'plain', 'no', 'dark', 'light', 'notty', 'auto-no',
        'dracula', 'tokyo-night', 'tokyonight', 'pink', 'solarized', 'monokai', 'github',
    ];

    /** CLI-only aliases, answered here rather than by sugar-markdown's catalog. */
    private const THEME_ALIASES = ['no' => 'plain', 'auto-no' => 'notty'];

    /**
     * Resolve a theme name. The lookup lives in sugar-markdown's Theme
     * (P1-12c-mdview): stock names through Theme::byName(), the bundled JSON
     * slugs through Theme::catalogByName(). The roster and the two aliases
     * remain this CLI's contract.
     */
    public static function pickTheme(string $name): Theme
    {
        $key = strtolower(str_replace('_', '-', $name));
        if (!in_array($key, self::THEME_NAMES, true)) {
            throw new \InvalidArgumentException(Lang::t('render.unknown_theme', ['name' => $name]));
        }

        // The stock names answer from their factories. Only the three bundled
        // slugs reach catalog(), which reads their JSON files: a built-in name
        // must not depend on sugar-markdown's themes/ directory being present.
        $slug = self::THEME_ALIASES[$key] ?? $key;

        return Theme::byName($slug)
            ?? Theme::catalogByName($slug)
            ?? throw new \InvalidArgumentException(Lang::t('render.unknown_theme', ['name' => $name]));
    }

    /**
     * Should this stream receive terminal decoration (SGR, OSC 8)?
     *
     * --no-ansi vetoes, --ansi asserts, CLICOLOR_FORCE/FORCE_COLOR decorate
     * even a pipe (house ladder step 5). Otherwise a plain `stream_isatty`
     * answers — deliberately NOT {@see OutputInterface::isDecorated()},
     * because Symfony folds NO_COLOR and TERM=dumb into decoration (see
     * StreamOutput::hasColorSupport), which would collapse the color
     * question into the terminal question and cost a NO_COLOR user even
     * their bold text.
     */
    private static function decoratedOutput(InputInterface $input, OutputInterface $output): bool
    {
        if ($input->hasOption('no-ansi') && $input->getOption('no-ansi') === true) {
            return false;
        }
        if ($input->hasOption('ansi') && $input->getOption('ansi') === true) {
            return true;
        }
        if (self::colorDecisionFromEnvironment() === true) {
            return true; // *FORCE means decoration regardless of stream kind.
        }
        // Symfony's isDecorated() is false under NO_COLOR/TERM=dumb on a real
        // tty; stream_isatty() keeps the terminal question separate, while a
        // decorated-but-unclaimed stream (--ansi handled upstream, wrappers)
        // still counts as decoration-capable.
        return self::stdoutIsTerminal() === true || $output->isDecorated() === true;
    }

    /** Raw stdout tty-ness, behind a test seam (the sibling of the color-probe seam). */
    private static function stdoutIsTerminal(): bool
    {
        if (self::$terminalCheckCallback !== null) {
            return (bool) (self::$terminalCheckCallback)();
        }
        return defined('STDOUT') === true && @stream_isatty(STDOUT) === true;
    }

    /**
     * The standard color environment conventions, decided BEFORE any probe.
     *
     * Returns true (force color), false (refuse color), or null (the
     * environment has no opinion — consult the terminal probe).
     *
     * NO_COLOR follows the no-color.org spec: set to ANY non-empty value —
     * including "0" — disables. Unset {@see getenv()} returns FALSE, not the
     * empty string, so the classic `!== ''` comparison reads "unset" as
     * "disable" and silently inverts the whole chain; that inversion is the
     * reason the shipped default rendered monochrome for every user.
     * CLICOLOR=0 disables (BSD convention). CLICOLOR_FORCE=1 / FORCE_COLOR=1
     * re-enable over everything, mirrors sugar-core ColorProfile::detect().
     */
    private static function colorDecisionFromEnvironment(): ?bool
    {
        foreach (['CLICOLOR_FORCE', 'FORCE_COLOR'] as $forceVar) {
            $force = getenv($forceVar);
            if ($force !== false && $force !== '' && $force !== '0') {
                return true;
            }
        }
        $noColor = getenv('NO_COLOR');
        if ($noColor !== false && $noColor !== '') {
            return false;
        }
        if (getenv('CLICOLOR') === '0') {
            return false;
        }
        return null;
    }

    /**
     * Cheap color-capability facts the terminal declares through its name
     * (092, CALIBER rule-10 env→cheap-facts→probe order): dumb stays
     * colorless, truecolor/24bit and the *-color TERM family are color
     * capable. NULL means "the environment is not answering — ask the
     * terminfo probe".
     */
    private static function colorCapableFromEnvironment(): ?bool
    {
        $term = strtolower((string) getenv('TERM'));
        if ($term === 'dumb') {
            return false;
        }
        $colorterm = strtolower((string) getenv('COLORTERM'));
        if ($colorterm === 'truecolor' || $colorterm === '24bit') {
            return true;
        }
        if ($term !== '' && str_contains($term, 'color') === true) {
            return true;
        }

        return null;
    }

    /**
     * Probe the terminal for ANSI color capability.
     *
     * Order: test seam, then the environment verdict (NO_COLOR / CLICOLOR=0 /
     * *FORCE), then cheap color-capability facts from TERM/COLORTERM (092:
     * TERM=dumb answers colorless here, truecolor/24bit and *color* TERM
     * answer colored here — a COLORTERM-answering startup never forks
     * infocmp), then the sugar-colorprofile terminfo probe as the fallback
     * for terminals the env facts do not classify. Falls back to true
     * (assume color capable) on any probe error so we never lose output to
     * a broken probe.
     */
    private static function terminalSupportsColor(): bool
    {
        try {
            if (self::$colorProbeCallback !== null) {
                return (self::$colorProbeCallback)();
            }
            $verdict = self::colorDecisionFromEnvironment();
            if ($verdict !== null) {
                return $verdict;
            }
            $capable = self::colorCapableFromEnvironment();
            if ($capable !== null) {
                return $capable;
            }
            // An EMPTY NO_COLOR is treated as unset (no-color.org: "if present
            // and not empty" takes no position), but sugar-colorprofile's probe
            // disables on ANY value including empty. So the empty value is
            // removed from the environment for the probe, then restored.
            // The putenv hide spans the whole await. The infocmp child never
            // sees it either way: it runs under the minimal environment from
            // InfocmpBinary::childEnvironment() (TERM and PATH only). The
            // ambient environment is read when the report is built and again
            // by the replay pass when the child settles, so both reads sit
            // inside this window.
            $noColor = getenv('NO_COLOR');
            if ($noColor === false || $noColor !== '') {
                $report = self::awaitTerminalReport();
                return !$report->has(Capability::NoColor);
            }
            putenv('NO_COLOR');
            try {
                $report = self::awaitTerminalReport();
                return !$report->has(Capability::NoColor);
            } finally {
                putenv('NO_COLOR=');
            }
        } catch (\Throwable) {
            return true; // Fall back to assuming color is available.
        }
    }

    /**
     * Await the terminal color report on the shared loop. The terminfo leg
     * runs as an infocmp child there, bounded by the probe's own 5 s TERM
     * and 1 s KILL ladder, so the budget only has to outlast that ladder.
     *
     * Await refuses to nest inside a running loop, so this stays on the
     * command's synchronous path; a stalled report surfaces as a
     * TimeoutException and falls back to color-capable in the caller.
     */
    private static function awaitTerminalReport(): ProbeReport
    {
        $loop = Loop::get();

        return Await::until(AsyncProbe::report($loop), self::COLOR_PROBE_BUDGET_SECONDS, $loop);
    }

    /**
     * Read a `--theme-config` JSON file under a byte cap, then decode it.
     *
     * {@see Theme::fromJson()} slurps the whole file unbounded; reading at
     * most {@see self::MAX_THEME_CONFIG_BYTES}+1 bytes here bounds memory and
     * rejects an oversized config instead of letting it through to the decoder.
     *
     * Two JSON schemas are accepted: a top-level `document` OBJECT marks a
     * glamour style file and routes through
     * {@see StyleGuide::theme()} behind the {@see GlamourDecorationGate} via the sniff below; anything
     * else keeps the historic flat per-element shape. The signatures cannot
     * collide — the flat schema has no `document` key.
     */
    private static function loadThemeConfig(string $path): Theme
    {
        // The door speaks before it reads (finding 015): is_readable()
        // passes for directories, FIFOs and devices, @filesize() returns
        // false exactly when the size is unknowable (skipping the cap), and
        // the windowed read of a FIFO with no writer blocks forever
        // (FUZZ-proved rc=124). A regular file or a named refusal — the
        // same law DocumentGate brought to the document doors.
        if (is_file($path) === false) {
            throw new \InvalidArgumentException(Lang::t('render.theme_config_unreadable', ['path' => $path]));
        }

        $raw = @file_get_contents($path, false, null, 0, self::MAX_THEME_CONFIG_BYTES + 1);
        if ($raw === false) {
            throw new \InvalidArgumentException(Lang::t('render.theme_config_unreadable', ['path' => $path]));
        }
        if (strlen($raw) > self::MAX_THEME_CONFIG_BYTES) {
            throw new \InvalidArgumentException(Lang::t('render.theme_config_too_large', [
                'path'  => $path,
                'limit' => self::MAX_THEME_CONFIG_BYTES,
            ]));
        }

        // Finding 006: the byte ceiling bounds payload size, not structure —
        // a 1.2 KB document can stack 200 nesting levels and reach the
        // decoder (FUZZ-4 measured 16.20 s on its under-cap deep shape).
        // Both accepted schemas are depth 2 by construction, so anything
        // past the cap matches neither however it is spelled: the refusal
        // reuses the same "unrecognized" answer the post-decode schema door
        // below gives, the depth scan being its cheap pre-decode form.
        if (self::themeConfigNestingDepth($raw) > self::MAX_THEME_CONFIG_DEPTH) {
            throw new \InvalidArgumentException(Lang::t('render.theme_config_unrecognized', ['path' => $path]));
        }

        $decoded = json_decode($raw, associative: true);
        if (is_array($decoded) && StyleGuide::isGlamourSchema($decoded)) {
            return StyleGuide::fromDecoded(GlamourDecorationGate::admit($decoded))->theme();
        }

        // Explicit means explicit (finding 020): an object that feeds
        // NEITHER schema — a typo'd container like {"documnet": …} — used
        // to render the fully stock theme at exit 0, silently losing the
        // whole look the user just asked for. The flat reader below already
        // refuses scalars and JSON lists; a schema-less object gets the
        // same fail-fast its neighbours practice.
        if (is_array($decoded) && array_is_list($decoded) === false && array_intersect_key($decoded, array_flip(self::themeSlotNames())) === []) {
            throw new \InvalidArgumentException(Lang::t('render.theme_config_unrecognized', ['path' => $path]));
        }

        return Theme::fromJsonString($raw);
    }

    /**
     * Maximum JSON nesting depth of the raw config bytes, counted as open
     * `{`/`[` tokens outside string literals (the matching closes decrement
     * the run). This is the same convention the {@see self::MAX_THEME_CONFIG_DEPTH}
     * docblock states: the flat schema `{"slot":{"k":"v"}}` measures 2.
     *
     * The scan is string-state-aware — braces inside a JSON string VALUE are
     * content, not structure, and a backslash escape (`\"`, `\\`) never ends
     * the string — so a shallow theme whose color names or comments carry
     * `{`/`[` reads its true depth instead of tripping the guard.
     */
    private static function themeConfigNestingDepth(string $raw): int
    {
        $depth = 0;
        $max   = 0;
        $inString = false;
        $escaped  = false;

        for ($i = 0, $n = strlen($raw); $i < $n; $i++) {
            $c = $raw[$i];
            if ($inString) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($c === '\\') {
                    $escaped = true;
                } elseif ($c === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($c === '"') {
                $inString = true;
            } elseif ($c === '{' || $c === '[') {
                $depth++;
                $max = max($max, $depth);
            } elseif ($c === '}' || $c === ']') {
                $depth--;
            }
        }

        return $max;
    }

    /**
     * Names the flat `--theme-config` schema may consume: the sugar-markdown
     * Theme constructor's own parameter roster, read by reflection so this
     * door can never drift from what the library actually accepts.
     *
     * @return list<string>
     */
    private static function themeSlotNames(): array
    {
        static $names = null;

        return $names ??= array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(Theme::class, '__construct'))->getParameters(),
        );
    }

    /**
     * Build the MdViewModel for pager mode from rendered content and terminal
     * size. A document name switches on the status header, which reserves its
     * own row inside withDocument() — the viewport is never pre-shrunk here.
     *
     * The name arrives from argv, so it is sanitized before display with the
     * same single-line cellValue policy the error channel applies to path
     * echoes: invalid UTF-8 repaired, newlines collapsed to the ↵ glyph, and
     * every remaining control byte — ESC included, killing forged SGR/OSC-8
     * envelopes — replaced by a visible dot.
     */
    private static function buildPagerModel(string $rendered, int $cols, int $rows, string $document = '', ?\Closure $reflowAt = null): MdViewModel
    {
        $model = MdViewModel::fromContent($rendered, $cols, $rows);
        if ($reflowAt !== null) {
            $model = $model->withReflow($reflowAt);
        }

        return $document === '' ? $model : $model->withDocument(Sanitize::cellValue($document));
    }

    /**
     * Arm the pager's file-watch pump. The reload closure re-renders fresh
     * Markdown with the live {@see Renderer}, so a save while paging shows
     * the updated document with identical styling. The $adaptive flag is
     * the --adaptive-watch mode flip: the fixed 0.5 s tuple pump (false,
     * the byte-stable default) or the adaptive arm consuming the bounded
     * PollingWatcher backoff from sugar-async (true, D25 consumption).
     */
    private static function armPagerWatch(MdViewModel $model, string $path, Renderer $renderer, bool $adaptive = false): MdViewModel
    {
        $reRender = static fn(string $markdown): string => self::memoizedRender($renderer, $renderer->wrapWidth, $markdown);

        return $adaptive
            ? $model->withPollingWatch($path, $reRender)
            : $model->withWatch($path, $reRender);
    }
}
