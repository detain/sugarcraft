<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

/**
 * The trust/policy ledger family D froze (v4 S1b), now one object behind one
 * static slot on {@see LaunchContext} (D22-L3, plan :250).
 *
 * The shape is the one family A adjudicated at L1 ({@see LaunchOverrides}) and
 * family B repeated at L2 ({@see ServiceMemoShelf}): a final mutable holder
 * with private, deliberately NOT-static properties, reached from ONE accessor
 * on {@see LaunchContext} behind ONE static slot, with the doors keeping their
 * names while the folds live here.
 *
 * WHY THE SINGLE SLOT IS THE FORK-SAFETY CONTRACT, and not an accident. This
 * family answers trust questions, and the answers MUST be visible to a worker
 * forked after the parent launched: a worker that re-read the trust files
 * fresh could widen a grant the launch already refused. The slot is process
 * memory, so a child forked after the parent populated the ledger sees the
 * parent's state at fork instant — exactly what it saw of the flat statics
 * before the move — and copy-on-write keeps the child's later writes
 * child-local. Every family-D read and write reaches the ledger through the
 * one slot, so the migration is visibility-equivalent.
 *
 * Unlike family B, none of these keys are per-pid buckets: the freezes are
 * keyed by the resolved config PATH they answered under (see
 * {@see Bootstrap::trustedRootsForThisProcess()}), the latch by project root.
 * The path, not the pid, is what makes the answer identical in parent and
 * child. No stop*()/clear*() line reaches this ledger by design — production
 * clears none of these answers mid-process (the E74b freeze holds refusals
 * too); the only reset is the test seam behind {@see LaunchContext::resetTrustDialogLatchForTesting()}.
 *
 * Like families A and B, the mint is once per process and nothing resets
 * between tests; the install door ({@see LaunchContext::installTrustPolicy()})
 * runs at the composition-root endgame, and the lazy ??= keeps unit contexts
 * working without ceremony.
 *
 * @see LaunchContext for the door methods.
 */
final class TrustPolicyLedger
{
    /**
     * Project hook files this process has already reported as skipped, keyed
     * by path — see the notice in {@see Bootstrap::hookFiles()} for why it may only fire
     * once per launch. Process-scoped because the duplication comes from ONE launch
     * building two hook chains, which is a property of the process rather than
     * of any instance.
     *
     * @var array<string, true>
     */
    private array $reportedUntrustedHookFiles = [];

    /**
     * The trusted project roots this process resolved, keyed by the
     * `config.json` they came out of — see {@see Bootstrap::trustedRootsForThisProcess()}
     * for why the answer may not be recomputed mid-session.
     *
     * @var array<string, list<string>>
     */
    private array $trustedRoots = [];

    // rv-sec-3 policy-freshness guard state — see Bootstrap::ensurePolicyFreshnessChecked().
    private bool $policyFreshnessChecked = false;

    private bool $policyChanged = false;

    private array $policyPreviousProjectHooks = [];

    private array $policyPreviousTrustedRoots = [];

    /**
     * The same, for {@see Bootstrap::TRUSTED_PROJECT_MCP_CONFIG_KEY} — a SEPARATE map
     * because it holds a separate key's answer, frozen for the same reason
     * {@see Bootstrap::trustedRootsForThisProcess()} gives: a session that prompt-injects a
     * line into the user's config must not be able to make that line take effect
     * in the session that wrote it.
     *
     * @var array<string, list<string>>
     */
    private array $trustedMcpRoots = [];

    /**
     * The same again, for {@see Bootstrap::TRUSTED_PROJECT_COMMANDS_CONFIG_KEY}, frozen for
     * the reason {@see Bootstrap::trustedRootsForThisProcess()} gives: a session that gets
     * a line appended to the user's config must not be able to make that line
     * take effect in the session that wrote it.
     *
     * @var array<string, list<string>>
     */
    private array $trustedCommandRoots = [];

