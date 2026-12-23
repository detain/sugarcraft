<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * The sugar-core PathJail call-site inventory, DERIVED instead of trusted. It used to
 * live in ContainedPath's class doc-block, which is gone with the class (PL-2b).
 *
 * The inventory is a security argument — "one implementation, and here is every
 * place that does not use it" — and it was hand-maintained across three rounds,
 * drifting each time. Every figure it quotes is measured here, per file, so the
 * prose cannot outlive the tree.
 *
 * WHAT CHANGED IN THIS REVISION, and why the previous bound statement was not
 * good enough. It read: "this counts the compares that are WRITTEN … it cannot
 * catch a read path that never had a compare." True, and much too flattering.
 * Two classes of defect were measured passing straight through the old
 * regex-based instrument, and NEITHER of them is a read path without a compare:
 *
 *  (a) A NEUTERED GATE KEEPS ITS COUNT. Replacing `InstructionFileLoader::loadRoot()`'s
 *      `if (!\SugarCraft\Core\Util\PathJail::within($path, $this->repoRoot)) { continue; }` with
 *      the bare statement `\SugarCraft\Core\Util\PathJail::within($path, $this->repoRoot);` —
 *      call present, RESULT DISCARDED, escape fully restored — left this file at
 *      `OK (5 tests, 14 assertions)`. The escape was caught, but by
 *      {@see \SugarCraft\Code\Tests\Context\InstructionFileLoaderContainmentTest}
 *      (2 failures), not by the instrument whose whole job is to see gates.
 *
 *  (b) FIVE REAL HAND-SPELLED CONTAINMENT COMPARES WENT UNCOUNTED. Each was
 *      added to `src/Support/HomeDirectory.php` in turn and the inventory stayed
 *      `OK (5 tests, 14 assertions)` every time: arguments swapped
 *      (`str_starts_with($b . '/', $p)`), interpolated (`"$b/"`),
 *      `DIRECTORY_SEPARATOR`, `strncmp(…) === 0`, and a variable class name
 *      (`$c = \SugarCraft\Core\Util\PathJail::class; $c::within(…)`).
 *
 * So the instrument is no longer a line-regex. Both halves are derived from
 * `token_get_all()`:
 *
 *  - the ROUTED half counts a call site only when its RESULT IS USED, and a
 *    discarded result is a hard failure with its file and line named
 *    ({@see testNoRoutedContainmentCallHasItsResultDiscarded()});
 *  - the HAND-SPELLED half parses each `str_starts_with`/`strncmp`/
 *    `substr_compare` call's ARGUMENT LIST and asks whether any argument is
 *    boundary-suffixed, in any of the five spellings above.
 *
 * WHAT CHANGED AGAIN, because the previous revision's own two headline claims
 * were both false in the commit that made them:
 *
 *  (c) "ROUTED counts a call only when its result is consumed, and a discarded
 *      result is a hard failure." It was decided by the ONE token two places
 *      before the call, against the set `['{', '}', ';']` — while the doc-block
 *      claimed `:` was in it too. Probed directly, SEVEN discarded shapes
 *      reported `used: true`; mutating `InstructionFileLoader::loadRoot()`'s gate
 *      to `$unusedGateResult = \SugarCraft\Core\Util\PathJail::within(…);` left this file at
 *      `OK (26 tests, 39 assertions)` while `loadRoot()` returned
 *      `TOP-SECRET-AAA sk-live-DEADBEEF` out of a file symlinked out of the
 *      checkout. All seven are now data rows on
 *      {@see testTheInstrumentTellsAGateFromADiscardedCall()} and the rule is
 *      the STATEMENT rather than a token — see {@see routedCallsIn()}.
 *
 *  (d) "its blind spots are now MEASURED." Four more were measured that fell in
 *      none of the stated categories:
 *      `strncasecmp($p, $b . '/', …)` (the case-insensitive-filesystem
 *      spelling — the FUNCTION LIST was closed at three names),
 *      `sprintf('%s/', $b)`, a heredoc boundary, and `$b . '/' . ''` (only the
 *      LAST concat operand was examined). All four are now data rows on
 *      {@see testTheInstrumentRecognisesEverySpellingItClaimsTo()}.
 *
 * AND AGAIN, because the STATEMENT rule that replaced the one-token rule was
 * itself wrong in both directions:
 *
 *  (e) TWO FALSE GREENS — the direction this instrument exists to remove. The rule
 *      was "a prefix made only of value-neutral operators is an expression
 *      statement", i.e. anything ELSE meant used; so `$x && \SugarCraft\Core\Util\PathJail::within($a,
 *      $b);` reported `used: true` on the strength of `$x` and `&&`, while the
 *      statement is an expression statement and the call is its LAST operand, whose
 *      value nothing reads. And a closure — `$gate = function () { return
 *      \SugarCraft\Core\Util\PathJail::within($a, $b); };`, never invoked — reported `used: true`
 *      because `return` genuinely consumes a value inside a function that never
 *      runs. Consumption is now NAMED rather than inferred from "not neutral"
 *      ({@see prefixConsumesTheValue()}), and when the consumer is an anonymous
 *      function the same question is asked of ITS value
 *      ({@see enclosingAnonymousFunction()}).
 *
 *  (f) TWO FALSE REDS, which fail
 *      {@see testNoRoutedContainmentCallHasItsResultDiscarded()} on correct code
 *      rather than letting an escape through — the cheaper direction, and still a
 *      defect. A NAMED ARGUMENT's `:` (`f(anchoredIn: \SugarCraft\Core\Util\PathJail::below(…))`)
 *      was the third kind of `:` and was absent from the enumeration in
 *      {@see statementStartIn()}, which listed only the ternary and the
 *      `case`/label forms. And `\SugarCraft\Core\Util\PathJail::within($a, $b) or throw new …;`
 *      has an empty prefix while being a gate — in `a OP b` with a
 *      short-circuiting `OP`, `a`'s value is read to decide whether `b` runs
 *      ({@see shortCircuitsAfter()}).
 *
 *      A THIRD, found by running the corrected rule against `src/` rather than
 *      against the data provider: `)` was treated as a statement boundary, on the
 *      claim that a `)` reachable back from a class expression "can only be a
 *      control-structure header". `if (is_dir($dir) && !\SugarCraft\Core\Util\PathJail::below($dir,
 *      $projectRoot))` — inside `ForeignMemoryImporter::importOpencode()` — reaches back over `!`
 *      and `&&` to the `)` of `is_dir($dir)`, so the statement was cut mid-condition
 *      and a live gate read as discarded. A `)` is now stepped over to its matching
 *      `(`.
 *
 *      The ternary disambiguation itself was correct in both directions and is
 *      untouched.
 *
 * THE BOUND THAT REMAINS, re-measured after that widening rather than restated.
 * This instrument sees a containment compare when it is a call to one of the
 * four functions in {@see COMPARE_FUNCTIONS} carrying a separator-suffixed
 * argument in one of three token shapes, or a `::within()`/`::below()` whose
 * result the enclosing statement consumes. It does NOT see:
 *
 *  - a compare whose separator was concatenated onto a variable in an EARLIER
 *    statement (`$prefix = $b . '/';` then `str_starts_with($p, $prefix)`);
 *  - a compare built out of `preg_match()`, `substr()`, `strpos()` or
 *    `str_contains()`;
 *  - a compare whose boundary is a bare LITERAL (`str_starts_with($p, '/srv/')`),
 *    excluded on purpose — see {@see isBoundarySuffixed()} clause 3 for why the
 *    argument must also mention a variable, and for the six files that
 *    condition keeps out;
 *  - a compare living in a dependency;
 *  - a result assigned to a PROPERTY, an array element or anything else that is not
 *    a bare `$var` at the start of the statement, and then never read
 *    ({@see resultIsUsed()} handles the `$var = …` shape only — for any right-hand
 *    side now, but only for that left-hand one);
 *  - a discarded result inside a NAMED function or method nobody calls: the closure
 *    recursion above stops at a named declaration on purpose, since "who calls this
 *    method" is a whole-program question and this instrument's unit is a statement;
 *  - a read path with no compare at all — which is what
 *    `InstructionFileLoader::loadRoot()` and `loadForPath()` were while this
 *    file's ancestor listed the file as audited, and what
 *    `WorktreeConfig::new()` was one round later.
 *
 * The first three are asserted as misses in
 * {@see testTheInstrumentsOwnBlindSpotsAreMeasuredNotAssumed()}, so the bound is
 * a measurement rather than a claim. THE LAST ONE IS THE ONE THAT KEEPS
 * BITING: it has now produced the sixth, seventh, eighth and ninth read paths,
 * and no widening of this instrument will ever catch it. Only a reviewer reading
 * the read paths does.
 */
final class ContainedPathInventoryTest extends TestCase
{
    use DropsInsignificantTokensTrait;

    /**
     * The functions a path-against-boundary prefix compare can be written with.
     *
     * `strncasecmp` is the fourth and it was the one that mattered: it is how a
     * containment compare is written for a CASE-INSENSITIVE filesystem, and with
     * the list closed at three it was invisible to the instrument and to every
     * category of the instrument's own stated bound.
     */
    private const COMPARE_FUNCTIONS = ['str_starts_with', 'strncmp', 'strncasecmp', 'substr_compare'];

    /** The class every routed call must resolve to, however it is spelled. */
    private const SUGAR_CORE_PATH_JAIL = 'SugarCraft\Core\Util\PathJail';

    /**
     * The compare calls the sugar-core PathJail predicate holds, pinned by
     * {@see testThePathJailPredicateHoldsItsCompareCount()}. Each is named so a
     * failure says where the new compare landed:
     *  - `candidate()`: the absolute-path test (`str_starts_with($path, '/')`),
     *    which is not a containment compare at all;
     *  - `insideBeneath()`: the containment compare `inside()` delegates to;
     *  - `relation()`: the containment compare `compare()` delegates to, with
     *    the boundary suffix taken from the separator it is handed.
     */
    private const PATH_JAIL_COMPARE_CALLS = 3;

    /**
     * Which `src/` files hold an ENFORCING containment call, and how many.
     *
     * PUBLIC because {@see ReadPathCensusTest} asks it: that instrument enumerates
     * read/execute SINKS and requires each to name its gate, and a row claiming
     * `CONTAINED` is checked against this map. Sharing the constant is what stops
     * the two instruments holding two answers to "which files hold a gate" — the
     * same reason {@see \SugarCraft\Core\Util\PathJail} is one predicate.
     *
     * It is a LITERAL that {@see testTheRoutedCallSiteInventory()} asserts against a
     * derivation over `src/`, not a hand-maintained list: the derivation is what
     * makes it true, and its publication is what makes it reusable.
     *
     * @var array<string, int>
     */
    public const ROUTED_CALL_SITES = [
        'Agents/AgentPresetRegistry.php' => 3,
        // The a2a lane added this call but never took the row; cured here so
        // the derivation and the map agree again (the scan found it, the map
        // did not name it — exactly the drift this guard exists for).
        // a5 (cc-eval capability bank): a stored card is read back only
        // through the jail — the is_link()/below() refusal at the store's
        // read leg is one routed compare, and it answers refusal with null.
        'Agents/CapabilityCardStore.php' => 1,
        // Whether another worktree sits inside the one about to be removed.
        'Agents/ForeignAgentPresetRegistry.php' => 2,
        'Agents/WorktreeConfig.php' => 2,
        'Agents/WorktreeInspection.php' => 1,
        'Agents/WorktreeManager.php' => 3,
        // C-WEB-7.c: the non-git walk's per-frame containment re-check moved
        // with the walk into the memoized lister.
        'Attachments/WorkspaceWalk.php' => 1,
        // siblingRunsDir(): the worktrees directory is hidden from a worktree
        // agent's parent read root unless it holds the parent checkout itself.
        'Backend/EngineBackend.php' => 1,
        // Two compares: manifestPath()'s escapesBundle() refuses a manifest whose
        // real path leaves the bundle directory before fromDir() reads it, and the
        // entrypoints reader bounds every declared file with one
        // \SugarCraft\Core\Util\PathJail::below() compare before the loader may touch it.
        'Bundles/Bundle.php' => 2,
        // C-EXT-4.a: the catalog file and every relative source inside its
        // checkout are bounded by one compare each — the read gate in
        // read(), the path gate in resolveRelative().
        'Bundles/Marketplace.php' => 2,
        // C-EXT-4.a: the checkout a catalog is read from is re-checked below
        // the base the registry was built with, so a planted link out of it
        // answers null instead of a path.
        'Bundles/MarketplaceRegistry.php' => 1,
        // C-CTX-3.a: `/instructions open` creates the personal instruction
        // file empty when the editor is asked to open it before it exists.
        // The routed within() asks the one boundary that makes that write safe
        // — the freshly-ensured `.candy-code` directory must still resolve
        // inside the owned home after the mkdir (the post-check quick-add
        // spells by hand at Chat.php's count of two; this arm reaches the
        // routed class instead, so no by-hand spelling grows here).
        // Channels/BundleChannelLoader.php: the trust-gated loader bounds every
        // manifest-named entrypoint file with its own containment compare.
        'Channels/BundleChannelLoader.php' => 1,
        'Chat.php' => 1,
        // P4PRODUCT: the doctor's channel-status rows bound each manifest-named
        // entrypoint below its bundle directory before reporting it — one
        // compare at src/Cli/DoctorChannelsChecks.php:129, names only, never
        // rows(): the doctor answers what a trusted bundle declares and reads
        // none of the inbound content sitting behind that gate.
        'Cli/DoctorChannelsChecks.php' => 1,
        // harnessReadRoots(): a workflow capture directory or skill directory
        // already inside the workspace root needs no extra read root, so the
        // routed within() drops it — a names-only compare, no file is read.
        'Cli/LaunchContext.php' => 1,
        'Cli/McpDecision.php' => 1,
        // PLG-1 P1 step 6 (code-chat §10, owner ruling D1 reversal; FIX-2: the
        // loop moved out of Bootstrap::hooks() with the ratchet extraction, so
        // the credit follows the bytes): the trusted-bundle hooks loop in
        // Bootstrap::registerTrustedBundleHooks() (trait TrustedBundleHooks)
        // re-asserts bundle containment over every raw manifest-declared hook
        // path before the entry is loaded — the loader's own compare guards
        // classes, this one guards hook data files.
        'Cli/TrustedBundleHooks.php' => 1,
        'Commands/CommandLoader.php' => 2,
        'Commands/CommandSpec.php' => 1,
        'Config/LayeredSettings.php' => 2,
        'Config/Settings/SettingsWriter.php' => 1,
        'Context/Compaction/ReinjectionPlan.php' => 2,
        'Context/InstructionFileLoader.php' => 9,
        'Context/ProjectMemoryWriter.php' => 1,
        'Context/RepoMapBlock.php' => 3,
        'Context/RuleLoader.php' => 3,
        // ISS-039 (W1 review fix): a bare relative user-tier hook command is
        // anchored to the config directory only when a contained file exists
        // there — the anchor refuses a candidate that escapes the base before
        // anything decides to run it. ONE compare, the directory-is-base shape:
        // the boundary is the config directory the command was found under.
        'Hooks/HookConfig.php' => 1,
        // A file a chat's text names: `PathJail::resolve()` lets a tool read its
        // own spilled output outside the project, and this compare does not.
        'Host/ChatTextJudge.php' => 1,
        // C-EXT-3.d: the draft tier of /agents. Both compares bound a READ:
        // the listing read of each glob-found draft, and the accept leg's
        // body read before the consent print and the rename. A grafted
        // DIRECTORY link passes is_link() and is_file(); only the realpath
        // compare under the project root keeps a foreign body out of the
        // live tier.
        'Host/Commands/AgentsHostCommand.php' => 2,
        'Host/Commands/MemoryCommand.php' => 1,
        'MCP/GitCommandHandlers.php' => 2,
        // C-AGT-3.b: the agent-scoped memory tier writes its note through a
        // temp-create + rename and asks `below()` that the resolved store
        // directory still sits under the boundary the caller named — the one
        // path leg where a grafted link could otherwise land bytes outside
        // the agent's own store.
        'Memory/AgentMemory.php' => 1,
        'Memory/ForeignMemoryImporter.php' => 2,
        // Only judges: a read-only command's file is looked up behind its
        // links before the command may run unasked.
        'Permissions/GitRepositories.php' => 1,
        'Permissions/ProjectLinks.php' => 1,
        // A listed instruction file is judged against the directory it was listed from.
        'Protocol/InstructionDocument.php' => 1,
        'Protocol/Methods/ContextMethods.php' => 1,
        'Providers/ProviderFactory.php' => 2,
        'Server/Http/StaticFiles.php' => 1,
        'Skills/ProposedSkills.php' => 1,
        // C-EXT-2.a grew the fourth: the asset walk bounds every depth-capped
        // entry it yields under the skill directory, beside the two read
        // gates and the anchored-directory leg already counted.
        'Skills/SkillLoader.php' => 4,
        'Support/Directories/DirectoryBrowser.php' => 3,
        // ROOTFIX: SafeDelete is the single answer to "may this be unlinked"
        // for every sweep routine; its two arms (symlink, regular) each ask
        // this class instead of re-spelling a boundary compare.
        'Support/SafeDelete.php' => 2,
        // hidden(): the agent's own worktree sits in the hidden worktrees
        // directory, so a path inside it is never hidden.
        'Tools/FileToolConfinement.php' => 2,
        'Workflows/WorkflowRegistry.php' => 3,
    ];

    private string $srcDir;

    protected function setUp(): void
    {
        $this->srcDir = \dirname(__DIR__, 2) . '/src';
    }

    /**
     * `Host/Commands/MemoryCommand.php` is the SIXTEENTH file (the gate sat in
     * `Chat.php` until roadmap O-2h moved `/memory` there), and like
     * `Cli/McpDecision.php` it arrived with the operation it gates — a WRITE
     * rather than a read: the `/memory import` sentinel directory
     * `.candy-code/memory` under the project root is chosen by the clone, so
     * `MemoryCommand::writeImportSentinel()` anchors it before recording anything (and lands the file by temp-create
     * + rename, so the compare plus the rename together leave a planted
     * symlink neither a read target nor a write path). ONE compare, the
     * McpDecision shape: the boundary is the project root and the guarded path
     * is a single directory, not a walk over a directory's entries.
     *
     * `Config/LayeredSettings.php` is the THIRTEENTH file, and it arrived with
     * the reads it gates: the project tier's `.candy-code/settings.json` and
     * `settings.local.json` are chosen by whoever wrote the repository, so the
     * settings DIRECTORY and each file inside it are both bounded before a byte
     * is read. TWO compares for the layer as a whole rather than two per file —
     * `below()` on the directory once, then `within()` per file — which is the
     * anchor-plus-entry pair `Commands/CommandLoader.php` holds and NOT
     * `Cli/McpDecision.php`'s single compare, because here the boundary is not the
     * root: `.candy-code` is a directory inside it that one committed symlink
     * relocates wholesale, and a per-file check inside a relocated directory
     * passes. Both boundaries are driven by
     * {@see \SugarCraft\Code\Tests\Config\LayeredSettingsTest} — the
     * directory's by one test, the per-file compare by TWO, and the second of
     * those is the one that pins WHAT the per-file compare is against. It was
     * one test each until a mutation swapping the per-file boundary from the
     * settings directory to the project root survived: the only case that
     * existed pointed its link OUTSIDE the checkout, which the root-level
     * compare catches too. `…AnInTreeFileOutsideTheSettingsDirIsRefused` is the
     * case that separates them, and the sentence this replaces claimed a
     * coverage that did not exist.
     *
     * `Commands/CommandSpec.php` is the twelfth file to acquire a routed call
     * site (FOURTH in this map's order, which is alphabetical), and it arrived with the read
     * it gates: {@see \SugarCraft\Code\Commands\CommandSpec::includeFile()}
     * resolves an `@path` written inside a command file — a path chosen by
     * whoever authored that `*.md`, which for the project tier is whoever wrote
     * the repository — and confines it to the checkout before a byte is read.
     * ONE compare rather than the anchor-plus-entry pair its sibling
     * `Commands/CommandLoader.php` holds, for `Cli/McpDecision.php`'s reason: the
     * boundary here IS the root, and a tree cannot be confined to itself.
     *
     * `Context/RepoMapBlock.php` is the FOURTEENTH file, and it too arrived with
     * the read it gates: the `<repo-map>` prompt block walks the directories a
     * manifest's `autoload.psr-4` names, and those values are written by whoever
     * wrote the repository — `"../../.."` is a legal one. ONE compare, for
     * `Cli/McpDecision.php`'s reason: the boundary IS the root, and a tree cannot
     * be confined to itself. `within()` and not `below()`, because a prefix
     * mapped to `""` means the package root itself.
     *
     * "EIGHTY-ONE call sites in FORTY-FIVE files", per file — the sum and the key
     * count of {@see ROUTED_CALL_SITES} as it stands below, which is what
     * {@see testTheRoutedCallSiteInventory()} checks against the derivation over
     * `src/`. (It read "twenty-seven in eleven", then "twenty-eight in twelve",
     * then "THIRTY in THIRTEEN" — and that last one was ALREADY WRONG when
     * `RepoMapBlock` arrived: the map summed to thirty-one across thirteen
     * files, so the sentence had drifted by one without anybody noticing. That
     * is the cost of a restatement no test asserts, and it is recorded here
     * rather than quietly corrected.) Each count is one read
     * decision, so a dropped gate shows up as the file's number falling — which
     * is the half of #89 an instrument like this genuinely covers.
     *
     * The class doc-block that used to restate this sentence a third time went with
     * `ContainedPath` (PL-2b). The sentence above is the only restatement left, and
     * {@see testTheRoutedInventorySentenceAgreesWithTheRoster()} reads it back from this
     * file, so it cannot drift apart from the roster.
     *
     * `Cli/McpDecision.php` holds the eleventh file's slot (it arrived as
     * `Cli/Bootstrap.php` and was re-pathed by the S1 extraction), and it arrived with the READ it
     * gates: `mcpConfigDecision()` resolves `$root/.mcp.json`, a repository-chosen file
     * whose entries `proc_open()` arbitrary commands, and nothing in `src/` built
     * an {@see \SugarCraft\Code\MCP\McpClient} before it — which is why
     * {@see ReadPathCensusTest}'s row for `MCP/McpClient.php` read
     * `CALLER_SUPPLIED — nothing in src/ builds one yet` and now reads
     * `CONTAINED_UPSTREAM:Cli/McpDecision.php`. ONE compare rather than the
     * anchor-plus-entry pair, because the boundary here IS `$root` and a tree
     * cannot be confined to itself; the same shape as `WorktreeManager`'s two
     * entry-level compares.
     *
     * `Providers/ProviderFactory.php` is the tenth file and was the same
     * `__DIR__`-relative construction as `WorktreeConfig`'s, closed a round earlier:
     * `__DIR__ . '/../../.candy-code/config.dev.json'`, read by
     * `fromProjectConfig()`, `projectProviderConfig()` and — at launch —
     * `Bootstrap::availableProviders()`, with no containment of any kind. It was on
     * NEITHER inventory: nothing was written for this one to count, and the dot-path
     * census classified the string rather than the read.
     *
     * `WorkflowRegistry`'s THIRD is this round's, and it is the clearest case yet
     * of what this instrument cannot do: the file's row was GREEN at 2 while its
     * user tier — the directory whose `.php` files it `require`s — had no
     * containment call of any kind. A count of what is written cannot miss a
     * deletion and cannot see an absence. That is what
     * {@see ReadPathCensusTest} was added for.
     *
     * The two foreign readers were the previous round's additions and were not
     * omissions of wording: {@see \SugarCraft\Code\Agents\ForeignAgentPresetRegistry}
     * and {@see \SugarCraft\Code\Memory\ForeignMemoryImporter} each held
     * repository-chosen read paths with NO compare at all, in classes whose
     * doc-blocks honestly said they were unwired.
     *
     * {@see \SugarCraft\Code\Agents\WorktreeConfig} and
     * {@see \SugarCraft\Code\Agents\WorktreeManager} are this round's, and they
     * were the NINTH read path — invisible to this instrument for the reason
     * stated in its own bound (no compare was written, so there was nothing to
     * count) and invisible to
     * {@see \SugarCraft\Code\Tests\Cli\ProjectTierRefusalInventoryTest} for a
     * different one: it classified `.candy-code/config.json` as user-tier from
     * the STRING, which is true of `Bootstrap`'s call site and false of
     * `WorktreeConfig::new()`'s. One string covering two tiers is a defect that
     * test now refuses by construction.
     */
    public function testTheRoutedCallSiteInventory(): void
    {
        $this->assertSame(
            self::ROUTED_CALL_SITES,
            $this->countPerFile($this->routedCalls(...)),
        );
    }

    /**
     * The sentence in the routed-inventory doc-block above, read back out of THIS
     * file and compared to {@see ROUTED_CALL_SITES}.
     *
     * It used to be read out of `ContainedPath`'s own class doc-block, which
     * restated the count a third time and drifted for three rounds. That class
     * now lives in sugar-core, so the one restatement left is this one: it is
     * parsed rather than eyeballed, because both halves are spelled in WORDS,
     * which is the form that makes a stale number read as prose.
     */
    public function testTheRoutedInventorySentenceAgreesWithTheRoster(): void
    {
        $words = [
            'ELEVEN' => 11, 'TWELVE' => 12, 'THIRTEEN' => 13, 'FOURTEEN' => 14,
            'FIFTEEN' => 15, 'SIXTEEN' => 16, 'SEVENTEEN' => 17, 'EIGHTEEN' => 18, 'NINETEEN' => 19, 'TWENTY' => 20,
            'TWENTY-ONE' => 21, 'TWENTY-TWO' => 22, 'TWENTY-THREE' => 23, 'TWENTY-FOUR' => 24, 'TWENTY-FIVE' => 25,
            'TWENTY-SEVEN' => 27, 'TWENTY-EIGHT' => 28, 'TWENTY-NINE' => 29,
            'THIRTY' => 30, 'THIRTY-ONE' => 31, 'THIRTY-TWO' => 32, 'THIRTY-THREE' => 33, 'THIRTY-FOUR' => 34,
            'THIRTY-FIVE' => 35, 'THIRTY-SIX' => 36, 'THIRTY-SEVEN' => 37, 'THIRTY-EIGHT' => 38, 'THIRTY-NINE' => 39,
            'FORTY' => 40, 'FORTY-ONE' => 41, 'FORTY-TWO' => 42, 'FORTY-THREE' => 43, 'FORTY-FOUR' => 44,
            'FORTY-FIVE' => 45, 'FORTY-SIX' => 46, 'FORTY-SEVEN' => 47, 'FORTY-EIGHT' => 48, 'FORTY-NINE' => 49,
            'FIFTY' => 50, 'FIFTY-ONE' => 51, 'FIFTY-TWO' => 52, 'FIFTY-THREE' => 53, 'FIFTY-FOUR' => 54, 'FIFTY-FIVE' => 55, 'FIFTY-SIX' => 56,
            'SIXTY' => 60, 'SIXTY-ONE' => 61, 'SIXTY-FOUR' => 64, 'SIXTY-FIVE' => 65, 'SIXTY-SEVEN' => 67,
            'SIXTY-EIGHT' => 68, 'SIXTY-NINE' => 69,
            'SEVENTY' => 70, 'SEVENTY-ONE' => 71, 'SEVENTY-TWO' => 72, 'SEVENTY-THREE' => 73, 'SEVENTY-FOUR' => 74, 'SEVENTY-FIVE' => 75,
            'SEVENTY-SIX' => 76, 'SEVENTY-SEVEN' => 77, 'SEVENTY-EIGHT' => 78, 'SEVENTY-NINE' => 79,
            'EIGHTY' => 80, 'EIGHTY-ONE' => 81,
        ];

        $source = (string) file_get_contents(__FILE__);

        $this->assertSame(
            1,
            preg_match('/"([A-Z]+(?:-[A-Z]+)?) call sites in ([A-Z]+(?:-[A-Z]+)?) files", per file/', $source, $m),
            'the routed-inventory sentence left its pinned shape',
        );

        $this->assertArrayHasKey($m[1], $words, 'unrecognised number word for the call-site count: ' . $m[1]);
        $this->assertArrayHasKey($m[2], $words, 'unrecognised number word for the file count: ' . $m[2]);

        $this->assertSame(
            array_sum(self::ROUTED_CALL_SITES),
            $words[$m[1]],
            'the inventory sentence disagrees with the derived call-site total',
        );
        $this->assertSame(
            count(self::ROUTED_CALL_SITES),
            $words[$m[2]],
            'the inventory sentence disagrees with the derived file count',
        );
    }


    /**
     * FINDING (a), the one the old instrument could not see. A call whose result
     * is thrown away is not a gate, and there is no legitimate reason to write
     * one: both methods are pure predicates. This fails LOUDLY with file and
     * line rather than merely declining to count, because a discarded
     * containment result is always a defect.
     */
    public function testNoRoutedContainmentCallHasItsResultDiscarded(): void
    {
        $discarded = [];
        foreach ($this->sourceFiles() as $relative => $path) {
            foreach ($this->routedCalls($path) as $call) {
                if (!$call['used']) {
                    $discarded[] = "src/{$relative}:{$call['line']}";
                }
            }
        }

        $this->assertSame(
            [],
            $discarded,
            '\SugarCraft\Core\Util\PathJail::within()/below() called for effect, which they have none of: '
            . implode(', ', $discarded),
        );
    }

    /**
     * "NINETEEN spellings remain by hand, in SEVENTEEN files" (TWENTY-THREE until
     * the Windows audit of 2026-12-13 folded PathJail's six into one helper;
     * EIGHTEEN in SIXTEEN until Grep's hidden-root line filter, whose subject
     * is an output line rather than a path) — the §7 closeout
     * re-derived the set after the waves that landed since it last read
     * "THIRTEEN ... EIGHT": the new spellings are the boundary judgement in
     * {@see \SugarCraft\Code\Cli\LaunchContext}'s extra-root dedup, the
     * EnvironmentBlock root probe, the HookLog fallback-arm anchor, the two
     * host-command shelf gates (context dump, memory export), the
     * TranscriptProjector media-store containment, the Bubblewrap `--config`
     * under-the-root refusal and its jail-cwd tmpfs re-bind (LANE-CC,
     * 2026-11-11), its question whether a writable bind reaches the short socket
     * directory (which need not exist yet, so it is asked of the text), and one further compare in PathJail's
     * ancestor walk. All of them admit or refuse with their answer; none
     * joins the exclusion list below.
     *
     * plus the eleven the
     * inventory deliberately EXCLUDES, named here so the exclusion is a recorded
     * decision rather than a hole. `WorktreeManager`'s pair matches relative paths
     * against a glob directory; it is not a boundary compare. `SkillLoader`'s one
     * (`skillKeyFor()`, audit 15d-18) derives a registry KEY for a SKILL.md the
     * loader already found by walking that very base; nothing is admitted or
     * refused on its answer. `Renderer`'s one (`restoreLiftedZones()`, audit
     * 15b-09) tells a zone CLOSE marker (`Sentinel::OPEN . '/'`) from an open one;
     * it compares no path at all. `TuiErrorLog`'s one (`describeDestination()`,
     * audit C4) only abbreviates the home to `~` in a notice's wording; nothing
     * is admitted or refused on its answer. `Chat`'s one (`mentionFor()`, audit
     * 15b-15) only shortens a pasted or dropped image's path to project-relative
     * for the draft's `@` mention; the mention attaches whatever it names, inside
     * the root or not, so nothing is admitted or refused on its answer.
     * `SessionPicker`'s one (`renderFooter()`, audit B1/B3) abbreviates a
     * session's recorded cwd to `~` for display, like `TuiErrorLog`'s; nothing
     * is admitted or refused on its answer. `AgentPresetRegistry`'s one
     * (`isBundledPresetPath()`, agents-qa) asks whether a preset resolves inside the
     * package's own bundled tree — `$bundled` is `__DIR__`-derived, and a FALSE answer
     * only routes the file through the stricter user-audit; nothing untrusted sits on
     * the compared-with side. `BuildsUnifiedDiff`'s one (`headerPaths()`, ISS-100)
     * abbreviates an in-root absolute path to a relative `a/`/`b/` diff header label
     * and shows an out-of-root one bare; the answer selects the SPELLING a header
     * displays, nothing is admitted or refused on it. `StartupSummary`'s one
     * (`shortenHome()`, plan_comparison VIS-1) abbreviates the owned home to `~`
     * in a launch-summary row, like `TuiErrorLog`'s and `SessionPicker`'s; the
     * answer selects the string that is displayed, nothing is admitted or refused
     * on it. `Router`'s and `SharePageController`'s one (share routing,
     * plan_comparison W2) test `'/' . ShareStore::URL_PREFIX . '/'` against a
     * request path — a URL predicate choosing a controller; no file sits on
     * either side of the compare, so nothing filesystem-shaped is admitted or
     * refused on its answer. `LockSet`'s two (`tokensOverlap()`, plan boards)
     * compare two rows' lock tokens as text, `pkg-b` against `pkg-b/README.md`,
     * to decide whether the rows may run at once; neither side is a path that
     * is opened, so nothing is read or written on its answer.
     */
    public function testTheHandSpelledInventoryIncludingItsStatedExclusion(): void
    {
        $counts = $this->countPerFile($this->handSpelledCompares(...));

        $this->assertSame(
            [
                'Agents/AgentPresetRegistry.php' => 1,
                // AgentRunProfile::ownFirst(): sorts the user's own presets
                // behind the project's on the Task roster; order only.
                'Agents/AgentRunProfile.php' => 1,
                // PathJailConfig::underneath(): hides() refuses a read under a
                // hidden root (other runs' worktrees and scratch) unless it lies
                // in the agent's own scratch directory. Lexical on purpose: the
                // creation paths it guards do not exist yet, so the realpath-
                // resolving within() would answer false for every one of them;
                // both sides are canonical text by contract.
                'Agents/PathJailConfig.php' => 1,
                'Agents/WorktreeManager.php' => 2,
                'Chat.php' => 2,
                // C-CTX-3.b (# quick-add): appendQuickAddNote() compares the
                // RESOLVED `.candy-code` directory against the owned home —
                // the post-check that admits or refuses where bytes land
                // (a mkdir through a planted symlink would write straight
                // through it), the same shape as ExportCommand's shelf gate
                // below. The mentionFor() compare stays in the exclusion
                // paragraph above; this one is a boundary.
                // C-TOOL-4.g: the extra-root dedup refuses a `--root` whose
                // resolved directory sits INSIDE an already-listed root —
                // str_starts_with against the canonical boundary, a judgement.
                'Cli/LaunchContext.php' => 1,
                // plan_comparison W4-B (/export): the shelf gate in
                // homeShelfTarget() admits only the subtree under
                // `~/.candy-code` — a boundary that admits or refuses where a
                // file is written, not an abbreviation, so it lands in the
                // inventory rather than the exclusion paragraph.
                'Commands/ExportCommand.php' => 1,
                // C-CTX-4.f review fix: the environment block's repo-file
                // enumeration re-checks each candidate under the root before
                // quoting it into the prompt.
                'Context/EnvironmentBlock.php' => 1,
                'Diagnostics/TuiErrorLog.php' => 1,
                'Hooks/BuiltIn/BashEscapeDenyHook.php' => 1,
                // C-EXT-6.b: the hook log recognises its temp-directory
                // fallback arm by prefix against the boundary it would write
                // under — the arm decides the retention warning.
                'Hooks/HookLog.php' => 1,
                // P-CTX.b: the /context shelf gate — a dump path is written
                // only under `~/.candy-code/context`.
                'Host/Commands/ContextHostCommand.php' => 1,
                // C-CTX-3.e: the memory-export shelf gate, same shape.
                'Host/Commands/MemoryCommand.php' => 1,
                // C-WEB-1.d: media-card adoption refuses an `@path` whose
                // realpath leaves the session media anchor.
                'Host/TranscriptProjector.php' => 1,
                // Whether a copy goes into a directory the `--config` file
                // lies in, or `find` looks through one: both sides are
                // resolved, and a yes only refuses.
                'Permissions/LaunchConfigLine.php' => 2,
                // No gate either: it names a path that lies where a link of
                // a policy directory leads, so that the question is asked.
                'Permissions/LinkedPolicyPaths.php' => 1,
                // A git pathspec against tracked names, not a containment gate:
                // it only leaves names out of what a listing can print.
                'Permissions/ListedNames.php' => 1,
                // The directory answer of a policy question: a grant covers a
                // path only when the path IS the root or sits below its boundary.
                'Permissions/PolicyPathGrants.php' => 1,
                'Permissions/ReadTargets.php' => 2,
                // Whether a path, its links followed, lies in the directory a
                // run keeps its stages' files in: compared as canonical spellings.
                'Permissions/RunStageFiles.php' => 2,
                'Renderer.php' => 1,
                // Plan_comparison W2 (share routing): '/' . ShareStore::URL_PREFIX
                // . '/' is a URL-path predicate choosing which controller sees a
                // request — no file sits on either side of the compare. Seen by
                // the instrument, excluded from the by-hand boundary census below,
                // like `Renderer`'s zone marker.
                'Server/Http/Router.php' => 1,
                'Server/Http/SharePageController.php' => 1,
                'Skills/SkillLoader.php' => 1,
                'Support/MediaStore.php' => 1,
                'Support/StartupSummary.php' => 1,
                'Tools/BuiltIn/Glob.php' => 1,
                // withoutHiddenHits(): a grep output LINE (hit, context or
                // file-name line) is matched against a hidden root by its
                // prefix — the line is no path realpath() can answer, so the
                // compare is lexical over the search's canonical prefix.
                'Tools/BuiltIn/Grep.php' => 1,
                // SHL-2 (plan_comparison w1f): the jail-escape refusal in collect() —
                // a listed entry whose realpath leaves the jail is dropped and counted.
                // Same realpath test as Glob's withinRoot(), inlined because the count
                // feeds a note. A boundary, not an abbreviation: it goes in the
                // inventory, not the exclusion list.
                'Tools/BuiltIn/Ls.php' => 1,
                'Tools/Concerns/BuildsUnifiedDiff.php' => 1,
                // Text, not a boundary: whether a path that does not exist was
                // meant inside the root decides the refusal's wording only; what
                // the refusal lists is held by PathJail::within().
                'Tools/FileToolConfinement.php' => 1,
                'Tools/IgnoreRules.php' => 1,
                // C-SEC-2.b grew a sixth (the server-computed-diff ancestor
                // walk); the Windows audit (2026-12-13) folded all six into
                // the one separator-aware inside() helper they now call, so
                // its POSIX arm is the single spelling left.
                'Tools/PathJail.php' => 1,
                // C-TOOL-4.c: the bwrap `--config` re-bind refuses a path
                // that does not sit under the jail root — binding it would
                // undo the jail, so the compare is the refusal. LANE-CC
                // jail-cwd (2026-11-11): the `--chdir` target sitting under
                // the private tmpfs is re-bound read-only only when the
                // normalised path lies under /tmp — a second compare. The
                // third asks whether a writable bind reaches the short socket
                // directory, which is then bound read-only.
                'Tools/Sandbox/Bubblewrap.php' => 3,
                'Tui/SessionPicker.php' => 1,
                // C4 (cc-eval workflow include/output walk): the glob
                // fan-out re-contains every found name against the workflow
                // root's realpath before reading it — a planted link out of
                // the root is refused, not read. One boundary compare.
                // Plan-board lock tokens compared as text; see the exclusion above.
                'Workflows/Queue/LockSet.php' => 2,
                'Workflows/WorkflowEngine.php' => 1,
            ],
            $counts,
        );

        unset($counts['Permissions/LinkedPolicyPaths.php'], $counts['Workflows/Queue/LockSet.php'], $counts['Agents/AgentPresetRegistry.php'], $counts['Agents/WorktreeManager.php'], $counts['Chat.php'], $counts['Permissions/PolicyPathGrants.php'], $counts['Diagnostics/TuiErrorLog.php'], $counts['Renderer.php'], $counts['Server/Http/Router.php'], $counts['Server/Http/SharePageController.php'], $counts['Skills/SkillLoader.php'], $counts['Tui/SessionPicker.php'], $counts['Tools/Concerns/BuildsUnifiedDiff.php'], $counts['Tools/FileToolConfinement.php'], $counts['Support/StartupSummary.php'], $counts['Agents/AgentRunProfile.php'], $counts['Permissions/ListedNames.php'], $counts['Permissions/RunStageFiles.php']);
        $this->assertSame(23, array_sum($counts), 'containment spellings still by hand');
        $this->assertCount(19, $counts, 'files still holding one');
    }

    /**
     * FINDING (b), driven: the five spellings that slipped past the line regex,
     * each parsed rather than pattern-matched. Without this, a widening that
     * quietly failed to widen would read as zero-drift.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function compareSpellings(): array
    {
        return [
            'the canonical form' => ["str_starts_with(\$real, \$rootReal . '/');", 1],
            'against $this' => ["str_starts_with(\$p, \$this->root . '/');", 1],
            'arguments swapped' => ["str_starts_with(\$b . '/', \$p);", 1],
            'interpolated separator' => ['str_starts_with($p, "$b/");', 1],
            'braced interpolation' => ['str_starts_with($p, "{$b}/");', 1],
            'DIRECTORY_SEPARATOR' => ['str_starts_with($p, $b . DIRECTORY_SEPARATOR);', 1],
            'strncmp' => ["strncmp(\$p, \$b . '/', strlen(\$b) + 1) === 0;", 1],
            'substr_compare' => ["substr_compare(\$p, \$b . '/', 0, strlen(\$b) + 1) === 0;", 1],
            'nested call in the first argument' => [
                "str_starts_with(\$realPath . '/', rtrim(\$realBoundary, '/') . '/');",
                1,
            ],
            // The four measured misses of the previous revision — three of them
            // spellings this tail-only scanner could not reach, one a function
            // name the list did not hold.
            'strncasecmp, the case-insensitive filesystem spelling' => [
                "strncasecmp(\$p, \$b . '/', strlen(\$b) + 1) === 0;",
                1,
            ],
            'a separator that is not the last concat operand' => ["str_starts_with(\$p, \$b . '/' . '');", 1],
            'built with sprintf' => ["str_starts_with(\$p, sprintf('%s/', \$b));", 1],
            'built with a heredoc' => ["str_starts_with(\$p, <<<T\n\$b/\nT);", 1],
            // The controls. An absolute-path test is not a containment test, and
            // there are many of those.
            'an absolute-path test' => ["str_starts_with(\$path, '/');", 0],
            'an option-flag test' => ["str_starts_with(\$token, '-');", 0],
            // The false positive a line regex produced on
            // `BashEscapeDenyHook::lexicalResolve()` — a separator concat
            // that belongs to a DIFFERENT expression on the same line.
            'a separator concat outside the call' => [
                "\$base = str_starts_with(\$token, '/') ? \$token : \$root . '/' . \$token;",
                0,
            ],
            // THE COMMENT HALF OF THE SHARED STRIP, PINNED (rule 15).
            // {@see DropsInsignificantTokensTrait} drops T_WHITESPACE, T_COMMENT
            // and T_DOC_COMMENT, and until this row and its twin in
            // routedShapes() NOTHING in this file noticed if it stopped dropping
            // the last two. MEASURED, PHP 8.3.6, by mutating the trait: with
            // T_COMMENT/T_DOC_COMMENT out of the strip every other row here was
            // still green, and this one answers 0. The comment has to sit
            // BETWEEN the two operands of the concat — a comment before the
            // whole argument survives the mutation, because what the strip buys
            // is ADJACENCY and only the operand walk reads neighbours.
            'a separator concat with a comment between its operands' => [
                "str_starts_with(\$p, \$b . /* c */ '/');",
                1,
            ],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('compareSpellings')]
    public function testTheInstrumentRecognisesEverySpellingItClaimsTo(string $code, int $expected): void
    {
        $this->assertCount($expected, $this->handSpelledComparesIn("<?php\n" . $code . "\n"));
    }

    /**
     * A null expectation means the shape must produce NO routed call at all.
     *
     * @return array<string, array{0: string, 1: ?bool}>
     */
    public static function routedShapes(): array
    {
        return [
            'negated in a condition' => ['if (!\SugarCraft\Core\Util\PathJail::within($a, $b)) { return null; }', true],
            'returned' => ['return \SugarCraft\Core\Util\PathJail::below($dir, $anchor);', true],
            // The READ of `$ok` is load-bearing in this row and was added with the
            // generalised assignment rule: an assignment whose target is never read
            // discards its value however the right-hand side computed it, so a
            // chain assigned to a dead variable is no longer a gate. The row's
            // subject is the CHAIN, so it keeps a live target.
            'in a boolean chain' => ['$ok = $x !== null && \SugarCraft\Core\Util\PathJail::below($a, $b); return $ok;', true],
            'fully qualified' => ['if (\\SugarCraft\\Core\\Util\\PathJail::within($a, $b)) { }', true],
            'through a variable class name' => ['if ($c::within($a, $b)) { }', true],
            'a ternary arm, whose `:` is NOT a statement start' => [
                '$x = $cond ? false : \SugarCraft\Core\Util\PathJail::within($a, $b); return $x;',
                true,
            ],
            'assigned and then read' => [
                'function f() { $ok = \SugarCraft\Core\Util\PathJail::within($a, $b); if (!$ok) { return; } }',
                true,
            ],
            // The neutered gate — finding (a) — and the SEVEN further shapes the
            // one-token-wide rule reported as `used: true`.
            'result discarded' => ['\SugarCraft\Core\Util\PathJail::within($a, $b);', false],
            'result discarded through a variable' => ['$c::below($a, $b);', false],
            'in a switch case' => ['switch ($x) { case 1: \SugarCraft\Core\Util\PathJail::within($a, $b); }', false],
            'in an alternative-syntax if' => ['if ($x): \SugarCraft\Core\Util\PathJail::within($a, $b); endif;', false],
            'as a braceless else body' => ['if ($x) foo(); else \SugarCraft\Core\Util\PathJail::within($a, $b);', false],
            'as a braceless if body' => ['if ($x) \SugarCraft\Core\Util\PathJail::within($a, $b);', false],
            'assigned and never read' => [
                'function f() { $unusedGateResult = \SugarCraft\Core\Util\PathJail::within($a, $b); return 1; }',
                false,
            ],
            'cast and discarded' => ['(bool) \SugarCraft\Core\Util\PathJail::within($a, $b);', false],
            'double-negated and discarded' => ['!!\SugarCraft\Core\Util\PathJail::within($a, $b);', false],
            // THIS ROUND'S FOUR. Two false GREENS — the direction the instrument
            // exists to remove — and two false REDS, which fail
            // testNoRoutedContainmentCallHasItsResultDiscarded() on correct code.
            'the LAST operand of a discarded boolean chain' => ['$x && \SugarCraft\Core\Util\PathJail::within($a, $b);', false],
            'returned from a closure nobody calls' => [
                'function f() { $gate = function () { return \SugarCraft\Core\Util\PathJail::within($a, $b); }; return 1; }',
                false,
            ],
            'returned from an arrow function nobody calls' => [
                'function f() { $gate = fn () => \SugarCraft\Core\Util\PathJail::within($a, $b); return 1; }',
                false,
            ],
            'the CONTROL: returned from a closure that IS called' => [
                'function f() { $gate = function () { return \SugarCraft\Core\Util\PathJail::within($a, $b); }; return $gate(); }',
                true,
            ],
            'the CONTROL: a closure passed straight to a caller' => [
                'array_filter($x, function () { return \SugarCraft\Core\Util\PathJail::within($a, $b); });',
                true,
            ],
            'a named argument, whose `:` is the third kind' => [
                'f(anchoredIn: \SugarCraft\Core\Util\PathJail::below($a, $b));',
                true,
            ],
            'used to decide a throw' => ['\SugarCraft\Core\Util\PathJail::within($a, $b) or throw new \\RuntimeException();', true],
            'used to guard a right-hand side' => ['\SugarCraft\Core\Util\PathJail::within($a, $b) && $this->read($a);', true],
            // THE COMMENT HALF OF THE SHARED STRIP, PINNED (rule 15) — the
            // routed-call twin of the row at the end of compareSpellings().
            // This walk reads the neighbours of the `::` by index and a comment
            // is legal in exactly that position. MEASURED, PHP 8.3.6: 1 at head,
            // 0 with T_COMMENT/T_DOC_COMMENT out of the trait's strip, so it
            // fails as a MISSED call rather than as a miscounted one — which is
            // the direction that reads as a clean tree.
            'with a comment between the class and the operator' => [
                'if (\\SugarCraft\\Core\\Util\\PathJail /* c */ :: within($a, $b)) { }',
                true,
            ],
            // The bare spellings a file reaches the class by, which the FQN-only
            // matcher counted as ZERO. A zero is never recorded in
            // ROUTED_CALL_SITES, so a gate written this way passed unseen.
            'a use-imported bare name, negated' => ['use SugarCraft\Core\Util\PathJail; if (!PathJail::below($a, $b)) { return null; }', true],
            'a use-imported bare name, discarded' => ['use SugarCraft\Core\Util\PathJail; PathJail::within($a, $b);', false],
            'an aliased import, returned' => ['use SugarCraft\Core\Util\PathJail as Jail; return Jail::within($a, $b);', true],
            'an aliased import, discarded' => ['use SugarCraft\Core\Util\PathJail as Jail; Jail::within($a, $b);', false],
            'a leading-backslash import' => ['use \SugarCraft\Core\Util\PathJail; return PathJail::below($a, $b);', true],
            // A different class that shares the short name is not sugar-core's gate,
            // and a method other than within()/below() is not a routed call at all.
            'another PathJail, method not routed' => ['use SugarCraft\Code\Tools\PathJail; return PathJail::resolve($root, $path);', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routedShapes')]
    public function testTheInstrumentTellsAGateFromADiscardedCall(string $code, ?bool $used): void
    {
        $calls = $this->routedCallsIn("<?php\n" . $code . "\n");

        if ($used === null) {
            $this->assertSame([], $calls);

            return;
        }

        $this->assertCount(1, $calls);
        $this->assertSame($used, $calls[0]['used']);
    }

    /**
     * A spelling the instrument cannot resolve is REFUSED, not counted as zero.
     * Each row names a PathJail-shaped call that does not resolve to sugar-core's
     * class, so each must throw with the line named.
     *
     * @return array<string, array{0: string}>
     */
    public static function unresolvedSpellings(): array
    {
        return [
            'a namespace import reaching the class' => ['use SugarCraft\Core\Util; return Util\PathJail::within($a, $b);'],
            'an alias of another class' => ['use SugarCraft\Code\Tools\PathJail as Jail; return Jail::within($a, $b);'],
            'the fully qualified other class' => ['return \SugarCraft\Code\Tools\PathJail::below($a, $b);'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unresolvedSpellings')]
    public function testAnUnresolvedSpellingIsRefusedLoudlyNotCountedAsZero(string $code): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not resolve to sugar-core');

        $this->routedCallsIn("<?php\n" . $code . "\n");
    }

    /**
     * THE PREDICATE'S OWN COMPARE COUNT. The deleted testTheClassItselfHoldsExactlyOneCompare
     * pinned ContainedPath's single hand-spelled prefix compare. Its successor is the
     * sugar-core PathJail predicate that replaced the class. A second boundary compare added
     * there (in inside(), relation(), or anywhere else in the file) reaches no candy-code src
     * file, so no other test here would see it.
     *
     * The count is EVERY call to COMPARE_FUNCTIONS in the file, not only the boundary-suffixed
     * ones: sugar-core's separator is a variable ($separator), which handSpelledComparesIn()
     * cannot see by design.
     */
    public function testThePathJailPredicateHoldsItsCompareCount(): void
    {
        $path = \dirname(__DIR__, 3) . '/sugar-core/src/Util/PathJail.php';
        $this->assertFileExists($path);

        $this->assertCount(
            self::PATH_JAIL_COMPARE_CALLS,
            $this->compareCallsIn((string) file_get_contents($path)),
            'sugar-core PathJail holds a different number of prefix compares than its three named predicates '
                . '(candidate, insideBeneath, relation). A new one is a second containment predicate; '
                . 'route it through the existing compare or re-pin this count deliberately.',
        );
    }

    /**
     * The lines of every call to one of {@see COMPARE_FUNCTIONS} in $code, with the same
     * method-and-declaration exclusions {@see handSpelledComparesIn()} applies.
     *
     * @return list<int>
     */
    private function compareCallsIn(string $code): array
    {
        $tokens = self::significantTokens($code);
        $lines = [];

        foreach ($tokens as $i => $token) {
            if (!$this->isToken($token, \T_STRING)
                || !\in_array(strtolower((string) $token[1]), self::COMPARE_FUNCTIONS, true)
            ) {
                continue;
            }

            if ($this->isToken($tokens[$i - 1] ?? null, \T_OBJECT_OPERATOR, \T_DOUBLE_COLON, \T_FUNCTION)) {
                continue;
            }

            if (($tokens[$i + 1] ?? null) === '(') {
                $lines[] = (int) $token[2];
            }
        }

        return $lines;
    }

    /**
     * THE BOUND, MEASURED. Two shapes this instrument is known not to see,
     * asserted as misses so the doc-block's limitation is a fact rather than a
     * hedge. Both are legitimate containment compares; neither is counted.
     *
     * If a future revision teaches the scanner one of these, this test fails and
     * the bound statement above has to be rewritten — which is the point.
     */
    public function testTheInstrumentsOwnBlindSpotsAreMeasuredNotAssumed(): void
    {
        $viaVariable = "<?php\n\$prefix = \$b . '/';\nif (!str_starts_with(\$p, \$prefix)) { return; }\n";
        $this->assertCount(0, $this->handSpelledComparesIn($viaVariable), 'separator bound to a variable first');

        $viaRegex = "<?php\nif (!preg_match('#^' . preg_quote(\$b, '#') . '/#', \$p)) { return; }\n";
        $this->assertCount(0, $this->handSpelledComparesIn($viaRegex), 'a compare built out of preg_match()');

        $viaLiteral = "<?php\nif (!str_starts_with(\$p, '/srv/jail/')) { return; }\n";
        $this->assertCount(0, $this->handSpelledComparesIn($viaLiteral), 'a boundary held in a bare literal');

        // The ROUTED half's residue, in the same place, so both halves' bounds
        // are one measurement: a result parked on a PROPERTY and never read is
        // a discarded gate this reports as used.
        $viaProperty = "<?php\nclass C { function f() { \$this->ok = \SugarCraft\Core\Util\PathJail::within(\$a, \$b); } }\n";
        $this->assertTrue(
            $this->routedCallsIn($viaProperty)[0]['used'],
            'a result assigned to a property is reported as used whether or not it is ever read',
        );
    }

    /**
     * The measured divergence behind the corrected `BashEscapeDenyHook` entry:
     * this class refuses a path it cannot resolve, and a file about to be CREATED
     * does not resolve. `false` therefore fails CLOSED at a `!within(...)` deny
     * site — the opposite of what the old entry claimed — and the real cost of
     * consolidating that hook is over-denial.
     */
    public function testAnUnresolvablePathIsRefusedWhichIsWhyTheDenyHookStaysHandSpelled(): void
    {
        $root = sys_get_temp_dir() . '/contained_path_inventory_' . uniqid((string) getmypid(), true);
        mkdir($root . '/sub', 0o777, true);

        try {
            $real = (string) realpath($root);

            // The case the old entry cited as inverting into an allow.
            $this->assertFalse(\SugarCraft\Core\Util\PathJail::within('/nonexistent', $real));

            // The case that actually diverges: in-root, lexically fine, not there yet.
            $this->assertFalse(\SugarCraft\Core\Util\PathJail::within($real . '/newfile.txt', $real));

            // The control: the same path once it exists.
            file_put_contents($real . '/newfile.txt', '');
            $this->assertTrue(\SugarCraft\Core\Util\PathJail::within($real . '/newfile.txt', $real));
        } finally {
            @unlink($root . '/newfile.txt');
            @rmdir($root . '/sub');
            @rmdir($root);
        }
    }

    // ─── the instrument ─────────────────────────────────────────────

    /** @return array<string, string> path relative to `src/` => absolute path, sorted by key */
    private function sourceFiles(): array
    {
        $files = [];
        $walk = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->srcDir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
        );

        /** @var \SplFileInfo $file */
        foreach ($walk as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                // Keyed with `/` on every host: the inventories below are spelled that way.
                $files[strtr(substr($file->getPathname(), \strlen($this->srcDir) + 1), \DIRECTORY_SEPARATOR, '/')] = $file->getPathname();
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * @param  callable(string): list<mixed> $scan
     * @return array<string, int> path relative to `src/` => matches, sorted by key
     */
    private function countPerFile(callable $scan): array
    {
        $counts = [];
        foreach ($this->sourceFiles() as $relative => $path) {
            $n = \count($scan($path));
            if ($n > 0) {
                $counts[$relative] = $n;
            }
        }

        return $counts;
    }

    /** @return list<array{line: int, used: bool}> */
    private function routedCalls(string $path): array
    {
        return $this->routedCallsIn((string) file_get_contents($path));
    }

    /**
     * Every `\SugarCraft\Core\Util\PathJail::within()`/`::below()` call in $code, with whether its
     * RESULT IS USED.
     *
     * THE PREVIOUS RULE WAS ONE TOKEN WIDE AND REINTRODUCED THE DEFECT IT WAS
     * WRITTEN TO CLOSE. It read "used is decided by the token immediately
     * preceding the class expression: a call that starts a statement (previous
     * significant token is `;`, `{`, `}`, `:` or the open tag) has nowhere to put
     * its answer" — and `:` was in the prose and NOT in the code, which was
     * `[';', '{', '}']`. Probed directly, SEVEN discarded-result shapes reported
     * `used: true`:
     *
     *     case 1: \SugarCraft\Core\Util\PathJail::within($a, $b);          before = ':'
     *     if ($x): \SugarCraft\Core\Util\PathJail::within($a, $b); endif;  before = ':'
     *     if ($x) foo(); else \SugarCraft\Core\Util\PathJail::within(…);   before = T_ELSE
     *     if ($x) \SugarCraft\Core\Util\PathJail::within($a, $b);          before = ')'
     *     $ok = \SugarCraft\Core\Util\PathJail::within($a, $b);            $ok never read
     *     (bool) \SugarCraft\Core\Util\PathJail::within($a, $b);           before = T_BOOL_CAST
     *     !!\SugarCraft\Core\Util\PathJail::within($a, $b);                before = '!'
     *
     * Mutating `InstructionFileLoader::loadRoot()`'s gate to the fifth shape left
     * this whole file at `OK (26 tests, 39 assertions)` while `loadRoot()`
     * returned `TOP-SECRET-AAA sk-live-DEADBEEF` out of a file symlinked clean
     * out of the checkout and `refusedPaths()` was `[]`.
     *
     * SO THE RULE IS NOW THE STATEMENT, not the token. The enclosing statement's
     * first token is found ({@see statementStartIn()}), and everything between it
     * and the call is examined: a prefix made only of VALUE-NEUTRAL operators —
     * `!`, `@`, `+`, `-`, `~`, a cast, a grouping paren — is an expression
     * statement, and an expression statement throws its value away. An empty
     * prefix is the bare call.
     *
     * THE ASSIGNMENT SHAPE IS DIFFERENT and is handled separately: `$ok =
     * \SugarCraft\Core\Util\PathJail::within(…);` is a legitimate gate when `$ok` is later read
     * and a discarded result when it is not, which is a question about the rest
     * of the function rather than about the statement. The variable's other
     * occurrences are counted inside the ENCLOSING FUNCTION
     * ({@see variableIsReadElsewhere()}) — file-wide would let an unrelated
     * function's identically-named variable vouch for this one, which is the
     * false-green direction.
     *
     * WHICH SPELLINGS RESOLVE TO THE CLASS. The class name is resolved the way PHP binds it:
     * the fully qualified name, or a `use` import of it under its alias or its short name
     * ({@see useImportsIn()}). The earlier matcher took only the fully qualified token, so a
     * `use`-imported gate counted as zero and was never recorded in ROUTED_CALL_SITES.
     * Any other name whose short form is `PathJail`, or that is an import of some other
     * class, throws rather than counting as zero. Nothing else is a routed call. The one
     * unimported bare name that would resolve to sugar-core is `PathJail` inside namespace
     * SugarCraft\Core\Util, and no candy-code file lives there, so it throws like any other.
     *
     * A VARIABLE class expression counts, because `$c = \SugarCraft\Core\Util\PathJail::class;
     * $c::within(…)` is a real call this class's own inventory used to miss.
     * There is no other `::within(`/`::below(` in the package for it to
     * over-count, which {@see testTheRoutedCallSiteInventory()} pins.
     *
     * @return list<array{line: int, used: bool}>
     */
    private function routedCallsIn(string $code): array
    {
        $tokens = self::significantTokens($code);
        $imports = $this->useImportsIn($tokens);
        $calls = [];

        foreach ($tokens as $i => $token) {
            if (!$this->isToken($token, \T_DOUBLE_COLON)) {
                continue;
            }

            $subject = $tokens[$i - 1] ?? null;
            $method = $tokens[$i + 1] ?? null;

            if (!$this->isToken($method, \T_STRING)
                || !\in_array(strtolower((string) $method[1]), ['within', 'below'], true)
            ) {
                continue;
            }

            if (!$this->isToken($subject, \T_VARIABLE)) {
                $name = $this->isToken($subject, \T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED)
                    ? \ltrim((string) $subject[1], '\\')
                    : null;

                if ($name === null) {
                    continue;
                }

                if (($imports[$name] ?? $name) !== self::SUGAR_CORE_PATH_JAIL) {
                    // A name that LOOKS like PathJail but does not resolve to sugar-core's
                    // is refused loudly. Skipping it would let a spelling the instrument
                    // cannot read count as zero, which is the silent green this guards.
                    if (\str_ends_with($name, 'PathJail') || \array_key_exists($name, $imports)) {
                        throw new \LogicException(\sprintf(
                            'line %d calls %s::%s(), which does not resolve to sugar-core\'s PathJail; '
                            . 'write the fully qualified name or a use import of it',
                            (int) $subject[2],
                            $name,
                            (string) $method[1],
                        ));
                    }

                    continue;
                }
            }

            $calls[] = [
                'line' => \is_array($subject) ? (int) $subject[2] : 0,
                'used' => $this->resultIsUsed($tokens, $i - 1),
            ];
        }

        return $calls;
    }

    /**
     * The class imports of $tokens, as alias => fully qualified name with no
     * leading backslash, the way PHP binds them: `use A\B;` binds `B`, and
     * `use A\B as C;` binds `C`.
     *
     * Function and constant imports are not class imports and are skipped by
     * their keyword. A closure's `use (...)` is followed by `(`, so it binds
     * nothing either. A trait `use` in a class body is recorded too, which is
     * harmless: it names a trait, never sugar-core's PathJail.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array<string, string>
     */
    private function useImportsIn(array $tokens): array
    {
        $imports = [];

        foreach ($tokens as $i => $token) {
            if (!$this->isToken($token, \T_USE)) {
                continue;
            }

            $name = $tokens[$i + 1] ?? null;
            if (!$this->isToken($name, \T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED)) {
                continue;
            }

            $fqn = \ltrim((string) $name[1], '\\');
            $aliased = $this->isToken($tokens[$i + 2] ?? null, \T_AS)
                && $this->isToken($tokens[$i + 3] ?? null, \T_STRING);
            $alias = $aliased ? (string) $tokens[$i + 3][1] : \substr((string) \strrchr('\\' . $fqn, '\\'), 1);

            $imports[$alias] = $fqn;
        }

        return $imports;
    }

    /**
     * Does the call whose class expression sits at $subject put its answer
     * anywhere? See {@see routedCallsIn()} for the rule and the seven shapes
     * that motivated it.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function resultIsUsed(array $tokens, int $subject): bool
    {
        $start = $this->statementStartIn($tokens, $subject);

        /** @var list<array{0: int, 1: string, 2: int}|string> $prefix */
        $prefix = \array_slice($tokens, $start, $subject - $start);

        // `$ok = … <call> …;` — a gate exactly when `$ok` is read again, whatever
        // sits between the `=` and the call.
        //
        // THE PREVIOUS VERSION REQUIRED THE PREFIX TO BE EXACTLY `$ok =`, which
        // made the rule depend on the SHAPE of the right-hand side rather than on
        // whether the answer is ever read: `$ok = \SugarCraft\Core\Util\PathJail::within(…);` with
        // `$ok` unused was correctly discarded, while
        // `$gate = fn () => \SugarCraft\Core\Util\PathJail::within(…);` with `$gate` unused was
        // reported as a gate — the closure false-green, arriving through the
        // arrow-function spelling that has no brace for
        // {@see enclosingAnonymousFunction()} to find. An assignment whose target is
        // never read discards its value however it was computed.
        if ($this->isToken($prefix[0] ?? null, \T_VARIABLE) && ($prefix[1] ?? null) === '=') {
            return $this->variableIsReadElsewhere($tokens, $start, (string) $prefix[0][1]);
        }

        if (!$this->prefixConsumesTheValue($prefix) && !$this->shortCircuitsAfter($tokens, $subject)) {
            return false;
        }

        // THE VALUE GOES SOMEWHERE — but "somewhere" can be the return value of a
        // closure NOBODY CALLS, which is a discarded gate one level up. Measured
        // false-green: `$gate = function () { return \SugarCraft\Core\Util\PathJail::within($a,
        // $b); };` with `$gate` never invoked reported `used: true`, because
        // `return` consumes a value perfectly well inside a function that never
        // runs. So when the consumer is an ANONYMOUS function, the same question is
        // asked of ITS value — which lands on the `$gate = …` assignment shape
        // above and answers correctly in both directions.
        //
        // A NAMED function or method returns null from the search below and the
        // answer stays "used": chasing a private method's callers is a different
        // (whole-program) question, and this instrument's bound is a statement.
        $closure = $this->enclosingAnonymousFunction($tokens, $start);

        return $closure === null || $closure >= $start
            ? true
            : $this->resultIsUsed($tokens, $closure);
    }

    /**
     * Does anything between the statement's first token and the call CONSUME the
     * call's value?
     *
     * THE PREVIOUS RULE WAS "anything at all other than a value-neutral operator",
     * and it produced a false GREEN — the direction this instrument exists to
     * remove. Measured: `$x && \SugarCraft\Core\Util\PathJail::within($a, $b);` reported
     * `used: true` because `$x` and `&&` are not value-neutral, while the statement
     * is an expression statement whose value is thrown away and the call is its
     * LAST operand. A short-circuit chain uses every operand's value EXCEPT the
     * last one, whose value is the statement's — see {@see shortCircuitsAfter()}
     * for the other half of that symmetry.
     *
     * So consumption is named rather than inferred from "not neutral":
     *
     *  - an ASSIGNMENT operator (`=` and the whole compound family) — the value is
     *    stored;
     *  - `return`, `throw`, `yield`, `print`, `echo` — the value leaves the
     *    statement;
     *  - `=>` — the value is an arrow function's result or an array element;
     *  - an UNBALANCED `(` or `[` — the call is an argument, an array element or a
     *    control-structure condition, so something outside it reads the answer.
     *    This is what makes `if (…)`, `while (…)`, `match (…)` and
     *    `foo(within(…))` all report used without enumerating them.
     *
     * Everything else — variables, `&&`, `||`, `?`, `??`, comparisons, casts,
     * literals, balanced calls — leaves the value flowing to the statement's own
     * value, which an expression statement discards.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $prefix
     */
    private function prefixConsumesTheValue(array $prefix): bool
    {
        $depth = 0;

        foreach ($prefix as $token) {
            if (\in_array($token, ['(', '['], true)) {
                ++$depth;

                continue;
            }

            if (\in_array($token, [')', ']'], true)) {
                --$depth;

                continue;
            }

            if ($token === '=') {
                return true;
            }

            if ($this->isToken(
                $token,
                \T_DOUBLE_ARROW,
                \T_RETURN,
                \T_THROW,
                \T_YIELD,
                \T_PRINT,
                \T_ECHO,
                \T_PLUS_EQUAL,
                \T_MINUS_EQUAL,
                \T_MUL_EQUAL,
                \T_DIV_EQUAL,
                \T_MOD_EQUAL,
                \T_POW_EQUAL,
                \T_CONCAT_EQUAL,
                \T_AND_EQUAL,
                \T_OR_EQUAL,
                \T_XOR_EQUAL,
                \T_SL_EQUAL,
                \T_SR_EQUAL,
                \T_COALESCE_EQUAL,
            )) {
                return true;
            }
        }

        return $depth > 0;
    }

    /**
     * Is the call followed, inside the same statement, by an operator that READS
     * its value to decide what happens next?
     *
     * THE OTHER HALF OF THE SHORT-CIRCUIT SYMMETRY, and a measured false RED
     * without it: `\SugarCraft\Core\Util\PathJail::within($a, $b) or throw new \RuntimeException();`
     * is a gate — the value decides whether the right-hand side runs — and the
     * prefix rule sees an empty prefix and calls it discarded. In `a OP b` with a
     * short-circuiting `OP`, `a`'s value is used and `b`'s is the expression's.
     *
     * Scanned at the statement's own nesting depth so a `&&` inside the call's own
     * argument list, or inside a later parenthesised group, does not vouch for it.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function shortCircuitsAfter(array $tokens, int $subject): bool
    {
        $depth = 0;

        for ($i = $subject + 1, $n = \count($tokens); $i < $n; ++$i) {
            $token = $tokens[$i];

            if (\in_array($token, ['(', '[', '{'], true)) {
                ++$depth;

                continue;
            }

            if (\in_array($token, [')', ']', '}'], true)) {
                // The statement's own group closing — a call's argument list opens
                // at depth 0 and closes back to it, so a NEGATIVE depth means the
                // enclosing group ended and the statement with it.
                if (--$depth < 0) {
                    return false;
                }

                continue;
            }

            if ($depth !== 0) {
                continue;
            }

            if ($token === ';' || $token === ',') {
                return false;
            }

            if (\in_array($token, ['?'], true)
                || $this->isToken($token, \T_BOOLEAN_AND, \T_BOOLEAN_OR, \T_LOGICAL_AND, \T_LOGICAL_OR, \T_COALESCE)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * The token index of the innermost ANONYMOUS function enclosing $from, or null
     * when the enclosing scope is a named function, a method, or the file itself.
     *
     * TWO SHAPES, because closures have two spellings and only one of them has a
     * brace: an arrow function's body is an expression terminated by the enclosing
     * statement, so it is searched for FIRST and abandoned at the first `;` — a
     * completed `$f = fn() => 1;` sitting earlier in the same scope must not be
     * mistaken for an enclosing one.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function enclosingAnonymousFunction(array $tokens, int $from): ?int
    {
        for ($i = $from - 1; $i >= 0; --$i) {
            $token = $tokens[$i];

            if ($this->isToken($token, \T_FN)) {
                return $i;
            }

            if (\in_array($token, [';', '{', '}'], true)) {
                break;
            }
        }

        $depth = 0;
        for ($i = $from - 1; $i >= 0; --$i) {
            $token = $tokens[$i];

            if ($token === '}') {
                ++$depth;

                continue;
            }

            if ($token !== '{') {
                continue;
            }

            if ($depth > 0) {
                --$depth;

                continue;
            }

            return $this->anonymousFunctionTokenBefore($tokens, $i);
        }

        return null;
    }

    /**
     * The `function` token of the anonymous function whose body opens at $brace, or
     * null when that brace opens anything else — a named function, a class, a
     * control structure.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function anonymousFunctionTokenBefore(array $tokens, int $brace): ?int
    {
        for ($i = $brace - 1; $i >= 0 && $i > $brace - 200; --$i) {
            $token = $tokens[$i];

            if ($this->isToken($token, \T_FUNCTION)) {
                // `function (` / `function &(` is anonymous; `function name(` is
                // not, and a named function's callers are out of this
                // instrument's scope.
                $next = $tokens[$i + 1] ?? null;

                return $next === '(' || $next === '&' ? $i : null;
            }

            if (\in_array($token, [';', '{', '}'], true)) {
                return null;
            }
        }

        return null;
    }

    /**
     * The index of the first token of the statement containing $from.
     *
     * `:` IS A BOUNDARY (`case 1:`, `default:`, `if (…):`, a goto label) EXCEPT
     * in a ternary, where the value is consumed by the surrounding expression —
     * so a `:` is only accepted as a boundary when no `?` precedes it inside the
     * same statement. Getting that backwards in either direction is a
     * false-green: a ternary arm read as a statement start would report every
     * `$x ? … : \SugarCraft\Core\Util\PathJail::within(…)` as discarded.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function statementStartIn(array $tokens, int $from): int
    {
        for ($i = $from - 1; $i >= 0; --$i) {
            $token = $tokens[$i];

            if ($token === ':') {
                // The scan runs BACKWARDS, so the `?` of a ternary is reached
                // AFTER its `:` — the question has to be asked here rather than
                // remembered from earlier, which is the direction an earlier
                // draft of this method got wrong.
                if ($this->hasTernaryQuestionMarkBefore($tokens, $i)) {
                    continue;
                }

                // THE THIRD KIND OF `:`, absent from this method's own enumeration
                // for a round: a NAMED ARGUMENT. `f(anchoredIn: \SugarCraft\Core\Util\PathJail::below(…))`
                // put a statement boundary in the middle of an argument list, so the
                // call's prefix came out empty and a real gate was reported as a
                // DISCARDED result — a false RED, which fails
                // {@see testNoRoutedContainmentCallHasItsResultDiscarded()} on
                // correct code. `name:` is a T_STRING directly after `(` or `,`,
                // which is what tells it from `case 1:`, `default:`, `if (…):` and a
                // goto label.
                if ($this->isNamedArgumentColon($tokens, $i)) {
                    continue;
                }

                return $i + 1;
            }

            // `)` IS NOT A STATEMENT BOUNDARY, and treating it as one was a
            // measured false RED. The claim was that "a `)` immediately reachable
            // back from a call's class expression can only be a control-structure
            // header — `if (…) X::within();` — since no PHP expression yields a
            // class name from a call", which forgets the operand case:
            // `if (is_dir($dir) && !\SugarCraft\Core\Util\PathJail::below($dir, $projectRoot))`
            // (inside `ForeignMemoryImporter::importOpencode()`) reaches back over `!` and
            // `&&` to the `)` of `is_dir($dir)`, and cutting the statement there
            // left a prefix of `&& !` — no assignment, no keyword, balanced — i.e.
            // a real gate reported as a discarded call.
            //
            // So a `)` is stepped OVER to its matching `(`, which keeps the whole
            // condition in the prefix and lets the unbalanced-paren rule in
            // {@see prefixConsumesTheValue()} see that something outside reads the
            // answer. An UNMATCHED `)` really is the end of an enclosing group, and
            // there the statement does start.
            if ($token === ')') {
                $open = $this->matchingOpenParenIn($tokens, $i);
                if ($open === null) {
                    return $i + 1;
                }

                $i = $open;

                continue;
            }

            if (\in_array($token, [';', '{', '}'], true)) {
                return $i + 1;
            }

            if ($this->isToken($token, \T_OPEN_TAG, \T_ELSE, \T_DO)) {
                return $i + 1;
            }
        }

        return 0;
    }

    /**
     * The index of the `(` matching the `)` at $close, or null when there is none.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function matchingOpenParenIn(array $tokens, int $close): ?int
    {
        $depth = 0;

        for ($i = $close; $i >= 0; --$i) {
            if ($tokens[$i] === ')') {
                ++$depth;

                continue;
            }

            if ($tokens[$i] === '(' && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Is the `:` at $colon a named argument's (`f(name: $value)`)?
     *
     * The label form `name:` requires the token before it to be a plain T_STRING
     * and the one before THAT to open or continue an argument list. A `case 1:` has
     * a number or a constant expression before it and T_CASE further back; an
     * alternative-syntax `if (…):` has `)`; a goto label sits after `;`, `{` or `}`.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function isNamedArgumentColon(array $tokens, int $colon): bool
    {
        $name = $tokens[$colon - 1] ?? null;
        $opener = $tokens[$colon - 2] ?? null;

        return $this->isToken($name, \T_STRING) && ($opener === '(' || $opener === ',');
    }

    /**
     * Is the `:` at $colon a ternary's, rather than a `case`/`default`/
     * alternative-syntax/label/named-argument one?
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function hasTernaryQuestionMarkBefore(array $tokens, int $colon): bool
    {
        for ($i = $colon - 1; $i >= 0; --$i) {
            $token = $tokens[$i];

            if ($token === '?') {
                return true;
            }

            if (\in_array($token, [';', '{', '}', ':'], true)
                || $this->isToken($token, \T_OPEN_TAG, \T_CASE, \T_DEFAULT)
            ) {
                return false;
            }
        }

        return false;
    }

    /**
     * Is $name read anywhere in the function enclosing $statementStart, other
     * than at the assignment itself?
     *
     * Scoped to the enclosing function by brace depth, falling back to the whole
     * token list for a snippet with no function in it (which is what the data
     * providers feed). File-wide would be the false-green direction: another
     * function's `$ok` would vouch for this one's.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function variableIsReadElsewhere(array $tokens, int $statementStart, string $name): bool
    {
        [$from, $to] = $this->enclosingFunctionRange($tokens, $statementStart);

        for ($i = $from; $i <= $to; ++$i) {
            if ($i === $statementStart) {
                continue;
            }

            if ($this->isToken($tokens[$i] ?? null, \T_VARIABLE) && (string) $tokens[$i][1] === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * The token range of the function body containing $index, or the whole list.
     *
     * @param  list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return array{0: int, 1: int}
     */
    private function enclosingFunctionRange(array $tokens, int $index): array
    {
        $depth = 0;
        for ($i = $index; $i >= 0; --$i) {
            $token = $tokens[$i];

            if ($token === '}') {
                ++$depth;
            } elseif ($token === '{') {
                if ($depth === 0) {
                    // The opening brace of the block containing $index. Walk
                    // back over the signature looking for `function`.
                    for ($j = $i - 1; $j >= 0 && $j > $i - 200; --$j) {
                        if ($this->isToken($tokens[$j], \T_FUNCTION)) {
                            return [$i, $this->matchingBraceIn($tokens, $i)];
                        }

                        if (\in_array($tokens[$j], [';', '}', '{'], true)) {
                            break;
                        }
                    }

                    // A nested block (if/foreach) — keep climbing.
                    $index = $i;
                } else {
                    --$depth;
                }
            }
        }

        return [0, \count($tokens) - 1];
    }

    /**
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function matchingBraceIn(array $tokens, int $open): int
    {
        $depth = 0;
        for ($i = $open, $n = \count($tokens); $i < $n; ++$i) {
            if ($tokens[$i] === '{' || $this->isToken($tokens[$i], \T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES)) {
                ++$depth;
            } elseif ($tokens[$i] === '}') {
                if (--$depth === 0) {
                    return $i;
                }
            }
        }

        return \count($tokens) - 1;
    }

    /** @return list<array{line: int, function: string}> */
    private function handSpelledCompares(string $path): array
    {
        return $this->handSpelledComparesIn((string) file_get_contents($path));
    }

    /**
     * Every call to one of {@see COMPARE_FUNCTIONS} in $code that passes a
     * BOUNDARY-SUFFIXED argument — the ` . '/'` (or its four other spellings)
     * that makes a prefix test a containment test rather than an absolute-path
     * test.
     *
     * Parsed rather than pattern-matched, because a line regex cannot tell an
     * argument from the rest of the line: `$base = str_starts_with($token, '/')
     * ? $token : $root . '/' . $token;` (the opening statement of `BashEscapeDenyHook::lexicalResolve()`)
     * was counted as a containment compare by the previous instrument, and it is
     * not one.
     *
     * @return list<array{line: int, function: string}>
     */
    private function handSpelledComparesIn(string $code): array
    {
        $tokens = self::significantTokens($code);
        $found = [];

        foreach ($tokens as $i => $token) {
            if (!$this->isToken($token, \T_STRING)
                || !\in_array(strtolower((string) $token[1]), self::COMPARE_FUNCTIONS, true)
            ) {
                continue;
            }

            // A method or a declaration of the same name is not a call to it.
            $before = $tokens[$i - 1] ?? null;
            if ($this->isToken($before, \T_OBJECT_OPERATOR, \T_DOUBLE_COLON, \T_FUNCTION)) {
                continue;
            }

            if (($tokens[$i + 1] ?? null) !== '(') {
                continue;
            }

            foreach ($this->arguments($tokens, $i + 1) as $argument) {
                if ($this->isBoundarySuffixed($argument)) {
                    $found[] = ['line' => (int) $token[2], 'function' => (string) $token[1]];

                    break;
                }
            }
        }

        return $found;
    }

    /**
     * The top-level arguments of the call whose `(` sits at $open.
     *
     * @param  list<array{0: int, 1: string, 2: int}|string> $tokens
     * @return list<list<array{0: int, 1: string, 2: int}|string>>
     */
    private function arguments(array $tokens, int $open): array
    {
        $depth = 0;
        $arguments = [];
        $current = [];

        for ($i = $open, $n = \count($tokens); $i < $n; ++$i) {
            $token = $tokens[$i];

            // `"{$b}/"` opens its brace as T_CURLY_OPEN — an ARRAY token — and
            // closes it with a bare `}`. Counting only the string form left the
            // close unbalanced, which ended the argument list early and made the
            // braced-interpolation spelling invisible.
            if ($this->isToken($token, \T_CURLY_OPEN, \T_DOLLAR_OPEN_CURLY_BRACES)) {
                ++$depth;
            } elseif (\in_array($token, ['(', '[', '{'], true)) {
                ++$depth;
                if ($depth === 1) {
                    continue;
                }
            } elseif (\in_array($token, [')', ']', '}'], true)) {
                --$depth;
                if ($depth === 0) {
                    if ($current !== []) {
                        $arguments[] = $current;
                    }

                    return $arguments;
                }
            } elseif ($token === ',' && $depth === 1) {
                $arguments[] = $current;
                $current = [];

                continue;
            }

            $current[] = $token;
        }

        return $arguments;
    }

    /**
     * Does this argument carry a path separator glued onto something else?
     *
     * THE WHOLE ARGUMENT IS SCANNED, not its last two tokens, and that is the
     * fix for four measured misses. The previous version examined only the
     * TAIL, so:
     *
     *     str_starts_with($p, $b . '/' . '')      0 — only the last operand seen
     *     str_starts_with($p, sprintf('%s/', $b)) 0 — the tail is `)`
     *     str_starts_with($p, <<<T\n$b/\nT)       0 — heredoc, tail is T_END_HEREDOC
     *
     * and a fourth miss was in the FUNCTION list rather than here:
     * `strncasecmp($p, $b . '/', strlen($b) + 1) === 0`, a case-insensitive
     * containment compare of exactly the kind a case-insensitive filesystem
     * calls for, was invisible because {@see COMPARE_FUNCTIONS} closed at three
     * names.
     *
     * The three shapes recognised anywhere in the argument:
     *
     *  1. `… . '/'`, `… . "/"`, `… . DIRECTORY_SEPARATOR` — a separator
     *     CONCATENATED onto something;
     *  2. a `"…/"`-style interpolated part (`"$b/"`, `"{$b}/"`, and the heredoc
     *     body, which tokenises the same way) whose literal text ends in `/`
     *     once trailing whitespace is removed — the heredoc's closing newline is
     *     part of that token;
     *  3. a plain string literal LONGER THAN ONE CHARACTER ending in `/`, which
     *     is what makes `sprintf('%s/', …)` visible.
     *
     * A bare `'/'` is NOT one of them — `str_starts_with($path, '/')` is an
     * absolute-path test and there are many of those in `src/`, which is why
     * clause 3 carries the length condition rather than matching any literal
     * ending in a separator.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $argument
     */
    private function isBoundarySuffixed(array $argument): bool
    {
        foreach ($argument as $i => $token) {
            // 1. a separator concatenated on.
            if (($argument[$i - 1] ?? null) === '.') {
                if ($this->isToken($token, \T_CONSTANT_ENCAPSED_STRING)
                    && \in_array((string) $token[1], ["'/'", '"/"'], true)
                ) {
                    return true;
                }

                if ($this->isToken($token, \T_STRING) && (string) $token[1] === 'DIRECTORY_SEPARATOR') {
                    return true;
                }
            }

            // 2. an interpolated or heredoc part ending in a separator.
            if ($this->isToken($token, \T_ENCAPSED_AND_WHITESPACE)
                && str_ends_with(rtrim((string) $token[1]), '/')
            ) {
                return true;
            }

            // 3. a multi-character literal ending in a separator, in an argument
            //    that also mentions a VARIABLE. The variable is what separates
            //    `sprintf('%s/', $b)` from `str_starts_with($url, 'https://')`
            //    — measured, this condition is the difference between the five
            //    files the inventory names and eleven, the six extra being URL
            //    and prefix literals in WebFetch, WebSearch, ImportResolver,
            //    LspClient, TeamManager and Bootstrap. A containment compare
            //    tests a path against a BOUNDARY, and a boundary held in a
            //    literal is not one a repository can move.
            if ($this->isToken($token, \T_CONSTANT_ENCAPSED_STRING) && $this->mentionsAVariable($argument)) {
                $literal = trim((string) $token[1], '\'"');
                if (\strlen($literal) > 1 && str_ends_with($literal, '/')) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param list<array{0: int, 1: string, 2: int}|string> $argument */
    private function mentionsAVariable(array $argument): bool
    {
        foreach ($argument as $token) {
            if ($this->isToken($token, \T_VARIABLE)) {
                return true;
            }
        }

        return false;
    }

    /** @param array{0: int, 1: string, 2: int}|string|null $token */
    private function isToken(mixed $token, int ...$kinds): bool
    {
        return \is_array($token) && \in_array($token[0], $kinds, true);
    }
}
