<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentPresetRegistry;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Agents\ForeignAgentPresetRegistry;
use SugarCraft\Code\Commands\CommandLoader;
use SugarCraft\Code\Skills\SkillManager;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * The two counts {@see Bootstrap::$projectTierRefusals} and
 * {@see Bootstrap::projectTierRefusals()} state in prose, measured.
 *
 * Both went stale in the SAME COMMIT that changed them: the collector doc-block
 * said "both subsystems" after a third started feeding it, and the enumeration of
 * repository-chosen directories listed four after a fifth was added. Neither is a
 * behaviour bug; both are a security argument's inventory describing a tree it no
 * longer matched, which is the defect class this session keeps finding.
 *
 * AND THE ENUMERATION ITSELF WAS THE NEXT INSTANCE. Its replacement's doc-block
 * said "Derived from `src/`, so the enumeration cannot drift from the tiers that
 * exist" over a hard-coded five-element literal whose only contact with the tree
 * was `assertStringContainsString()` on names it already held, closing with
 * `assertCount(5, $names)` — a literal asserted to have the length it was
 * written with. It could not discover a sixth tier, and the two it was missing
 * were already `true` in its own haystack. Derived-in-name is worse than prose,
 * because it reads as proven; see
 * {@see testTheDotPathEnumerationIsDerivedFromSrc()} for what replaced it.
 *
 * WHAT THIS PINS AND WHAT IT DOES NOT: it pins the number of subsystems that
 * EXPOSE a refusal seam, every dot-path literal in `src/` and its
 * classification, and the presence of both containment gates in every holder of a
 * repository-chosen directory — dormant ({@see dormantHolders()}) or wired
 * ({@see wiredHolders()}), because acquiring a production caller must not be how a
 * holder loses its gate requirement.
 * It cannot tell whether a gate that is present is CORRECT — that is
 * what each tier's own containment test is for
 * ({@see \SugarCraft\Code\Tests\Agents\AgentPresetDirContainmentTest},
 * {@see \SugarCraft\Code\Tests\Agents\ForeignAgentPresetDirContainmentTest} and
 * their siblings) — and it cannot see a repository-chosen path built from
 * fragments rather than written as one literal.
 */
final class ProjectTierRefusalInventoryTest extends TestCase
{
    /**
     * FOUR feeders, named. Each exposes a pull-based refusal seam that
     * {@see Bootstrap::agentPresets()} and its siblings merge into one collector.
     *
     * The fourth is {@see ForeignAgentPresetRegistry}, which arrived when
     * Phase 1 item 3 gave its seam a reader in
     * {@see Bootstrap::foreignAgentPresets()}. It had been listed as a named GAP
     * on the collector for the round its gates existed without a consumer, which
     * is the transition this file exists to keep visible in both directions.
     */
    public function testTheFourSubsystemsThatFeedTheCollectorAllExposeTheirSeam(): void
    {
        $this->assertTrue(method_exists(WorkflowRegistry::class, 'projectTierRefusal'));
        $this->assertTrue(method_exists(SkillManager::class, 'refusedDirectories'));
        $this->assertTrue(method_exists(AgentPresetRegistry::class, 'refusedDirectories'));
        $this->assertTrue(method_exists(ForeignAgentPresetRegistry::class, 'refusedDirectories'));

        $bootstrap = (string) file_get_contents(
            \dirname(__DIR__, 2) . '/src/Cli/Bootstrap.php',
        );

        foreach (
            [
                'projectTierRefusal()',
                'refusedDirectories()',
                // The CONSTRUCTION, not only the drain: `refusedDirectories()`
                // above is satisfied by the native registry's call alone, so a
                // deleted foreign call site would leave this test green on the
                // seam it is meant to be checking.
                'new ForeignAgentPresetRegistry()',
            ] as $seam
        ) {
            $this->assertStringContainsString($seam, $bootstrap, "Bootstrap must drain {$seam}");
        }
    }

    /**
     * THE FOURTH SEAM, and the collector's own doc-block now says so: the workflow
     * registry exposes TWO, because its user tier — `~/.candy-code/workflows`, the
     * one directory in the package whose `.php` files are `require`d — can be refused
     * as well as its project tier.
     *
     * Asserted rather than left in prose, since "three feeders quietly becoming four"
     * is the exact drift this file exists to refuse. It is the one entry in the
     * collector that is NOT a project tier; the collector's doc-block states that
     * mismatch, and this test pins that the sentence and the drain both exist.
     */
    public function testTheWorkflowRegistryExposesAUserTierSeamAndBootstrapDrainsIt(): void
    {
        $this->assertTrue(method_exists(WorkflowRegistry::class, 'userTierRefusal'));

        $bootstrap = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Cli/Bootstrap.php');
        $this->assertStringContainsString('userTierRefusal()', $bootstrap, 'Bootstrap must drain it');

        $collector = $this->docBlockAbove(
            \dirname(__DIR__, 2) . '/src/Cli/Bootstrap.php',
            'private static array $projectTierRefusals = [];',
        );
        $this->assertStringContainsString(
            'userTierRefusal()',
            $collector,
            "the collector's own doc-block must name the seam that is not a project tier",
        );
    }

    /**
     * The FOURTH holder of a repository-chosen directory, WIRED — this test is
     * the "or stay three after this one is wired" half of what its predecessor
     * pinned, now discharged. Phase 2 item 4 gave
     * {@see CommandLoader} a production caller
     * ({@see Bootstrap::chat()} builds one and hands it to {@see \SugarCraft\Code\Chat}),
     * so `.candy-code/commands` moved from the gap column to the feeder column
     * and this asserts BOTH halves of that move rather than the method's
     * existence alone.
     *
     * `error_log()` is still required, and that is not leftover: a refusal that
     * reaches the collector AND the log is reported twice, while one that reaches
     * only the log is invisible under a full-screen TUI. Dropping the log would be
     * a silent narrowing.
     */
    public function testCommandLoaderFeedsTheCollectorNowThatItIsWired(): void
    {
        $this->assertTrue(method_exists(CommandLoader::class, 'refusedDirectories'));

        $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Commands/CommandLoader.php');
        $this->assertStringContainsString('error_log', $source);

        // The drain, and the construction it drains from, are both in Bootstrap.
        $bootstrap = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Cli/Bootstrap.php');
        $this->assertStringContainsString('new CommandLoader()', $bootstrap, 'a production caller exists');
        $this->assertStringContainsString(
            '$commandLoader->refusedDirectories()',
            $bootstrap,
            'and its refusals reach $projectTierRefusals',
        );
        // The per-FILE seam added with the control-plane reservation. It is
        // NAME-keyed upstream, so the drain is a loop that prefixes the key
        // rather than a spread — asserted separately for that reason.
        $this->assertTrue(method_exists(CommandLoader::class, 'refusedCommands'));
        $this->assertStringContainsString(
            '$commandLoader->refusedCommands()',
            $bootstrap,
            'and a refused control-plane override reaches it too',
        );

        // INT-3 (w5d) added the fourth: the foreign floor tags every spec with
        // its origin (`?SkillSource`), so a badge can name where a command came
        // from. Anchor discipline unchanged — still second, still optional.

        // The anchor survived the wiring — the gate was added BEFORE the
        // consumer, and acquiring a consumer must not relax it. FIVE parameters
        // now, not two, three or four: the third is `$tier`, added when `` !`cmd` `` shipped,
        // because which DIRECTORY a command came out of is what decides whether
        // its shell form may run, and the fifth is C-EXT-4.c's `$bundle`, the
        // namespace prefix for rows read from a bundle's own tree — optional and
        // nullable like the rest, so no existing caller moved. What is pinned is
        // that the anchor is still SECOND and still optional — the count is
        // asserted so a further parameter cannot arrive unremarked, not because
        // two was the property.
        $anchored = (new \ReflectionMethod(CommandLoader::class, 'loadFromDirectory'))
            ->getParameters();
        $this->assertCount(5, $anchored);
        $this->assertSame('anchoredIn', $anchored[1]->getName());
        $this->assertTrue($anchored[1]->isOptional());
        $this->assertSame('tier', $anchored[2]->getName());
        $this->assertTrue($anchored[2]->isOptional());
    }

