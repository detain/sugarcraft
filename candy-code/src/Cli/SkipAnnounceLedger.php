<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

/**
 * The skip/override/frontmatter report ledger family C froze (v4 S1b split,
 * W7-D C4), now one object behind one static slot on {@see LaunchContext}
 * (D22-L4, plan :250).
 *
 * The shape is the one family A adjudicated at L1 ({@see LaunchOverrides}),
 * family B repeated at L2 ({@see ServiceMemoShelf}) and family D confirmed
 * at L3 ({@see TrustPolicyLedger}): a final holder with private, deliberately
 * NOT-static properties, reached from ONE accessor on {@see LaunchContext}
 * behind ONE static slot, with the doors keeping their names while the folds
 * live here — each door body a single forwarding line.
 *
 * WHY THE SINGLE SLOT IS THE FORK-SAFETY CONTRACT: family C collects launch
 * notices inside the builders and drains them in the launch tail, and the
 * worker pool forks between those moments. The slot is process memory, so a
 * child forked AFTER the parent populated the ledger sees that state at fork
 * instant exactly as it saw the flat statics before the move, and
 * copy-on-write keeps the child's later writes child-local — the whole
 * family reaching the ledger through this one accessor is the migration's
 * visibility-equivalence proof (the wave probe's 2026-12-10 verdict — these
 * memos had to survive a root re-mint — is answered the same way the one
 * slot answers it for B and D: install before collection, or, as today,
 * nobody installs at all).
 *
 * Unlike {@see ServiceMemoShelf} these keys are paths, command names and
 * audit formats, not pids — no per-pid buckets, no stop*() drains, and
 * nothing resets between tests: the lazy ??= mint on the slot keeps unit
 * contexts working without ceremony, exactly as the flat statics did.
 */
final class SkipAnnounceLedger
{

    /**
     * Every SKILL.md the launch's skill scan gave up on, keyed by path — the
     * diagnostic {@see \SugarCraft\Code\Skills\SkillLoader::recordSkip()}
     * keeps instead of writing to stderr, hoisted here so it survives past the
     * manager that produced it. See {@see skillSkips()}.
     *
     * @var array<string, string>
     */
    private array $skillSkips = [];
    /**
     * The subset of {@see $skillSkips} already put in front of the user — see
     * {@see reportSkillSkips()}.
     *
     * @var array<string, true>
     */
    private array $reportedSkillSkips = [];
    /**
     * Memory note files already put in front of the user as unreadable, keyed
     * by path — see {@see reportMemorySkips()}. Process-wide for the reason
     * {@see $reportedSkillSkips} is.
     *
     * @var array<string, true>
     */
    private array $reportedMemorySkips = [];
    /**
     * Every `*.md` command file this process's command walks could not read,
     * keyed by path (E172) — the `Bootstrap`-side twin of {@see $skillSkips},
     * fed by {@see chat()} from {@see \SugarCraft\Code\Commands\CommandLoader::skippedFiles()}
     * and surfaced by {@see reportCommandSkips()} as ONE aggregate row.
     *
     * HOISTED off the loader instance for the same reason {@see $skillSkips}
     * is hoisted off the skill manager: the object that produced the
     * diagnostic does not outlive the construction that ran it, and a
     * diagnostic nothing can reach after the fact is the same as no
     * diagnostic. PATH-KEYED, which is what makes
     * {@see reportCommandSkips()}'s once-per-path reporting work across a
     * process that builds more than one Chat.
     *
     * NOT a ninth feeder of {@see $projectTierRefusals}, deliberately: that
     * collector's readers print one line per entry, and the whole point of
     * this map is that command skips need a COUNT row instead (the per-entry
     * flood argument runs on {@see LAUNCH_NOTICE_LIMIT}).
     *
     * @var array<string, string> sourcePath => why it was skipped
     */
    private array $commandSkips = [];
    /**
     * The subset of {@see $commandSkips} already put in front of the user —
     * process-scoped noise control, same contract as
     * {@see $reportedSkillSkips}.
     *
     * @var array<string, true>
     */
    private array $reportedCommandSkips = [];
    /**
     * Which built-ins this process's command walks replaced, keyed by command
     * name (ISS-036) — the `Bootstrap`-side twin of {@see $commandSkips}, fed
     * by {@see chat()} from {@see \SugarCraft\Code\Commands\CommandLoader::overrides()}
     * and surfaced by {@see reportCommandOverrides()} as ONE aggregate row.
     *
     * The values are the loader's own per-override sentences — name, tier and
     * winning path, already localized — so the aggregate carries the facts
     * without a second render pass.
     *
     * @var array<string, string> commandName => announcement sentence
     */
    private array $commandOverrides = [];
    /**
     * The subset of {@see $commandOverrides} already put in front of the user —
     * process-scoped noise control, same contract as
     * {@see $reportedCommandSkips}.
     *
     * @var array<string, true>
     */
    private array $reportedCommandOverrides = [];
    /**
     * Frontmatter keys the launch's files declare and nothing acts on, per
     * format ({@see \SugarCraft\Code\Support\FrontmatterKeyAudit::AGENT} …),
     * keyed by an identity that includes where the file came from =>
     * [display name, labels].
     *
     * Hoisted for {@see $commandSkips}'s reason — the registries and loaders
     * that found them do not outlive the construction — and keyed per file so
     * {@see reportIgnoredFrontmatter()} reports each one once per process.
     * Fed by {@see agentPresets()}, {@see skillRegistry()} and {@see chat()}'s
     * command and rule drain (X-37a).
     *
     * @var array<string, array<string, array{0: string, 1: list<string>}>>
     */
    private array $ignoredFrontmatter = [];
    /**
     * The subset of {@see $ignoredFrontmatter} already reported, same keys.
     *
     * @var array<string, array<string, true>>
     */
    private array $reportedIgnoredFrontmatter = [];

