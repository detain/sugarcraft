<?php

declare(strict_types=1);

namespace SugarCraft\Git;

use SugarCraft\Async\ChildRun;
use SugarCraft\Core\Util\Executable\Locator;

/**
 * The OS seam under {@see Process}: every place the subprocess runner differs
 * between POSIX and Windows is answered here, and nowhere else.
 *
 * WHY A SEAM. Three POSIX assumptions were hard-coded in Process: the
 * `/dev/null` stdin spec, `stream_select` over child pipes, and
 * `proc_terminate(15)`. On Windows the null device is `NUL`, `stream_select`
 * cannot poll a `proc_open` pipe (it reports ready then blocks in fread), and
 * there is no SIGTERM — `taskkill /T` is the only tree-aware stop. Because the
 * values are injected, both ladders run in the Linux test suite
 * (`Platform::windows()->withNullDevice(Platform::new()->nullDevice())`) and the Windows CI leg
 * (`WINDOWS_LIBS` in scripts/affected-libs.php) verifies the real thing.
 *
 * Immutable: every `with*()` returns a new instance.
 */
final class Platform
{
    /** @var \Closure(int): void */
    private \Closure $killTree;

    /**
     * @param \Closure(int): void|null $killTree Force-stops the child process tree rooted at a pid; default `taskkill /F /T`.
     */
    private function __construct(
        public readonly bool $windows,
        public readonly string $nullDevice,
        ?\Closure $killTree = null,
    ) {
        $this->killTree = $killTree ?? static function (int $pid): void {
            if ($pid <= 0) {
                return;
            }
            // Git-for-Windows bash first: its fork emulation leaves backgrounded
            // children with no living Windows parent, so taskkill's tree walk
            // cannot reach them; the MSYS process-group kill does (it runs the
            // taskkill walk itself first). The pid may be Git's native
            // bin\bash.exe launcher, so the script also looks one Windows level
            // down for the MSYS bash it started. A pid with no MSYS process at
            // or under it falls through to the plain walk below.
            $bash = self::msysBash();
            if ($bash !== '' && self::runBounded(
                [$bash, '-c', self::MSYS_GROUP_KILL_SCRIPT, 'msys-group-kill', (string) $pid],
                self::msysStepBoundSeconds(),
            )) {
                return;
            }
            self::runBounded(['taskkill', '/F', '/T', '/PID', (string) $pid]);
        };
    }

    /**
     * Run under Git-for-Windows bash with $1 = the Windows pid. Finds the MSYS
     * process carrying that winpid and records its process group BEFORE
     * anything dies, because the /proc entry goes with the process. It then
     * runs taskkill's tree walk (natives still linked to a living parent) and
     * SIGKILLs the MSYS group (members whose Windows parent is a dead fork
     * stub). Exit 0 means the group was found and signalled; exit 1 means
     * neither the pid nor any Windows child of it is an MSYS process.
     *
     * The child step exists because the pid is often not the MSYS bash. The
     * bash.exe a plain Windows PATH finds is Git for Windows' `bin\bash.exe`,
     * a native launcher that starts `usr\bin\bash.exe` as its child and
     * waits; the launcher has no /proc winpid entry, so a pid-only lookup
     * exited 1, the plain `taskkill /T /F` walk answered 0, and the
     * backgrounded children survived. MSYS /proc carries no Windows parent
     * pid, so the launcher's children are asked of Windows (a PowerShell CIM
     * query) once. Ported from candy-code's `WindowsTaskKill` (CIF-9), sync
     * only.
     *
     * The query is a cold powershell.exe and WMI start, so it runs only when
     * the pid is a native `bash.exe`: MSYS `ps -W` lists every Windows process
     * with its image path, matched in the WINPID column (the fourth number,
     * after an optional status letter); a pid listed under any other image,
     * or not listed at all (already gone), exits 1 without starting
     * powershell.exe. A line whose image carries argv after it is first cut
     * at its first `.exe `, so a bash.exe launcher matches with or without
     * argv. The gate fails toward the kill: a missing or different `ps -W`
     * header, or no `ps -W` output at all, runs the query for every pid. The
     * query also runs under `timeout -s KILL` at
     * {@see KILLER_QUERY_BOUND_SECONDS}, because PHP's bound reaches only
     * this bash on Windows, never its powershell.exe grandchild.
     *
     * UNVERIFIED on Windows: no `ps -W` output from a Git for Windows host is
     * recorded in this repo, so the column layout and the image spelling are
     * assumptions taken from Cygwin's ps (a `PID PPID PGID WINPID ...`
     * header, the image path last).
     */
    private const MSYS_GROUP_KILL_SCRIPT = 'w=$1; g=; '
        . 'lookup() { for d in /proc/[0-9]*; do '
        . 'read -r x < "$d/winpid" 2>/dev/null || continue; '
        . '[ "$x" = "$1" ] || continue; '
        . 'read -r g < "$d/pgid" 2>/dev/null; return; done; }; '
        . 'lookup "$w"; '
        . 'if [ -z "$g" ]; then n=; h=; '
        . 'while IFS= read -r l; do l=${l%$\'\r\'}; '
        . 'read -r -a f <<< "$l"; '
        . 'if [ "${f[0]}" = PID ]; then [ "${f[3]}" = WINPID ] && h=1; continue; fi; '
        . 'case ${f[0]} in *[!0-9]*) f=("${f[@]:1}");; esac; '
        . '[ "${f[3]}" = "$w" ] || continue; '
        . 'i=${l,,}; [[ $i == *\'.exe \'* ]] && i=${i%%.exe *}.exe; '
        . 'case $i in *\'\\bash.exe\'|*\'\\bash\'|*/bash.exe|*/bash|*\' bash.exe\'|*\' bash\') n=1;; esac; break; '
        . 'done <<< "$(ps -W 2>/dev/null)"; '
        . '[ -n "$h" ] || n=1; '
        . 'if [ -n "$n" ]; then '
        . 'for c in $(MSYS_NO_PATHCONV=1 timeout -s KILL ' . self::KILLER_QUERY_BOUND_SECONDS . ' '
        . 'powershell.exe -NoLogo -NoProfile -NonInteractive -Command '
        . '"Get-CimInstance Win32_Process -Filter \'ParentProcessId=$w\' | ForEach-Object ProcessId" '
        . '</dev/null 2>/dev/null); do '
        . 'lookup "${c%$\'\r\'}"; [ -n "$g" ] && break; done; fi; fi; '
        . '[ -n "$g" ] || exit 1; '
        . 'MSYS_NO_PATHCONV=1 taskkill /T /F /PID "$w" >/dev/null 2>&1; '
        . 'kill -9 -- "-$g" 2>/dev/null; '
        . 'exit 0';