    /**
     * The dot-paths that exist in `src/`, CLASSIFIED — every one of them, not a
     * list of the ones somebody remembered.
     *
     * KEYED BY `file|dot-path`, NOT BY THE DOT-PATH, and that is this revision's
     * whole point. The previous map keyed on the STRING, so one classification
     * covered every occurrence of it — and `.candy-code/config.json` was
     * classified `user-tier` with the note "rooted at `~`, so nobody but the user
     * chose the location", which is true of {@see Bootstrap}'s call site and
     * FALSE of {@see \SugarCraft\Code\Agents\WorktreeConfig::new()}'s, where the
     * same string is resolved from `__DIR__` and had no containment at all. The
     * ninth ungated read path was therefore classified as safe by the instrument
     * whose job is to classify it. Two more strings are the same shape:
     * `.claude/skills` and `.candy-code/skills` each serve BOTH tiers inside one
     * file, from one constant.
     *
     * The KEYS are asserted against a derivation over `src/`, so this map cannot
     * be short: a new dot-path literal anywhere in `src/` reds
     * {@see testTheDotPathEnumerationIsDerivedFromSrc()} until it is classified
     * here. The VALUES are a judgement — "is this a path a cloned REPOSITORY
     * chooses" is not visible in a string literal — and they are written down so
     * the judgement is reviewable rather than implicit.
     *
     * @var array<string, string>
     */
    private const DOT_PATHS = [
        // Repository-chosen: the checkout under analysis says where these point.
        // f-agents-qa (rv-qa-3): the bundled-preset exemption anchor — realpath'd
        // against the package's OWN `<root>/.candy-code/agents` so a preset read
        // from the shipped checkout skips the frontmatter-key audit, while a HOME
        // copy of the same name stays audited. It reads nothing and refuses
        // nothing here; the containment judgements live in the tier loaders.
        'Agents/AgentPresetRegistry.php|.candy-code/agents' => self::REPOSITORY,
        'Agents/ForeignAgentPresetRegistry.php|.opencode/agents' => self::REPOSITORY,
        // PLG-1 (plan_comparison W6, lane w6a): the bundle floor and the bundle
        // manifest. BOTH tiers from one literal each — `Bundle::INSTALLED_RELATIVE_PATH`
        // anchors `<root>/.candy-code/bundles` and `~/.candy-code/bundles` alike, and
        // `Bundle::MANIFEST_RELATIVE_PATH` is read inside a bundle of either tier —
        // so the project legs are repository-chosen. The floor drains (its refusal
        // rides `$discovery->refusedDirectories()` at the `Bootstrap::bundles()`
        // choke); the manifest is gated WITH its bundle directory and answers as a
        // loader-local gap, the command-floor discipline entered one row younger.
        'Bundles/Bundle.php|.candy-code/bundles' => self::BOTH,
        // PLG-1 `bundles install`: the verb's default write destination, the user
        // bundle root — the same PATH the reader above already classifies,
        // arriving in a SECOND file, which the derivation flags by name. The
        // default writes nobody's project tier: USER, like the serve state
        // directory. PLG-2a `--project` adds a second destination, the project
        // bundle root `<root>/.candy-code/bundles`, where `<root>` is the
        // operator's `--root` or the working directory. The working directory
        // is usually a clone, and a clone chooses its own project tier, so this
        // literal serves the project tier exactly as the Bundle reader does:
        // BOTH (PL-2a review, classification reversed from USER). Its gate is
        // bundlesProjectRoot(): a symlinked `.candy-code` or bundle root is
        // refused with a line, and manifest names are regex-validated before
        // any path is built. The write is not sugar-core PathJail-gated because this
        // holder is not in wiredHolders(); its containment is the symlink refusal.
        'Cli/Subcommands.php|.candy-code/bundles' => self::BOTH,
        // C-EXT-4.b 2026-10-28: the two git-metadata reads bundlesGitSha()
        // performs on a checkout — the scratch this verb minted inside the
        // user root, or the source directory the operator named at
        // `bundles marketplace add`. Never a project-chosen path: no
        // repository file decides which .git is opened.
        'Cli/Subcommands.php|.git/HEAD' => self::USER,
        'Cli/Subcommands.php|.git/packed-refs' => self::USER,
        'Bundles/Bundle.php|.claude-plugin/plugin.json' => self::BOTH,
        'Cli/Bootstrap.php|.candy-code/agents' => self::REPOSITORY,
        'Cli/Bootstrap.php|.candy-code/hooks.yaml' => self::REPOSITORY,
        'Cli/Bootstrap.php|.candy-code/workflows' => self::REPOSITORY,
        'Commands/CommandLoader.php|.candy-code/commands' => self::REPOSITORY,
        // The project rules tier (Phase 6 P6.S2). Repository-chosen on the same
        // basis as the two rows around it: `<repoRoot>/.candy-code/rules` is a
        // directory the shipped tree picks. It is a NAMED GAP rather than a feeder
        // (OD2) - `RuleLoader` records refusals loader-local in its own
        // `refusedPaths()` and nothing in `Cli/Bootstrap.php` drains them into
        // `$projectTierRefusals`, so it has no {@see DRAIN_EVIDENCE} entry.
        'Context/RuleLoader.php|.candy-code/rules' => self::REPOSITORY,
        // Roadmap 5.14d: `/newrule` lists the `*.md` NAMES already in the same
        // project directory so the model knows which are taken; it reads no
        // rule and refuses nothing, so there is nothing to drain either.
        'Host/Commands/NewRulePrompt.php|.candy-code/rules' => self::REPOSITORY,
        // The `/status` host pane reads the serve-mode state dir under the
        // user's own home (or CANDY_CODE_SERVER_DIR) to report the running
        // server; it never touches a project tier and refuses nothing.
        'Host/Commands/StatusHostCommand.php|.candy-code/server' => self::USER,
        // WFA (C14): `registryFor()` mirrors the engine's two-tier registry, and
        // the flagged literal is its PROJECT tier — `<root>/.candy-code/workflows`
        // with `$configRoot` from the checkout, so the repository chooses it on
        // exactly the basis `Cli/Bootstrap.php`'s row above does. The ledger read
        // that shipped with the lane resolves through the USER-tier accessor
        // (`workflowsPath()`), never this path: the literal configures the mirror
        // only, touches no project tier file, and refuses nothing — no drain.
        'Host/Commands/WorkflowCommand.php|.candy-code/workflows' => self::REPOSITORY,
        // MOVED OUT OF THE PACKAGE-RELATIVE BLOCK BELOW, and the move is the
        // finding rather than a tidy-up. This literal was package-relative
        // because {@see \SugarCraft\Code\Agents\WorktreeManager} constructed
        // its config as a bare `WorktreeConfig::new()`, so the only directory the
        // read ever resolved against was `dirname(__DIR__, 3)`. That constructor
        // now passes `configDir: $repoRoot`, which makes the dominant caller's
        // directory the REPOSITORY UNDER MANAGEMENT — a tree the operator cloned.
        // The package-relative answer survives only as the residue reached by a
        // bare `new()` with no repository named, which is why this row is
        // repository-chosen and `.candy-code/config.json` now carries this tier
        // alongside the user tier rather than the package one.
        'Agents/WorktreeConfig.php|.candy-code/config.json' => self::REPOSITORY,
        // The settings layering's project tier. Both files arrive with a CLONE,
        // and neither feeds this collector — see the gap list in
        // {@see testTheTenThatFeedTheCollectorAndTheNineteenThatAreNamedGaps()}
        // for why a silent refusal is right for these two specifically. THREE
        // rows joined the repository-chosen block in this change-set; the row
        // above is the third and it is a RECLASSIFICATION, not a new path, so
        // "these two" means the two settings files and nothing else.
        'Config/LayeredSettings.php|.candy-code/settings.json' => self::REPOSITORY,
        'Config/LayeredSettings.php|.candy-code/settings.local.json' => self::REPOSITORY,
        // P7.S6: the sentinel directory of `/memory import`. `MemoryCommand::import()`
        // (in `Chat` until roadmap O-2h) records its re-import guard at
        // `.candy-code/memory/.imported-<target>` under the PROJECT root, so the
        // clone under analysis chooses where it points — repository-chosen on the
        // same basis as `Workflows/WorkflowRegistry.php`'s workflows row below. It is a named GAP like `.opencode/memory` directly below:
        // the refusals surface in the command's own response and nothing
        // reaches `$projectTierRefusals` (DRAIN_EVIDENCE stays without an entry,
        // which is what keeps the derivation calling it a gap). The write is
        // gated AT THE CALL SITE — `\SugarCraft\Core\Util\PathJail::below` on the directory and
        // temp-create + rename for the file, so no write ever follows a planted
        // symlink — which is why no collector entry is owed here.
        'Host/Commands/MemoryCommand.php|.candy-code/memory' => self::REPOSITORY,
        // INT-1(c): the Copilot tail alias. `.github/copilot-instructions.md` is
        // a file the shipped tree carries, looked for one level down from every
        // candidate directory — repository-chosen on the same basis as the
        // instruction tiers around it, gated by the very same sugar-core PathJail
        // compares (`an alias adds candidates, never a new read path`). NAMED
        // GAP, the eighth: `InstructionFileLoader` records refusals loader-local
        // in its own `refusedPaths()` and only `instructionDeferrals()` reads
        // them for the launch transcript row; nothing spreads them into
        // `$projectTierRefusals`, so DRAIN_EVIDENCE stays without an entry.
        'Context/InstructionFileLoader.php|.github/copilot-instructions.md' => self::REPOSITORY,
        'Context/ProjectMemoryWriter.php|.candy-code/memory' => self::REPOSITORY,
        'Memory/ForeignMemoryImporter.php|.opencode/memory' => self::REPOSITORY,
        'Skills/SkillLoader.php|.candy-code/skills' => self::REPOSITORY,
        'Workflows/WorkflowRegistry.php|.candy-code/workflows' => self::REPOSITORY,

        // ONE STRING, BOTH TIERS, inside one file — the shape the old key could
        // not express. Each of these builds a project path and a `~` path from
        // the same literal (`ForeignAgentPresetRegistry::scanClaude()`,
        // `ForeignSkillDiscovery::discoverClaude()`, and `SkillDiscovery`'s
        // PROJECT_SUBDIR/USER_SUBDIR pair, which are the same string twice).
        'Agents/ForeignAgentPresetRegistry.php|.claude/agents' => self::BOTH,
        'Skills/ForeignSkillDiscovery.php|.claude/skills' => self::BOTH,
        'Skills/ForeignSkillDiscovery.php|.opencode/skills' => self::BOTH,
        'Skills/ForeignSkillDiscovery.php|.agents/skills' => self::BOTH,
        'Skills/SkillDiscovery.php|.candy-code/skills' => self::BOTH,
        // INT-2 (plan_comparison W4): the foreign rule trees. Each is ONE
        // literal inside `RuleLoader` serving both tiers — `~/.claude/rules`
        // and `<repoRoot>/.claude/rules` (same for `.cursor`) — so repository-
        // chosen on the project leg exactly like the skill rows above, and a
        // named GAP there: refusals stay loader-local in `refusedPaths()`
        // (the OD2 discipline its native `.candy-code/rules` row already keeps).
        'Context/RuleLoader.php|.claude/rules' => self::BOTH,
        'Context/RuleLoader.php|.cursor/rules' => self::BOTH,
        // C-TUI-6.g: the output-styles tier, one literal in `RuleLoader`
        // serving both `~/.candy-code/styles` and `<repoRoot>/.candy-code/styles`
        // — repository-chosen on the project leg exactly like the rules trees
        // above, gated loader-local in the same `refusedPaths()` and named as a
        // GAP beside them (§7 closeout classification).
        'Context/RuleLoader.php|.candy-code/styles' => self::BOTH,
        // C-CTX-6.a: the per-agent memory stores. The bare tier is ONE string
        // serving both `~/.candy-code/agent-memory/<name>` and
        // `<root>/.candy-code/agent-memory/<name>`; the `-local` sibling is a
        // `<root>`-only tier, so the checkout picks its location outright. Both
        // are written behind `sugar-core PathJail` gates at their call sites and refuse
        // nothing of their own to drain — named GAPS (§7 closeout classification).
        'Memory/AgentMemory.php|.candy-code/agent-memory' => self::BOTH,
        'Memory/AgentMemory.php|.candy-code/agent-memory-local' => self::REPOSITORY,
        // C-TUI-6.m: `/newagent`'s two project-tree paths. TARGET is the same
        // `<root>/.candy-code/agents` the preset readers above classify — a
        // SECOND file arriving with it, which is exactly what the derivation
        // exists to catch — because the prompt lists the names already taken
        // there before drafting. DIRECTORY is the proposal draft tree beside it,
        // where a `/newagent` write lands instead of a refused direct write.
        // Neither reads a preset nor refuses anything here: named GAPS, the
        // `Host/Commands/NewRulePrompt.php` discipline in full (§7 closeout).
        'Host/Commands/NewAgentPrompt.php|.candy-code/agents' => self::REPOSITORY,
        'Host/Commands/NewAgentPrompt.php|.candy-code/agents-proposed' => self::REPOSITORY,
        // C-TOOL-6.n: `node_modules/.bin/prettier` ships INSIDE the checkout and
        // is deliberately project-local — the repository chooses the very binary
        // exec'd, which is why the formatter allowlist is the attack this row
        // exists to make visible. It reads nothing and refuses nothing, so there
        // is nothing to drain: a named GAP (§7 closeout classification).
        'Format/FormatAutoTable.php|.bin/prettier' => self::REPOSITORY,

        // User-tier: rooted at `~`, so nobody but the user chose the location.
        'Agents/ForeignAgentPresetRegistry.php|.config/opencode' => self::USER,
        // SystemPromptMemo::keyFor() stats the working tree's `.git/index` for
        // its mtime ONLY, as one input to a cache fingerprint: no byte is read,
        // nothing is refused or trusted, and the worst a hostile index does is
        // change a hash. A user-tier read of git's own metadata, like the
        // bundlesGitSha() pair below.
        'Agents/SystemPromptMemo.php|.git/index' => self::USER,
        'Agents/Team.php|.candy-code/teams' => self::USER,
        'Agents/TeamManager.php|.candy-code/teams' => self::USER,
        // INT-4: the user's Claude Code settings file, read for its `hooks`
        // block at launch. Home-rooted like every entry around it —
        // `userClaudeSettingsFile()` derives it one level up from
        // `trustedConfigDirPath()`, so no clone chooses this location. (The
        // project tier's `{root}/.claude/settings.json` is built in
        // `Hooks/ClaudeSettingsHooks` from its own FILENAMES constant, a
        // different occurrence, behind `trustedProjectHooks`.)
        'Cli/Bootstrap.php|.claude/settings.json' => self::USER,
        // A SENTENCE IN THE CATALOGUE IS NOT AN OCCURRENCE IN `src/`. The
        // transcript sentences that told the operator where a `~` file lives —
        // `Chat::refuseCommandShell()`'s `trustedProjectCommands`, the
        // `/permissions` pair naming `config.json` and `settings.json`, the
        // `/budget` lower bound's `modelPrices`, `/workflow`'s project
        // directory, `/rules`' two pack directories, `/memory log`'s home
        // memory directory — moved into `lang/en.php` with audit 15b-14 (as the help
        // screen did), and the derivation walks `src/` only. Deliberately: a
        // catalogue entry is text a person reads, never a path anything builds
        // or opens, and every one of those paths still occurs in the code that
        // does (or in a sentence below that is still a source literal), so no
        // DISTINCT path left this map with them.
        //
        // C-SEC-6.c retired the sentence in `permission.respond` that named
        // `~/.candy-code/settings.json`: remembering "user" now WRITES the rule
        // through `SavedRules` — a writer call carrying no path literal — so the
        // occurrence left `src/` and this row left the map with it. The path
        // itself stays classified: `Config/LayeredSettings.php` below opens it.
        // The rulebook tier (Phase 6 P6.S3). Reused class, not a new one: the
        // classification axis here is WHO CHOSE the path, not which loader opens
        // it, and `~/.candy-code/rulebooks` is rooted at `~` exactly like the
        // `teams` rows above and the rules-directory row it sits beside in
        // `RuleLoader`. A cloned repository cannot place a file there, which is
        // the whole test for this class — so the path stays OUT of
        // `repositoryChosenPaths()` and out of both the feeder and the gap column.
        // `RuleLoader::loadUserRulebooks()` anchors containment at the PARENT
        // `$HOME/.candy-code`, the same boundary its sibling `loadUserRules()`
        // uses, so this second directory adds no gate of its own.
        'Context/RuleLoader.php|.candy-code/rulebooks' => self::USER,
        // The command-file shell refusal's sentence, telling the operator where
        // `trustedProjectCommands` is declared — moved out of `Chat` with the
        // rest of the submit pipeline (roadmap O-2g). Never read or built here;
        // rooted at `~`, so user-tier like the protocol sentence above.
        'Host/TurnController.php|.candy-code/config.json' => self::USER,
        // The lint of a command stage says where the rule that lets it run is
        // declared. Never read or built here; rooted at `~`, so user-tier.
        'Workflows/PlanCommandLint.php|.candy-code/config.json' => self::USER,
        // The install path `candy-code completion fish` PRINTS, in a comment.
        // Rooted at `~`, so it is user-tier by the same rule as every entry
        // around it -- and it is never read: nothing in src/ opens it, the
        // string exists only to tell the operator where to redirect stdout.
        'Cli/Subcommands.php|.config/fish' => self::USER,
        // plan_rename.md 8A: the migration table in Cli/LegacyMigration.php —
        // every path is HOME-rooted through HomeDirectory::owned() (user-tier
        // by the same rule as Serve's state dir below), the old spellings are
        // deliberately the pre-rename names the fold must find, and nothing
        // here is repository-chosen: a clone cannot place a file in someone's
        // home, and the project-tier sibling of the move lives in
        // Support/ProjectRoot.php using only bare dot-names the extractor
        // does not count (no `.<dir>/<segment>` shape).
        'Cli/LegacyMigration.php|.sugar-crush/server' => self::USER, // @rename-keep
        'Cli/LegacyMigration.php|.config/sugarcraft-crush' => self::USER, // @rename-keep
        'Cli/LegacyMigration.php|.config/candy-code' => self::USER,
        'Cli/LegacyMigration.php|.local/share' => self::USER,
        // O-3a: `serve`'s state directory (the owner token today), rooted at
        // HomeDirectory::owned() and overridable only by the user's own
        // CANDY_CODE_SERVER_DIR — Serve builds it, Attach (O-8a) reads its
        // record and token from it (the help screen that names it is the
        // `cli.help.screen` catalogue entry, outside src/ since 15b-14-2). A cloned
        // repository cannot place it, and it is created 0700 and refused when
        // loose or linked.
        'Cli/Attach.php|.candy-code/server' => self::USER,
        'Cli/Serve.php|.candy-code/server' => self::USER,
        // Audit C2a: where the interactive TUI points `error_log` (written, never
        // read for content). The home is HomeDirectory::owned(), passed in by
        // bin/candy-code, so nobody but the user chose the location; a cloned
        // repository cannot place anything there.
        'Diagnostics/TuiErrorLog.php|.candy-code/logs' => self::USER,
        'Hooks/BuiltIn/AuditHook.php|.candy-code/audit' => self::USER,
        'Hooks/HookConfig.php|.candy-code/hooks.yaml' => self::USER,
        // X-35a: `/share`'s default export dir, `~/.candy-code/exports`.
        'Commands/ShareCommand.php|.candy-code/exports' => self::USER,
        // Share state (plan_comparison W2): the token/state directory the
        // share page reads back, `~/.candy-code/server`, home-anchored like
        // its export sibling.
        'Commands/ShareCommand.php|.candy-code/server' => self::USER,
        // 5.5-1: the repo-map tag cache, `~/.candy-code/cache/repomap/`.
        'RepoMap/TagCache.php|.candy-code/cache' => self::USER,
        // 5.13a: the model-database cache, `~/.candy-code/cache/`, under
        // HomeDirectory::owned() — a checkout cannot place it.
        'Providers/ModelMetadata.php|.candy-code/cache' => self::USER,
        // 5.3-2: the memory-recall embedding cache, `~/.candy-code/cache/`,
        // the same home-anchored cache directory — a checkout cannot place it.
        'Memory/EmbeddingCache.php|.candy-code/cache' => self::USER,
        'Session.php|.config/candy-code' => self::USER,
        // SHL-1: the background-shell capture root, `~/.candy-code/shells`,
        // anchored at HomeDirectory::owned() — files THIS launch writes.
        'Background/BackgroundShellRegistry.php|.candy-code/shells' => self::USER,
        // 5.4-3: the dream pass's skill drafts, `~/.candy-code/skills-proposed`,
        // and the user's live tree an accepted draft is copied into — both under
        // HomeDirectory::owned(), so a checkout cannot place either. The settings
        // row is `memory.dreamProposeSkills`' help sentence naming the drafts'
        // directory. The `memory.dreamProposeSkills` help row moved to
        // `lang/en.php` with the W3-B i18n migration, so it no longer occurs in
        // `src/`.
        'Skills/ProposedSkills.php|.candy-code/skills' => self::USER,
        'Skills/ProposedSkills.php|.candy-code/skills-proposed' => self::USER,
        'Skills/ForeignSkillDiscovery.php|.config/opencode' => self::USER,
        // crush-media W1.9: the artifact store, `~/.candy-code/media/<session>`,
        // under HomeDirectory::owned() — created 0700 and refused when loose or
        // linked, so a checkout cannot place it. The DISTINCT path
        // `.candy-code/media` itself was already repository-chosen through
        // `ProjectMemoryWriter`; this occurrence adds no new path to the census.
        'Support/MediaStore.php|.candy-code/media' => self::USER,

        // PACKAGE-RELATIVE — the tier the old two-value map had no name for, and
        // the one the ninth read path lived in. Resolved from `__DIR__`, so the
        // location is chosen by whoever laid the INSTALL out: the monorepo root
        // in development, `vendor/sugarcraft/` under a composer install. Not `~`
        // and not the checkout under analysis. Still gated, because a
        // package-relative path is one a symlink can move just as easily.
        'Providers/ProviderFactory.php|.candy-code/config.dev.json' => self::PACKAGE,

        // INT-3 (plan_comparison W5, lane w5d): the foreign command floor
        // reads the claude/opencode trees the skills side already classifies
        // BOTH — a cloned repository chooses its own project copies, `~` holds
        // the user's, from one literal (XDG `.config/opencode` is home-only
        // here, so USER, matching the skills row above).
        'Commands/ForeignCommandDiscovery.php|.claude/commands' => self::BOTH,
        'Commands/ForeignCommandDiscovery.php|.opencode/command' => self::BOTH,
        'Commands/ForeignCommandDiscovery.php|.opencode/commands' => self::BOTH,
        'Commands/ForeignCommandDiscovery.php|.config/opencode' => self::USER,
        // AUT-1 (lane w5c): the schedule store is a user home file (0600,
        // `~`), same basis as the shells and media rows.
        'Background/ScheduleRegistry.php|.candy-code/schedules.json' => self::USER,

        // 'Background/ScheduleRegistry.php|.candy-code/schedules.json' row's
        // second file (§7 closeout): the schedule TOOL's description prose
        // names the same `~/.candy-code/schedules.json` store its registry
        // above classifies — the SAME path arriving in a SECOND file is the
        // derivation's bread and butter, and the classification rides with it.
        'Tools/BuiltIn/ScheduleTool.php|.candy-code/schedules.json' => self::USER,
        // C-EXT-4.b/.c (waves 16-17): the marketplace registry lives entirely
        // under `~` — `~/.candy-code/marketplaces.json` records the rows,
        // `~/.candy-code/marketplaces/<name>/` holds the checkouts — so nobody
        // but the user chose these locations, and `bundles marketplace add`
        // reads `.claude-plugin/marketplace.json` inside one of THOSE
        // home-backed checkouts (or an operator-named source dir): the manifest
        // rides its checkout's tier, which is USER here, the same basis the
        // C-EXT-4.b `.git` reads above adjudicated (§7 closeout classification).
        'Bundles/MarketplaceRegistry.php|.candy-code/marketplaces.json' => self::USER,
        'Bundles/MarketplaceRegistry.php|.candy-code/marketplaces' => self::USER,
        'Bundles/Marketplace.php|.claude-plugin/marketplace.json' => self::USER,
        // C-AGT-6.d: Bootstrap's fallback for the installed-bundle root —
        // `$home . '/.candy-code/bundles'`, the USER half of the path the
        // Bundle reader above classifies BOTH. PLG-2a adds the project leg from
        // the same literal in reportBundleRecommendations(): `$root .
        // '/.candy-code/bundles'`, where `$root` is the launch root (a clone in
        // practice), so this occurrence now serves both tiers and is BOTH (PL-2a
        // review, reclassified from USER). Its gate is is_link on both the
        // `.candy-code` directory and the bundle root, the refusal
        // bundlesExistingProjectRoot() applies to the update walk. The read
        // takes directory NAMES only (scandir plus is_dir) and never reads a
        // file's content, so a symlinked entry under a real bundle root adds
        // one name to the exclusion list and nothing more; sugar-core PathJail is the
        // gate for holders that read content, and this one does not.
        'Cli/Bootstrap.php|.candy-code/bundles' => self::BOTH,
        // C-TOOL-6.m + the self-update/push waves: three independent home-cache
        // files — the update-check notice, the mac-alt-option once-per-version
        // stamp, the first-run wizard's dismissal stamp — and the voice recorder's
        // take directory all live under `~/.candy-code/cache`, rooted at
        // `HomeDirectory::owned()`. No clone picks any of them (§7 closeout).
        'Cli/UpdateCheck.php|.candy-code/cache' => self::USER,
        'Support/MacAltNotice.php|.candy-code/cache' => self::USER,
        // Compiled PHP files, under HomeDirectory::owned() and 0700.
        'Support/OpcacheFlags.php|.candy-code/cache' => self::USER,
        // The shown-once stamp of the paid-defaults notes, under HomeDirectory::owned().
        'Support/PaidDefaultsNotice.php|.candy-code/cache' => self::USER,
        'Tui/FirstRunWizard/FirstRunWizard.php|.candy-code/cache' => self::USER,
        'Media/Voice/AudioRecorder.php|.candy-code/cache' => self::USER,
        // C-TOOL-6.j/l: the custom-theme surface is home-only — `ThemeFile`'s
        // SUBDIRECTORY constant joins onto `~`, and the settings validator's
        // refusal sentence NAMES that same path in prose. Neither resolves
        // against a checkout (§7 closeout classification).
        'Config/ThemeFile.php|.candy-code/themes' => self::USER,
        'Config/Settings/Validator/ThemeNameValidator.php|.candy-code/themes' => self::USER,
        // C-TOOL-6.a/.l: the user-tool tier, rooted at the owned home's
        // `.candy-code/tools` — the loader's one directory constant, and the
        // sentence in its own docblock is a comment the scanner never sees.
        // A project tier for tools does not exist (§7 closeout classification).
        'Tools/UserTools/UserToolLoader.php|.candy-code/tools' => self::USER,
        // C-DEV-6.b: the LSP installer's whole layout — downloads, venvs, the
        // server executables it fetches — lives under the home-private
        // `.candy-code/lsp` (installRoot()). The operator installed these; no
        // clone chooses the path (§7 closeout classification).
        'LSP/LspInstaller.php|.candy-code/lsp' => self::USER,
        // C-SES-6.h: the import-push path falls back to the user's serve state
        // dir (`$home/.candy-code/server`) when the env names none — the same
        // home-rooted state directory the `/status` pane above classifies USER.
        'Session/Import/RemoteSessionPush.php|.candy-code/server' => self::USER,
        // C-CTX-6.b/C-WEB-5.a: two protocol catalogue SENTENCES — the
        // `context.instructionWrite` description and its schema's `path`
        // field — name the operator's OWN `~/.candy-code/AGENTS.md` personal
        // memory file inside a wire string. The sentence is not a read path:
        // the loader that opens the file classifies it under the user tier,
        // and these occurrences ride with it. The trailing period is the
        // derivation's own greed at work — the capture class admits `.`, so a
        // sentence-final dot lands inside the key — and it is carried through
        // rather than laundered (§7 closeout classification).
        'Protocol/Methods/ContextMethods.php|.candy-code/AGENTS.md.' => self::USER,
        'Protocol/Schema/MethodSchemas.php|.candy-code/AGENTS.md' => self::USER,
        // rv-enduser-3's sentence, SECOND file-shape inside the SAME file: the
        // connect-failure and baseUrl hints end the sentence with the path and
        // its period in the string, so the derivation sees a distinct key. It
        // names the same user file the row above classifies (§7 closeout).
        'Providers/ProviderFactory.php|.candy-code/config.json.' => self::USER,

        // Neither: not a tier this collector is about.
        'Agents/WorktreeConfig.php|.candy-code/worktrees' => self::NOT_A_TIER,
        // OAuth discovery's wire paths. They used to sit in TWO files — the
        // `mcp auth add` command and E701's loopback flow each built the URL —
        // and audit MCP-6 collapsed both into the one helper they now share,
        // adding the RFC 9728 protected-resource suffix beside the RFC 8414
        // one. Not a tier: each is a URL path segment on an HTTP origin, never
        // joined to a filesystem root.
        // Roadmap 5.7-1: where plan mode's one allowed write may land — a
        // write DESTINATION, like the worktrees directory above, never a file
        // the session reads configuration from. `PermissionGate::isPlanFile()`
        // resolves the target as the tool will (symlinks followed) and allows
        // it only inside the root.
        'Permissions/PermissionGate.php|.candy-code/plans' => self::NOT_A_TIER,
        // The Workflow tool's description names the two `uses:` tiers to the
        // model in prose; the registry it loads through is
        // `Bootstrap::workflowRegistry()`'s, classified on Bootstrap's row.
        'Tools/BuiltIn/WorkflowTool.php|.candy-code/workflows' => self::NOT_A_TIER,
    ];

