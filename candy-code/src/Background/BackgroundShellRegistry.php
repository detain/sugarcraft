<?php

declare(strict_types=1);

namespace SugarCraft\Code\Background;

use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Code\Support\PosixShellQuote;
use SugarCraft\Code\Support\PrivateDir;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\WindowsShell;

/**
 * The launch's table of background shells — the state behind Bash's
 * `run_in_background`, `ShellOutput` and `ShellStop` (SHL-1).
 *
 * WHY A TABLE AT ALL: `Bash`'s synchronous path reaps its child inside the
 * call, so the model has no way to keep a process running between turns and
 * the human's `!cmd` channel is not its own. A background shell therefore
 * has to be owned by SOMETHING that outlives one tool call and is visible to
 * every later one. That owner is this registry — one per launch and root,
 * exactly like the {@see \SugarCraft\Code\Tools\ReadLedger} it is modelled
 * on, handed to Bash/ShellOutput/ShellStop through the one
 * {@see \SugarCraft\Code\Tools\Catalog\ToolBuildContext} the tools are built
 * from, so the three tools cannot disagree about which shells exist.
 *
 * WHY NOT A `BackgroundSupervisor` SESSION (the rejected alternative, kept
 * here so it stays rejected): a supervisor session is a full double-forked
 * daemon with a UNIX-socket handshake, a runner script, and a stalled/
 * settled status machine. A shell needs none of that: the containment spawn
 * already puts it in its own session and process group, its output already
 * fits on disk, and its answer is an exit code. Running shells as sessions
 * would pay the handshake and the daemon machinery for a `sleep 60` and
 * would inherit a lifecycle the shell did not ask for.
 *
 * THE GROUP IS THE UNIT OF OWNERSHIP. Every child is spawned through
 * {@see ProcessContainment::spawnSpec()}, so under a probed detach arm —
 * located `setsid -w` or the PHP helper arm — the direct
 * child pid IS the process-group id (and session id) by construction, and
 * every later signal goes to the GROUP — a shell that backgrounded children
 * takes them down with it. The pid is recorded AT SPAWN while the leader is
 * certainly alive (ISS-014, the same law `runCaptured()` follows):
 * re-deriving it after the leader exits would signal a recycled pid.
 *
 * THE GROUP OUTLIVES THE LEADER'S PROCESS TABLE ENTRY (MAJOR-2). When the
 * leader is fully reaped, {@see ProcessContainment::terminatePid()} can no
 * longer confirm the group through posix_getpgid() — both the group branch
 * and its per-pid fallback answer ESRCH, and the signal lands nowhere while
 * TERM-proof members keep running. Where {@see groupMemberAlive()} has just
 * proved live processes carry the recorded pgid, the ladder and the teardown
 * sweep signal the group DIRECTLY instead ({@see signalShellGroup()}) — that
 * is what makes the teardown guarantee true for corpse leaders. RESIDUAL
 * RISK, ACCEPTED AND WRITTEN DOWN: pid/pgid reuse. If this launch's group
 * has fully died and an unrelated process later takes the recorded pid as
 * its own group leader, the member census cannot distinguish the lineage,
 * and a late sweep would signal that stranger's group. The window is bounded
 * by teardown, every signal is gated on members carrying the recorded pgid,
 * and the exposure is the same one every pid-caching killer accepts.
 *
 * THE GROUP IS AS REAL AS THE DETACH PROBE (SHL-1, honest half —).
 * {@see ProcessContainment::spawnSpec()} now probes a detach prefix in order —
 * a real `setsid -w --`, else the PHP helper arm that `posix_setsid()`s and
 * `pcntl_exec`s through `/usr/bin/env` — and only where NEITHER arm passes
 * (no usable setsid, no ext-posix+ext-pcntl CLI, or Windows) does it hand back
 * the plain string, and THEN the recorded pid is NOT a group leader: every
 * group signal here degrades to the wrapper's own pid, and processes the
 * command started outlive it. The row
 * records that fact at spawn as `grouped` false; the status carries it, and
 * {@see \SugarCraft\Code\Tools\BuiltIn\ShellStop} narrates a confirmed stop as
 * per-pid-only when it is set — the same disclosure the synchronous
 * containment path documents, spoken in the answer rather than hidden in it.
 *
 * OUTPUT LANDS IN FILES, NOT PIPES. A background shell has no reader on the
 * parent side between calls, and keeping a pipe open across a later fork
 * hands the write end into every tool child — the fd-inheritance family the
 * descriptor guards police. So stdout/stderr are `proc_open()` file sinks
 * under a 0700 directory (`~/.candy-code/shells/<session>/`), settled 0600
 * before any payload — the `MediaStore` doctrine — and a shell's third file,
 * `<id>.exit`, is written LAST by the spawn wrapper itself. The exit file's
 * EXISTENCE-and-contents are the durable "settled" marker: no reader is
 * needed to learn that a shell finished, only to learn its code. Reading
 * them threads {@see read()}'s two-part cursor token — one offset per
 * stream, each advancing in its own file — so interleaved growth of the
 * two files can never skip one stream's bytes or replay the other's
 *.
 *
 * THE FILES ARE CAPPED AND SWEPT. An uncapped writer filled the filesystem
 * inside the lifetime wall — `while :; do cat /dev/zero; done` needs minutes,
 * not hours (SHL-1), which contradicted the synchronous path's 4 MiB spill
 * doctrine. The wrapper therefore caps the two SINKS, not the job: stdout and
 * stderr ride process-substitution recorder cats, each under its own
 * `ulimit -f` ({@see OUTPUT_LIMIT_BLOCKS}, RLIMIT_FSIZE in the kernel's
 * 512-byte blocks = 64 MiB), so a shell writing a 65 MiB artifact to a file of
 * its own choosing runs free — the flood the doctrine bounds is a flood of
 * OUTPUT (SHL-1-P4). A recorder writing past its cap dies of SIGXFSZ and its
 * writer's next pipe write dies of the broken pipe (128 + 13); the trailer
 * drains the recorders within {@see SINK_DRAIN_SECONDS} and the exit file
 * still lands last ({@see buildWrapper()}), reading {@see OUTPUT_LIMIT_EXIT_CODE}
 * where the writer carried the signal itself — and `ShellOutput` names the
 * limit from the settled sink size either way ({@see sinkCapped()}). Corpses are swept:
 * with the cap and the kernel leash below, shell files this launch no longer
 * tracks are dead weight, and {@see start()} unlinks any whose row is gone and
 * that have not changed for {@see CORPSE_RETENTION_SECONDS}; a dead launch's
 * whole directory goes after {@see DEAD_LAUNCH_RETENTION_SECONDS}, swept at
 * {@see start()} and at {@see teardown()}.
 *
 * LIFETIMES ARE BOUNDED. A shell may not outlive the max-lifetime wall
 * unnoticed: {@see status()}, {@see read()} and {@see stop()} enforce it
 * lazily (a still-live shell past the wall gets the TERM→grace→KILL ladder
 * and is reported expired). This is a RESOURCE bound on the launch's process
 * table — the same class of rule as `timeout` on the synchronous path, a
 * bound on the SHELL, never on a model request — so it is E646-clean.
 * {@see teardown()} is the hard guarantee: every live shell is killed and
 * every handle released. The wall additionally does not depend on the launch
 * staying alive: the wrapper runs the command under `timeout -s KILL` (probed
 * at spawn, {@see buildWrapper()}) so even a `kill -9` of the PHP parent
 * leaves the kernel enforcing the same bound. `-s KILL` is the deliberate
 * spelling — a TERM first stage would target the group the exec'd timeout
 * itself leads, so timeout would die by its own first rung before the
 * escalation could fire and a TERM-proof member would survive the wall
 * (measured; a KILL-only rung is one signal the kernel cannot be trapped
 * out of, and it reaches the whole group).
 *
 * THE PAYLOAD CROSSES THE FORK AS PLAIN ARRAYS. Under the forked tool-child
 * path ({@see \SugarCraft\Code\Tools\CarriesSessionState}) a child's rows
 * ride `exportSessionState()` to the parent; `proc_open()` resources stay
 * UNSERIALISED in the local `$handles` map, and a copy entered by a process
 * that did not perform the spawns — a forked child holding the parent's
 * duplicates — drops them on ENTRY ({@see dropForkInheritedHandles()},
 * {@see forgetHandles()}, {@see localIds()}) so only the process that owns
 * a child keeps a handle to it; {@see start()} adopts ownership when a
 * child spawns through its copy, so the child's OWN shells stay observable
 * there. {@see merge()} is order-independent: a row reporting an exit code
 * beats one that does not, and among equally informed rows the later record
 * wins, so applying the same export twice is a no-op.
 *
 * ROWS CARRY AN OWNER TAG. A served launch shares one
 * registry across every session it hosts, so a row records the session id
 * that started it ({@see start()}'s `$owner`); {@see status()},
 * {@see read()} and {@see stop()} accept an optional owner and answer a
 * foreign row exactly as they answer a missing one — the refusal is the
 * same "not registered" shape, so a foreign id leaks nothing about what
 * the other session is running. The table itself stays whole: the design
 * deliberately tags rows instead of splitting one map per session, so
 * {@see teardown()} remains a single pass over a single map and the
 * launch's kill-everything guarantee cannot be widened or narrowed by
 * whoever supplied the owner. A null owner — a shell started before any
 * session was bound, or a row that predates the tag — is visible to every
 * caller: the ABSENCE of a tag is never treated as a claim, which is also
 * what keeps a merged pre-tag export readable. {@see ownedBy()} answers
 * the ids one caller may see.
 */
final class BackgroundShellRegistry
{
    /** The key the tools' {@see \SugarCraft\Code\Tools\CarriesSessionState} export carries the rows under. */
    public const SESSION_STATE_KEY = 'backgroundShells';

    /** Environment arm naming the exit-code file, handed to the spawn wrapper. */
    public const EXIT_CODE_FILE_ENV = 'SHELL_EXIT_CODE_FILE';

    /**
     * Environment arm carrying the wall-watchdog's pid to the trailer, set
     * only by the no-`timeout` arm of {@see buildWrapper}.
     */
    public const WATCHDOG_PID_ENV = 'SHELL_WATCHDOG';

    /** Permission bits every shell file carries for its whole life (the MediaStore doctrine). */
    public const FILE_MODE = 0o600;

    /** Ceiling on shells tracked at once; a launch at the cap must stop one before starting another. */
    public const MAX_SHELLS = 64;

    /**
     * Wall a background shell may live for. DECISION (SHL-1): thirty
     * minutes — long enough to outlive every build or test suite a turn
     * would plausibly detach, short enough that a forgotten `while true`
     * cannot accumulate across a day-long session (the row cap and the
     * per-shell files bound the debris; this bounds the processes). The
     * model is TOLD the number in Bash's schema, so a deliberate long-runner
     * asks for more with `lifetime_seconds`, and `ShellStop` is the polite
     * exit ramp.
     */
    public const MAX_LIFETIME_SECONDS = 1800;

    /** Shortest wall a caller may ask for with `lifetime_seconds`. */
    public const MIN_LIFETIME_SECONDS = 60;

    /** Longest wall a caller may ask for with `lifetime_seconds` (six hours). */
    public const MAX_LIFETIME_CEILING_SECONDS = 21600;

    /**
     * The wall a shell gets: the caller's `lifetime_seconds` clamped to
     * [{@see MIN_LIFETIME_SECONDS}, {@see MAX_LIFETIME_CEILING_SECONDS}], or
     * {@see MAX_LIFETIME_SECONDS} when none was asked for.
     */
    public static function clampLifetime(?int $seconds): int
    {
        if ($seconds === null) {
            return self::MAX_LIFETIME_SECONDS;
        }

        return \max(self::MIN_LIFETIME_SECONDS, \min(self::MAX_LIFETIME_CEILING_SECONDS, $seconds));
    }

    /**
     * The wall a row was started with. A row that predates the field, or a
     * forged one that omits it, gets the default wall it always had.
     *
     * @param array<string, mixed> $row
     */
    private static function lifetimeOf(array $row): int
    {
        return self::clampLifetime(\is_int($row['lifetimeSeconds'] ?? null) ? $row['lifetimeSeconds'] : null);
    }

