<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Util\Tty;

/**
 * Fake Kernel32 for unit testing WindowsBackend on non-Windows platforms.
 *
 * Handles are plain PHP integers (H_STDIN=10, H_STDOUT=11, H_STDERR=12),
 * avoiding all FFI pointer-handle complexity on Linux.  All other state
 * (modes, codepages, screen-buffer info) is real PHP data.
 *
 * CONIN$/CONOUT$ createFile returns stdio fd 0/1 so that
 * fopen("php://fd/0", "rb") always succeeds on Linux.
 *
 * @internal test-only
 */
final class FakeKernel32 implements \SugarCraft\Core\Util\Tty\Kernel32Interface
{
    private const H_STDIN  = 10;
    private const H_STDOUT = 11;
    private const H_STDERR = 12;

    // WAIT_TIMEOUT / WAIT_OBJECT_0 are defined as const in Kernel32Interface.
    // FakeKernel32 references them via self::, so we alias them here.
    public const WAIT_TIMEOUT  = \SugarCraft\Core\Util\Tty\Kernel32Interface::WAIT_TIMEOUT;
    public const WAIT_OBJECT_0 = \SugarCraft\Core\Util\Tty\Kernel32Interface::WAIT_OBJECT_0;

    private int|null $consoleModeStdin  = null;
    private int|null $consoleModeStdout = null;
    /** @var array<int, int> handle => mode, for the handles createFile() returns and stderr */
    private array $consoleModes = [];
    private int $consoleCpIn  = 437;
    private int $consoleCpOut = 437;

    /** Shared empty-cdef \FFI scope: primitive CData allocation without the deprecated static \FFI::new(). */
    private static ?\FFI $wideScope = null;
    /** Single snapshot (PR1/PR2 style) or null. */
    private ?array $screenBufferInfo = null;

    /**
     * Optional sequence of snapshots returned across successive calls.
     * Each call to getConsoleScreenBufferInfo() pops the next entry.
     * When exhausted, falls back to $screenBufferInfo (or null).
     *
     * @var list<?array{cols:int,rows:int}>
     */
    private array $screenBufferInfoSequence = [];

    /** @var list<array{0:int,1:int}> handle → mode */
    private array $setConsoleModeCalls = [];

    /** When true, setConsoleMode() records the attempt and reports failure (A-10 pins). */
    private bool $setConsoleModeFails = false;

    /** @var list<int> */
    private array $setConsoleCPCalls = [];

    /** @var list<int> */
    private array $setConsoleOutputCPCalls = [];

    /**
     * Configurable return for createFile (key = name, value = handle int|false).
     *
     * @var array<string, int|false>
     */
    private array $createFileHandles = [];

    /**
     * Pre-seeded console input records returned by readConsoleInput().
     * Each entry: ['type' => KEY_EVENT, ...]
     *
     * @var list<array{type:int, vk?:int, ctrl?:bool}>
     */
    private array $readConsoleInputSequence = [];

    /** Whether waitForSingleObject returns WAIT_OBJECT_0 (signalled) or WAIT_TIMEOUT. */
    private bool $waitSignalled = false;

    // ─── Test lifecycle ─────────────────────────────────────────────────────

    /**
     * Reset all mutable state (call in tearDown).
     *
     * @internal test-only
     */
    public function reset(): void
    {
        $this->consoleModeStdin           = null;
        $this->consoleModeStdout          = null;
        $this->consoleModes               = [];
        $this->consoleCpIn                = 437;
        $this->consoleCpOut               = 437;
        $this->screenBufferInfo           = null;
        $this->screenBufferInfoSequence   = [];
        $this->setConsoleModeCalls        = [];
        $this->setConsoleModeFails        = false;
        $this->setConsoleCPCalls          = [];
        $this->setConsoleOutputCPCalls    = [];
        $this->createFileHandles          = [];
        $this->readConsoleInputSequence   = [];
        $this->waitSignalled              = false;
    }

    // ─── Configurators ───────────────────────────────────────────────────────

    public function setConsoleModeStdin(int $mode): void
    {
        $this->consoleModeStdin = $mode;
    }

    public function setConsoleModeStdout(int $mode): void
    {
        $this->consoleModeStdout = $mode;
    }

    public function setConsoleModeStderr(int $mode): void
    {
        $this->consoleModes[self::H_STDERR] = $mode;
    }

    /** Make $handle (one createFile() returns) a console with this mode. */
    public function setConsoleModeOf(int $handle, int $mode): void
    {
        $this->consoleModes[$handle] = $mode;
    }