    private const REPOSITORY = 'repository-chosen';
    private const USER = 'user-tier';
    private const BOTH = 'both tiers, from one string';
    private const PACKAGE = 'package-relative';
    private const NOT_A_TIER = 'not a tier';

    /**
     * THE DERIVATION, and it is the whole point of this revision.
     *
     * The test this replaces carried the sentence "Derived from `src/`, so the
     * enumeration cannot drift from the tiers that exist" above a hard-coded
     * five-element literal. Its only contact with `src/` was
     * `assertStringContainsString($name, $wholeSrcConcatenated)` — an assertion
     * that each name it already knew was somewhere in the tree — and it closed
     * with `assertCount(5, $names)`, asserting that a five-element literal has
     * five elements. It was structurally incapable of discovering a sixth tier,
     * and BOTH names it was missing (`.claude/agents` and `.opencode/agents`)
     * were already in its own haystack, `true` on both counts. A test that calls
     * itself derived and is a literal is worse than prose, because it reads as
     * proven.
     *
     * This walks `src/` with `token_get_all()`, takes every string literal, and
     * pulls out every `.<dot-dir>/<segment>` it contains, KEYED BY THE FILE IT
     * APPEARS IN. On this tree that is NINETY-FOUR occurrences — one per entry
     * in {@see DOT_PATHS} — of SIXTY-TWO distinct paths. THIRTY-EIGHT of those
     * occurrences are repository-chosen by this file's own definition
     * ({@see repositoryChosenPaths()}: class `REPOSITORY` or class `BOTH`), and
     * they are TWENTY-NINE distinct paths — which is the figure
     * {@see testEveryRepositoryChosenPathIsNamedWhereTheClaimIsMade()} asserts,
     * on PATHS. All four figures are measured off the map above, and each is
     * written next to the thing it counts because the pair has been mixed up in
     * both directions: the first two were left at 28/20 while the map grew to
     * 30/21, and the correction that fixed them replaced a correct "ten distinct
     * paths are repository-chosen" with 10-occurrences/8-paths, which is the
     * `REPOSITORY`-class-only measurement and not what `repositoryChosenPaths()`
     * returns.
     *
     * AND THEN ALL FOUR WENT STALE AGAIN, which is why they are now ASSERTED
     * ({@see testBothCensusFiguresThisDocBlockQuotes()}) rather than merely
     * written down. Measured on the tree that added this paragraph, the map held
     * 32/23 with 16 repository-chosen occurrences over 13 paths while this
     * doc-block still read 30/21/13/10 — every one of them wrong, in the
     * doc-block whose own next sentence is about a number in prose sitting next
     * to a number that is checked. Nothing checked THESE: the assertion that
     * existed read `Bootstrap::projectTierRefusals()`'s doc-block, not this one.
     * Prose a test does not read is not documentation, it is a comment that used
     * to be true.
     *
     * A new dot-path anywhere in `src/` fails here by file and name
     * until somebody classifies it — and the SAME path arriving in a SECOND file fails too,
     * which is the case the string-keyed version could not express.
     */
    public function testTheDotPathEnumerationIsDerivedFromSrc(): void
    {
        $derived = $this->dotPathsIn(\dirname(__DIR__, 2) . '/src');

        // Sorted on both sides: the map above is grouped by classification for
        // a reader, the derivation is `ksort`ed, and the comparison is about
        // membership rather than either ordering.
        $classified = array_keys(self::DOT_PATHS);
        sort($classified);

        $this->assertSame(
            $classified,
            array_keys($derived),
            'a dot-path occurrence in src/ that this inventory does not classify: '
            . implode(', ', array_diff(array_keys($derived), array_keys(self::DOT_PATHS))),
        );
    }

