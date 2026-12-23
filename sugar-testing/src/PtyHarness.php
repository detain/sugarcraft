<?php

declare(strict_types=1);

namespace SugarCraft\Testing;

use SugarCraft\Pty\Contract\Child;
use SugarCraft\Pty\Contract\MasterPty;
use SugarCraft\Pty\Posix\PosixPtySystem;

/**
 * Live-PTY test harness: a real binary on a real pty, driven without
 * script(1) or sleeps.
 *
 * The one house copy (sp-S15, consolidating the ~200-line per-app copies
 * that had drifted apart in candy-top/tests/Support/PtyRun.php and
 * candy-files/tests/Support/PtyRun.php). Consumers keep only their own
 * argv/base-env assembly and delegate everything else here.
 *
 * Every wait is condition-based and bounded: {@see readUntil()} loops on
 * the pty until a needle shows up or its deadline passes, {@see reap()}
 * polls the child's exit under a hard deadline and SIGKILLs an overrun,
 * so a regression fails the test instead of hanging the runner.
 *
 * The reconciled signal truth the consolidation settles: signals go
 * through sugar-pty's {@see Child::kill()} — a Libc FFI path with a
 * post-reap pid-reuse guard — never a bare posix_kill(), so ext-posix is
 * not a hard requirement and the capability gate asks only for what the
 * harness actually uses (ext-ffi, ext-pcntl).
 *
 * {@see unavailable()} is the honest gate: a host that cannot do pty
 * tests skips with a NAMED reason, never a silent green.
 */
final class PtyHarness
{
    private string $output = '';

    private function __construct(private readonly MasterPty $pty, private readonly Child $child)
    {
    }

    /** null when this host cannot do pty tests (no FFI / pcntl / ptmx / the pty refuses to open). */
    public static function unavailable(): ?string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            return 'POSIX ptys only';
        }
        if (!class_exists(PosixPtySystem::class)) {
            return 'sugar-pty is not installed (php scripts/refresh-deps.php --mode=linked)';
        }
        if (!extension_loaded('ffi') || !extension_loaded('pcntl')) {
            return 'needs ext-ffi and ext-pcntl';
        }
        if (!file_exists('/dev/ptmx')) {
            return '/dev/ptmx is missing';
        }
        try {
            (new PosixPtySystem())->open()->master()->close();
        } catch (\Throwable $e) {
            return 'pty cannot open: ' . $e->getMessage();
        }

        return null;
    }

    /**
     * Start a command on a real pty.
     *
     * Callers own the argv; the base environment is a minimal UTF-8 set
     * that $env may override.
     *
     * @param list<string>          $argv full command line (PHP_BINARY + binary + args)
     * @param array<string, string> $env  overrides on the minimal UTF-8 base environment
     */
    public static function start(array $argv, array $env = [], int $cols = 120, int $rows = 40): self
    {
        $base = [
            'PATH' => (string) getenv('PATH'),
            'HOME' => sys_get_temp_dir(),
            'TERM' => 'xterm-256color',
            'COLORTERM' => 'truecolor',
            'LANG' => 'C.UTF-8',
            'LC_ALL' => 'C.UTF-8',
        ];
        $pair = (new PosixPtySystem())->open($cols, $rows);
        $child = $pair->slave()->spawn(
            $argv,
            [...$base, ...$env],
            $cols,
            $rows,
            controllingTerminal: true,
        );

        return new self($pair->master(), $child);
    }

    public function pid(): int
    {
        return $this->child->pid();
    }

    public function output(): string
    {
        return $this->output;
    }

    /** Read until $needle appears in the accumulated output; false on the deadline or EOF. */
    public function readUntil(string $needle, float $seconds = 15.0): bool
    {
        $until = microtime(true) + $seconds;
        while (!str_contains($this->output, $needle)) {
            if (microtime(true) >= $until || $this->child->exited()) {
                $this->drain();

                return str_contains($this->output, $needle);
            }
            $this->drain();
        }

        return true;
    }

    /** Read until $needle has appeared at least $times times. */
    public function readUntilCount(string $needle, int $times, float $seconds = 15.0): bool
    {
        $until = microtime(true) + $seconds;
        while (substr_count($this->output, $needle) < $times) {
            if ($this->child->exited()) {
                $this->drainUntilQuiet();

                return substr_count($this->output, $needle) >= $times;
            }
            if (microtime(true) >= $until) {
                $this->drain();

                return substr_count($this->output, $needle) >= $times;
            }
            $this->drain();
        }

        return true;
    }

    /**
     * Live/exit snapshot for failure messages: a bare 'false is true' cannot
     * tell a crashed child from a stalled loop (wave-4 F11, macOS CI).
     */
    public function liveState(): string
    {
        $pid = $this->child->pid();
        if (!$this->child->exited()) {
            return "child {$pid} still running";
        }
        $code = $this->child->exitCode();
        if ($code === null) {
            return "child {$pid} exited, code unavailable (reaped elsewhere)";
        }

        return $code > 128
            ? "child {$pid} exited code {$code} (signal " . ($code - 128) . ' under the 128+sig convention)'
            : "child {$pid} exited code {$code}";
    }

    public function write(string $bytes): void
    {
        $this->pty->write($bytes);
    }

    /** Signal through the contract's kill: Libc-backed, with the post-reap pid-reuse guard. */
    public function signal(int $signal): void
    {
        $this->child->kill($signal);
    }

    /** Wait for the child to exit; null (after SIGKILL) when it outlives the deadline. */
    public function reap(float $seconds = 10.0): ?int
    {
        $until = microtime(true) + $seconds;
        while (!$this->child->exited()) {
            if (microtime(true) >= $until) {
                $this->child->kill(Child::SIGKILL);
                $this->child->wait();
                $this->drain();
                $this->pty->close();

                return null;
            }
            $this->drain();
        }
        $this->drain();
        $code = $this->child->exitCode();
        $this->pty->close();

        return $code;
    }

    /**
     * Flush what is still in flight after the child is gone: a dead child
     * cannot write further, so the first empty read ends the stream. Without
     * this, output written just before the exit sits unseen in the pty buffer
     * and a late frame reads like a stall (wave-4 F11).
     */
    public function drainUntilQuiet(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $length = strlen($this->output);
            $this->drain();
            if (strlen($this->output) === $length) {
                return;
            }
        }
    }

    private function drain(): void
    {
        $chunk = $this->pty->read(65536, 0.05);
        if (is_string($chunk)) {
            $this->output .= $chunk;
        }
    }
}
