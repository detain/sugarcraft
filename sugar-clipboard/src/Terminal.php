<?php

declare(strict_types=1);

namespace SugarCraft\Clipboard;

/**
 * Terminal capability detection for OSC 52.
 *
 * The gate answers one question: is an OSC 52 write credible on its own?
 * Detection is evidence-based and ordered by reliability — the environment
 * variables a real terminal actually sets, not a version sniff:
 *
 *  - no tty on STDOUT            -> Refused (the bytes would print as garbage)
 *  - Apple_Terminal, TERM=dumb   -> Refused (OSC 52 unimplemented)
 *  - inside tmux / GNU screen    -> Conditional (both swallow app OSC 52
 *    unless configured to pass it through: tmux's set-clipboard, screen's
 *    termcap 'Co'). The native tmux load-buffer chain is the credible route.
 *  - iTerm.app / WezTerm / kitty / alacritty / foot / Windows Terminal
 *    (and their TERM spellings)  -> Accepted
 *  - VS Code integrated terminal -> Conditional (its shellIntegration env
 *    rides along, but OSC 52 handling varies with the terminal backend)
 *  - xterm family / bare xterm   -> Conditional (allowWindowOps is off by
 *    default on stock xterm, so a write may be silently dropped)
 *  - anything else               -> Unknown (never guess Accepted)
 *
 * An explicit override wins over all evidence; tests (and unusual hosts)
 * use it to pin the policy without inventing environment.
 */
final class Terminal
{
    /** Terminals that implement OSC 52 and advertise themselves via TERM_PROGRAM. */
    private const ACCEPTED_TERM_PROGRAMS = ['iTerm.app', 'WezTerm', 'kitty', 'ghostty'];

    /** TERM values that themselves are the evidence. */
    private const ACCEPTED_TERMS = ['xterm-kitty', 'alacritty', 'foot', 'foot-direct', 'wezterm', 'contour', 'xterm-ghostty', 'wxterm'];

    /** TERM_PROGRAM values that usually ride with working OSC 52 but vary. */
    private const CONDITIONAL_TERM_PROGRAMS = ['vscode'];

    /** The environment keys detection reads; ::new() snapshots these live. */
    private const ENVIRONMENT_KEYS = ['TMUX', 'TERM_PROGRAM', 'STY', 'WT_SESSION', 'TERM'];

    /** @var array<string, string> */
    private array $environment;

    private function __construct(array $environment, private readonly ?Support $override, private readonly ?bool $stdoutIsTty)
    {
        $this->environment = $environment;
    }

    /**
     * @param array<string, string>|null $environment explicit map, or null to snapshot the live process
     */
    public static function new(?array $environment = null, ?Support $override = null, ?bool $stdoutIsTty = null): self
    {
        return new self($environment ?? self::snapshotEnvironment(), $override, $stdoutIsTty);
    }

    /** @return array<string, string> */
    public static function snapshotEnvironment(): array
    {
        $snapshot = [];
        foreach (self::ENVIRONMENT_KEYS as $key) {
            $snapshot[$key] = (getenv($key) === false) ? '' : (string) getenv($key);
        }

        return $snapshot;
    }

    /** @return array<string, string> */
    public function environment(): array
    {
        return $this->environment;
    }

    public function override(): ?Support
    {
        return $this->override;
    }

    public function stdoutIsTty(): ?bool
    {
        return $this->stdoutIsTty;
    }

    public function withEnvironment(?array $environment): self
    {
        return new self($environment ?? self::snapshotEnvironment(), $this->override, $this->stdoutIsTty);
    }

    public function withOsc52Support(?Support $override): self
    {
        return new self($this->environment, $override, $this->stdoutIsTty);
    }

    public function withStdoutIsTty(?bool $isTty): self
    {
        return new self($this->environment, $this->override, $isTty);
    }

    public function detect(): Support
    {
        return $this->classify()[0];
    }

    /** One-line human explanation of the detection, for diagnostics and the Outcome record. */
    public function reason(): string
    {
        return $this->classify()[1];
    }

    /**
     * @return array{0: Support, 1: string}
     */
    private function classify(): array
    {
        if ($this->override !== null) {
            return [$this->override, 'explicit override'];
        }

        $value = fn (string $key): string => (string) ($this->environment[$key] ?? '');

        if (($this->stdoutIsTty ?? stream_isatty(STDOUT)) !== true) {
            return [Support::Refused, 'stdout is not a terminal; OSC 52 bytes would print as garbage'];
        }

        $term = $value('TERM');
        $termProgram = $value('TERM_PROGRAM');

        if ($term === 'dumb') {
            return [Support::Refused, 'TERM=dumb declares a terminal with no escape handling'];
        }
        if ($termProgram === 'Apple_Terminal') {
            return [Support::Refused, 'Apple Terminal does not implement OSC 52'];
        }

        if ($value('TMUX') !== '' || $termProgram === 'tmux') {
            return [Support::Conditional, 'inside tmux, which drops app OSC 52 unless set-clipboard is enabled; the tmux load-buffer chain is the credible route'];
        }
        if ($value('STY') !== '') {
            return [Support::Conditional, 'inside GNU screen, whose OSC 52 passthrough depends on the termcap Co entry'];
        }

        if (in_array($termProgram, self::ACCEPTED_TERM_PROGRAMS, true)) {
            return [Support::Accepted, 'TERM_PROGRAM=' . $termProgram . ' implements OSC 52'];
        }
        if ($value('WT_SESSION') !== '') {
            return [Support::Accepted, 'Windows Terminal implements OSC 52'];
        }
        if (in_array($term, self::ACCEPTED_TERMS, true)) {
            return [Support::Accepted, 'TERM=' . $term . ' names a terminal that implements OSC 52'];
        }

        if (in_array($termProgram, self::CONDITIONAL_TERM_PROGRAMS, true)) {
            return [Support::Conditional, 'TERM_PROGRAM=' . $termProgram . ' varies with its terminal backend'];
        }
        if (str_starts_with($term, 'xterm')) {
            return [Support::Conditional, 'stock xterm family; allowWindowOps (off by default) gates OSC 52 writes'];
        }

        return [Support::Unknown, 'no environment evidence for OSC 52 on this terminal'];
    }
}