    /**
     * THE TIER IS A PROPERTY OF THE OCCURRENCE, not of the string — asserted so
     * a future revision cannot quietly go back to keying on the path.
     *
     * Two strings prove it on this tree: `.candy-code/config.json` is user-tier
     * in `Host/TurnController.php` and repository-chosen in
     * `Agents/WorktreeConfig.php` (where it had no containment at all for nine
     * rounds), and `.candy-code/skills` is user-tier in
     * `Skills/ProposedSkills.php` while it serves BOTH tiers in
     * `Skills/SkillDiscovery.php`.
     */
    public function testOneDotPathCanCarryDifferentTiersInDifferentFiles(): void
    {
        $byPath = [];
        foreach (self::DOT_PATHS as $occurrence => $kind) {
            [, $path] = explode('|', $occurrence, 2);
            $byPath[$path][$kind] = true;
        }

        $this->assertSame(
            [self::REPOSITORY => true, self::USER => true],
            $byPath['.candy-code/config.json'],
            'the string that was classified user-tier everywhere while one of its two homes was ungated',
        );

        $this->assertArrayHasKey(self::BOTH, $byPath['.candy-code/skills']);
    }

    /**
     * TWENTY-NINE repository-chosen paths, and the enumeration in
     * {@see Bootstrap::projectTierRefusals()}'s own doc-block must name every one
     * of them. It named FOUR, then FIVE, both hand-written, while `src/` held
     * ten; it now names twenty-nine — the §7 closeout classified the last
     * twenty-three occurrences and grew the set with five loader-local gaps.
     * See that doc-block for which of the additions are NEW paths and which are
     * one literal reclassified.
     *
     * `BOTH` counts here: a string serving the project tier is repository-chosen
     * whatever else it also serves.
     */
    public function testEveryRepositoryChosenPathIsNamedWhereTheClaimIsMade(): void
    {
        $repository = $this->repositoryChosenPaths();

        $this->assertCount(29, $repository);

        // SCOPED TO THE DOC-BLOCKS THAT MAKE THE CLAIM, not to the file. Asserted
        // file-wide, this passed while the enumeration itself was missing a name,
        // because the same name appears backticked in another comment a few
        // hundred lines away — a false green of exactly the shape being fixed.
        $bootstrap = \dirname(__DIR__, 2) . '/src/Cli/Bootstrap.php';
        $enumeration = $this->docBlockAbove($bootstrap, 'public static function projectTierRefusals()')
            . "\n" . $this->docBlockAbove($bootstrap, 'private static array $projectTierRefusals = [];');

        foreach ($repository as $name) {
            $this->assertStringContainsString(
                '`' . $name . '`',
                $enumeration,
                "the collector's own doc-blocks must name {$name}",
            );
        }
    }