    /**
     * A-10: make setConsoleMode() record its attempts but answer false, to
     * script a console that refuses the mode write (legacy Windows / a
     * rejected handle). Off by default; WindowsBackendTest relies on that.
     */
    public function setSetConsoleModeFails(bool $fails = true): void
    {
        $this->setConsoleModeFails = $fails;
    }

    public function setConsoleCpIn(int $cp): void
    {
        $this->consoleCpIn = $cp;
    }

    public function setConsoleCpOut(int $cp): void
    {
        $this->consoleCpOut = $cp;
    }

    public function setScreenBufferInfo(?array $info): void
    {
        $this->screenBufferInfo = $info;
    }

    /**
     * Set a sequence of screen-buffer snapshots returned on successive
     * calls to getConsoleScreenBufferInfo().  First call returns index 0,
     * second call returns index 1, and so on.  After the sequence is
     * exhausted the value falls through to $screenBufferInfo.
     *
     * @param list<?array{cols:int,rows:int}> $sequence
     */
    public function setScreenBufferInfoSequence(array $sequence): void
    {
        $this->screenBufferInfoSequence = $sequence;
    }

    /** @internal for assertions */
    public function getSequenceConsumed(): int
    {
        return \count($this->screenBufferInfoSequence);
    }

    // ─── openTty / CONIN$ support ──────────────────────────────────────────

    /**
     * Configure what createFile() returns for a given device name.
     *
     * @param string        $name  e.g. 'CONIN$'
     * @param int|false     $h     handle value to return, or false to simulate failure
     */
    public function setCreateFileHandle(string $name, int|false $h): void
    {
        $this->createFileHandles[$name] = $h;
    }

    /**
     * Set a sequence of console input records returned by readConsoleInput().
     *
     * Each array entry: ['type' => KEY_EVENT (0x0001), 'vk' => 0x43, 'ctrl' => true]
     * vk=0x43 is 'C', ctrl=true means Ctrl was held (Ctrl+C).
     *
     * @param list<array{type:int, vk?:int, ctrl?:bool}> $records
     */
    public function setReadConsoleInputSequence(array $records): void
    {
        $this->readConsoleInputSequence = $records;
    }

    /**
     * Configure whether waitForSingleObject returns signalled or timeout.
     */
    public function setWaitSignalled(bool $signalled): void
    {
        $this->waitSignalled = $signalled;
    }

    // ─── Queryors (for assertions) ───────────────────────────────────────────

    /** @return list<array{0:int,1:int}> */
    public function getSetConsoleModeCalls(): array
    {
        return $this->setConsoleModeCalls;
    }

    /** @return list<int> */
    public function getSetConsoleCPCalls(): array
    {
        return $this->setConsoleCPCalls;
    }

    /** @return list<int> */
    public function getSetConsoleOutputCPCalls(): array
    {
        return $this->setConsoleOutputCPCalls;
    }

    // ─── Kernel32Interface ───────────────────────────────────────────────────

    public static function self(): \SugarCraft\Core\Util\Tty\Kernel32Interface
    {
        return new self();
    }

    public function ffi(): \FFI
    {
        throw new \LogicException('Not implemented in test double');
    }

    public function getStdHandle(int $nStdHandle): int
    {
        return match ($nStdHandle) {
            self::STD_INPUT_HANDLE  => self::H_STDIN,
            self::STD_OUTPUT_HANDLE => self::H_STDOUT,
            self::STD_ERROR_HANDLE  => self::H_STDERR,
            default => throw new \InvalidArgumentException("Unknown handle: $nStdHandle"),
        };
    }

    public function stdIn(): int
    {
        return self::H_STDIN;
    }

    public function stdOut(): int
    {
        return self::H_STDOUT;
    }

    public function stdErr(): int
    {
        return self::H_STDERR;
    }

    public function getConsoleMode(int $h): int|false
    {
        if ($h === self::H_STDIN && $this->consoleModeStdin !== null) {
            return $this->consoleModeStdin;
        }
        if ($h === self::H_STDOUT && $this->consoleModeStdout !== null) {
            return $this->consoleModeStdout;
        }
        return $this->consoleModes[$h] ?? false;
    }

    public function setConsoleMode(int $h, int $mode): bool
    {
        $this->setConsoleModeCalls[] = [$h, $mode];
        return !$this->setConsoleModeFails;
    }

    public function setConsoleCP(int $cp): bool
    {
        $this->setConsoleCPCalls[] = $cp;
        return true;
    }

    public function setConsoleOutputCP(int $cp): bool
    {
        $this->setConsoleOutputCPCalls[] = $cp;
        return true;
    }

    public function getConsoleCP(): int
    {
        return $this->consoleCpIn;
    }

    public function getConsoleOutputCP(): int
    {
        return $this->consoleCpOut;
    }