    /** How long a killer child may run before it is itself stopped. */
    private const KILLER_BOUND_SECONDS = 10.0;

    /**
     * Bound on the MSYS script's PowerShell child query, enforced inside the
     * script by MSYS timeout(1). A cold powershell.exe and WMI start can run
     * past a few seconds on a loaded host, and a query killed by this bound
     * prints nothing, so the step exits 1 and the plain walk leaves the
     * backgrounded children alive; the bound is generous because it costs
     * time only when the query is that slow, and only for a native bash.exe
     * pid.
     */
    private const KILLER_QUERY_BOUND_SECONDS = 15;

    /**
     * The bound on the MSYS group-kill bash: the query bound plus one
     * {@see KILLER_BOUND_SECONDS} before it (bash startup, `ps -W`) and one
     * after it (the taskkill walk, the group kill), so a query that answers
     * late or runs to its timeout still leaves the script time to kill
     * instead of being stopped and falling back to the plain walk.
     */
    private static function msysStepBoundSeconds(): float
    {
        return 2 * self::KILLER_BOUND_SECONDS + self::KILLER_QUERY_BOUND_SECONDS;
    }

    /**
     * A Git/MSYS bash.exe — never System32's WSL launcher — or '' when the host
     * has none: PATH first, then the stock installer location.
     */
    private static function msysBash(): string
    {
        $found = self::windows()->findExecutable('bash');
        if ($found !== null && !str_contains(strtolower($found), '\\system32\\')) {
            return $found;
        }
        $programFiles = getenv('ProgramFiles');
        if ($programFiles === false || $programFiles === '') {
            return '';
        }
        $candidate = rtrim($programFiles, '\\/') . '\\Git\\bin\\bash.exe';

        return is_file($candidate) ? $candidate : '';
    }

    /**
     * Spawn $argv (a list, no shell), discard its output under a bound with
     * pipes + polling (never a blocking read), and report exit status 0.
     *
     * @param non-empty-list<string> $argv
     * @param float                  $bound seconds the child may live before it is stopped
     */
    private static function runBounded(array $argv, float $bound = self::KILLER_BOUND_SECONDS): bool
    {
        // Unified onto sugar-async ChildRun (P4-6a, 2026-12-11): the kill
        // steps are the only consumer, and the legacy shape they need is
        // exactly 'exit 0 within a bound, output discarded, never a blocking
        // read, false on spawn failure'. The library ladder owns the term
        // budget now; withMaxBytes(0) reproduces 'discard its output' and a
        // null stdin payload gives the child immediate EOF on a closed pipe,
        // same as the old manual fclose.
        try {
            return ChildRun::new($argv)
                ->withTimeout($bound)
                ->withMaxBytes(0)
                ->withStdin(null)
                ->run()
                ->succeeded();
        } catch (\RuntimeException) {
            return false;
        }
    }