    /**
     * THE DERIVATION'S SHAPE IS THE DOMAIN OF BOTH NUMBERS, and this is what says
     * so — because a number stated without its domain is the defect this whole
     * file exists to catch, and the enumeration above had made it about itself.
     *
     * {@see dotPathsIn()} matches `.<dir>/<segment>`, so a bare dot-FILE is
     * invisible to it. `.mcp.json` is exactly that: repository-chosen, whose
     * contents name commands to `proc_open()`, gated by containment AND by
     * `trustedProjectMcp`, and a direct writer of the collector — and it is not
     * one of the ten. Both halves are asserted, so neither "TEN" nor the
     * enumeration under it can quietly start reading as "every repository-chosen
     * path".
     */
    public function testTheDerivationCannotSeeABareDotFileAndTheOneThisCollectorHoldsIsNamedAnyway(): void
    {
        $derived = $this->dotPathsIn(\dirname(__DIR__, 2) . '/src');

        foreach (array_keys($derived) as $occurrence) {
            $this->assertStringNotContainsString(
                '.mcp.json',
                $occurrence,
                'the derivation matches a dot-DIRECTORY path; a bare dot-file appearing here '
                . 'means the shape widened and both counts need re-deriving',
            );
        }

        $this->assertNotContains('.mcp.json', $this->repositoryChosenPaths());
        $this->assertSame('.mcp.json', Bootstrap::MCP_CONFIG_FILENAME, 'the file the claim below is about');

        // ...and it must still be NAMED where the counts are stated, exactly as
        // each of the ten is.
        $bootstrap = \dirname(__DIR__, 2) . '/src/Cli/Bootstrap.php';
        $enumeration = $this->docBlockAbove($bootstrap, 'public static function projectTierRefusals()')
            . "\n" . $this->docBlockAbove($bootstrap, 'private static array $projectTierRefusals = [];');

        $this->assertStringContainsString('`.mcp.json`', $enumeration);
        // And the qualifier that makes "TEN" true, rather than the bare number
        // the last revision of that doc-block carried.
        $this->assertStringContainsString('DOT-DIRECTORY', $enumeration);
    }