    /** @var list<int> handles getConsoleScreenBufferInfo() was asked about */
    public array $screenBufferInfoHandles = [];

    public function getConsoleScreenBufferInfo(int $_h): ?array
    {
        $this->screenBufferInfoHandles[] = $_h;
        if ($this->screenBufferInfoSequence !== []) {
            return array_shift($this->screenBufferInfoSequence);
        }
        return $this->screenBufferInfo;
    }

    /** @var array<string, int> device name => access rights it was last opened with */
    public array $createFileAccess = [];

    public function createFile(
        string $name,
        int $_dwDesiredAccess,
        int $_dwShareMode,
        int $_dwCreationDisposition = self::OPEN_EXISTING,
    ): int|false {
        $this->createFileAccess[$name] = $_dwDesiredAccess;
        // Explicit override from test config (handles false for failure).
        if (\array_key_exists($name, $this->createFileHandles)) {
            return $this->createFileHandles[$name];
        }

        // Default: use stdio file descriptors directly.
        // fd 0 (stdin) works for CONIN$ — fopen('php://fd/0','rb') is always valid.
        // fd 1 (stdout) works for CONOUT$ — fopen('php://fd/1','wb') is always valid.
        return match ($name) {
            'CONIN$'  => 0,
            'CONOUT$' => 1,
            default   => self::H_STDIN,
        };
    }

    public function closeHandle(int $_h): bool
    {
        return true;
    }

    public function getLastError(): int
    {
        return 0;
    }

    public function setConsoleCtrlHandler(\Closure $_handler, bool $add = true): bool
    {
        return true;
    }

    /** @var array<int, ?bool> pid → seeded processAlive() answer */
    public array $processes = [];

    public function processAlive(int $pid): ?bool
    {
        return \array_key_exists($pid, $this->processes) ? $this->processes[$pid] : false;
    }

    public function waitForSingleObject(int $_h, int $_timeoutMs): int
    {
        return $this->waitSignalled
            ? self::WAIT_OBJECT_0
            : self::WAIT_TIMEOUT;
    }

    public function peekConsoleInput(int $_h, array &$records, int $recordSize = 1): int|false
    {
        if ($this->readConsoleInputSequence === []) {
            $records = [];
            return 0;
        }

        $take = \min($recordSize, \count($this->readConsoleInputSequence));
        // Same shape normalisation readConsoleInput() gives — peeked records
        // carry the dataIndex the real binding stamps (sc-02 contract).
        $records = \array_map(
            fn (array $r): array => $r + ['dataIndex' => 0],
            \array_slice($this->readConsoleInputSequence, 0, $take),
        );

        return \count($records);
    }

    /**
     * Read and consume console input records.
     *
     * Returns the pre-seeded sequence (from {@see setReadConsoleInputSequence})
     * if set.  Each call pops up to $recordSize entries.
     *
     * @return list<array{type:int, dataIndex:int, keyDown?:bool, repeat?:int, vk?:int, scan?:int, char?:int, ctrl?:int}>|false
     */
    public function readConsoleInput(int $_h, int $recordSize = 1): array|false
    {
        if ($this->readConsoleInputSequence === []) {
            return [];
        }

        $take = \min($recordSize, \count($this->readConsoleInputSequence));
        $records = \array_splice($this->readConsoleInputSequence, 0, $take);

        // Normalise to the shape the real binding returns: seeded key fields
        // (keyDown/char/repeat/...) pass through, dataIndex defaults to 0.
        return \array_map(
            fn (array $r): array => $r + ['dataIndex' => 0],
            $records,
        );
    }

    public function toWideString(string $str): \FFI\CData
    {
        // The surrogate math mirrors Kernel32::toWideString EXACTLY (the
        // sc-42/finding-066 leg): UTF-16LE through mbstring, one unit per
        // UTF-16 code unit, so a character beyond U+FFFF becomes its
        // surrogate PAIR. The previous per-codepoint mb_ord() store here
        // replicated the OLD live defect — a double that truncates the way
        // production no longer does hides the shape instead of pinning it,
        // which matters because the Windows-gated live pin skips on Linux
        // runners and this fake is the only surrogate-arm witness there.
        // (Instance \FFI scope, not the deprecated static \FFI::new().)
        $bytes = (string) \mb_convert_encoding($str, 'UTF-16LE', 'UTF-8');
        $units = \intdiv(\strlen($bytes), 2);
        $w     = (self::$wideScope ??= \FFI::cdef(''))->new("unsigned short[" . ($units + 1) . "]");

        if ($units > 0) {
            \FFI::memcpy($w, $bytes, $units * 2);
        }
        $w[$units] = 0;

        return $w;
    }
}