    /**
     * The same again, for {@see LayeredSettings::PROJECT_SETTINGS_TRUST_KEY},
     * frozen for {@see Bootstrap::trustedRootsForThisProcess()}'s reason and for that
     * reason ALONE. The freeze is per resolved config PATH, so a test that
     * repoints `--config` gets a fresh answer.
     *
     * NO EXTRA THREAT OVER ITS THREE SIBLINGS, stated because the first cut of
     * this doc-block claimed one: that "a project's own `settings.local.json`
     * is writable by anything running in the checkout, so without the freeze a
     * turn could append a trust line and have its own later reads honour it".
     * That is not reachable, and the review that caught it measured why. This
     * key is not in {@see LayeredSettings::LAYERED_KEYS}, so
     * `LayeredSettings::only()` drops it from every settings file at every
     * tier — a project's, and the user's own `settings.json` too — and the list
     * itself is read from `config.json` through {@see Bootstrap::permissionConfig()},
     * which the layering does not touch. A write to a settings file therefore
     * cannot add a trust entry at all, frozen or not. What the freeze actually
     * buys here is what it buys for hooks, MCP and commands: one answer per
     * process, so a mid-session edit to the user's OWN `config.json` cannot
     * widen the grant a launch already decided.
     *
     * AND SINCE E74b THAT HOLDS FOR THE REFUSED ANSWER TOO. The one door this
     * freeze used to leave open was the throw: an unusable `config.json` cached
     * nothing, so a later call re-read the file and a config repaired
     * mid-process started contributing the layer its own unparseability had
     * just cost. A refusal now caches the empty list under the path it
     * resolved; only a home this process cannot name — no key to answer under —
     * still reaches the parser twice, and both attempts fail closed.
     *
     * @var array<string, list<string>>
     */
    private array $trustedSettingsRoots = [];

    /**
     * The C-SEC-3.b per-origin opt-ins, frozen per resolved config path exactly
     * like the four root lists beside them — the difference is only WHAT they
     * hold: ORIGIN NAMES (a bundle's manifest name; an MCP server key) rather
     * than canonicalised roots. {@see Bootstrap::trustedBundleCommandNames()}
     * and {@see Bootstrap::mcpPromptShellServers()} seed these; the freeze is
     * what makes "restart to grant" true of the opt-ins too, so a prompt that
     * appends a line to the user's config cannot unlock a stranger's shell
     * inside the very session that wrote it.
     *
     * @var array<string, list<string>>
     */
    private array $trustedBundleNames = [];

    /** @var array<string, list<string>> see {@see self::$trustedBundleNames} */
    private array $mcpPromptShellNames = [];

    /** @var array<string, list<string>> see {@see self::$trustedBundleNames} */
    private array $trustedChannelNames = [];

    /**
     * The project root {@see Bootstrap::readUserConfig()}'s project layer is read from, or
     * null for "no project named yet" — see
     * {@see Bootstrap::useProjectRootForSettings()}.
     */
    private ?string $projectRootForSettings = null;

    /**
     * The hook entries this process read, keyed by file path — see
     * {@see Bootstrap::hookFileEntries()} for why the file is read once per launch.
     *
     * @var array<string, array<array{name: string, event: string, matcher: string, command: string, description: string, disabled: bool}>>
     */
    private array $hookFileEntries = [];

    /**
     * Roots the launch dialog has already asked about — process memory only,
     * the same once-per-process discipline the launch notices keep (C-SEC-5.d).
     * A grant taken from the dialog lands in the FROZEN lists, so it cannot
     * change this process's census; re-asking the identical question in the
     * same launch could only annoy.
     *
     * @var array<string, true>
     */
    private array $trustDialogAsked = [];

    /** The memoised trusted roots for $path, or an unset sentinel via hasTrustedRootsFor(). */
    public function trustedRootsFor(string $path): array
    {
        return $this->trustedRoots[$path];
    }

    public function hasTrustedRootsFor(string $path): bool
    {
        return \array_key_exists($path, $this->trustedRoots);
    }

    public function rememberTrustedRoots(string $path, array $roots): void
    {
        $this->trustedRoots[$path] = $roots;
    }

    public function trustedMcpRootsFor(string $path): array
    {
        return $this->trustedMcpRoots[$path];
    }

    public function hasTrustedMcpRootsFor(string $path): bool
    {
        return \array_key_exists($path, $this->trustedMcpRoots);
    }

    public function rememberTrustedMcpRoots(string $path, array $roots): void
    {
        $this->trustedMcpRoots[$path] = $roots;
    }

    public function trustedCommandRootsFor(string $path): array
    {
        return $this->trustedCommandRoots[$path];
    }

    public function hasTrustedCommandRootsFor(string $path): bool
    {
        return \array_key_exists($path, $this->trustedCommandRoots);
    }

    public function rememberTrustedCommandRoots(string $path, array $roots): void
    {
        $this->trustedCommandRoots[$path] = $roots;
    }

    /** The frozen C-SEC-3.b bundle opt-ins for $path (see Bootstrap::trustedBundleCommandNames()). */
    public function trustedBundleNamesFor(string $path): array
    {
        return $this->trustedBundleNames[$path];
    }

    public function hasTrustedBundleNamesFor(string $path): bool
    {
        return \array_key_exists($path, $this->trustedBundleNames);
    }

    public function rememberTrustedBundleNames(string $path, array $names): void
    {
        $this->trustedBundleNames[$path] = $names;
    }