    /**
     * THE TWO FIGURES {@see Bootstrap::projectTierRefusals()}'s doc-block QUOTES,
     * pinned — which is the only reason either sentence can be trusted.
     *
     * The distinct-path figure had no assertion behind it and drifted: it read
     * "twenty" while `src/` held twenty-one. Nothing was wrong with the
     * enumeration — {@see testTheDotPathEnumerationIsDerivedFromSrc()} compares
     * OCCURRENCES (`file|path`) and was green throughout — but a count of
     * DISTINCT paths is a different figure over a different domain, and no test
     * had ever looked at it. That is this project's recurring defect in its
     * smallest form: a number in prose, next to a number that is checked.
     *
     * Both are asserted here rather than in the two tests that already derive
     * them, so a change that moves either one reds a test whose name says the
     * doc-block is what needs editing.
     */
    public function testBothCensusFiguresThisDocBlockQuotes(): void
    {
        $distinct = [];
        foreach (array_keys($this->dotPathsIn(\dirname(__DIR__, 2) . '/src')) as $occurrence) {
            [, $path] = explode('|', $occurrence, 2);
            $distinct[$path] = true;
        }

        self::assertCount(62, $distinct, 'distinct dot-DIRECTORY paths in src/');
        self::assertCount(29, $this->repositoryChosenPaths(), 'of which repository-chosen');

        $enumeration = $this->docBlockAbove(
            \dirname(__DIR__, 2) . '/src/Cli/Bootstrap.php',
            'public static function projectTierRefusals()',
        );

        self::assertStringContainsString('TWENTY-NINE repository-chosen', $enumeration);
        // C-EXT-4.b (wave 16) left this arm deliberately red so the prose fix
        // could not be laundered past the guard; the §7 closeout IS that fix —
        // the derived truth is now SIXTY-TWO distinct paths (57 at this file's
        // last re-derivation, plus the marketplace pin reads and the
        // twenty-three occurrences the closeout classified), and the
        // collector's doc-block below carries it. The arm keeps its design:
        // the doc-block is what needs editing when a number moves, and
        // laundering a literal down to a stale figure recreates the defect
        // this test exists to catch.
        self::assertStringContainsString('SIXTY-TWO distinct', $enumeration);

        // AND THIS FILE'S OWN DOC-BLOCK, which is where all four figures went
        // stale unnoticed — the assertions above only ever read `Bootstrap`'s.
        // Spelled out in words in the prose, so they are compared in words:
        // a digit here would pass against a paragraph that says something else.
        $ownWords = [30 => 'THIRTY', 31 => 'THIRTY-ONE', 32 => 'THIRTY-TWO',
            33 => 'THIRTY-THREE', 34 => 'THIRTY-FOUR', 35 => 'THIRTY-FIVE',
            36 => 'THIRTY-SIX', 37 => 'THIRTY-SEVEN', 38 => 'THIRTY-EIGHT',
            39 => 'THIRTY-NINE', 40 => 'FORTY', 41 => 'FORTY-ONE',
            42 => 'FORTY-TWO', 43 => 'FORTY-THREE', 44 => 'FORTY-FOUR', 45 => 'FORTY-FIVE',
            46 => 'FORTY-SIX', 47 => 'FORTY-SEVEN', 48 => 'FORTY-EIGHT', 49 => 'FORTY-NINE',
            50 => 'FIFTY', 51 => 'FIFTY-ONE', 52 => 'FIFTY-TWO', 53 => 'FIFTY-THREE',
            54 => 'FIFTY-FOUR', 55 => 'FIFTY-FIVE',
            56 => 'FIFTY-SIX', 57 => 'FIFTY-SEVEN', 58 => 'FIFTY-EIGHT',
            59 => 'FIFTY-NINE', 60 => 'SIXTY', 61 => 'SIXTY-ONE',
            62 => 'SIXTY-TWO', 63 => 'SIXTY-THREE', 64 => 'SIXTY-FOUR', 65 => 'SIXTY-FIVE',
            66 => 'SIXTY-SIX', 67 => 'SIXTY-SEVEN', 68 => 'SIXTY-EIGHT',
            69 => 'SIXTY-NINE', 70 => 'SEVENTY', 71 => 'SEVENTY-ONE', 72 => 'SEVENTY-TWO',
            73 => 'SEVENTY-THREE', 74 => 'SEVENTY-FOUR', 75 => 'SEVENTY-FIVE',
            76 => 'SEVENTY-SIX', 77 => 'SEVENTY-SEVEN', 78 => 'SEVENTY-EIGHT',
            79 => 'SEVENTY-NINE', 80 => 'EIGHTY', 81 => 'EIGHTY-ONE', 82 => 'EIGHTY-TWO',
            83 => 'EIGHTY-THREE', 84 => 'EIGHTY-FOUR', 85 => 'EIGHTY-FIVE',
            86 => 'EIGHTY-SIX', 87 => 'EIGHTY-SEVEN', 88 => 'EIGHTY-EIGHT',
            89 => 'EIGHTY-NINE', 90 => 'NINETY', 91 => 'NINETY-ONE', 92 => 'NINETY-TWO',
            93 => 'NINETY-THREE', 94 => 'NINETY-FOUR', 95 => 'NINETY-FIVE',
            96 => 'NINETY-SIX'];
        $pathWords = [21 => 'TWENTY-ONE', 22 => 'TWENTY-TWO', 23 => 'TWENTY-THREE',
            24 => 'TWENTY-FOUR', 25 => 'TWENTY-FIVE', 26 => 'TWENTY-SIX', 27 => 'TWENTY-SEVEN',
            28 => 'TWENTY-EIGHT', 29 => 'TWENTY-NINE', 30 => 'THIRTY', 31 => 'THIRTY-ONE', 32 => 'THIRTY-TWO',
            33 => 'THIRTY-THREE', 34 => 'THIRTY-FOUR', 35 => 'THIRTY-FIVE', 36 => 'THIRTY-SIX', 37 => 'THIRTY-SEVEN',
            38 => 'THIRTY-EIGHT', 39 => 'THIRTY-NINE', 40 => 'FORTY',
            41 => 'FORTY-ONE', 42 => 'FORTY-TWO', 43 => 'FORTY-THREE',
            44 => 'FORTY-FOUR', 45 => 'FORTY-FIVE', 46 => 'FORTY-SIX',
            47 => 'FORTY-SEVEN', 48 => 'FORTY-EIGHT', 49 => 'FORTY-NINE',
            50 => 'FIFTY', 51 => 'FIFTY-ONE', 52 => 'FIFTY-TWO', 53 => 'FIFTY-THREE',
            54 => 'FIFTY-FOUR', 55 => 'FIFTY-FIVE', 56 => 'FIFTY-SIX', 57 => 'FIFTY-SEVEN',
            58 => 'FIFTY-EIGHT', 59 => 'FIFTY-NINE', 60 => 'SIXTY', 61 => 'SIXTY-ONE',
            62 => 'SIXTY-TWO', 63 => 'SIXTY-THREE', 64 => 'SIXTY-FOUR', 65 => 'SIXTY-FIVE'];
        $repoWords = [13 => 'THIRTEEN', 14 => 'FOURTEEN', 15 => 'FIFTEEN',
            16 => 'SIXTEEN', 17 => 'SEVENTEEN', 18 => 'EIGHTEEN', 19 => 'NINETEEN', 20 => 'TWENTY',
            21 => 'TWENTY-ONE', 22 => 'TWENTY-TWO',
            23 => 'TWENTY-THREE', 24 => 'TWENTY-FOUR', 25 => 'TWENTY-FIVE',
            26 => 'TWENTY-SIX', 27 => 'TWENTY-SEVEN',
            28 => 'TWENTY-EIGHT', 29 => 'TWENTY-NINE',
            30 => 'THIRTY', 31 => 'THIRTY-ONE', 32 => 'THIRTY-TWO',
            33 => 'THIRTY-THREE', 34 => 'THIRTY-FOUR', 35 => 'THIRTY-FIVE',
            36 => 'THIRTY-SIX', 37 => 'THIRTY-SEVEN', 38 => 'THIRTY-EIGHT',
            39 => 'THIRTY-NINE'];

        $occurrences = \count(self::DOT_PATHS);
        $repositoryOccurrences = 0;
        foreach (self::DOT_PATHS as $kind) {
            if ($kind === self::REPOSITORY || $kind === self::BOTH) {
                ++$repositoryOccurrences;
            }
        }

        $own = $this->docBlockAbove(__FILE__, 'public function testTheDotPathEnumerationIsDerivedFromSrc()');

        self::assertArrayHasKey($occurrences, $ownWords, 'the occurrence count left the spelled-out range');
        self::assertArrayHasKey($repositoryOccurrences, $repoWords, 'the repository-chosen count left it too');

        self::assertStringContainsString(
            $ownWords[$occurrences] . ' occurrences',
            $own,
            'this file\'s doc-block quotes an occurrence count the map no longer has',
        );
        self::assertStringContainsString(
            'of ' . $pathWords[\count($distinct)] . ' distinct paths',
            $own,
            'this file\'s doc-block quotes a distinct-path count the map no longer has',
        );
        self::assertStringContainsString(
            $repoWords[$repositoryOccurrences] . ' of those',
            $own,
            'this file\'s doc-block quotes a repository-chosen OCCURRENCE count the map no longer has',
        );
        self::assertStringContainsString(
            'they are ' . $repoWords[\count($this->repositoryChosenPaths())] . ' distinct paths',
            $own,
            'this file\'s doc-block quotes a repository-chosen PATH count the map no longer has',
        );
    }