    public function skillSkips(): array
    {
        return $this->skillSkips;
    }

    public function extendSkillSkips(array $found): void
    {
        $this->skillSkips = [...$this->skillSkips, ...$found];
    }

    public function reportedSkillSkips(): array
    {
        return $this->reportedSkillSkips;
    }

    public function markSkillSkipReported(int|string $path): void
    {
        $this->reportedSkillSkips[$path] = true;
    }

    public function reportedMemorySkips(): array
    {
        return $this->reportedMemorySkips;
    }

    public function markMemorySkipReported(int|string $path): void
    {
        $this->reportedMemorySkips[$path] = true;
    }

    public function commandSkips(): array
    {
        return $this->commandSkips;
    }

    public function extendCommandSkips(array $found): void
    {
        $this->commandSkips = [...$this->commandSkips, ...$found];
    }

    public function reportedCommandSkips(): array
    {
        return $this->reportedCommandSkips;
    }

    public function markCommandSkipReported(int|string $path): void
    {
        $this->reportedCommandSkips[$path] = true;
    }

    public function commandOverrides(): array
    {
        return $this->commandOverrides;
    }

    public function extendCommandOverrides(array $found): void
    {
        $this->commandOverrides = [...$this->commandOverrides, ...$found];
    }

    public function reportedCommandOverrides(): array
    {
        return $this->reportedCommandOverrides;
    }

    public function markCommandOverrideReported(int|string $name): void
    {
        $this->reportedCommandOverrides[$name] = true;
    }

    public function ignoredFrontmatter(): array
    {
        return $this->ignoredFrontmatter;
    }

    public function putIgnoredFrontmatter(int|string $format, string $identity, array $row): void
    {
        $this->ignoredFrontmatter[$format][$identity] = $row;
    }

    public function hasIgnoredFrontmatter(int|string $format, string $identity): bool
    {
        return isset($this->ignoredFrontmatter[$format][$identity]);
    }

    public function reportedIgnoredFrontmatterFor(int|string $format): array
    {
        return $this->reportedIgnoredFrontmatter[$format] ?? [];
    }

    public function markIgnoredFrontmatterReported(int|string $format, string $identity): void
    {
        $this->reportedIgnoredFrontmatter[$format][$identity] = true;
    }
}