    /** The frozen C-SEC-3.b MCP prompt-shell opt-ins for $path (see Bootstrap::mcpPromptShellServers()). */
    public function mcpPromptShellNamesFor(string $path): array
    {
        return $this->mcpPromptShellNames[$path];
    }

    public function hasMcpPromptShellNamesFor(string $path): bool
    {
        return \array_key_exists($path, $this->mcpPromptShellNames);
    }

    public function rememberMcpPromptShellNames(string $path, array $names): void
    {
        $this->mcpPromptShellNames[$path] = $names;
    }

    public function trustedChannelNamesFor(string $path): array
    {
        return $this->trustedChannelNames[$path];
    }

    public function hasTrustedChannelNamesFor(string $path): bool
    {
        return \array_key_exists($path, $this->trustedChannelNames);
    }

    /** The frozen C-SEC-3.b bundle channel opt-ins for $path (see Bootstrap::trustedBundleChannelNames()). */
    public function rememberTrustedChannelNames(string $path, array $names): void
    {
        $this->trustedChannelNames[$path] = $names;
    }

    public function trustedSettingsRootsFor(string $path): array
    {
        return $this->trustedSettingsRoots[$path];
    }

    public function hasTrustedSettingsRootsFor(string $path): bool
    {
        return \array_key_exists($path, $this->trustedSettingsRoots);
    }

    public function rememberTrustedSettingsRoots(string $path, array $roots): void
    {
        $this->trustedSettingsRoots[$path] = $roots;
    }

    /**
     * The E74b freeze: a refusal caches the empty list under the path it
     * resolved — mirrors `??= []`, so an already-cached answer (positive
     * included) is never overwritten.
     */
    public function freezeTrustedSettingsRootsWithoutTrust(string $path): void
    {
        $this->trustedSettingsRoots[$path] ??= [];
    }

    public function projectRootForSettings(): ?string
    {
        return $this->projectRootForSettings;
    }

    public function rememberProjectRootForSettings(?string $root): void
    {
        $this->projectRootForSettings = $root;
    }

    public function policyFreshnessChecked(): bool
    {
        return $this->policyFreshnessChecked;
    }

    public function markPolicyFreshnessChecked(): void
    {
        $this->policyFreshnessChecked = true;
    }

    public function policyChanged(): bool
    {
        return $this->policyChanged;
    }

    public function rememberPolicyChanged(bool $changed): void
    {
        $this->policyChanged = $changed;
    }

    /** @return array<string, list<string>> */
    public function policyPreviousProjectHooks(): array
    {
        return $this->policyPreviousProjectHooks;
    }

    /** @param array<string, list<string>> $entries */
    public function rememberPolicyPreviousProjectHooks(array $entries): void
    {
        $this->policyPreviousProjectHooks = $entries;
    }

    /** @return list<string> */
    public function policyPreviousTrustedRoots(): array
    {
        return $this->policyPreviousTrustedRoots;
    }

    /** @param list<string> $roots */
    public function rememberPolicyPreviousTrustedRoots(array $roots): void
    {
        $this->policyPreviousTrustedRoots = $roots;
    }

    public function hookFileEntriesFor(string $path): array
    {
        return $this->hookFileEntries[$path];
    }

    public function hasHookFileEntriesFor(string $path): bool
    {
        return \array_key_exists($path, $this->hookFileEntries);
    }

    public function rememberHookFileEntries(string $path, array $entries): void
    {
        $this->hookFileEntries[$path] = $entries;
    }

    public function hasReportedUntrustedHookFile(string $file): bool
    {
        return isset($this->reportedUntrustedHookFiles[$file]);
    }

    public function markUntrustedHookFileReported(string $file): void
    {
        $this->reportedUntrustedHookFiles[$file] = true;
    }

    /**
     * The E-latch fragment absorbed byte-for-byte (C-SEC-5.d): whether this
     * process has already ASKED about $root this launch — asked, not
     * necessarily answered; the arm lands before the dialog is built.
     */
    public function hasTrustDialogAsked(string $root): bool
    {
        return isset($this->trustDialogAsked[$root]);
    }

    /**
     * The E-latch arm: mark $root as asked. Reached only through
     * {@see LaunchContext::launchTrustDialog}, whose order — guard, pending
     * census, ARM, build — is the read-once semantics the latch test pins.
     */
    public function markTrustDialogAsked(string $root): void
    {
        $this->trustDialogAsked[$root] = true;
    }

    /**
     * The E-latch clear behind the test seam only: production never resets
     * it — the process exiting does.
     */
    public function resetTrustDialogAsked(): void
    {
        $this->trustDialogAsked = [];
    }
}