    /**
     * Which of the TWENTY-NINE reach the collector, and which are gated elsewhere.
     * TEN and NINETEEN — stated here so "nine feeders" cannot quietly stand in
     * for "and eight paths nobody drains".
     *
     * It was FIVE AND FIVE until Phase 1 item 3 wired
     * {@see Bootstrap::foreignAgentPresets()}: `.claude/agents` and
     * `.opencode/agents` moved from the gap column to the feeder column, which is
     * a named gap being closed rather than a count drifting. It became SEVEN AND
     * THREE there, and EIGHT AND TWO when Phase 2 item 4 wired
     * {@see CommandLoader} into {@see Bootstrap::chat()} and drained its
     * `refusedDirectories()` — the same shape of move, recorded the same way.
     * Phase 6 items 1+2 added THREE gaps and no feeder, making it EIGHT AND FIVE,
     * and P6.S2 added a SIXTH gap: `.candy-code/rules`, whose `RuleLoader` records
     * refusals loader-local in its own `refusedPaths()` and is never drained into
     * `$projectTierRefusals` (OD2) — a gap DELIBERATELY, not pending work, so the
     * feeder column stays EIGHT. P7.S6 added a SEVENTH gap, `.candy-code/memory`
     * — the sentinel directory `Chat::memoryImport()` records for `/memory import`
     * — gated AT ITS CALL SITE and answered in the command's own response, never
     * drained here, so the feeder column again stays EIGHT. The agents-spec
     * skill tree (`.agents/skills`) made it NINE and SEVEN: its refusals drain
     * through the same `$manager->refusedDirectories()` seam the other skill
     * trees use — the same shape of move, recorded the same way. INT-1(c)'s
     * instruction tail alias (`.github/copilot-instructions.md`) made it NINE
     * and EIGHT: `InstructionFileLoader` records refusals loader-local in its
     * own `refusedPaths()` and nothing drains them into `$projectTierRefusals`
     * — the same shape of gap `RuleLoader` keeps, entered the same way.
     * INT-2's two foreign rule trees (`.claude/rules`, `.cursor/rules`) made it NINE
     * and TEN: the SAME holder as the native rules directory, refusals loader-local in
     * `refusedPaths()` (OD2), nothing drained — the fourth reason, entered twice.
     * INT-3's three command-floor trees made it NINE and THIRTEEN, loader-gated like
     * the rules pair before them. PLG-1 (lane w6a) made it TEN and FOURTEEN: the
     * bundle floor `.candy-code/bundles` drains its containment refusals at the
     * `Bootstrap::bundles()` choke through `$discovery->refusedDirectories()`, and
     * the bundle manifest `.claude-plugin/plugin.json` is gated WITH its bundle
     * directory — a gap by the command-floor discipline, one row younger.
     * The §7 closeout made it TEN and NINETEEN: the styles tier
     * `.candy-code/styles`, the two agent-memory tiers `.candy-code/agent-memory`
     * and `.candy-code/agent-memory-local`, the `/newagent` draft tree
     * `.candy-code/agents-proposed` and the project-shipped formatter binary
     * `.bin/prettier` join the gap column — each loader-local or never-refusing,
     * none drained, entered the same way as the rows above.
     *
     * `.candy-code/commands` NEARLY WENT BACK TO THE GAP COLUMN, and the union
     * check below could not have stopped it: `assertSame($union, $paths)` plus
     * `assertSame([], $intersection)` is satisfied by 8/5 and by 7/6 alike, so
     * those two lines pin the PARTITION and say nothing about the PLACEMENT.
     * That is this project's other recurring defect — a test asserting that a
     * clause is present rather than that it is true. `chat()` really does spread
     * `$commandLoader->refusedDirectories()` into the collector, so the row is a
     * fact about `src/` and is now DERIVED from it: every path's column comes
     * from {@see DRAIN_EVIDENCE} checked against
     * {@see collectorDrains()}, and the two literals below are what that
     * derivation is compared to rather than what decides it.
     *
     * WHAT THE DERIVATION DOES NOT COVER, since a half-derived instrument that
     * reads as derived is the thing this file was rewritten once to stop being:
     * the GAP column is the absence of a {@see DRAIN_EVIDENCE} entry, so a
     * deleted entry moves a path to the gaps and reds this test with the path
     * named, but nothing here would notice a subsystem that grew a drain and a
     * matching evidence row in the same edit. The positive direction is what
     * this covers, and it is the direction the defect ran in.
     */
    public function testTheTenThatFeedTheCollectorAndTheNineteenThatAreNamedGaps(): void
    {
        $feeders = ['.agents/skills', '.claude/agents', '.claude/skills', '.opencode/agents',
            '.opencode/skills', '.candy-code/agents', '.candy-code/bundles',
            '.candy-code/commands', '.candy-code/skills', '.candy-code/workflows'];
        $gaps = ['.opencode/memory', '.candy-code/hooks.yaml',
            '.candy-code/config.json', '.candy-code/memory',
            '.candy-code/settings.json', '.candy-code/settings.local.json',
            '.candy-code/rules', '.claude/rules', '.cursor/rules',
            // INT-3 (w5d): loader-gated command floors, refusals recorded
            // loader-local and never drained — the same discipline as the
            // rules trees beside them.
            '.github/copilot-instructions.md',
            '.claude/commands', '.opencode/command', '.opencode/commands',
            // PLG-1 (w6a): the manifest is read inside a bundle directory whose
            // containment was already judged — it refuses nothing of its own.
            '.claude-plugin/plugin.json',
            // §7 closeout: the five classified late, all loader-local or
            // never-refusing. The styles tier refuses inside its own loader;
            // the two agent-memory tiers write user-home and read the
            // repository through sugar-core PathJail at their single call sites;
            // /newagent drafts are gated at the write seam; and the prettier
            // binary is located through PATH-style lookup that records
            // nothing into this collector.
            '.candy-code/styles', '.candy-code/agent-memory',
            '.candy-code/agent-memory-local', '.candy-code/agents-proposed',
            '.bin/prettier'];

        $this->assertCount(10, $feeders, 'the TEN this test is named for');
        $this->assertCount(19, $gaps, 'and the NINETEEN');

        $union = array_merge($feeders, $gaps);
        sort($union);

        $this->assertSame(
            $this->repositoryChosenPaths(),
            $union,
            'every repository-chosen path is one or the other',
        );
        $this->assertSame([], array_intersect($feeders, $gaps), 'and never both');

        // THE PLACEMENT, derived. `src/` decides which column each path is in;
        // the arrays above only get to agree with it.
        foreach ($this->repositoryChosenPaths() as $path) {
            $evidence = self::DRAIN_EVIDENCE[$path] ?? null;
            $drained = $evidence !== null && $this->collectorDrains($evidence);

            $this->assertContains(
                $path,
                $drained ? $feeders : $gaps,
                $drained
                    ? "{$path}: src/Cli/Bootstrap.php spreads `{$evidence}` into "
                        . '$projectTierRefusals, so this path is a FEEDER'
                    : "{$path}: nothing in src/Cli/Bootstrap.php spreads its subsystem's "
                        . 'refusals into $projectTierRefusals, so this path is a named GAP',
            );
        }
    }

    /**
     * The drain expression that carries each FEEDER's refusals into
     * {@see Bootstrap::$projectTierRefusals}. A path with no entry here is a
     * named gap.
     *
     * KEYED BY DOT-PATH, NOT BY OWNING CLASS, and that is not a convenience.
     * `.candy-code/agents` and `.candy-code/hooks.yaml` are both literals in
     * `Cli/Bootstrap.php` — one a feeder, one a gap — so "which class holds the
     * literal" cannot answer "does it reach the collector". Three receivers do
     * double duty in the other direction: `$registry->refusedDirectories()`
     * covers the native and foreign agent registries alike (both write through a
     * `$registry` variable), and `$manager->refusedDirectories()` covers all
     * three skill tiers, which is correct — a single drain feeding several tiers
     * is one drain.
     *
     * @var array<string, string>
     */
    private const DRAIN_EVIDENCE = [
        '.agents/skills' => '$manager->refusedDirectories()',
        '.claude/agents' => '$registry->refusedDirectories()',
        '.claude/skills' => '$manager->refusedDirectories()',
        '.opencode/agents' => '$registry->refusedDirectories()',
        '.opencode/skills' => '$manager->refusedDirectories()',
        '.candy-code/agents' => '$registry->refusedDirectories()',
        '.candy-code/bundles' => '$discovery->refusedDirectories()',
        '.candy-code/commands' => '$commandLoader->refusedDirectories()',
        '.candy-code/skills' => '$manager->refusedDirectories()',
        '.candy-code/workflows' => '$registry->projectTierRefusal()',
    ];

    /**
     * Does `src/Cli/Bootstrap.php` carry `$expression` in a position that
     * reaches {@see Bootstrap::$projectTierRefusals}?
     *
     * COMMENTS STRIPPED FIRST, with `token_get_all()`, because this file's own
     * doc-blocks quote every one of these expressions — a plain
     * `str_contains()` over the source would answer `true` for a drain that had
     * been deleted and only described. That is the exact shape of the defect
     * this method exists to catch, so it must not be built out of it.
     *
     * A WINDOW rather than the statement, because two of the six drains assign
     * the seam's result to a local first (`$refusal = $registry->…;` then
     * `self::$projectTierRefusals[$path] = $refusal;`), so the expression and
     * the write are different statements. 1200 code characters before each
     * mention of the collector and 400 after; measured against the widest gap in
     * `src/` today, which is the workflow registry's at roughly 120.
     */
    private function collectorDrains(string $expression): bool
    {
        $code = '';
        foreach (token_get_all((string) file_get_contents(
            \dirname(__DIR__, 2) . '/src/Cli/Bootstrap.php',
        )) as $token) {
            if (\is_array($token)) {
                if ($token[0] === \T_COMMENT || $token[0] === \T_DOC_COMMENT) {
                    continue;
                }
                $code .= $token[1];
                continue;
            }
            $code .= $token;
        }

        $needle = 'self::$projectTierRefusals';
        $offset = 0;
        while (($at = strpos($code, $needle, $offset)) !== false) {
            $from = max(0, $at - 1200);
            if (str_contains(substr($code, $from, ($at - $from) + 400), $expression)) {
                return true;
            }
            $offset = $at + \strlen($needle);
        }

        return false;
    }

    /**
     * The distinct dot-paths any occurrence of which serves the project tier.
     *
     * @return list<string>
     */
    private function repositoryChosenPaths(): array
    {
        $paths = [];
        foreach (self::DOT_PATHS as $occurrence => $kind) {
            if ($kind === self::REPOSITORY || $kind === self::BOTH) {
                [, $path] = explode('|', $occurrence, 2);
                $paths[$path] = true;
            }
        }

        $paths = array_keys($paths);
        sort($paths);

        return $paths;
    }

    /**
     * DORMANT IS NOT UNGATED — the finding this round's gating work came from.
     * Each dormant holder routes its non-`~` directory through
     * {@see \SugarCraft\Core\Util\PathJail}, so "nothing constructs it
     * yet" is never again the whole answer to "is it contained".
     *
     * THIS PROVIDER NO LONGER CARRIES THE GATE REQUIREMENT ON ITS OWN. The
     * requirement is keyed to holding a repository-chosen directory, not to being
     * dormant, so it is driven from {@see holdersOfARepositoryChosenDirectory()};
     * a holder that acquires a production caller moves to
     * {@see wiredHolders()} and keeps every gate. What this list still states, and
     * the only thing it states, is which holders nothing in `src/` or `bin/`
     * constructs.
     *
     * THE DOC-BLOCK HERE SAID "FOUR" WHILE THE PROVIDER RETURNED THREE, and a
     * fourth genuinely existed: {@see \SugarCraft\Code\Agents\WorktreeConfig}
     * read `.candy-code/config.json` from `__DIR__` with no containment at all,
     * and {@see \SugarCraft\Code\Agents\WorktreeManager} then turned that file's
     * `worktreeIncludeFile` value into a read of an arbitrary file and every one
     * of its lines into a copy pattern — measured reading outside the checkout
     * AND writing outside the worktree. A count in a doc-block disagreeing with
     * the list under it, in the test that exists to catch counts disagreeing with
     * lists, is why this provider is now the ONLY place the number lives.
     *
     * THE REQUIRED GATE KINDS ARE PER-HOLDER, not one blanket pair, because
     * "both gates everywhere" is a claim that is FALSE of one of them and a test
     * asserting it would have to be weakened rather than met.
     * {@see \SugarCraft\Code\Agents\WorktreeManager} has no directory to
     * ANCHOR: both of its boundaries are entry-level — the include file against
     * the repo root, and each copy pattern's source against the same root — so
     * it needs `within` twice and `below` never. Writing the expectation down
     * per holder is the difference between a pinned decision and a hole.
     *
     * @return array<string, array{0: string, 1: class-string, 2: list<string>}>
     */
    public static function dormantHolders(): array
    {
        return [
            'worktree config' => [
                'src/Agents/WorktreeConfig.php',
                \SugarCraft\Code\Tests\Agents\WorktreeConfigTest::class,
                ['below', 'within'],
            ],
            'worktree include resolution' => [
                'src/Agents/WorktreeManager.php',
                \SugarCraft\Code\Tests\Agents\WorktreeIncludeContainmentTest::class,
                ['within'],
            ],
        ];
    }