    /** Grace between the TERM and the KILL rung of the stop ladder, and the confirmation budget after it. */
    public const TERM_GRACE_SECONDS = 2.0;

    /** Default answer size for one {@see read()}; the tool clamps a model-supplied figure to {@see MAX_READ_BYTES}. */
    public const DEFAULT_READ_BYTES = 65536;

    /** Hard ceiling on bytes one {@see read()} hands back, whatever the caller asked for. */
    public const MAX_READ_BYTES = 262144;

    /**
     * Default pty geometry for {@see startInteractive()} — the classic
     * 80x24 terminal default, so a shell that queries
     * `stty size` sees a terminal shape even before any caller resizes.
     */
    public const INTERACTIVE_COLS = 80;

    /** {@see INTERACTIVE_COLS}' row twin. */
    public const INTERACTIVE_ROWS = 24;

    /**
     * Per-file output cap handed to `ulimit -f`: RLIMIT_FSIZE counts in the
     * kernel's 512-byte blocks, so 131072 blocks = 64 MiB. Generous enough
     * that no build log a background shell plausibly produces is truncated,
     * small enough that a runaway writer dies against the cap long before the
     * disk does (SHL-1: the sync path spills at 4 MiB; an uncapped background
     * writer filled the filesystem inside the lifetime wall).
     */
    public const OUTPUT_LIMIT_BLOCKS = 131072;

    /** {@see OUTPUT_LIMIT_BLOCKS} expressed in bytes — the figure prose quotes. */
    public const OUTPUT_LIMIT_BYTES = 67108864;

    /**
     * The exit code a capped shell settles with: 128 + SIGXFSZ (25), the same
     * spelling on Linux and Darwin. The idiom mirrors the launch's other
     * kernel-enforced budget (a wall-clock death reads 137 = 128 + SIGKILL).
     * A command that chooses 153 for itself reads identically — the note's
     * wording owns that ambiguity rather than hiding it.
     */
    public const OUTPUT_LIMIT_EXIT_CODE = 153;

    /**
     * Silence after which shell files with no row in the table are corpses:
     * one day without a write, with no launch tracking the shell, outruns
     * every legitimate reader, and the cap plus the kernel leash make the
     * files dead weight rather than data worth hoarding ({@see start()}
     * sweeps; retention is stated here so the sweep is a policy, not a hunch).
     */
    public const CORPSE_RETENTION_SECONDS = 86400;

    /**
     * Silence after which a DEAD launch's whole `launch-<pid>` directory is
     * swept ({@see sweepDeadLaunchDirs()}). Shorter than
     * {@see CORPSE_RETENTION_SECONDS} because nothing can ever read those
     * files again: the table that addressed them died with its launch, and
     * every background Task lane is a launch of its own, so a busy day left
     * a hundred such directories behind under the day-long rule. An hour
     * still covers a hand post-mortem of a launch that just crashed.
     */
    public const DEAD_LAUNCH_RETENTION_SECONDS = 3600;

    /**
     * How long the trailer gives the sink recorders to drain before the exit
     * file is written anyway ({@see buildWrapper()}). A daemon the command
     * inherits the output pipes to (`X & exit 0`) keeps the recorder reading,
     * and the wrapper's flush-before-settle law must not hand the launch an
     * exit file that never lands because of a child it already walked away
     * from; three seconds covers every real drain (measured: clean recorders
     * exit within one poll tick of the compound's death) and the bound keeps
     * the settled-with-an-orphan-running boundary the observe() doctrine
     * documents at least as prompt as its eight-second readers.
     */
    private const SINK_DRAIN_SECONDS = 3;

    /** Poll cadence while the stop ladder waits for the group to go quiet. */
    private const STOP_POLL_SECONDS = 0.01;

    /**
     * Bytes one {@see send()} may hand the pty. A send rides the model's
     * keystroke budget, not a file channel: anything longer than a terminal
     * line a human could press is a paste shaped like an escape-strategy
     * probe, and the pty's own buffer would silently coalesce it into the
     * next read window.
     */
    private const SEND_MAX_BYTES = 4096;

    /**
     * @var array<string, array<string, mixed>> rows keyed by shell id, insertion-ordered
     */
    private array $rows = [];

    /**
     * Live `proc_open()` handles for shells THIS process spawned directly.
     * Deliberately outside the exported payload: a resource cannot cross the
     * fork boundary, and the parent owns the child regardless.
     *
     * @var array<string, resource>
     */
    private array $handles = [];

    /** Bytes of each stream's tail {@see takeEnded()} carries with an ended shell. */
    public const END_TAIL_BYTES = 1500;

    /**
     * When this table was built, in this process. A row spawned before it
     * came from an earlier launch's export (a restored session): that launch
     * owned it and its teardown killed it, so {@see takeEnded()} never
     * reports it as news.
     */
    private float $bornAt;

    /**
     * Shells whose end {@see takeEnded()} has handed over. Process-local and
     * never exported: the announcing process is the only reader, and a
     * forked child's copy of the mark would mean nothing to anyone.
     *
     * @var array<string, true>
     */
    private array $announced = [];

    /**
     * The owners whose shell ends something in this process reads — recorded by
     * {@see hasUnannouncedFor()} and {@see takeEnded()}, which only the TUI's
     * background poll calls, for the session on screen. Bash promises the
     * model it is told when a shell ends only to an owner listed here
     * ({@see endsAreAnnouncedFor()}): a headless or served launch has no
     * poll, and an in-process sub-agent's shells are tagged with its own
     * session, which the poll does not read.
     *
     * @var array<string, true>
     */
    private array $endsListenedFor = [];

    /** Which processes this directory's shells are, for when the table is gone. */
    private readonly ShellProcessLedger $ledger;

    /**
     * The forked agent run this copy of the table works for, and the ids it
     * held when that run began ({@see beginAgentScope()}).
     */
    private ?string $agentScope = null;

    /** @var list<string> */
    private array $idsBeforeScope = [];

    /**
     * @param (callable(float): void)|null $sleeper poll-sleep seam for the stop ladder (tests inject a no-op)
     * @param int $ownerPid the pid whose process performed the spawns the
     *        handle map names; entry from any other pid is a fork-inherited
     *        copy and drops the duplicated `proc_open()` resources it can
     *        honestly neither wait nor terminate ({@see forgetHandles()}).
     *        {@see start()} adopts the pid when a child spawns through
     *        this copy, so a child's OWN shells keep their handles.
     */
    private function __construct(
        private readonly string $directory,
        private readonly ?\Closure $sleeper = null,
        private int $ownerPid = 0,
    ) {
        $this->bornAt = \microtime(true);
        $this->ledger = new ShellProcessLedger($directory);
    }

    /**
     * Open the shell table for one session. `$root` relocates the tree
     * wholesale (a test seam); the default roots at
     * {@see HomeDirectory::owned()} — an unestablishable home throws rather
     * than parking a shell log under a world-writable stand-in. The
     * directory itself is created on first {@see start()}, so building the
     * registry touches no disk.
     *
     * @param (callable(float): void)|null $sleeper
     *
     * @throws \RuntimeException when the home cannot be established.
     */
    public static function forSession(string $sessionId, ?string $root = null, ?callable $sleeper = null): self
    {
        $root ??= self::defaultRoot();
        $safe = self::sanitizeSessionId($sessionId);

        return new self(rtrim($root, '/\\') . '/' . $safe, $sleeper === null ? null : \Closure::fromCallable($sleeper), \getmypid());
    }

    /** The HOME-rooted tree every default session shares one level above. */
    public static function defaultRoot(): string
    {
        // The house doctrine is `HomeDirectory::owned() . '/.candy-code/…'`
        // (agents, teams, commands, workflows, servers all live there); a
        // bare `$HOME/shells` would litter the home directory itself.
        return HomeDirectory::owned() . '/.candy-code/shells';
    }

    /** Absolute path of this table's session directory (created lazily by {@see start()}). */
    public function directoryPath(): string
    {
        return $this->directory;
    }

    /**
     * Spawn `$command` detached and record it. The command string is the
     * CALLER's job (Bash builds the same `bash -c` + cd-guard + sandbox
     * stack the synchronous path runs); this method adds only the exit-code
     * trailer, the file sinks, and the containment spawn.
     *
     * @param array<string, string> $envOverrides handed to {@see ProcessContainment::scrubbedEnv()} and applied after the scrub
     * @param string|null $owner the session id that will claim this row; null keeps the row visible to every caller (a launch that binds no session, or the pre-tag world)
     *
     * @return array{ok: bool, error?: string, shell?: array<string, mixed>}
     */
    public function start(string $command, string $label, array $envOverrides = [], ?string $owner = null, ?int $lifetimeSeconds = null): array
    {
        $lifetime = self::clampLifetime($lifetimeSeconds);
        // The fork door, with adoption: a child that spawns through this
        // copy owns its own handles, and its parent's inherited duplicates
        // must already be gone before the new row joins the map.
        $this->dropForkInheritedHandles(true);
        // The cap counts TABLE SIZE, not liveness: a row this process cannot
        // observe (a merged export, a zombie awaiting the launch's reaper) is
        // still a shell the launch has taken responsibility for, and a cap
        // that ignored those could be walked past by an accumulation of rows
        // nobody can currently see.
        if (count($this->rows) >= self::MAX_SHELLS) {
            return ['ok' => false, 'error' => sprintf(
                'this launch already tracks %d background shells, which is the cap; stop one with ShellStop first',
                self::MAX_SHELLS,
            )];
        }

        // C-TUI-6.a, before anything is written: the same resolution the
        // Bash tool applies — Git for Windows' bash.exe over PATH first,
        // then the installer's stock %ProgramFiles%\Git\bin\bash.exe, and a
        // loud refusal with no cmd.exe fallback when neither exists. A
        // refused start leaves no sink files behind and no row.
        $bashPath = null;
        if (WindowsShell::isWindows()) {
            $resolved = WindowsShell::bash();
            if ($resolved === '') {
                return ['ok' => false, 'error' => WindowsShell::BASH_MISSING_NOTICE];
            }
            $bashPath = $resolved;
        }

        $id = $this->mintId();
        $paths = self::pathFor($this->directory, $id);
        $failure = $this->sinkFiles($paths);
        if ($failure !== null) {
            return ['ok' => false, 'error' => $failure];
        }
        // A launch that never calls start() again leaves nothing to clean; a
        // launch that does pays one scandir to keep the cap-and-leash doctrine
        // from quietly becoming an unbounded inode budget (SHL-1). The sweep
        // runs AFTER the row is registered below — deliberately the last act
        // of start(): its filemtime() checks leave entries in PHP's stat
        // cache, and a sink this launch is about to serve reads from must
        // never be among the files it stats.
        $this->ledger->hold();
        $wrapped = self::buildWrapper($command, $lifetime);
        // Stdin sink: the null device of the KERNEL the spawn lands on, read
        // from the path separator, NOT from the family — a Windows-family
        // spawn executed by the injected-family tests runs on a POSIX runner
        // where the literal 'NUL' is a missing path, and a ['file', ...]
        // descriptor on a missing path fails the whole spawn. Real hosts
        // answer as before: '\\' means Windows means NUL; '/' means
        // /dev/null, and the detached shell's stdin reads EOF on either.
        $nullDevice = \DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        if ($bashPath !== null) {
            // Windows spawn shape (C-TUI-6.a): [bash.exe, '-c', wrapper] —
            // the ARRAY form proc_open hands to CreateProcess quoted by its
            // rules, with no cmd.exe in between; spawnSpec passes it
            // unchanged on a host whose detach probe can only answer "no
            // wrapper" (there is no setsid(1) there).
            $spawnSpec = ProcessContainment::spawnSpec([$bashPath, '-c', $wrapped]);
        } else {
            $spawnSpec = ProcessContainment::spawnSpec($wrapped);
        }
        $env = ProcessContainment::scrubbedEnv($envOverrides + [self::EXIT_CODE_FILE_ENV => $paths['exit']]);
        $descriptors = [
            0 => ['file', $nullDevice, 'r'],
            1 => ['file', $paths['stdout'], 'w'],
            2 => ['file', $paths['stderr'], 'w'],
        ];

        error_clear_last();
        $process = @proc_open($spawnSpec, $descriptors, $pipes, $this->directory, $env);
        if (!\is_resource($process)) {
            $cause = error_get_last()['message'] ?? 'proc_open() failed';

            return ['ok' => false, 'error' => 'the background command was not started: ' . $cause];
        }

        // pid recorded NOW, while the leader is certainly alive (ISS-014):
        // under the containment wrapper this pid is also the pgid by
        // construction, which is why `pgid` simply copies it.
        $status = proc_get_status($process);
        $pid = (int) $status['pid'];
        $this->handles[$id] = $process;
        $this->rows[$id] = [
            'id' => $id,
            'label' => $label,
            // Session claim for the visibility law ({@see rowVisible()});
            // null is "nobody's yet", not "everybody's enemy".
            'owner' => $owner,
            'pid' => $pid,
            'pgid' => $pid,
            // Recorded AT SPAWN, not observed later: whether the containment
            // wrapper really made this pid a group leader is a property of
            // the spawn that no later call can re-derive ({@see the class
            // doc-block's detach-probe paragraph}).
            'grouped' => ProcessContainment::groupsSpawns(),
            'stdoutPath' => $paths['stdout'],
            'stderrPath' => $paths['stderr'],
            'exitPath' => $paths['exit'],
            'spawnedAt' => \microtime(true),
            'lifetimeSeconds' => $lifetime,
            'exitCode' => null,
            'exitNote' => null,
            'stopped' => false,
            'expired' => false,
        ];
        $this->ledger->record($id, $pid, $paths['exit'], $this->agentScope);
        // Last act of a successful start, and only now: sweepCorpseFiles()
        // stats name-shaped files it finds, and a filemtime() stat leaves the
        // observed size in PHP's stat cache — for the shell being started
        // here that would poison read()'s later filesize() with the empty
        // sink's size (measured). With the row registered, this launch's own
        // sinks are skipped as addressed; corpses and other registries'
        // fresh files are none of read()'s business either way.
        $this->sweepCorpseFiles();

        return ['ok' => true, 'shell' => $this->status($id)];
    }