    /** The host platform. */
    public static function new(): self
    {
        return PHP_OS_FAMILY === 'Windows' ? self::windows() : self::posix();
    }

    public static function posix(): self
    {
        return new self(false, '/dev/null');
    }

    public static function windows(): self
    {
        return new self(true, 'NUL');
    }

    public function isWindows(): bool
    {
        return $this->windows;
    }

    /** Path whose read end is an immediate EOF (the child's stdin when no payload is given). */
    public function nullDevice(): string
    {
        return $this->nullDevice;
    }

    public function withNullDevice(string $path): self
    {
        return new self($this->windows, $path, $this->killTree);
    }

    /** @param \Closure(int): void $killTree */
    public function withKillTree(\Closure $killTree): self
    {
        return new self($this->windows, $this->nullDevice, $killTree);
    }

    /**
     * Resolves a program on PATH the way the OS would (PATHEXT suffixes on
     * Windows), or null. Lets the CLI tell "git is not installed" apart from
     * "git is installed but could not be launched".
     */
    public function findExecutable(string $name, ?string $path = null): ?string
    {
        $path ??= (string) getenv($this->windows ? 'Path' : 'PATH');
        if ($path === '' && $this->windows) {
            $path = (string) getenv('PATH');
        }
        if ($path === '') {
            return null;
        }

        // Unified onto the shared Locator law (P4-6a, 2026-12-11): the POSIX
        // answer now defers to the one tree-wide resolution authority rather
        // than a sixth copy of the same walk - ':' split, empty element
        // skipped, rtrim + separator join, exact name only, the mode-bit law.
        // The Windows branch stays app-local on purpose: the simulation pins
        // (and the real hosts this seam exists for) need the fixed
        // .exe/.cmd/.bat/.com append order and the backslash join answered
        // independent of the host, while Locator derives separator and
        // extensions from the host it runs on.
        if (!$this->windows && DIRECTORY_SEPARATOR !== '\\') {
            return Locator::search($name, $path);
        }

        $suffixes = $this->windows ? ['.exe', '.cmd', '.bat', '.com'] : [''];
        foreach (explode($this->windows ? ';' : ':', $path) as $dir) {
            if ($dir === '') {
                continue;
            }
            foreach ($suffixes as $suffix) {
                $candidate = rtrim($dir, '/\\') . ($this->windows ? '\\' : '/') . $name . $suffix;
                if (is_file($candidate) && ($this->windows || is_executable($candidate))) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Rewrite a bare argv[0] to its OS-resolved path, the way cmd.exe would.
     * CreateProcess appends only `.exe` to a bare program name, so a git that
     * ships as git.cmd - a shim, or a PATH wrapper - dies with error 2 at spawn
     * time on the very hosts where it IS installed. Resolving through
     * findExecutable walks the same PATHEXT family. Best-effort by contract:
     * tokens that already spell a path, and names nothing resolves, are handed
     * back untouched so spawnFailure's reason stays honest.
     *
     * Two more seams the door probe measured on the Windows runner
     * (ci-wave-4, error 267): CreateProcess rejects ANY program path carrying
     * a '/' - and a PATH entry built from sys_get_temp_dir() concatenation
     * spells exactly that - so the resolved program is folded to all-backslash;
     * and a .cmd/.bat is not a PE image, which CreateProcess answers with
     * ERROR_BAD_EXE_FORMAT, so batch shims are handed to cmd.exe itself
     * (/d skips AutoRun, /c runs-and-exits, the batch's exit code propagates).
     *
     * @param list<string>  $argv
     * @param string|null   $path  search path override (test seam; null reads the live env)
     *
     * @return list<string>
     */
    public function resolveSpawnProgram(array $argv, ?string $path = null): array
    {
        if (!$this->windows || $argv === []) {
            return $argv;
        }
        $program = $argv[0];
        if ($program === '' || str_contains($program, '/') || str_contains($program, '\\')) {
            return $argv;
        }
        $resolved = $this->findExecutable($program, $path);
        if ($resolved === null) {
            return $argv;
        }
        $resolved = str_replace('/', '\\', $resolved);
        if (preg_match('/\.(?:cmd|bat)$/i', $resolved) === 1) {
            return ['cmd.exe', '/d', '/c', $resolved, ...array_slice($argv, 1)];
        }
        $argv[0] = $resolved;

        return $argv;
    }

    /** Force-stop the process tree rooted at $pid (Windows ladder only). */
    public function killTree(int $pid): void
    {
        ($this->killTree)($pid);
    }
}