    /**
     * The holders that are NO LONGER DORMANT and must keep every gate they were
     * given while they were.
     *
     * {@see \SugarCraft\Code\Agents\ForeignAgentPresetRegistry} left
     * {@see dormantHolders()} when Phase 1 item 3 wired it into
     * {@see Bootstrap::foreignAgentPresets()}. Moving it out of that provider
     * without moving it into this one would have DELETED the gate requirement at
     * the exact moment the class acquired a production caller — the inverse of the
     * defect this file was written for, and the reason the requirement is keyed to
     * "holds a repository-chosen directory" rather than to "is dormant".
     *
     * @return array<string, array{0: string, 1: class-string, 2: list<string>}>
     */
    public static function wiredHolders(): array
    {
        return [
            'foreign agent presets' => [
                'src/Agents/ForeignAgentPresetRegistry.php',
                \SugarCraft\Code\Tests\Agents\ForeignAgentPresetDirContainmentTest::class,
                ['below', 'within'],
            ],
            // Left dormantHolders() when Phase 2 item 4 wired it
            // into Bootstrap::chat(). Same tuple, deliberately: the gate
            // requirement is keyed to holding a repository-chosen directory, not
            // to being dormant, so acquiring a caller must not drop a single
            // required gate.
            'custom commands' => [
                'src/Commands/CommandLoader.php',
                \SugarCraft\Code\Tests\Support\CommandLoaderContainmentTest::class,
                ['below', 'within'],
            ],
            // Left dormantHolders() when P6.S2 rulings D1/D2 shipped: `Runtime`
            // now constructs `RuleLoader` at the single prompt-sections
            // construction site, so the three-tier rules surface has a
            // production caller. Same tuple, deliberately — the gate
            // requirement is keyed to holding the repository-chosen
            // `.candy-code/rules` directory, not to being dormant, so the move
            // keeps the `below` (directory anchor) + `within` (per-entry) pair
            // the row carried while it was dormant, exactly as the
            // `custom commands` precedent above records.
            'rule files' => [
                'src/Context/RuleLoader.php',
                \SugarCraft\Code\Tests\Context\RuleLoaderContainmentTest::class,
                ['below', 'within'],
            ],
            // Left dormantHolders() when P7.S6 wired it into
            // Chat::memoryImport() behind `/memory import`. Same tuple,
            // deliberately — the gate requirement is keyed to holding the
            // repository-chosen `.opencode/memory` directory, not to being
            // dormant, so acquiring a production caller must not drop a single
            // required gate, exactly as the `custom commands` precedent above
            // records.
            'foreign memory import' => [
                'src/Memory/ForeignMemoryImporter.php',
                \SugarCraft\Code\Tests\Memory\ForeignMemoryImporterContainmentTest::class,
                ['below', 'within'],
            ],
        ];
    }

    /**
     * Every holder of a repository-chosen directory, dormant or wired — the union
     * the gate requirement is actually keyed to.
     *
     * @return array<string, array{0: string, 1: class-string, 2: list<string>}>
     */
    public static function holdersOfARepositoryChosenDirectory(): array
    {
        return [...self::dormantHolders(), ...self::wiredHolders()];
    }

    /**
     * PRESENCE IS NOT ENFORCEMENT, which is the category this class's own
     * doc-block opens by condemning — and this test was an instance of it. It
     * was `assertStringContainsString('\SugarCraft\Core\Util\PathJail::below(', $source)`, which a
     * gate whose RESULT IS DISCARDED satisfies exactly as well as a real one.
     * That is the same defect
     * {@see \SugarCraft\Code\Tests\Support\ContainedPathInventoryTest} measured
     * on `InstructionFileLoader::loadRoot()`: call present, result thrown away,
     * escape fully live, every string-presence assertion green.
     *
     * So each holder must have BOTH gates with their results CONSUMED — decided
     * by the same statement-level rule the inventory uses — and must name a test
     * class that DRIVES them. A gate nobody executes is a gate nobody has
     * checked; the inventory can see that a compare is written and enforcing,
     * and only a behavioural test can see that it is correct.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('holdersOfARepositoryChosenDirectory')]
    public function testEveryHolderOfARepositoryChosenDirectoryIsGated(
        string $relative,
        string $driver,
        array $requiredGates,
    ): void {
        $consumed = $this->consumedContainmentCalls(\dirname(__DIR__, 2) . '/' . $relative);

        foreach ($requiredGates as $gate) {
            $this->assertContains($gate, $consumed, "{$relative} calls \SugarCraft\Core\Util\PathJail::{$gate}() and uses the answer");
        }

        $this->assertTrue(class_exists($driver), "{$relative} names a test class that drives its gates");
        $this->assertNotSame(
            [],
            array_filter(
                get_class_methods($driver),
                static fn (string $method): bool => str_starts_with($method, 'test'),
            ),
            "{$driver} has at least one test",
        );
    }

    /**
     * The names of every `\SugarCraft\Core\Util\PathJail::within()`/`::below()` in $file whose
     * result the enclosing statement CONSUMES.
     *
     * A deliberately small reimplementation of
     * {@see \SugarCraft\Code\Tests\Support\ContainedPathInventoryTest}'s rule
     * rather than a call into it: this file asks a yes/no question per holder,
     * that one derives a whole-tree census, and sharing the machinery would make
     * the census's data providers depend on this class's fixtures. What is
     * shared is the RULE — a call that is the whole of its own expression
     * statement has nowhere to put its answer.
     *
     * @return list<string>
     */
    private function consumedContainmentCalls(string $file): array
    {
        $tokens = [];
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (\is_array($token)
                && \in_array($token[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)
            ) {
                continue;
            }

            $tokens[] = $token;
        }

        $consumed = [];
        foreach ($tokens as $i => $token) {
            if (!\is_array($token) || $token[0] !== \T_DOUBLE_COLON) {
                continue;
            }

            $subject = $tokens[$i - 1] ?? null;
            $method = $tokens[$i + 1] ?? null;

            if (!\is_array($method) || $method[0] !== \T_STRING
                || !\in_array(strtolower($method[1]), ['within', 'below'], true)
            ) {
                continue;
            }

            if (!\is_array($subject) || $subject[0] !== \T_NAME_FULLY_QUALIFIED || $subject[1] !== '\\SugarCraft\\Core\\Util\\PathJail') {
                continue;
            }

            $before = $tokens[$i - 2] ?? null;
            $discarded = $before === null
                || \in_array($before, [';', '{', '}', ':', ')'], true)
                || (\is_array($before) && \in_array($before[0], [\T_OPEN_TAG, \T_ELSE, \T_DO], true));

            if (!$discarded) {
                $consumed[] = strtolower($method[1]);
            }
        }

        return array_values(array_unique($consumed));
    }

    /**
     * Every `.<dir>/<segment>` appearing in a string literal under $src, keyed
     * `<file>|<dot-path>`.
     *
     * KEYED BY THE OCCURRENCE, not by the path — see {@see DOT_PATHS} for the
     * ninth ungated read path the path-keyed version classified as safe. The
     * file is part of the key because the TIER is a property of where the
     * string is used, not of the string.
     *
     * Token-derived rather than grepped: a `.claude/agents` inside a doc-comment
     * is a cross-reference, and an earlier instrument's whole-file concatenation
     * could not tell one from a path the code builds.
     *
     * @return array<string, true> `<file>|<dot-path>` => true, sorted by key
     */
    private function dotPathsIn(string $src): array
    {
        $found = [];
        $walk = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
        );

        /** @var \SplFileInfo $file */
        foreach ($walk as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), \strlen($src) + 1);
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (!\is_array($token)
                    || !\in_array($token[0], [\T_CONSTANT_ENCAPSED_STRING, \T_ENCAPSED_AND_WHITESPACE], true)
                ) {
                    continue;
                }

                if (preg_match_all('#(?:^|/|\'|")(\.[a-z][a-z0-9._-]*/[A-Za-z0-9._-]+)#', $token[1], $matches)) {
                    foreach ($matches[1] as $hit) {
                        $found[$relative . '|' . $hit] = true;
                    }
                }
            }
        }

        ksort($found);

        return $found;
    }

    /**
     * The doc-comment immediately preceding $signature, and nothing else in the
     * file — see {@see testEveryRepositoryChosenPathIsNamedWhereTheClaimIsMade()}
     * for why the narrowing is the point. (This cited
     * `testTheFiveRepositoryChosenDirectoryNames()`, a method renamed two rounds
     * ago and gone; a `{@see}` to nothing is the same drift class in miniature.)
     */
    private function docBlockAbove(string $file, string $signature): string
    {
        $lines = (array) file($file);

        $end = null;
        foreach ($lines as $i => $line) {
            if (str_contains((string) $line, $signature)) {
                $end = $i;

                break;
            }
        }

        $this->assertNotNull($end, "{$signature} not found in {$file}");

        $block = [];
        for ($i = (int) $end - 1; $i >= 0; --$i) {
            $trimmed = trim((string) $lines[$i]);
            $block[] = $trimmed;
            if (str_starts_with($trimmed, '/**')) {
                break;
            }

            $this->assertTrue(
                $trimmed === '' || str_starts_with($trimmed, '*'),
                "no doc-block immediately above {$signature}",
            );
        }

        return implode("\n", array_reverse($block));
    }
}