    /**
     * Start a shell that OUTLIVES every tool call: a relay process owns a
     * real pty, the shell runs on it with a controlling terminal, and input
     * arrives later through {@see send()}.
     *
     * WHY A RELAY PROCESS (and not a live handle in this launch): every tool
     * answer is a new process view of the registry, and a pty master is a
     * file descriptor — it cannot cross that boundary, so a shell whose
     * master died with the tool would lose its screen between turns. The
     * relay is the long-lived owner instead (src/Background/PtyRelay.php):
     * it opens the pty at $cols x $rows, execs `$shell -c <staged command>`
     * with the controlling-terminal wrap so the shell LEADS its own session
     * (a group kill reaches it and every job), appends the master's output
     * to <id>.out, feeds <id>.in (a FIFO) to the master, and settles by
     * writing <id>.exit — the same file shape the plain path's recorder
     * trailer leaves, which is why status()/read()/outputLimitNote() narrate
     * both kinds unchanged. The wrapper trailer and its `ulimit -f` are
     * deliberately NOT reused: SIGXFSZ would kill the relay, not the shell,
     * so the relay measures the output cap in-process and records
     * {@see OUTPUT_LIMIT_EXIT_CODE} itself (E646: process bounds — the wall
     * and the cap — never a blanket timer on user work below them).
     *
     * The command text NEVER rides argv or environ: it is staged in
     * <id>.cmd (0600) and the relay unlinks it after reading, so a
     * `ps auxww` observer learns the shape of the launch, not its payload.
     *
     * Host refusal is total, not degraded: without
     * {@see ProcessContainment::interactiveAvailable()}, posix_mkfifo,
     * pcntl_signal, or pcntl_fork (the relay forks its pty pump — see
     * {@see PtyRelay}) the answer is `ok: false` and nothing is spawned —
     * a mode that silently became a pipe would hand the caller a
     * tty-shaped lie (the same law Bash's interactive opt-in obeys).
     *
     * @param array<string, string> $envOverrides
     */
    public function startInteractive(string $command, string $label, int $cols = self::INTERACTIVE_COLS, int $rows = self::INTERACTIVE_ROWS, array $envOverrides = [], ?string $owner = null, ?int $lifetimeSeconds = null): array
    {
        $lifetime = self::clampLifetime($lifetimeSeconds);
        $this->dropForkInheritedHandles(true);
        if (count($this->rows) >= self::MAX_SHELLS) {
            return ['ok' => false, 'error' => sprintf(
                'this launch already tracks %d background shells, which is the cap; stop one with ShellStop first',
                self::MAX_SHELLS,
            )];
        }
        if (!ProcessContainment::interactiveAvailable()) {
            return ['ok' => false, 'error' => 'pty mechanism unavailable on this host (no pty); the interactive shell was refused and never started'];
        }
        if (!\function_exists('posix_mkfifo') || !\function_exists('pcntl_signal') || !\function_exists('pcntl_fork')) {
            return ['ok' => false, 'error' => 'the interactive shell needs a FIFO, a signal handler, and a fork this build does not have (posix_mkfifo/pcntl_signal/pcntl_fork); the shell was refused and never started'];
        }

        $autoload = BackgroundSupervisor::autoloadPath();
        if ($autoload === null) {
            return ['ok' => false, 'error' => 'cannot find the composer autoloader the relay must load'];
        }

        $id = $this->mintId();
        $paths = self::pathFor($this->directory, $id);
        $failure = $this->sinkFiles($paths);
        if ($failure !== null) {
            return ['ok' => false, 'error' => $failure];
        }
        $this->ledger->hold();
        if (!@\posix_mkfifo($paths['in'], 0600)) {
            return ['ok' => false, 'error' => 'the input FIFO could not be created; the interactive shell was refused and never started'];
        }
        // Stage-then-unlink: the file exists only between here and the
        // relay's first act, and carries mode 0600 the whole time.
        if (@\file_put_contents($paths['cmd'], $command) === false) {
            @\unlink($paths['in']);

            return ['ok' => false, 'error' => 'the command could not be staged for the relay; the interactive shell was refused and never started'];
        }
        @\chmod($paths['cmd'], self::FILE_MODE);

        $code = \sprintf(
            'require %s; exit(\\%s::main());',
            \var_export($autoload, true),
            PtyRelay::class,
        );
        $spawnSpec = ProcessContainment::spawnSpec([
            \PHP_BINARY,
            '-d', 'display_errors=stderr',
            '-r', $code,
            // argv[5] is the test-only output cap seam; '0' keeps the production cap.
            '--', $this->directory, $id, (string) $cols, (string) $rows, '0', (string) $lifetime,
        ]);
        // The relay takes its paths from argv; the variable is here so the
        // relay and its shell can be recognized as this shell's processes.
        $env = ProcessContainment::scrubbedEnv($envOverrides + [self::EXIT_CODE_FILE_ENV => $paths['exit']]);
        $descriptors = [
            0 => ['file', \DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
            // The relay has no stdout contract; the transcript rides <id>.out.
            1 => ['file', \DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'w'],
            // The relay's OWN stderr — warnings about a failed spawn, never
            // shell output (that is the pty's). Discarding it would erase
            // the only account of a relay that died before recording.
            2 => ['file', $paths['stderr'], 'a'],
        ];

        error_clear_last();
        $process = @proc_open($spawnSpec, $descriptors, $pipes, $this->directory, $env);
        if (!\is_resource($process)) {
            $cause = error_get_last()['message'] ?? 'proc_open() failed';
            @\unlink($paths['in']);
            @\unlink($paths['cmd']);

            return ['ok' => false, 'error' => 'the interactive shell was not started: ' . $cause];
        }

        $status = proc_get_status($process);
        $pid = (int) $status['pid'];
        $this->handles[$id] = $process;
        $this->rows[$id] = [
            'id' => $id,
            'label' => $label,
            'owner' => $owner,
            'pid' => $pid,
            'pgid' => $pid,
            'grouped' => ProcessContainment::groupsSpawns(),
            'stdoutPath' => $paths['stdout'],
            'stderrPath' => $paths['stderr'],
            'exitPath' => $paths['exit'],
            'spawnedAt' => \microtime(true),
            'exitCode' => null,
            'exitNote' => null,
            'stopped' => false,
            'expired' => false,
            // Interactive extras: the row must survive a fork round trip
            // ({@see parseRow()}) because send()/stop() may run in a
            // different process view of this same launch.
            'interactive' => true,
            'cols' => $cols,
            'rows' => $rows,
            // The pty CHILD's pid — written by the relay, read by the kill
            // ladder as the backstop for a shell that ignores SIGHUP when
            // the relay itself is SIGKILLed. This row's `pid` is the relay.
            'ptyPidPath' => $paths['ptyPid'],
            // The input FIFO. An r+ open never blocks and never EOFs, so the
            // relay can hold it for its whole life while send()s come and go.
            'inPath' => $paths['in'],
            'lastInputAt' => null,
            'humanInputs' => 0,
        ];
        $this->ledger->record($id, $pid, $paths['exit'], $this->agentScope);
        // Same last-act stat-cache law as plain start().
        $this->sweepCorpseFiles();

        return ['ok' => true, 'shell' => $this->status($id)];
    }

    /**
     * Feed bytes to an interactive shell's pty and answer where its output
     * stood BEFORE the write.
     *
     * The cursor-before semantics is what makes the send→read pairing
     * race-free: the caller reads from the returned cursor and sees exactly
     * the bytes this keystroke (or a later one) produced, never a frame that
     * had already been waiting. The write opens <id>.in fresh each time —
     * r+ so the open never blocks even in the window between the relay's
     * death and the row's settle — and is bounded non-blocking: a relay not
     * draining within the poll budget is a refusal, not a hang.
     *
     * $origin tags who pressed: 'human' bumps the row's humanInputs counter
     * (the audit answer for "did anyone actually touch this"), anything
     * else stamps lastInputAt without the counter. The only callers are the
     * the interactive forked tools — until those land nothing reaches this,
     * exactly as Bash refuses the interactive combination today.
     *
     * @return array{ok: bool, error?: string, cursor?: int}
     */
    public function send(string $shellId, string $bytes, string $origin = 'model', ?string $owner = null): array
    {
        $this->dropForkInheritedHandles(false);
        $row = $this->rows[$shellId] ?? null;
        if ($row === null || !self::rowVisible($row['owner'], $owner)) {
            // The identical no-trace answer the visibility law gives every
            // other call: foreign rows do not exist.
            return ['ok' => false, 'error' => 'no background shell ' . $shellId . ' is tracked by this launch'];
        }
        if (($row['interactive'] ?? false) !== true) {
            return ['ok' => false, 'error' => 'shell ' . $shellId . ' is not an interactive (pty) shell; its input closed with the command'];
        }
        if (strlen($bytes) > self::SEND_MAX_BYTES) {
            return ['ok' => false, 'error' => sprintf(
                'a send is capped at %d bytes; this one carried %d',
                self::SEND_MAX_BYTES,
                strlen($bytes),
            )];
        }
        $state = $this->observe($shellId, $row);
        if ($state['state'] !== 'running') {
            return ['ok' => false, 'error' => 'shell ' . $shellId . ' has already finished; start a new one to type again'];
        }

        $cursor = (int) (@filesize($row['stdoutPath']) ?: 0);
        $fifo = @fopen($row['inPath'], 'r+');
        if ($fifo === false) {
            return ['ok' => false, 'error' => 'the input FIFO could not be opened; the relay may have just died'];
        }
        @stream_set_blocking($fifo, false);
        $written = @fwrite($fifo, $bytes);
        @fclose($fifo);
        if ($written === false || $written <= 0) {
            return ['ok' => false, 'error' => 'the relay is not reading input; the send was refused'];
        }

        $this->rows[$shellId]['lastInputAt'] = \microtime(true);
        if ($origin === 'human') {
            $this->rows[$shellId]['humanInputs'] = (int) $row['humanInputs'] + 1;
        }

        return ['ok' => true, 'cursor' => $cursor];
    }

    /**
     * Assemble the spawn wrapper: the two sink-capped recorders, the
     * parent-independent lifetime wall, and the exit-code recorder.
     *
     * The command runs inside `( ... )` so an `exit N` in the user's own
     * text ends the SUBSHELL, never the wrapper — a bare append would let
     * `exit 3` skip the trailer entirely (measured).
     *
     * The outer shell that {@see ProcessContainment::spawnSpec()} runs this
     * string under is plain POSIX `sh` — no bashisms — and BOTH rungs `exec`,
     * so the pid the containment spawn recorded stays the pid of the running
     * wrapper chain: one process to signal, one group for the census. A
     * non-exec layer here would move the shell's members into a second group
     * and blind the member-alive check the stop ladder is built on. The sink
     * recorders below are children of the INNER bash, so the outer single-
     * group shape is untouched and the recorded string stays bashism-free.
     *
     * The cap rides the RECORDERS, not the job (SHL-1-P4): the global
     * `ulimit -f` this wrapper used to set fell any shell that wrote a file
     * over the cap — a build artifact, a database growth, a core dump —
     * because RLIMIT_FSIZE is per-process, not per-sink. Now the inner bash
     * routes only its own stdout/stderr through process substitutions,
     * `(trap "" TERM; ulimit -f N; cat > "$SINK"; : > "$MARKER")`, so the cap bounds the two
     * recorded files and nothing else. A flooding log still dies at the cap:
     * the recorder falls to SIGXFSZ and the writer's next pipe write is EPIPE.
     *
     * The recorder trailer: it captures `$?` BEFORE the drain can clobber
     * it, closes the wrapper's own copies of the sink pipes (`exec >&-
     * 2>&-`) so the recorders see EOF the moment the command is done, waits
     * for both done markers bounded by {@see SINK_DRAIN_SECONDS} — a recorder
     * a daemon's inherited pipe still pins open is left reading, since the
     * group the launch owns is its reaper — and only then stamps the exit
     * file — whose path rides the env, so no figure is interpolated into the
     * quoted string — re-exiting with the command's own code. Flush-before-
     * settle: the exit file is still written LAST, so a reader that sees a
     * settled row never reads a half-flushed sink; the bound is the honest
     * cost of the daemon shape (the markers land within a poll tick of a
     * clean recorder's exit, and the settled-with-an-orphan-running
     * boundary the observe() doctrine documents pays at most the bound).
     * Built from
     * single-quoted segments because PHP interpolates `$SHELL_STATUS` inside
     * a double-quoted string exactly as eagerly as `$foo` — only quoting
     * keeps the child's variables verbatim. A wrapper killed before the
     * trailer leaves the exit file empty: the honest `exitCode: null` of a
     * signalled shell. The trailer appears exactly ONCE in the spawn string
     * — both timeout and fallback arms exec the same bound variable — so a
     * shell is never double-recorded and a large command never pays for its
     * text twice (embedding the literal in both arms blew the per-argument
     * exec limit on a 72 KiB quoted command, measured).
     *
     * `timeout` is probed with `command -v`: hosts without coreutils (stock
     * macOS) fall to a pure-shell watchdog instead — a backgrounded subshell
     * that sleeps the same wall and, if it outlives the command, group-KILLs
     * `$$`. The trailer TERMs the watchdog before stamping the
     * exit file, so a settled shell leaves no sleeping member behind; the
     * sink recorders live inside the bash inner and still cap the two files
     * either way, and the launch-side lazy ladder and the shutdown hook still
     * apply regardless.
     */
    private static function buildWrapper(string $command, int $lifetime = self::MAX_LIFETIME_SECONDS): string
    {
        // Derived from the exit-file path already in the env (all these files
        // live at <id>.exit / <id>.out / <id>.outd in one directory —
        // {@see pathFor()}), so no sink figure is interpolated into the spawn
        // string either. Each recorder touches its DONE MARKER only when its
        // cat has exited — on EOF or on SIGXFSZ at the cap — because bash has
        // never listed process substitutions in `jobs` (measured, 5.2): the
        // trailer must observe recorder completion as a filesystem fact, not
        // a job-table one. `cat` is deliberately not `exec`'d, so the marker
        // command still runs when the cat falls to the cap. The recorders sit
        // IN the shell's process group, so the stop ladder's TERM rung would
        // otherwise kill a recorder before it drained the bytes its dying
        // subject was still pushing: `trap "" TERM` makes the disposition
        // IGNORED (inherited across the exec), so rung one cannot mute the
        // record and only the uncatchable KILL rung ends a recorder early.
        $recorders = ' > >(trap "" TERM; ulimit -f ' . self::OUTPUT_LIMIT_BLOCKS . '; cat > "${' . self::EXIT_CODE_FILE_ENV . '%.exit}.out"; :'
            . ' > "${' . self::EXIT_CODE_FILE_ENV . '%.exit}.outd")'
            . ' 2> >(trap "" TERM; ulimit -f ' . self::OUTPUT_LIMIT_BLOCKS . '; cat > "${' . self::EXIT_CODE_FILE_ENV . '%.exit}.err"; :'
            . ' > "${' . self::EXIT_CODE_FILE_ENV . '%.exit}.errd")';
        $drain = '; exec >&- 2>&-; SHELL_DEADLINE=$((SECONDS + ' . self::SINK_DRAIN_SECONDS
            . ')); while { [ ! -f "${' . self::EXIT_CODE_FILE_ENV . '%.exit}.outd" ] || [ ! -f "${'
            . self::EXIT_CODE_FILE_ENV . '%.exit}.errd" ]; } && [ "$SECONDS" -lt "$SHELL_DEADLINE" ]; do sleep 0.05; done;';
        // Watchdog disarm FIRST in the trailer: a settled shell must not leave
        // a sleeping member for groupMemberAlive() to find (the pid may also
        // be gone — `2>/dev/null` keeps the recorder quiet either way, and the
        // timeout arm never sets the variable so `${...:-}` skips cleanly).
        $trailer = chr(10) . 'SHELL_STATUS=$?'
            . '; if [ -n "${' . self::WATCHDOG_PID_ENV . ':-}" ]; then kill "$' . self::WATCHDOG_PID_ENV . '" 2>/dev/null; fi'
            . $drain . ' printf "%s" "$SHELL_STATUS" > "$' . self::EXIT_CODE_FILE_ENV . '"; exit "$SHELL_STATUS"';
        // PosixShellQuote (C-TUI-6.a), not escapeshellarg: this argument is
        // assigned and later re-parsed by bash on BOTH hosts (Git for
        // Windows ships one), and the host-dependent quoting would corrupt a
        // payload carrying `%`/`!`/`"` into that bash inner script. POSIX
        // bytes are identical to what escapeshellarg produced.
        $inner = PosixShellQuote::quote('(' . $command . ')' . $recorders . $trailer);

        // The inner command is bound ONCE (SHELL_INNER) and referenced by
        // both arms: embedding the literal in two exec lines doubled the
        // spawn string past the per-argument exec limit — a 72 KiB quoted
        // command died in posix_spawn with E2BIG where the pre-cap wrapper
        // started it fine (measured). The assignment lives only in the
        // outer sh; whichever arm execs replaces the image and takes the
        // variable name away with it, leaving the user's bash a normal env.
        // The else arm carries its own wall: a backgrounded watchdog subshell
        // sleeps MAX_LIFETIME_SECONDS and, if nothing disarms it, group-KILLs
        // `$$` — which is the real group only when a detach prefix made this
        // pid its leader; in the bare degraded shape that negative target
        // names no group, ESRCHs, and the `|| kill -KILL $$` rung ends just
        // the wrapper itself, exactly the pre-watchdog degradation the class
        // doc-block documents. The trap makes the trailer's disarm clean:
        // `kill $!` ends the sleeper and `exit 0` leaves the group alone, so
        // a settled shell is never SIGKILLed on its way to stamping the exit
        // file (a bare `kill $!` would fall through to the group rung). It is
        // `$!` and not a variable set after the fork: a command that ends at
        // once sends its TERM between the two, and the trap then killed
        // nothing and left the sleeper for its whole lifetime. The shell sets
        // `$!` with the fork itself, and before the sleep starts it is empty
        // in this subshell, so the trap never reaches a foreign process.
        return 'SHELL_INNER=' . $inner
            . '; if command -v timeout >/dev/null 2>&1; then exec timeout -s KILL ' . $lifetime . ' bash -c "$SHELL_INNER"'
            . '; else ( trap \'kill $! 2>/dev/null; exit 0\' TERM; sleep ' . $lifetime
            . ' & wait $!; kill -KILL -$$ || kill -KILL $$ ) & ' . self::WATCHDOG_PID_ENV . '=$!; export '
            . self::WATCHDOG_PID_ENV . '; exec bash -c "$SHELL_INNER"; fi';
    }

    /**
     * The cause a capped-sink settlement is narrated with — decided by the
     * settled SINK SIZE ({@see sinkCapped()}) or, for a shell whose writer
     * carried the signal itself, a legacy {@see OUTPUT_LIMIT_EXIT_CODE}.
     */
    private static function outputLimitNote(): string
    {
        return sprintf(
            'output limit exceeded: a sink stopped at the %d MiB recorder cap; the recorder died of SIGXFSZ and the writer of the broken pipe (128 + 13; a command exiting 153 = 128 + SIGXFSZ itself reads the same)',
            \intdiv(self::OUTPUT_LIMIT_BYTES, 1048576),
        );
    }

    /**
     * Did a settled shell's sink reach its recorder cap? The kernel lets the
     * crossing write land, so a capped sink sits AT or slightly ABOVE
     * {@see OUTPUT_LIMIT_BYTES} (measured: exactly the cap through the old
     * global-rlimit path, overshoot possible through the recorder path —
     * never pin an upper bound). At-or-over IS the cap signature whichever
     * exit code the writer carried: the recorder's death is invisible to the
     * trailer's `$?`, and a writer that ignored SIGPIPE leaves a full sink
     * with a clean code behind it.
     */
    private function sinkCapped(array $row): bool
    {
        return (int) (@filesize((string) $row['stdoutPath']) ?: 0) >= self::OUTPUT_LIMIT_BYTES
            || (int) (@filesize((string) $row['stderrPath']) ?: 0) >= self::OUTPUT_LIMIT_BYTES;
    }

    /**
     * Unlink shell files whose row the launch no longer has and that have not
     * changed within {@see CORPSE_RETENTION_SECONDS} — the sweep the OUTPUT
     * doctrine promises: shells killed at the wall or stopped long ago leave
     * capped-but-useless trios, and without this the session directory grows
     * for the life of the disk. A row still in the table owns its files, live
     * or settled: deleting under a reader's cursor is not cleaning. Sibling
     * launch directories get a mercy period from the outside too, the shorter
     * {@see DEAD_LAUNCH_RETENTION_SECONDS}: a dead pid's whole directory is
     * dead weight once it passes, {@see sweepDeadLaunchDirs()}.
     */
    private function sweepCorpseFiles(): void
    {
        $entries = @scandir($this->directory);
        if ($entries === false) {
            return; // no directory yet — start() creates it a moment later
        }
        $ceiling = \microtime(true) - self::CORPSE_RETENTION_SECONDS;
        foreach ($entries as $entry) {
            if (!\is_string($entry) || preg_match('/^(sh-[0-9a-f]{8})\.(?:out|err|exit|outd|errd|in|cmd|pid|stopped|proc)$/', $entry, $matches) !== 1) {
                continue; // not shell files this tree owns the names of
            }
            if (isset($this->rows[$matches[1]])) {
                continue; // still addressed by the table — not a corpse
            }
            $path = $this->directory . '/' . $entry;
            $mtime = @filemtime($path);
            if ($mtime !== false && (float) $mtime < $ceiling) {
                @unlink($path);
            }
        }

        $this->sweepDeadLaunchDirs(\microtime(true) - self::DEAD_LAUNCH_RETENTION_SECONDS);
    }

    /**
     * Remove SIBLING `launch-<pid>` directories whose launch is dead: a
     * crashed or finished launch leaves its whole directory behind, and its
     * id is never addressed again by any live table (the registry instance
     * died with its process). Death is proven by signal 0 ONLY when it
     * answers with `ESRCH` — without posix there is no honest way to tell a
     * dead pid from a live one, so the pass fails open and keeps everything.
     * Signal 0 answers false on `EPERM` too, and that pid is a REAL process
     * under another account: the directory belongs to something still
     * running, however foreign its owner, so the sweep keeps it. A live sibling's directory
     * is untouchable regardless of mtimes: its rows are being read RIGHT
     * NOW by another process this one cannot see. Past that gate, the same
     * retention ceiling as the file sweep applies, file by file; the
     * directory itself goes only once emptied (rmdir refuses non-empty,
     * which is the honest outcome when one fresh file spared the clock).
     *
     * A dead pid is not yet a dead launch: a process forked from it may still
     * run on its table, so a directory whose lease is held is kept too. Once
     * nobody holds it, the shells it records are orphans nobody can stop, and
     * they are killed BEFORE their files go, since the files are the only
     * record of them ({@see ShellProcessLedger}).
     */
    private function sweepDeadLaunchDirs(float $ceiling): void
    {
        if (!\function_exists('posix_kill')) {
            return;
        }
        $parent = @scandir(\dirname($this->directory));
        if ($parent === false) {
            return;
        }
        $own = \basename($this->directory);
        foreach ($parent as $entry) {
            if (!\is_string($entry) || \str_starts_with($entry, '.') || $entry === $own) {
                continue;
            }
            $path = \dirname($this->directory) . '/' . $entry;
            if (!\is_dir($path) || preg_match('/^launch-([1-9][0-9]*)$/', $entry, $m) !== 1) {
                continue; // not a launch directory this tree owns the name of
            }
            if (@posix_kill((int) $m[1], 0) !== false) {
                continue; // live launch — its table is reading those files now
            }
            if (\posix_get_last_error() !== (\defined('POSIX_ESRCH') ? \POSIX_ESRCH : 3)) {
                continue; // signal 0 failed for a reason other than no-such-process:
                // `EPERM` means the pid is a real process owned by someone else —
                // that launch is ALIVE, and its files are nobody's residue to take
            }
            $dirMtime = @filemtime($path);
            if ($dirMtime === false || (float) $dirMtime >= $ceiling) {
                continue; // recently touched: not yet dead weight
            }
            $ledger = ShellProcessLedger::claimAbandoned($path);
            if ($ledger === null) {
                continue; // a fork of that launch outlived it and still uses this
            }
            $ledger->reapAll();
            foreach ((array) @scandir($path) as $inner) {
                if (!\is_string($inner) || \str_starts_with($inner, '.')) {
                    continue;
                }
                $innerPath = $path . '/' . $inner;
                if (\is_file($innerPath) || self::pathIsFifo($innerPath)) {
                    $mtime = @filemtime($innerPath);
                    if ($mtime !== false && (float) $mtime < $ceiling) {
                        @unlink($innerPath);
                    }
                }
            }
            // The lease file goes last, and only from an otherwise empty
            // directory: what is left still needs it.
            $ledger->release(delete: \count(@scandir($path) ?: []) <= 3);
            @rmdir($path);
        }
    }

    /**
     * Is this path a named pipe (FIFO)? The interactive relay's `<id>.in` is a
     * FIFO, and {@see \is_file()} answers false for one, so the dead-launch
     * sweep needs a separate verdict to unlink it and reclaim the directory —
     * a leftover FIFO is the only thing that keeps a `launch-<pid>` dir from
     * being empty enough to rmdir.
     *
     * There is no `is_fifo()` in PHP core nor as an ext-posix function (a bare
     * call to it — the form this line once carried — is an uncaught
     * `Error: Call to undefined function is_fifo()`, `function_exists('is_fifo')`
     * being false everywhere; ext-posix only names the `POSIX_S_IFIFO` bit, and
     * its `posix_getstat()` is not portable). That fatal sat on the sweep loop,
     * so the first dead background shell whose directory held a FIFO took the
     * whole registry down with it. The verdict is the file-type nibble of the
     * inode mode read through {@see \fileperms()} instead: `S_IFIFO` (0x1000)
     * under the `S_IFMT` (0xF000) mask — the very bit `POSIX_S_IFIFO` names.
     * `clearstatcache()` first so a path the sweep already stat'd through
     * `is_file()` is answered from the inode rather than a possibly-stale cache.
     */
    private static function pathIsFifo(string $path): bool
    {
        \clearstatcache(true, $path);
        $perms = @\fileperms($path);

        return $perms !== false && ($perms & 0xF000) === 0x1000;
    }

    /**
     * One row with its LIVE state resolved, plus `ageSeconds`, the lifetime
     * verdict, and the `exitNote` a cap death is narrated with. Enforces the
     * max-lifetime wall on a live shell before answering.
     *
     * @return array<string, mixed>|null null when the id is not in the table, or when it belongs to a different owner
     */
    public function status(string $shellId, ?string $owner = null): ?array
    {
        $this->dropForkInheritedHandles();
        $row = $this->rows[$shellId] ?? null;
        if ($row === null) {
            return null;
        }
        // Checked before anything else reads the row: a foreign caller gets
        // the missing-id answer, and the id's real owner sees no side effect
        // (no lifetime enforcement, no observation) from the stranger's call.
        if (!self::rowVisible($row['owner'] ?? null, $owner)) {
            return null;
        }
        $row = $this->enforceLifetime($shellId, $row);
        $state = $this->observe($shellId, $row);
        $row['state'] = $state['state'];
        $row['exitCode'] = $state['exitCode'];
        // Derived on every status, never stored truth: the exit code or a
        // settled sink at/over the cap decides whether the cap narrative
        // applies, so a merged row that lost the note gets it back on the
        // first observation.
        $row['exitNote'] = ($state['exitCode'] === self::OUTPUT_LIMIT_EXIT_CODE || $this->sinkCapped($row))
            ? self::outputLimitNote()
            : null;
        $row['ageSeconds'] = \max(0.0, \microtime(true) - (float) $row['spawnedAt']);
        $row['outputHeldOpen'] = $this->outputHeldOpen($shellId, $row);
        $row['lifetimeRemainingSeconds'] = (int) \max(0.0, self::lifetimeOf($row) - $row['ageSeconds']);
        $this->rows[$shellId] = $row;

        return $row;
    }

    /**
     * Whether a finished shell's output is still held open by a process its
     * command left running. The recorders drop their done markers when the
     * last writer closes the pipe; the trailer stops waiting for them after
     * {@see SINK_DRAIN_SECONDS}, so a finished row without the markers and
     * with a living group is exactly that case.
     *
     * @param array<string, mixed> $row
     */
    private function outputHeldOpen(string $id, array $row): bool
    {
        if ($row['state'] !== 'finished' || $row['exitCode'] === null || ($row['interactive'] ?? false) === true) {
            return false;
        }
        $base = $this->directory . '/' . $id;

        return (!\is_file($base . '.outd') || !\is_file($base . '.errd')) && self::groupMemberAlive((int) $row['pid']);
    }

    /**
     * The output of one shell from `$cursor` forward — a TWO-PART token
     * `"<stdout offset>.<stderr offset>"`, one offset per stream, each
     * advancing in its own file. At most $maxBytes (clamped to
     * {@see MAX_READ_BYTES}, default {@see DEFAULT_READ_BYTES}) come back.
     * A bare integer is a legacy combined offset and decodes with today's
     * arithmetic (stdout first, the remainder stderr) — exact only while
     * stdout is frozen at decode time, which is precisely why the token
     * replaced it (a single global offset skipped stdout bytes
     * written after stderr had been read, and replayed those stderr
     * bytes). Only a DEFAULT fresh read is tail-wins: when its backlog
     * exceeds the budget the OLDEST bytes are skipped and `skippedBytes`
     * says how many. An explicit window or a threaded cursor paginates
     * without skipping — pagination never destroys unread output. The
     * returned `cursor` is the token just past the last byte handed back
     * for EACH stream; it never rewinds and never lies about position.
     * An offset past the end of a log that has since SHRUNK clamps to that
     * stream's true end; because the other stream's offset is its own, a
     * shrink can never strand unread bytes of it — the per-stream rule
     * absorbs what the old `lastStdoutSize` remap existed for (SHL-1).
     *
     * @return array{ok: bool, error?: string, stdout?: string, stderr?: string, cursor?: string, skippedBytes?: int, bytesAvailable?: int, state?: string, exitCode?: ?int, exitNote?: ?string, expired?: bool}
     */
    public function read(string $shellId, int|string $cursor = 0, ?int $maxBytes = null, ?string $owner = null): array
    {
        $this->dropForkInheritedHandles();
        $row = $this->status($shellId, $owner);
        if ($row === null) {
            return ['ok' => false, 'error' => 'no background shell ' . $shellId . ' is registered by this launch'];
        }
        $limit = $maxBytes === null ? self::DEFAULT_READ_BYTES : \max(0, \min(self::MAX_READ_BYTES, $maxBytes));

        $stdoutSize = (int) (@filesize((string) $row['stdoutPath']) ?: 0);
        $stderrSize = (int) (@filesize((string) $row['stderrPath']) ?: 0);
        // filesize() can only fail on a vanished sink; a vanished sink reads
        // as zero bytes, which is the honest "nothing there" answer.
        $available = $stdoutSize + $stderrSize;

        [$stdoutOffset, $stderrOffset, $isFresh] = self::decodeCursor($cursor, $stdoutSize, $stderrSize);

        $skipped = 0;
        if ($maxBytes === null && $isFresh && $available > $limit) {
            // Tail-wins applies to a DEFAULT fresh read: nobody chose a
            // window, and the newest output is the useful answer, so the
            // oldest bytes — stdout's head first, then stderr's — are
            // skipped and `skippedBytes` says how many. Once the caller
            // threads a cursor — or asks for an explicit window —
            // pagination owes every byte at or above the cursor; dropping
            // some to honour the budget would silently destroy unread
            // output. A huge backlog is simply walked with more steps.
            $skipped = $available - $limit;
            $stdoutOffset = \min($skipped, $stdoutSize);
            $stderrOffset = \max(0, \min($skipped - $stdoutSize, $stderrSize));
        }
        // The per-stream clamp: an offset past the end of a log that has
        // since shrunk restarts at that stream's true end, and the OTHER
        // stream keeps its own offset — nothing is stranded by arithmetic
        // against a file that no longer exists (collapses the old
        // global clamp and the SHL-1 `lastStdoutSize` remap into this).
        $stdoutOffset = \max(0, \min($stdoutOffset, $stdoutSize));
        $stderrOffset = \max(0, \min($stderrOffset, $stderrSize));

        $stdout = $this->sliceFrom((string) $row['stdoutPath'], $stdoutOffset, $limit);
        $stderrBudget = $limit - \strlen($stdout['bytes']);
        $stderr = $this->sliceFrom((string) $row['stderrPath'], $stderrOffset, $stderrBudget);
        // The answered cursor is the token just past the last byte handed
        // back in EACH file, recomputed from the per-file reads rather than
        // advanced from the entry offsets — the true end rather than a
        // fiction once a stream has shrunk. A window that only fits part of
        // stdout leaves stderr pending — the next step from the returned
        // token collects it. Advancing past unreturned bytes would silently
        // strand a stream.
        $nextCursor = $stdout['cursor'] . '.' . $stderr['cursor'];

        return [
            'ok' => true,
            'stdout' => $stdout['bytes'],
            'stderr' => $stderr['bytes'],
            'cursor' => $nextCursor,
            'skippedBytes' => $skipped,
            'bytesAvailable' => $available,
            'state' => (string) $row['state'],
            'exitCode' => $row['exitCode'],
            'exitNote' => $row['exitNote'] ?? null,
            'expired' => (bool) $row['expired'],
        ];
    }

    /**
     * Stop one shell: TERM to the group, a bounded grace, KILL to the same
     * the same group, then a bounded confirmation. Unknown ids answer
     * `found` false; an already-settled shell is a no-op success — the
     * ladder never signals a pid it has no claim on. `grouped` says whether
     * the recorded pid actually led a process group (false where the host
     * had no setsid at spawn — then `confirmed` speaks only of the wrapper).
     *
     * @return array{found: bool, wasRunning: bool, confirmed: bool, grouped: bool, exitCode: ?int, expired: bool}
     */
    public function stop(string $shellId, ?string $owner = null): array
    {
        $this->dropForkInheritedHandles();
        $row = $this->rows[$shellId] ?? null;
        // A foreign row is answered exactly like a missing one — the ladder
        // never runs on a shell the caller may not see, and the answer
        // carries no trace that the id exists at all.
        if ($row === null || !self::rowVisible($row['owner'] ?? null, $owner)) {
            return ['found' => false, 'wasRunning' => false, 'confirmed' => false, 'grouped' => false, 'exitCode' => null, 'expired' => false];
        }
        $wasRunning = $this->observe($shellId, $row)['state'] === 'running';
        $confirmed = true;
        if ($wasRunning) {
            // On disk too, and before the ladder (it can take seconds): a turn
            // child that stops a shell and then dies without writing its result
            // frame (Esc Esc, a crash) never brings the `stopped` mark home,
            // and the parent would announce the shell it stopped as an exit.
            // {@see takeEnded()} reads this.
            @touch(self::pathFor($this->directory, $shellId)['stopped']);
            $confirmed = $this->runKillLadder($shellId, (int) $row['pid']);
            $row['stopped'] = true;
            $this->rows[$shellId] = $row;
        }
        $settled = $this->status($shellId) ?? $row;

        return [
            'found' => true,
            'wasRunning' => $wasRunning,
            'confirmed' => $confirmed,
            'grouped' => (bool) ($settled['grouped'] ?? false),
            'exitCode' => $settled['exitCode'],
            'expired' => (bool) $settled['expired'],
        ];
    }

    /**
     * Kill every live shell (TERM→grace→KILL each) and release every
     * handle. The launch's teardown guarantee: no background child of this
     * registry survives it. Output files stay on disk for a post-mortem read.
     */
    public function teardown(): void
    {
        $this->dropForkInheritedHandles();
        $this->endShells(array_map('strval', array_keys($this->rows)));
        foreach ($this->handles as $process) {
            if (\is_resource($process)) {
                @proc_terminate($process);
            }
        }
        // Drop the map; each resource closes with its last reference. NOT
        // proc_close(): reaping belongs to the launch's wait machinery, and a
        // blocking close here would couple teardown to a child's schedule.
        $this->handles = [];
        $this->reapShellsWithoutRows();
        // A launch that started shells also reclaims its dead siblings on the
        // way out, not only when a later launch starts its next shell: lane
        // daemons start a shell or two and exit, so waiting for "the next
        // start" let their directories pile up. Only a launch that owns a
        // directory here sweeps, so a teardown with nothing started touches
        // no disk.
        if (\is_dir($this->directory)) {
            $this->sweepDeadLaunchDirs(\microtime(true) - self::DEAD_LAUNCH_RETENTION_SECONDS);
        }
    }

    /**
     * Work for forked agent run $scope from here on. Called in the fork,
     * whose copy of this table came with the parent's rows: those are the
     * parent's shells, and {@see endAgentScope()} leaves them alone.
     *
     * A run forked from inside another run is recorded under both, so ending
     * the outer one finds the inner one's shells as well.
     */
    public function beginAgentScope(string $scope): void
    {
        $this->agentScope = $this->agentScope === null ? $scope : $this->agentScope . '/' . $scope;
        $this->idsBeforeScope = $this->ids();
    }

    /**
     * End every shell this agent run started, itself or through a tool child
     * whose rows were merged back. The rows of a forked agent never reach its
     * parent, so nobody could read or stop these shells afterwards.
     */
    public function endAgentScope(): void
    {
        if ($this->agentScope === null) {
            return;
        }
        $this->dropForkInheritedHandles();
        $this->endShells(\array_values(\array_diff($this->ids(), $this->idsBeforeScope)));
        $this->agentScope = null;
    }

    /**
     * The parent's half, for an agent that was killed before it could run
     * {@see endAgentScope()}: kill what the directory records for $scope.
     * Costs one directory read when the agent left nothing.
     */
    public function reapAgentScope(string $scope): void
    {
        $this->ledger->reapScope($this->agentScope === null ? $scope : $this->agentScope . '/' . $scope);
    }

    /**
     * Kill the shells this launch's directory records but its table never
     * learned of: a forked turn that was killed mid-run took its rows with
     * it. Skipped while a fork of this launch is still using the directory.
     */
    private function reapShellsWithoutRows(): void
    {
        if ($this->ownerPid !== \getmypid()) {
            return;
        }
        // Released first: this process's own share would block the claim.
        $this->ledger->release();
        $claim = ShellProcessLedger::claimAbandoned($this->directory);
        $claim?->reapAll();
        $claim?->release();
    }

    /**
     * Stop $ids and leave no member of their groups alive.
     *
     * @param list<string> $ids
     */
    private function endShells(array $ids): void
    {
        foreach ($ids as $id) {
            $this->stop($id);
        }
        // Final group sweep: a row can look settled (leader reaped, even an
        // exit file written by a `cmd & exit 0` shape) while members of its
        // group outlive it — TERM-proof or merely orphaned. The teardown
        // guarantee is about the GROUP: no background process of this
        // registry survives the launch, so every still-living group gets a
        // KILL after the polite pass, unconditionally. The kill goes through
        // signalShellGroup() so a CORPSE leader — fully reaped, invisible to
        // posix_getpgid() — cannot route it into ESRCH and strand the
        // members the census just proved alive (MAJOR-2).
        foreach ($ids as $id) {
            $pid = (int) ($this->rows[$id]['pid'] ?? 0);
            if ($pid > 0 && self::groupMemberAlive($pid)) {
                self::signalShellGroup($pid, 9);
            }
        }
    }

    /** @return list<string> the ids in the table, insertion order */
    public function ids(): array
    {
        return array_map('strval', array_keys($this->rows));
    }

    /**
     * The ids one caller may see — its own rows plus the untagged ones —
     * in insertion order. This is the whole visibility law read as a list:
     * a null `$owner` (a caller bound to no session) sees every row, which
     * is what keeps the launch's own tools, panels, and teardown working
     * for a row started before the first session existed.
     *
     * @return list<string>
     */
    public function ownedBy(?string $owner): array
    {
        $ids = [];
        foreach ($this->rows as $id => $row) {
            if (self::rowVisible($row['owner'] ?? null, $owner)) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }

    /**
     * Whether session $owner has a shell whose end {@see takeEnded()} has not
     * yet handed over. Reads only the in-memory table (no exit file, no
     * kernel probe), so a caller may ask it on every message: the TUI keeps
     * its background poll armed on this answer, and the poll is what calls
     * {@see takeEnded()}.
     */
    public function hasUnannouncedFor(string $owner): bool
    {
        $this->endsListenedFor[$owner] = true;
        foreach ($this->rows as $id => $row) {
            if ($this->announceable((string) $id, $row, $owner)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The shells of session $owner that have ended since the last call, each
     * handed over exactly once, so the session that started them can be told
     * without polling (Bash's `run_in_background` promises that). Only rows
     * tagged with $owner itself are handed over: the table is shared by
     * every tab of the launch, and an untagged row belongs to no session in
     * particular. A shell `ShellStop` (or `/shells stop`) ended is never
     * handed over, since whoever stopped it already knows; a row from before
     * this table was built is never handed over.
     *
     * The caller asks only while no turn is running: a turn that runs in a
     * forked child brings its rows — the shells it started and the `stopped`
     * marks of the ones it stopped — home only when it settles, so a stop
     * made mid-turn is not yet visible here.
     *
     * Each answer is the {@see status()} row plus its `id`, the last
     * {@see END_TAIL_BYTES} of each stream (`stdoutTail`, `stderrTail`,
     * invalid UTF-8 replaced) and the full sizes (`stdoutBytes`,
     * `stderrBytes`). `status()` also enforces the lifetime wall here, so a
     * shell past it is killed and handed over as `expired`.
     *
     * @return list<array<string, mixed>>
     */
    public function takeEnded(string $owner): array
    {
        $this->dropForkInheritedHandles();
        $this->endsListenedFor[$owner] = true;
        $ended = [];
        foreach (array_keys($this->rows) as $key) {
            $id = (string) $key;
            if (!$this->announceable($id, $this->rows[$id], $owner)) {
                continue;
            }
            if (is_file(self::pathFor($this->directory, $id)['stopped'])) {
                $this->rows[$id]['stopped'] = true; // stopped by a copy whose mark never came home
                continue;
            }
            $row = $this->status($id, $owner);
            if ($row === null || !self::hasEnded($row)) {
                continue;
            }
            $this->announced[$id] = true;
            $stdoutBytes = (int) (@filesize((string) $row['stdoutPath']) ?: 0);
            $stderrBytes = (int) (@filesize((string) $row['stderrPath']) ?: 0);
            $ended[] = ['id' => $id] + $row + [
                'stdoutTail' => self::tailOf((string) $row['stdoutPath'], $stdoutBytes),
                'stderrTail' => self::tailOf((string) $row['stderrPath'], $stderrBytes),
                'stdoutBytes' => $stdoutBytes,
                'stderrBytes' => $stderrBytes,
            ];
        }

        return $ended;
    }

    /**
     * Whether this launch tells session $owner when its background shells
     * end: true once the TUI's background poll has asked for that owner
     * ({@see hasUnannouncedFor()}, {@see takeEnded()}), which it does on
     * every message, so before any of the session's turns is described.
     */
    public function endsAreAnnouncedFor(?string $owner): bool
    {
        return $owner !== null && isset($this->endsListenedFor[$owner]);
    }

    /**
     * A row {@see takeEnded()} may still hand over: tagged with $owner, not
     * handed over yet, not stopped by a caller, and spawned by this table's
     * lifetime rather than restored from an earlier launch.
     *
     * @param array<string, mixed> $row
     */
    private function announceable(string $id, array $row, string $owner): bool
    {
        return !isset($this->announced[$id])
            && ($row['stopped'] ?? false) !== true
            && (float) ($row['spawnedAt'] ?? 0.0) >= $this->bornAt
            && ($row['owner'] ?? null) === $owner;
    }

    /**
     * Whether an observed row has ended. `unknown` counts as ended only where
     * the host can probe processes at all: with ext-posix, `observe()` says
     * `unknown` when no exit file landed and no member of the group is
     * alive, i.e. the wrapper itself was killed; without it, `unknown` is all
     * it can ever say about a live shell.
     *
     * @param array<string, mixed> $row
     */
    private static function hasEnded(array $row): bool
    {
        return match ($row['state'] ?? null) {
            'finished' => true,
            'unknown' => \function_exists('posix_kill') || ($row['expired'] ?? false) === true,
            default => false,
        };
    }

    /** The last {@see END_TAIL_BYTES} of the sink at $path ($size bytes long), invalid UTF-8 replaced. */
    private static function tailOf(string $path, int $size): string
    {
        if ($size <= 0) {
            return '';
        }
        $bytes = @file_get_contents($path, false, null, \max(0, $size - self::END_TAIL_BYTES));
        if (!\is_string($bytes) || $bytes === '') {
            return '';
        }

        return \mb_scrub($bytes, 'UTF-8');
    }

    /**
     * The visibility law in one place: a row is visible to a caller when
     * the row carries no owner, the caller carries none, or the two are the
     * same session. Ownership is a CLAIM, never a lock — it scopes answers,
     * not teardown.
     */
    private static function rowVisible(?string $rowOwner, ?string $caller): bool
    {
        return $rowOwner === null || $caller === null || $rowOwner === $caller;
    }

    /**
     * The plain-array payload for the fork boundary: scalars only, by
     * construction (no handles — those live in the local `$handles` map).
     *
     * @return array<string, array<string, mixed>>
     */
    public function toArray(): array
    {
        return $this->rows;
    }

    /**
     * Fold an export from a forked child (or the same export again —
     * idempotent by the laws below). A row that reports an exit code beats
     * one that does not; among equally informed rows the later `spawnedAt`
     * wins. Malformed rows are skipped, never fatal.
     *
     * @param mixed $payload
     */
    public function merge(mixed $payload): void
    {
        if (!\is_array($payload)) {
            return;
        }
        foreach ($payload as $id => $row) {
            if (!\is_string($id) || !\is_array($row)) {
                continue;
            }
            $clean = $this->parseRow($id, $row);
            if ($clean === null) {
                continue;
            }
            $current = $this->rows[$id] ?? null;
            if ($current !== null) {
                // A stop or an expiry either copy saw is never undone by the
                // other: the end announcement reads `stopped` to stay quiet
                // about a shell its caller ended, whichever copy won.
                $winner = $this->rowWins($clean, $current) ? $clean : $current;
                $winner['stopped'] = $clean['stopped'] === true || ($current['stopped'] ?? false) === true;
                $winner['expired'] = $clean['expired'] === true || ($current['expired'] ?? false) === true;
                // A forked turn sends its whole table home, so a copy that
                // missed a human `ShellSend` made during the turn must not
                // roll back the input count or stamp.
                $winner['humanInputs'] = max((int) ($clean['humanInputs'] ?? 0), (int) ($current['humanInputs'] ?? 0));
                $stamps = array_filter([$clean['lastInputAt'] ?? null, $current['lastInputAt'] ?? null], static fn ($at): bool => $at !== null);
                $winner['lastInputAt'] = $stamps === [] ? null : (float) max($stamps);
                $this->rows[$id] = $winner;

                continue;
            }
            $this->rows[$id] = $clean;
        }
        // Adopting a row makes this process a user of the directory: the
        // child that started the shell is about to exit with its share.
        if ($this->rows !== [] && \is_dir($this->directory)) {
            $this->ledger->hold();
        }
        // Two children each at the cap could merge past it; trim the oldest
        // SETTLED rows, and stop rather than evicting a live shell.
        while (\count($this->rows) > self::MAX_SHELLS && $this->evictOldestSettled()) {
        }
    }

    /**
     * Drop this process's handle copies for $ids. Wired through
     * {@see dropForkInheritedHandles()} on entry to every public method from
     * a pid other than the one that spawned: after a fork, both processes'
     * copies point at the same kernel children, and a copy its holder never
     * spawned can honestly neither be waited (one waitpid, either process)
     * nor be terminated without reaching into the owner's child. The owner
     * keeps its handles; every later non-owner entry forgets again, cheaply
     * and idempotently.
     *
     * @param list<string> $ids
     */
    public function forgetHandles(array $ids): void
    {
        foreach ($ids as $id) {
            unset($this->handles[$id]);
        }
    }

    /**
     * The fork door every public entry passes through: when the calling
     * process is not the one that performed the spawns this copy records,
     * the handle map holds duplicated `proc_open()` resources inherited at
     * fork — neither waitable nor terminable from here without racing the
     * owner — so the copies are dropped before anything is read. Idempotent
     * for the owner itself, which is the common path.
     */
    private function dropForkInheritedHandles(bool $adoptingSpawn = false): void
    {
        if ($this->ownerPid === \getmypid()) {
            return;
        }
        $this->forgetHandles($this->localIds());
        if ($adoptingSpawn) {
            // A child that SPAWNS through this copy legitimately owns its
            // own handles; adopting keeps its fresh shell observable here.
            $this->ownerPid = \getmypid();
        }
    }

    /** The ids whose spawn this process itself performed (handle present). */
    public function localIds(): array
    {
        return array_map('strval', array_keys($this->handles));
    }

    /**
     * Resolve a row's live state without claiming more than this process can
     * see, in strict order of authority:
     *
     *  1. a settled `exitCode` already on the row — final, never re-observed;
     *  2. the exit FILE — the durable marker the wrapper writes; its contents
     *     are the code;
     *  3. a live local handle — `proc_get_status()` PEELS without reaping;
     *     `running === false` settles the row;
     *  4. no handle and no exit file: `kill(pid, 0)` answers, but a ZOMBIE
     *     answers signal 0 too, so an exited-but-unreaped child reads as
     *     "running" until the launch reaps it — the honest limit of
     *     file-based bookkeeping, written down rather than papered over.
     *
     * THE EXIT FILE IS THE WRAPPER'S TRUTH, NOT THE GROUP'S (documented
     * boundary, deliberate): route 2 settles the row WITHOUT a member check,
     * so a `nohup X & exit 0` shape answers `finished` while X keeps running
     * inside the group — stop() on such a row is a no-op by design and cannot
     * reach X. The launch-wide sweep in teardown() is the backstop that kills
     * the orphaned group; the member census lives on the handle route (3),
     * where the wrapper's own death is exactly the moment being judged.
     *
     * @param array<string, mixed> $row
     * @return array{state: string, exitCode: ?int}
     */
    private function observe(string $id, array $row): array
    {
        if (isset($row['exitCode']) && \is_int($row['exitCode'])) {
            return ['state' => 'finished', 'exitCode' => (int) $row['exitCode']];
        }
        $code = $this->readExitFile($row);
        if ($code !== null) {
            $this->settle($id, $code);
            $row['exitCode'] = $code;

            return ['state' => 'finished', 'exitCode' => $code];
        }
        $handle = $this->handles[$id] ?? null;
        if (\is_resource($handle)) {
            $status = @proc_get_status($handle);
            if (\is_array($status)) {
                if ($status['running'] === false) {
                    // Exited under our hands; the wrapper still wrote the
                    // exit file first (it precedes the exit), but read it
                    // directly — the code is what the answer needs. A DEAD
                    // LEADER IS NOT THE SHELL: the unit of life is the
                    // process group, and a member that survived the leader
                    // keeps the shell running (MAJOR-1: leader-only death
                    // let TERM-proof members outlive every later signal).
                    $code = $this->readExitFile($row);
                    if ($code === null && self::groupMemberAlive((int) $row['pid'])) {
                        return ['state' => 'running', 'exitCode' => null];
                    }

                    return ['state' => 'finished', 'exitCode' => $code];
                }

                return ['state' => 'running', 'exitCode' => null];
            }
            // 'unknown' — someone else reaped our child; fall through to the
            // env-level answers rather than claim a state we cannot see.
            unset($this->handles[$id]);
        }
        if (\function_exists('posix_kill')) {
            $leader = @posix_kill((int) $row['pid'], 0);

            return ['state' => ($leader || self::groupMemberAlive((int) $row['pid'])) ? 'running' : 'unknown', 'exitCode' => null];
        }

        return ['state' => 'unknown', 'exitCode' => null];
    }

    /**
     * TERM the group, grace, KILL the group, grace. Confirmation is GROUP
     * death, never leader death: the recorded pid leads a process group, and
     * a member that traps TERM outlives its leader — a ladder that accepted
     * "the wrapper exited" would report a shell as stopped while a trapped
     * survivor kept running, unreachable by anything afterwards (the group
     * id points at a dead leader). The ladder is given the leader PID, never
     * the recorded pgid: terminatePid() takes a pid and consults
     * posix_getpgid() itself, and because spawnSpec makes the child's pid its
     * group id, passing the leader pid IS the group kill. (Feeding it the
     * pgid as if it were a pid looks identical and signals nobody.) A fully
     * reaped leader blinds that consult — the rungs therefore go through
     * {@see signalShellGroup()}, which falls back to the direct group signal
     * the moment the member census proves the group is live (MAJOR-2).
     */
    private function runKillLadder(string $id, int $pid): bool
    {
        self::signalShellGroup($pid, 15);
        $confirmed = $this->awaitGroupDeath($id, $pid, self::TERM_GRACE_SECONDS);
        if (!$confirmed) {
            self::signalShellGroup($pid, 9);
            $confirmed = $this->awaitGroupDeath($id, $pid, self::TERM_GRACE_SECONDS);
        }

        // Interactive backstop: the row's pid is the RELAY, and a shell on
        // its pty leads a separate session (the controlling-terminal shim
        // setsid's it). A relay that died by SIGKILL closes the master and
        // the kernel hangs the session up — but a shell that traps or
        // ignores SIGHUP outlives that, so the recorded pty pid from
        // <id>.pid gets the same two-rung ladder. With the relay gone this
        // is the ONLY handle on the session (the Darwin risk paragraph:
        // no /proc census there either).
        $ptyPid = $this->ptyChildPid($id);
        if ($ptyPid !== null && self::groupMemberAlive($ptyPid)) {
            self::signalShellGroup($ptyPid, 15);
            if (!$this->awaitGroupDeath($id, $ptyPid, self::TERM_GRACE_SECONDS)) {
                self::signalShellGroup($ptyPid, 9);
                $confirmed = $confirmed && $this->awaitGroupDeath($id, $ptyPid, self::TERM_GRACE_SECONDS);
            }
        }

        return $confirmed;
    }

    /**
     * The pty child pid a settled relay recorded, or null for a row that is
     * not interactive or whose relay never got far enough to write the
     * handle. Read fresh every time on purpose: the file IS the spawn-time
     * record (ISS-014's "record at spawn" law, discharged by the relay
     * before it serves any input), and re-reading costs one stat while a
     * cached copy would go stale across the fork boundary this registry
     * already lives behind.
     */
    private function ptyChildPid(string $id): ?int
    {
        $row = $this->rows[$id] ?? null;
        if ($row === null || ($row['interactive'] ?? false) !== true) {
            return null;
        }
        $path = $row['ptyPidPath'] ?? null;
        if (!\is_string($path) || $path === '') {
            return null;
        }
        $raw = @file_get_contents($path);
        if (!\is_string($raw)) {
            return null;
        }
        $pid = (int) trim($raw);

        return $pid > 0 ? $pid : null;
    }

    /**
     * Signal the shell's process group, surviving a corpse leader.
     *
     * The documented route (terminatePid) group-kills only while
     * posix_getpgid() still answers $pid === $pid; once the leader has been
     * fully reaped both its pgid lookup and its per-pid signal answer ESRCH,
     * and TERM-proof members outlive every rung the launch fires. When that
     * route delivers nothing, {@see groupMemberAlive()} is the proof that
     * live processes still carry $pid as their pgid — so the group gets the
     * signal directly. A group with no proven members is never signalled:
     * the recorded pid may already belong to a stranger, and pgid -X could
     * alias pid X on a kill.
     */
    private static function signalShellGroup(int $pid, int $signal): void
    {
        if (ProcessContainment::terminatePid($pid, $signal)) {
            return;
        }
        if ($pid > 0 && \function_exists('posix_kill') && self::groupMemberAlive($pid)) {
            @posix_kill(-$pid, $signal);
        }
    }

    /**
     * Poll until NO live (non-zombie) member of the shell's process group
     * remains. A zombie leader holds the group id in `kill(-pgid, 0)`
     * answers, so the Linux path reads /proc and discounts state Z; the
     * fallback (no /proc) probes the group with signal 0. The exit file is
     * DELIBERATELY not consulted here: it proves the wrapper finished, not
     * that the group died (a `nohup X & exit 0` writes one with X alive —
     * the boundary documented on observe()), and accepting it would stop the
     * ladder early and strand exactly the members the confirmation exists
     * to catch.
     *
     * The leader counts too while it has not made its group yet: a shell
     * stopped right after its start is no member of any group with its pid.
     */
    private function awaitGroupDeath(string $id, int $pid, float $budgetSeconds): bool
    {
        $deadline = \microtime(true) + $budgetSeconds;
        while (true) {
            $alive = isset($this->rows[$id]) && (self::groupMemberAlive($pid) || $this->leaderRuns($id, $pid));
            if (!$alive || \microtime(true) >= $deadline) {
                return !$alive;
            }
            $this->sleep(self::STOP_POLL_SECONDS);
        }
    }

    private function leaderRuns(string $id, int $pid): bool
    {
        $handle = $this->handles[$id] ?? null;
        $status = \is_resource($handle) ? @proc_get_status($handle) : false;

        return \is_array($status) && $status['running'] && $status['pid'] === $pid;
    }

    /**
     * True while at least one NON-ZOMBIE process carries $pgid as its
     * process group. /proc scan on Linux (a zombie must not keep a dead
     * shell "alive"); signal-0 group probe elsewhere.
     */
    private static function groupMemberAlive(int $pgid): bool
    {
        if (\is_dir('/proc')) {
            foreach ((array) @\scandir('/proc') as $entry) {
                if ($entry === '' || $entry[0] === '.' || !\ctype_digit($entry)) {
                    continue;
                }
                $stat = @\file_get_contents('/proc/' . $entry . '/stat');
                if (!\is_string($stat)) {
                    continue; // vanished mid-scan
                }
                // comm may contain spaces: parse AFTER the last ')'.
                $close = \strrpos($stat, ')');
                if ($close === false) {
                    continue;
                }
                $fields = \explode(' ', \trim(\substr($stat, $close + 1)));
                // fields after comm: state ppid pgid ...
                if (($fields[0] ?? '') !== 'Z' && (int) ($fields[2] ?? -1) === $pgid) {
                    return true;
                }
            }

            return false;
        }

        return \function_exists('posix_kill') && @posix_kill(-$pgid, 0);
    }

    /**
     * Enforce the wall on a live shell: past {@see MAX_LIFETIME_SECONDS} the
     * ladder runs and the row is stamped expired. A settled row is returned
     * untouched. NOTE the recursion guard: enforceLifetime may ONLY be
     * called from a path that has already observed the row through a route
     * that does NOT itself re-enforce — observe() never calls this, and
     * liveCount() counts without status().
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function enforceLifetime(string $id, array $row): array
    {
        if ($row['expired'] === true) {
            return $row;
        }
        if ($this->observe($id, $row)['state'] !== 'running') {
            return $row;
        }
        if (\microtime(true) - (float) $row['spawnedAt'] <= self::lifetimeOf($row)) {
            return $row;
        }
        $this->runKillLadder($id, (int) $row['pid']);
        $row['expired'] = true;
        $this->rows[$id] = $row;

        return $row;
    }

    /**
     * Turn the cursor a caller threaded into a pair of per-stream offsets.
     * The token `"<out>.<err>"` carries each stream's own
     * offset; a bare integer — or digit string — is a pre-upgrade combined
     * offset decoded with today's arithmetic (stdout first, the remainder
     * stderr), which keeps a cursor threaded before the upgrade working on
     * a frozen stdout and is exact only there. An unparsable cursor starts
     * fresh at zero rather than silently picking a position. The third
     * element says whether the read is FRESH (both offsets at zero), which
     * is the only read the tail-wins default may serve.
     *
     * @return array{0: int, 1: int, 2: bool}
     */
    private static function decodeCursor(int|string $cursor, int $stdoutSize, int $stderrSize): array
    {
        if (\is_string($cursor) && \preg_match('/^\s*(\d+)\.(\d+)\s*$/', $cursor, $parts) === 1) {
            $out = (int) $parts[1];
            $err = (int) $parts[2];
            return [$out, $err, $out === 0 && $err === 0];
        }
        $combined = \is_int($cursor)
            ? \max(0, $cursor)
            : (\preg_match('/^\s*\d+\s*$/', $cursor) === 1 ? (int) \trim($cursor) : 0);

        return [\min($combined, $stdoutSize), \max(0, \min($combined - $stdoutSize, $stderrSize)), $combined === 0];
    }

    /**
     * Read up to $limit bytes of $path starting at $cursor.
     *
     * @return array{bytes: string, cursor: int}
     */
    private function sliceFrom(string $path, int $cursor, int $limit): array
    {
        $size = (int) (@filesize($path) ?: 0);
        if ($limit <= 0 || $cursor >= $size) {
            return ['bytes' => '', 'cursor' => $cursor];
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false || @fseek($handle, $cursor) !== 0) {
            if (\is_resource($handle ?? null)) {
                fclose($handle);
            }

            return ['bytes' => '', 'cursor' => $cursor];
        }
        $bytes = (string) @fread($handle, $limit);
        $read = ftell($handle);
        fclose($handle);

        return ['bytes' => $bytes, 'cursor' => \is_int($read) ? $read : $cursor + \strlen($bytes)];
    }

    /**
     * Create the 0600 sinks BEFORE proc_open runs (proc_open's file mode
     * would create them under the process umask instead). `fopen 'xb'`
     * refuses to follow a planted link at the target name; an existing file
     * from a crashed predecessor is re-settled, not followed.
     *
     * @param array{stdout: string, stderr: string, exit: string} $paths
     */
    private function sinkFiles(array $paths): ?string
    {
        PrivateDir::ensure($this->directory, 'background shell registry');
        foreach ([$paths['stdout'], $paths['stderr'], $paths['exit']] as $path) {
            $handle = @fopen($path, 'xb');
            if ($handle === false) {
                if (is_file($path)) {
                    @chmod($path, self::FILE_MODE);
                    continue;
                }

                return 'cannot create the output file ' . $path;
            }
            @chmod($path, self::FILE_MODE);
            fclose($handle);
        }

        return null;
    }

    /**
     * The file set one shell id owns inside a launch directory. Public and
     * static because the interactive relay ({@see PtyRelay}) is a separate
     * process that receives only the directory and the id on its argv, and
     * must derive the very same names — one spelling for both sides, since a
     * relay inventing its own paths is how a sweep starts orphaning files a
     * row still addresses. The three plain-path sinks plus the interactive
     * trio: `.pid` (the pty child's pid, the registry's kill-ladder handle),
     * `.in` (the FIFO the model's keystrokes arrive through), and `.cmd`
     * (the staged command file, read and unlinked by the relay before the
     * shell ever starts — no command text on argv or environ).
     *
     * @return array{stdout: string, stderr: string, exit: string, ptyPid: string, in: string, cmd: string, stopped: string}
     */
    public static function pathFor(string $directory, string $id): array
    {
        return [
            'stdout' => $directory . '/' . $id . '.out',
            'stderr' => $directory . '/' . $id . '.err',
            'exit' => $directory . '/' . $id . '.exit',
            'ptyPid' => $directory . '/' . $id . '.pid',
            'in' => $directory . '/' . $id . '.in',
            'cmd' => $directory . '/' . $id . '.cmd',
            'stopped' => $directory . '/' . $id . '.stopped',
        ];
    }

    /** Collision-checked id mint; 4 random hex bytes against a 64-row table cannot practically collide, and a hit simply mints again. */
    private function mintId(): string
    {
        for ($attempt = 0; $attempt < 8; ++$attempt) {
            $id = 'sh-' . bin2hex(random_bytes(4));
            if (!isset($this->rows[$id])) {
                return $id;
            }
        }

        throw new \RuntimeException('BackgroundShellRegistry: cannot mint a free shell id');
    }

    /**
     * @param array<string, mixed> $candidate
     * @param array<string, mixed> $current
     */
    private function rowWins(array $candidate, array $current): bool
    {
        $candidateInformed = $candidate['exitCode'] !== null || $candidate['stopped'] === true || $candidate['expired'] === true;
        $currentInformed = $current['exitCode'] !== null || $current['stopped'] === true || $current['expired'] === true;
        if ($candidateInformed !== $currentInformed) {
            return $candidateInformed;
        }

        return (float) $candidate['spawnedAt'] >= (float) $current['spawnedAt'];
    }

    /**
     * Validate a merged row at the boundary; a malformed row is dropped, and
     * nothing downstream re-checks what this accepted. The PATHS must be the
     * ones this tree derives for the id — an export naming files elsewhere
     * describes a shell this launch can neither read nor kill truthfully.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private function parseRow(string $id, array $row): ?array
    {
        if (preg_match('/^sh-[0-9a-f]{8}$/', $id) !== 1) {
            return null;
        }
        foreach (['pid', 'pgid'] as $field) {
            if (!isset($row[$field]) || !\is_int($row[$field]) || $row[$field] <= 0) {
                return null;
            }
        }
        $paths = self::pathFor($this->directory, $id);
        foreach (['stdoutPath' => $paths['stdout'], 'stderrPath' => $paths['stderr'], 'exitPath' => $paths['exit']] as $field => $expected) {
            if (($row[$field] ?? null) !== $expected) {
                return null;
            }
        }
        if (!isset($row['spawnedAt']) || !(\is_float($row['spawnedAt']) || \is_int($row['spawnedAt']))) {
            return null;
        }
        $exitCode = $row['exitCode'] ?? null;
        if ($exitCode !== null && !\is_int($exitCode)) {
            return null;
        }
        $interactive = ($row['interactive'] ?? false) === true;
        $cols = null;
        $rows = null;
        $ptyPidPath = null;
        $inPath = null;
        if ($interactive) {
            // An interactive row that loses its geometry or its relay paths
            // describes a shell this launch can neither size nor feed —
            // dropped whole, the same law the three plain paths obey.
            if (!isset($row['cols'], $row['rows']) || !\is_int($row['cols']) || !\is_int($row['rows'])
                || $row['cols'] <= 0 || $row['rows'] <= 0
                || ($row['ptyPidPath'] ?? null) !== $paths['ptyPid']
                || ($row['inPath'] ?? null) !== $paths['in']) {
                return null;
            }
            $cols = (int) $row['cols'];
            $rows = (int) $row['rows'];
            $ptyPidPath = $paths['ptyPid'];
            $inPath = $paths['in'];
        }
        $lastInputAt = $row['lastInputAt'] ?? null;
        if ($lastInputAt !== null && !(\is_float($lastInputAt) || \is_int($lastInputAt))) {
            $lastInputAt = null; // a stamped clock is an optimisation, never authority
        }

        return [
            'label' => \is_string($row['label'] ?? null) ? $row['label'] : '',
            // An export that predates the tag, or a forged one that omits
            // it, arrives untagged — visible to all, the same conservative
            // answer the `grouped` paragraph below makes for the group law.
            'owner' => (isset($row['owner']) && \is_string($row['owner']) && $row['owner'] !== '') ? $row['owner'] : null,
            'pid' => (int) $row['pid'],
            'pgid' => (int) $row['pgid'],
            // A row that predates this field, or a forged one that omits it,
            // loses the group promise — the conservative answer, since the
            // flag only ever widens what a confirmed stop claims.
            'grouped' => ($row['grouped'] ?? false) === true,
            'stdoutPath' => $paths['stdout'],
            'stderrPath' => $paths['stderr'],
            'exitPath' => $paths['exit'],
            'spawnedAt' => (float) $row['spawnedAt'],
            'lifetimeSeconds' => self::lifetimeOf($row),
            'exitCode' => $exitCode,
            'stopped' => ($row['stopped'] ?? false) === true,
            'expired' => ($row['expired'] ?? false) === true,
            // The interactive family: a row that predates it (or a plain
            // row) reads as the plain shell it is — every key defaulted,
            // because send() and the kill-ladder backstop gate on the flag.
            'interactive' => $interactive,
            'cols' => $cols,
            'rows' => $rows,
            'ptyPidPath' => $ptyPidPath,
            'inPath' => $inPath,
            'lastInputAt' => $lastInputAt === null ? null : (float) $lastInputAt,
            'humanInputs' => isset($row['humanInputs']) && \is_int($row['humanInputs']) ? $row['humanInputs'] : 0,
        ];
    }

    /** Evict the oldest settled row; false when every row is live (the cap goes advisory, never lethal). */
    private function evictOldestSettled(): bool
    {
        // A settled row whose end was already announced (or never will be:
        // stopped) goes first, so an end still waiting for its session to be
        // idle is not evicted before it is told.
        foreach ([true, false] as $toldOnly) {
            foreach ($this->rows as $id => $row) {
                if ($toldOnly && !isset($this->announced[(string) $id]) && $row['stopped'] !== true) {
                    continue;
                }
                if ($row['exitCode'] !== null || $row['stopped'] === true || $row['expired'] === true) {
                    // Settled says the wrapper ended, not the group: a member
                    // may be left, and with the row goes the last thing
                    // teardown() could have found it by.
                    $this->ledger->reap((string) $id);
                    unset($this->rows[$id]);

                    return true;
                }
            }
        }

        return false;
    }

    private function settle(string $id, int $code): void
    {
        if (isset($this->rows[$id])) {
            $this->rows[$id]['exitCode'] = $code;
        }
    }

    /** The code the wrapper wrote, or null while the file is absent or empty. */
    private function readExitFile(array $row): ?int
    {
        $raw = @file_get_contents((string) $row['exitPath']);
        if ($raw === false || trim($raw) === '') {
            return null;
        }
        if (preg_match('/^-?\d+$/', trim($raw)) !== 1) {
            return null;
        }

        return (int) trim($raw);
    }

    private function sleep(float $seconds): void
    {
        $sleeper = $this->sleeper;
        if ($sleeper !== null) {
            $sleeper($seconds);

            return;
        }
        \usleep((int) ($seconds * 1_000_000));
    }

    private static function sanitizeSessionId(string $id): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]/', '-', $id) ?? '';
        $clean = trim($clean, '.-');

        return $clean === '' ? 'session' : substr($clean, 0, 64);
    }
}
