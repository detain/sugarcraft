<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Config;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\AgentPoolConfig;
use SugarCraft\Code\Agents\AgentWorkerPool;
use SugarCraft\Code\Agents\Mailbox;
use SugarCraft\Code\Agents\MemoryScope;
use SugarCraft\Code\Agents\TaskList;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\ClaudeCodeMcpClient;
use SugarCraft\Code\Cli\ArgvParser;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Cli\ServiceMemoShelf;
use SugarCraft\Code\Commands\CommandRegistry;
use SugarCraft\Code\Commands\CommandSpec;
use SugarCraft\Code\Config\StatusLineCommand;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\EnvironmentBlock;
use SugarCraft\Code\Context\MemoryBlock;
use SugarCraft\Code\Context\PromptFence;
use SugarCraft\Code\Context\RepoMapBlock;
use SugarCraft\Code\Context\RuleLoader;
use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Diagnostics\TuiErrorLog;
use SugarCraft\Code\Hooks\HookConfig;
use SugarCraft\Code\Hooks\HookDispatcher;
use SugarCraft\Code\Hooks\HookEvent;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Hooks\ScriptHook;
use SugarCraft\McpClient\McpRouter;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Support\HookContextFiles;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Tests\Support\SourceFileWalkTrait;
use SugarCraft\Code\LSP\LspConnection;
use SugarCraft\Code\MCP\StdioMcpServer;
use SugarCraft\Code\Providers\ClaudeCodeProvider;
use SugarCraft\Code\Providers\Concerns\HttpClientDefaults;
use SugarCraft\Code\Providers\SglangProvider;
use SugarCraft\Code\Providers\TransientFailure;
use SugarCraft\Code\Renderer;
use SugarCraft\Code\Runtime;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Skills\SkillFileReader;
use SugarCraft\Code\Skills\SkillLoader;
use SugarCraft\Code\Skills\SkillOrigin;
use SugarCraft\Code\Skills\SkillPathNudge;
use SugarCraft\Code\Skills\SkillRegistry;
use SugarCraft\Code\Support\TimedFileLock;
use SugarCraft\Code\Support\ToolIpcFiles;
use SugarCraft\Code\Tools\BuiltIn\Grep;
use SugarCraft\Code\Tools\BuiltIn\Read;
use SugarCraft\Code\Tools\Concerns\TruncatesOutput;
use SugarCraft\Code\Workflows\Workflow;

/**
 * E633-SLICE-1: a doc-block that quotes measured figures AND draws a
 * qualitative conclusion from them reds instead of rotting.
 *
 * The parent entry's acceptance test is "a mutation of each CONCLUSION, not of
 * the figure underneath it", so each arm below parses the SENTENCE out of the
 * live source and recomputes every number and multiplier it states from the
 * constants it cites — changing a constant, a figure, or the multiplier
 * without the other two reddens here. Scope is the src/ directories no other
 * round-63 lane owns (Support, Skills, Diagnostics; full verdicts and the
 * remainder ledger live in the round-63 E633 notes).
 *
 * VACUITY: every arm asserts its pattern matched before comparing (a deleted
 * claim escapes the pin only by also deleting the test's ability to silently
 * pass), and the two rewritten sentences are themselves pinned as prose —
 * E633's own lesson that an unpinned correction rots back into the claim it
 * corrected.
 *
 * E686 TRANCHE-2 (round-65, lane be) extends the family to Providers, LSP,
 * MCP, Agents, Workflows and the docs/ pages: same rule, no exceptions — a
 * figure with an in-repo referent earns a live re-derivation, a figure without
 * one loses its digit, and a measured/historical figure stays labeled-by-
 * method. New symbols cited by name only, never by line number (line-number
 * prose rots; that is E686's own finding on this page).
 *
 * E686 TRANCHE-3 (round-66, lane cb) adds the Context/Hooks/RuleLoader/MCP
 * arms below and grows the stderr-tail family with its fourth site — and
 * judged zero FALSE claims: every digit measured this tranche re-derived
 * exactly, which is what the campaign's pinning is FOR.
 *
 * E686 TRANCHE-4 (round-67, lane dl) moves the HOOKS.md `CRUSH_*` roster
 * claims onto live derivation from the `$fixed`/`stagePayloads()` arrays
 * (arms O-S below — the carried "7×/8×" counts were the last hand-typed
 * environment roster in the docs set) — and judged TWO FALSE sentences:
 * TROUBLESHOOTING.md still spelled the hook environment six `CRUSH_*` keys
 * (the pre-`_FILE` count, contradicting this page's eight), and HOOKS.md's
  * own parenthetical claimed the empty-`toolOutput` run "coincidentally shows
  * six lines" while the same page's table printed eight. Both fixed in prose
  * here, and the corrections pinned in both directions — E633's lesson.
  *
  * E686 TRANCHE-5 (round-68, lane ed) judges the carried HELD set. Nothing in
  * it turned out false, and nothing needed a prose edit; six carries instead
  * upgraded to pins (arms T-Y), all of them the conclusion half of a measured
  * figure: the "~128 KB" rounding and the oversize example sizes against the
  * live entry boundary, EnvironmentBlock's self-described "derivable part"
  * arithmetic, the splice-history pair both files state, EnhancedSessionStore's
  * internal sums, the 0.47s window as a cross-page family (arm D's idiom for a
  * digit no constant owns), and the ARCHITECTURE Chat paragraph's live count.
  * The digits of genuinely-host-timed sentences stay free — but every RELATION
  * the prose itself states about them now re-evaluates here, so a half-updated
  * sentence reds instead of quietly lying (ref: lane cb/be/dl ledgers).
  *
  * E686 TRANCHE-6 (round-69, lane fl) judges the 12-row carry and splits holds
  * the way arm W split ESS's: a measured absolute stays free while every
  * arithmetic RELATION the sentence itself hangs on it re-evaluates. The
  * live-pane tick family (Z) gets pinned to the probe's own `addPeriodicTimer`
  * literal — the carry's premise that the tick had no referent was wrong, it
  * just lives one file away; SkillRegistry's byte tables (AA) re-derive their
  * per-entry quotients, generator product and microsecond subtraction while
  * honoring the paragraph's explicit refusal to tie a total to an allocator's
  * answer; the nudge cost table (AB) pins its multiplier labels to the bytes
  * they divide and its margin sentence to three live constants. Nothing judged
   * FALSE; the two retracted-figure laws (stale-vs-live) follow arm Y.
   *
   * E686 TRANCHE-7 (round-70, lane gd) closes E353's decision by FOLDING: the
   * HOOKS.md tables that restate code — entry keys, the delimiter alphabet, the
   * exit-code contract and its match arms, the events enum and the dormant/wired
   * dispatch partition, the built-in registration roster and the refusal grid —
   * are pinned to live derivation here (arms AC-AF), the cheap inventory E353
   * itself proposed: each named symbol still exists and still has the property
   * the row claims, never a golden-file comparison. The SKILLS.md nudge sentence
   * (AG) joins figures already pinned inside src to their cross-page restatement,
   * and the ENVIRONMENT.md streaming table (AH) keeps its measured absolutes free
    * while pinning the relations its own preamble states.
    *
    * E686 TRANCHE-8 (round-71, lane gg) works the gd carry: every HELD row was
    * re-adjudicated and stays held (reasons in the gg ledger — external facts,
    * self-labeled measurements, fixture domains), while the named next slices
    * (ARCHITECTURE prose figures, ENVIRONMENT per-var rows) produced nine new
    * arms (AI-AR) and the campaign's rare event: TWO FALSE paragraphs. The
    * maxSteps-ownership paragraph had rotted its four line-number anchors (and
    * Runtime had grown a second doc-comment mention), and "ext-sqlite3 is
    * called by nothing in src/" was refuted by TaskList's own `new \SQLite3`
    * task database — both sentences rewritten truthfully IN-STEP here, per the
    * page's own E686 rule that symbols are cited by name, never by line, and
    * their surviving claims pinned live.
    *
    * E686 TRANCHE-9 (round-72, lane ha) works the two pages the tranche-8 seed
    * named that actually exist — SKILLS.md and MCP.md (the ledger records the
    * PROVIDERS/ANTHROPICS/TOOLS names as phantom files; their claim domains
    * live in the merge-owned README, guarded by ReadmeRosterDriftTest). Nine
    * arms (AS-BA): tier counts and merge orders the SKILLS page cites, the
    * dormant-skill-call census, the glob page's own MEASURED pairs replayed
    * through the live matcher, loader bounds against their constants, the MCP
    * status/verdict tables against the constants and the doctor closure, the
    * server-type factory and the env-interpolation pattern, the bridge naming
    * and permission matrix, the command surface, and Backend.php's $onEvent
    * trio against the wire encoder's own unions. Two FALSE sentences were
    * fixed IN-STEP: MCP.md's drifted `line 175` anchor (E686's own
    * symbols-not-lines rule) and Backend.php's stale "tool-lifecycle observer"
    * on completeAsync, one word the tranche-8-era rewrite left behind.
    *
    * E686 TRANCHE-10 (round-73, lane hc) finally works docs/MEMORY.md — the
    * one page the earlier tranches inventoried and left for last. Seven arms
    * (BB-BH): the private index constants and the scope vocabulary (invoking
    * normalizeScope() itself, and honoring the page's `local`-appears-nowhere
    * claim with a comment-stripped literal census), the entry-type roster and
    * the project-only fold read through reflection and the live call shapes,
    * the three-bounds table re-derived by the class's OWN public MAX_* names
    * with the 512/527 marker arithmetic recomputed, the fence section's three
    * behavioural promises replayed against PromptFence::escape() directly, the
    * importer's tag/scope/sentinel literals against their construction sites,
    * the spelled SIX containment sites pinned three ways (doc word, token
    * census, ContainedPathInventoryTest roster row), and the loader-threading
    * paragraph matched list-for-list against the constructor calls that
    * actually receive the named argument. TWO FALSE sentences fixed IN-STEP:
    * the containment paragraph still said five call sites and left
    * loadAncestorRoots()' ancestor entry unnamed (the census grew to six
    * before the page did),  and the threading sentence omitted Grep — the fifth tool that
    * receives the loader. Both corrections are pinned by the arms above them.
    *
    * AUDIT 15d-19 adds three arms for three FALSE sentences that called
    * themselves drift-guarded and were pinned by nothing: SETTINGS.md's "only
    * two keys" re-applied per turn (runTurn() re-applies three), and the
    * PROMPT_ENGINEERING.md / SKILLS.md passages saying rule `paths:` scoping is
    * unapplied (P6.S5b applies it), plus the "only emitter" of
    * `<system-reminder>` beside them. Each figure, list and trigger verdict is
    * derived from comment-stripped src/.
    *
    * @internal
    */
final class DocFigureProseDriftTest extends TestCase
{
    use SourceFileWalkTrait;

    /**
     * ToolIpcFiles::STALE_AFTER_SECONDS justifies the hour against three named
     * budgets and a "~Nx the largest" multiplier. Every figure in that
     * sentence is re-derived live; at the time of writing 3600/120 is exactly
     * 30, so "~30x" holds — if EngineBackend's silence cap moves to 1800s the
     * sentence would claim 30x of a 2x margin and must red here instead.
     */
    public function testStalePayloadCutoffProseSurvivesItsConstants(): void
    {
        $doc = self::docBlockOf(ToolIpcFiles::class, 'STALE_AFTER_SECONDS');

        self::assertSame(
            1,
            preg_match(
                '/(\d+)s group deadline.*?(\d+)s tool timeout.*?\((\d+)s of silence\).*?An hour is.*?~(\d+)x the largest/s',
                $doc,
                $m,
            ),
            'the STALE_AFTER_SECONDS justification no longer names its three budgets and its '
            . 'multiplier in one sentence — rewrite the pin with the prose, do not delete it',
        );

        $deadline = (int) (new \ReflectionClass(Runtime::class))->getConstant('PARALLEL_TOOL_DEADLINE_SECONDS');
        $toolTimeout = (int) (new \ReflectionClass(Chat::class))->getConstant('PARALLEL_TOOL_TIMEOUT_SECONDS');
        $silence = (int) (new \ReflectionClass(EngineBackend::class))->getConstant('COMPLETE_TIMEOUT_SECONDS');
        $stale = (int) (new \ReflectionClass(ToolIpcFiles::class))->getConstant('STALE_AFTER_SECONDS');

        self::assertSame($deadline, (int) $m[1], 'prose group-deadline figure drifted from Runtime');
        self::assertSame($toolTimeout, (int) $m[2], 'prose tool-timeout figure drifted from Chat');
        self::assertSame($silence, (int) $m[3], 'prose silence-cap figure drifted from EngineBackend');

        $largest = max($deadline, $toolTimeout, $silence);
        self::assertSame(
            intdiv($stale, $largest),
            (int) $m[4],
            "the '~Nx the largest' multiplier no longer matches STALE_AFTER_SECONDS / max(budgets)",
        );
        self::assertSame(3600, $stale, 'the sentence still says "An hour" — keep the two in step');
    }

    /**
     * The sink clip must fit one datagram WITH margin — that is the pinned
     * form of the sentence, replacing the "order of magnitude" claim which
     * was FALSE as written (the worst case the very same paragraph states is
     * under 1,700 bytes; 8,192 is ~4.9x, not 10x).
     */
    public function testNoticeWorstCaseFitsOneDatagramWithPinnedMargin(): void
    {
        $maxChars = RuntimeNoticeSink::MAX_CHARS;
        // The third `%s` names where the full text went (audit C4); its
        // longest spelling is a destination at TuiErrorLog's description cap.
        $suffixLen = \strlen(\sprintf(
            RuntimeNoticeSink::OVERFLOW_FORMAT,
            \PHP_INT_MAX,
            's',
            \sprintf(RuntimeNoticeSink::FULL_TEXT_AT_FORMAT, 'in', str_repeat('x', TuiErrorLog::MAX_DESCRIBED_BYTES)),
        ));
        // MAX_CHARS counts UTF-8 characters; the widest encoding is 4 bytes.
        $worstCaseBytes = $maxChars * 4 + $suffixLen;

        $datagram = (int) (new \ReflectionClass(RuntimeNoticeSink::class))->getConstant('DATAGRAM_BYTES');

        self::assertIsInt($datagram, 'DATAGRAM_BYTES vanished — the clip-size claim has no referent');
        self::assertLessThan(
            $datagram,
            $worstCaseBytes,
            'the worst-case notice no longer fits one datagram; the MAX_CHARS doc-block still '
            . 'promises it does',
        );
        self::assertGreaterThanOrEqual(
            4,
            intdiv($datagram, $worstCaseBytes),
            'the margin collapsed under 4x — the sentence says "with margin to spare", so either '
            . 'restore the margin or reword the sentence here and in RuntimeNoticeSink together',
        );

        $doc = self::docBlockOf(RuntimeNoticeSink::class, 'DATAGRAM_BYTES');
        self::assertStringNotContainsString(
            'order of magnitude',
            $doc,
            'the retracted 10x claim is back; the arithmetic above is ~5x and the prose must not '
            . 'oversell it (E633: the correction carried the same defect as the claim)',
        );
        self::assertStringContainsString('with margin to spare', $doc, 'the pinned sentence moved');
    }

    /**
     * MAX_DIRECTORIES is a runaway guard, not a sizing target — pinned as
     * prose, and the retired multiplier is asserted ABSENT so the "two orders
     * of magnitude" headroom claim (built on an unpinned "tens of directories"
     * premise) cannot creep back.
     */
    public function testSkillDirectoryCapIsFramedAsARunawayGuard(): void
    {
        $doc = self::docBlockOf(SkillLoader::class, 'MAX_DIRECTORIES');

        self::assertStringContainsString('runaway guard, not a sizing target', $doc);
        self::assertStringNotContainsString('orders of magnitude', $doc);
        self::assertStringNotContainsString('tens of directories', $doc);
    }


    /**
     * E685 (E633-SLICE-2): the trait headline reserves Read a quarter and
     * states the resulting multiples ("sixteen times" DEFAULT_MAX_INSTRUCTION_
     * BYTES, "four times" DEFAULT_MAX_OUTPUT_BYTES) - live arithmetic on three
     * constants, so every word is re-derived here rather than trusted. The two
     * de-digitalised corrections minted the same round (the size-agnostic
     * CLAUDE.md sentence; the digit-less Glob rationale) are pinned as prose:
     * E633's lesson that an unpinned correction rots back into the claim it
     * corrected.
     */
    public function testToolsReserveMultipliersSurviveTheirConstants(): void
    {
        $traitDoc = (string) file_get_contents(
            \dirname(__DIR__, 2) . '/src/Tools/Concerns/TruncatesOutput.php',
        );

        self::assertSame(
            1,
            preg_match(
                '/default `\$\w+` is (\d+) MiB.{0,30}?reserve is (\d+).{0,12}?KiB.{0,12}?sixteen times the flat'
                . ' \{\@see DEFAULT_MAX_INSTRUCTION_BYTES\}.*?and four times this/s',
                $traitDoc,
                $m,
            ),
            'the reserve sentence no longer spells its MiB, its KiB reserve, and both multipliers'
            . ' in one sentence — rewrite the pin with the prose, do not delete it',
        );

        $readDefault = null;
        foreach ((new \ReflectionClass(Read::class))->getMethods() as $method) {
            foreach ($method->getParameters() as $parameter) {
                if ($parameter->isDefaultValueAvailable() && $parameter->getDefaultValue() === 1_048_576) {
                    $readDefault = 1_048_576;
                    break 2;
                }
            }
        }
        self::assertNotNull(
            $readDefault,
            'nothing in Read defaults to 1 MiB any more — the headline still says "is 1 MiB",'
            . ' so the sentence and this probe must move together',
        );
        self::assertSame((int) $m[1], intdiv($readDefault, 1_048_576), 'prose MiB figure drifted from Read');
        self::assertSame((int) $m[2], intdiv(intdiv($readDefault, 4), 1024), 'prose reserve-KiB drifted from Read/4');

        $instruction = (int) (new \ReflectionClass(TruncatesOutput::class))->getConstant('DEFAULT_MAX_INSTRUCTION_BYTES');
        $output = (int) (new \ReflectionClass(TruncatesOutput::class))->getConstant('DEFAULT_MAX_OUTPUT_BYTES');
        $reserve = intdiv($readDefault, 4);
        self::assertSame(16, intdiv($reserve, $instruction), '"sixteen times" is no longer the true multiple of DEFAULT_MAX_INSTRUCTION_BYTES');
        self::assertSame(4, intdiv($reserve, $output), '"four times" is no longer the true multiple of DEFAULT_MAX_OUTPUT_BYTES');

        // pinned corrections (each false as a digit, de-digitalised this round)
        self::assertStringNotContainsString('9,611-byte `CLAUDE.md` verbatim', $traitDoc, 'the stale repo-CLAUDE.md digit is back — the file is 9,167 bytes at 07a53049b and any digit rots');
        self::assertStringContainsString('verbatim - comfortably true at any', $traitDoc, 'the corrective sentence moved');
        $globDoc = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Tools/BuiltIn/Glob.php');
        self::assertStringNotContainsString('112,000', $globDoc, 'the unlabeled whole-tree figure is back; the point needs no digit');
        self::assertStringContainsString('whole tree and discarding nearly all of it', $globDoc, 'the Glob corrective sentence moved');
    }

    /**
     * E686 tranche-2 (A): HttpClientDefaults states its connect timeout against
     * an audited window, the engine idle ceiling it must stay under, and the
     * MCP client's different domain. Every figure here is re-derived from the
     * constant or cross-referenced symbol it names; the loose sentences the
     * judgment kept ("roughly an order of magnitude" against its own named
     * 1-3s premise; libcurl's external 300s; PHP's default_socket_timeout 60s)
     * stay unpinned because no symbol in this repo owns them.
     */
    public function testProviderConnectTimeoutProseSurvivesItsConstants(): void
    {
        $file = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Providers/Concerns/HttpClientDefaults.php');
        $doc = self::docBlockOf(HttpClientDefaults::class, 'CONNECT_TIMEOUT_SECONDS');

        self::assertSame(
            1,
            preg_match('/(\d+)s sits mid-range of the audited (\d+)-(\d+)s window/', $doc, $m),
            'the connect-timeout justification no longer states its figure and its window together',
        );
        self::assertSame(15.0, (float) (new \ReflectionClass(HttpClientDefaults::class))->getConstant('CONNECT_TIMEOUT_SECONDS'));
        self::assertSame((int) $m[1], 15, 'prose seconds figure drifted from CONNECT_TIMEOUT_SECONDS');
        self::assertGreaterThanOrEqual((int) $m[2], 15.0, '15s is no longer at or above the audited floor the sentence admits');
        self::assertLessThanOrEqual((int) $m[3], 15.0, '15s is no longer at or below the audited ceiling the sentence admits');

        $idleCeiling = (int) (new \ReflectionClass(EngineBackend::class))->getConstant('COMPLETE_TIMEOUT_SECONDS');
        self::assertSame(
            1,
            preg_match('/(\d+)s idle timer/', $file, $m),
            'the trait headline no longer names the engine idle timer it must undercut',
        );
        self::assertSame($idleCeiling, (int) $m[1], 'prose idle-timer figure drifted from EngineBackend::COMPLETE_TIMEOUT_SECONDS');

        self::assertSame(
            2,
            preg_match_all('/`EngineBackend::COMPLETE_TIMEOUT_SECONDS` \((\d+)s\)/', $file, $m),
            'exactly two sentences may cite COMPLETE_TIMEOUT_SECONDS with a digit (trait headline + stream-read justification)',
        );
        foreach ($m[1] as $stated) {
            self::assertSame($idleCeiling, (int) $stated, 'a prose (Ns) cite of COMPLETE_TIMEOUT_SECONDS drifted from the constant');
        }

        self::assertSame(
            1,
            preg_match('/`src\/MCP\/McpClient\.php`\'s `timeout => (\d+)`/', $file, $m),
            'the contrast sentence with the MCP client\'s timeout moved',
        );
        $mcpClient = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/MCP/McpClient.php');
        self::assertSame(
            1,
            preg_match("/'timeout' => (\d+)/", $mcpClient, $c),
            'McpClient no longer constructs its client with a literal timeout => N — update both sides',
        );
        self::assertSame((int) $m[1], (int) $c[1], 'prose MCP timeout drifted from McpClient\'s constructor');

        $streamDoc = self::docBlockOf(HttpClientDefaults::class, 'STREAM_READ_IDLE_TIMEOUT_SECONDS');
        self::assertStringContainsString('completely silent for an hour', $streamDoc, 'the hour claim moved');
        self::assertSame(3600.0, (float) (new \ReflectionClass(HttpClientDefaults::class))->getConstant('STREAM_READ_IDLE_TIMEOUT_SECONDS'), 'the sentence still says "an hour" — keep the two in step');
    }

    /**
     * E686 tranche-2 (B): TransientFailure's base-backoff prose names the
     * constant in milliseconds.
     */
    public function testProvidersBaseBackoffProseSurvivesItsConstant(): void
    {
        $doc = self::docBlockOf(TransientFailure::class, 'BASE_BACKOFF_MICROSECONDS');

        self::assertSame(
            1,
            preg_match('/(\d+)ms is long enough/', $doc, $m),
            'the base-backoff sentence no longer states its millisecond figure',
        );
        self::assertSame(
            intdiv((int) (new \ReflectionClass(TransientFailure::class))->getConstant('BASE_BACKOFF_MICROSECONDS'), 1000),
            (int) $m[1],
            'prose backoff milliseconds drifted from BASE_BACKOFF_MICROSECONDS',
        );
    }

    /**
     * E686 tranche-2 (C): LspConnection states the stderr drain rate as a
     * product of its own loop bound and chunk size over its poll interval, and
     * the select-failure backstop against the property default its deadline
     * uses. The measured 7.1s/1408-per-second pair is held labeled-by-method;
     * only digits with in-repo referents are pinned.
     */
    public function testLspDrainRateAndSelectBackstopProseSurviveTheirLiterals(): void
    {
        $lsp = self::sourceOf('LSP/LspConnection.php');
        $doc = self::docBlockOf(LspConnection::class, 'WRITE_POLL_MICROS');

        self::assertSame(
            1,
            preg_match('/(\d+) × (\d+) = (\d+) KiB per pass, so (\d+) ms is a ceiling of roughly (\d+) MB\/s/s', $doc, $m),
            'the drain-rate sentence no longer spells its product, its poll ceiling and its rate in one breath',
        );
        $drainBody = self::bodyExcerpt($lsp, 'drainStderr');
        self::assertSame(1, preg_match('/for \(\$i = 0; \$i < (\d+); \$i\+\+\)/', $drainBody, $loop), 'drainStderr lost its counted loop — the prose 16 lost its referent');
        self::assertSame(1, preg_match('/fread\(\$this->pipes\[2\], (\d+)\)/', $drainBody, $chunk), 'drainStderr no longer reads a fixed chunk — the prose 8192 lost its referent');

        self::assertSame((int) $loop[1], (int) $m[1], 'prose pass count drifted from drainStderr\'s loop bound');
        self::assertSame((int) $chunk[1], (int) $m[2], 'prose chunk size drifted from drainStderr\'s fread');
        self::assertSame((int) $m[3] * 1024, (int) $loop[1] * (int) $chunk[1], 'the stated KiB product no longer equals passes x chunk');
        self::assertSame((int) (new \ReflectionClass(LspConnection::class))->getConstant('WRITE_POLL_MICROS'), (int) $m[4] * 1000, 'prose poll milliseconds drifted from WRITE_POLL_MICROS');
        $bytesPerSecond = intdiv((int) $loop[1] * (int) $chunk[1] * 1_000_000, (int) $m[4] * 1000);
        self::assertSame(intdiv($bytesPerSecond, 1_000_000), (int) $m[5], "the 'roughly Nx MB/s' ceiling drifted from passes*chunk/poll");

        $backstopDoc = self::docBlockOf(LspConnection::class, 'MAX_CONSECUTIVE_SELECT_FAILURES');
        self::assertSame(
            1,
            preg_match('/at the (\d+\.\d+)s default the\s*\*?\s*backstop/s', $backstopDoc, $m),
            'the backstop sentence no longer names the deadline default it races',
        );
        self::assertSame(
            (float) (new \ReflectionProperty(LspConnection::class, 'requestTimeout'))->getDefaultValue(),
            (float) $m[1],
            'prose deadline default drifted from $requestTimeout',
        );
        self::assertSame(
            1,
            preg_match('/(\d+) failures in/', $backstopDoc, $m),
            'the measured failure-rate sentence no longer states its count',
        );
        self::assertSame(
            (int) (new \ReflectionClass(LspConnection::class))->getConstant('MAX_CONSECUTIVE_SELECT_FAILURES'),
            (int) $m[1],
            'prose failure count drifted from MAX_CONSECUTIVE_SELECT_FAILURES',
        );
    }

    /**
     * E686 tranche-2 (D) + tranche-3 extension: the crush-side children all
     * justify a 65536-byte stderr tail as "one pipe buffer on this host" (the
     * family grew with the tree, it does not fork; at phase-2a the stdio
     * transport left for `sugarcraft/sugar-mcp-client`, taking its own tail constant
     * with it, so the family derives here from the three classes that remain).
     * The figure is only true as a family if the constants move together, and
     * each 64 stays 64*1024 of its own constant; the host labels (PHP/Linux
     * versions, "this host") are held as measured-domain sentences by the
     * preserved substrings.
     */
    public function testStderrTailSixtyFourKibibyteFamilyAgrees(): void
    {
        $values = [];
        foreach ([LspConnection::class, ClaudeCodeProvider::class, ClaudeCodeMcpClient::class] as $class) {
            $value = (int) (new \ReflectionClass($class))->getConstant('MAX_STDERR_BYTES');
            self::assertSame(65536, $value, "{$class}::MAX_STDERR_BYTES moved — the family sentence must move with it");
            $doc = self::docBlockOf($class, 'MAX_STDERR_BYTES');
            self::assertSame(
                1,
                preg_match('/(\d+) KiB is one pipe buffer on this host/', $doc, $m),
                "{$class} lost the one-pipe-buffer justification its constant's value rests on",
            );
            self::assertSame(intdiv($value, 1024), (int) $m[1], "{$class}'s prose KiB figure drifted from MAX_STDERR_BYTES");
            $values[$class] = $value;
        }

        self::assertSame(
            $values[LspConnection::class],
            $values[ClaudeCodeMcpClient::class],
            'the stderr-tail family forked — one constant moved without the others',
        );
    }

    /**
     * E686 tranche-2 (E): the start timeout is spelled in words in src and in
     * decimals in docs/MCP.md — both must agree with the constant. (The arm's
     * other half, the stdio pump bound's passes × chunk arithmetic, left with
     * the transport at phase-2a and is pinned inside `sugarcraft/sugar-mcp-client`.)
     */
    public function testStdioPumpBoundAndStartTimeoutProseSurviveTheirLiterals(): void
    {
        $startValue = (float) (new \ReflectionClass(StdioMcpServer::class))->getConstant('DEFAULT_START_TIMEOUT_SECONDS');
        $startDoc = self::docBlockOf(StdioMcpServer::class, 'DEFAULT_START_TIMEOUT_SECONDS');
        self::assertStringContainsString('SIXTY SECONDS', $startDoc, 'the start-timeout sentence is spelled in words — keep both halves in step');
        self::assertSame(60.0, $startValue, 'the word says SIXTY; the constant must too');

        $mcpDoc = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        self::assertSame(
            1,
            preg_match('/DEFAULT_START_TIMEOUT_SECONDS`, which\s+is `(\d+\.\d+)`\./s', $mcpDoc, $m),
            'docs/MCP.md no longer states the start-timeout fallback in decimals — re-pin with the prose',
        );
        self::assertSame($startValue, (float) $m[1], 'docs/MCP.md decimal drifted from DEFAULT_START_TIMEOUT_SECONDS');
    }

    /**
     * E686 tranche-2 (F): the three agent-side backoff windows — pool reap
     * (shared with EngineBackend by an explicit "same pair of numbers"
     * contract), mailbox poll (5ms → 100ms, literals in the method body), and
     * the flock poll/deadline pair that must keep matching the SQLite
     * busyTimeout it names.
     */
    public function testAgentBackoffWindowsProseSurviveTheirConstants(): void
    {
        $poolClass = new \ReflectionClass(AgentWorkerPool::class);
        $poolDoc = self::docBlockOf(AgentWorkerPool::class, 'REAP_ATTEMPTS');
        self::assertSame(
            1,
            preg_match('/(\d+) attempts x[^\d]*(\d+)ms is a (\d+)ms ceiling/s', $poolDoc, $m),
            'the reap-window sentence no longer spells attempts, poll and ceiling together',
        );
        self::assertSame((int) $poolClass->getConstant('REAP_ATTEMPTS'), (int) $m[1], 'prose attempts drifted from AgentWorkerPool::REAP_ATTEMPTS');
        self::assertSame(intdiv((int) $poolClass->getConstant('REAP_POLL_MICROSECONDS'), 1000), (int) $m[2], 'prose poll drifted from REAP_POLL_MICROSECONDS');
        self::assertSame((int) $m[1] * (int) $m[2], (int) $m[3], 'the stated ceiling is no longer attempts x poll');

        $engineClass = new \ReflectionClass(EngineBackend::class);
        self::assertSame(
            (int) $poolClass->getConstant('REAP_ATTEMPTS'),
            (int) $engineClass->getConstant('REAP_ATTEMPTS'),
            'the prose promises "the same pair of numbers" as EngineBackend — one side moved',
        );
        self::assertSame(
            (int) $poolClass->getConstant('REAP_POLL_MICROSECONDS'),
            (int) $engineClass->getConstant('REAP_POLL_MICROSECONDS'),
            'the prose promises "the same pair of numbers" as EngineBackend — one side moved',
        );

        $taskListDoc = self::methodDocOf(TaskList::class, 'flockTimed');
        self::assertSame(
            1,
            preg_match('/polled every (\d+)ms[^\d]*?([\d.]+)s to match the SQLite busyTimeout/s', $taskListDoc, $m),
            'the flock sentence no longer ties its poll, deadline and busyTimeout match together',
        );
        self::assertSame(
            intdiv((int) (new \ReflectionClass(TimedFileLock::class))->getConstant('POLL_MICROSECONDS'), 1000),
            (int) $m[1],
            'prose poll drifted from TimedFileLock::POLL_MICROSECONDS',
        );
        self::assertSame(
            (float) (new \ReflectionClass(TaskList::class))->getConstant('DEFAULT_LOCK_WAIT_SECONDS'),
            (float) $m[2],
            'prose deadline drifted from DEFAULT_LOCK_WAIT_SECONDS',
        );
        self::assertSame(1, preg_match('/busyTimeout\((\d+)\)/', self::sourceOf('Agents/TaskList.php'), $busy), 'the SQLite busyTimeout literal vanished — the "to match" claim has no referent');
        self::assertSame((int) $busy[1], (int) round((float) $m[2] * 1000), 'busyTimeout and the flock deadline are no longer the same duration');
    }

    /**
     * E686 tranche-2 (G): the Workflow defaults are quoted in the promoted
     * constructor doc, again in docs/WORKFLOWS.md twice (own defaults and the
     * per-task fallback note), and every engine call site falls back to the
     * workflow's per-stage budget (WF-1) — all derived from
     * ReflectionParameter or the engine source, never trusted.
     */
    public function testWorkflowDefaultFiguresSurviveTheirSignatures(): void
    {
        $constructor = (new \ReflectionClass(Workflow::class))->getConstructor();
        $defaults = [];
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isDefaultValueAvailable()) {
                $defaults[$parameter->getName()] = $parameter->getDefaultValue();
            }
        }
        // array_key_exists, not `??`: the value the guard wants IS null, which
        // the coalescing operator would read as a missing key.
        self::assertArrayHasKey('maxConcurrent', $defaults, 'Workflow::$maxConcurrent no longer defaults at all');
        // P0-3: null still defaults, but it now means UNSET (the computed
        // default width), with an explicit 0 as the no-cap spelling.
        self::assertNull($defaults['maxConcurrent'], 'Workflow::$maxConcurrent no longer defaults to unset (null)');
        // An agent carries no default timeout: an unset stage budget is null.
        self::assertArrayHasKey('timeout', $defaults, 'Workflow::$timeout no longer defaults at all');
        self::assertNull($defaults['timeout'], 'Workflow::$timeout default moved off "no stage budget" (null)');

        $workflowDoc = (string) $constructor->getDocComment();
        self::assertSame(
            1,
            preg_match('/0 is the explicit "no cap"[^\n]*\n\s*\*\s*@param \?int\s+\$timeout\s+Per-stage timeout in seconds; null \(the default\) is no stage budget\./s', $workflowDoc),
            'the @param block no longer spells the explicit no-cap 0 next to the timeout\'s "null is no stage budget" gloss',
        );

        $workflowsDoc = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/WORKFLOWS.md');
        self::assertSame(
            1,
            preg_match('/Defaults are `Workflow`\'s own: `maxConcurrent` unset \(the default width[^)]*\), `timeout` unset \(no stage budget\),/', $workflowsDoc),
            'docs/WORKFLOWS.md no longer mirrors Workflow\'s own defaults — the width and the stage budget must read as unset',
        );

        // WF-1: the engine's per-task fallback is no longer a literal of its
        // own (the old 300, which no bound ever read) but the workflow's
        // per-stage budget, so the doc sentence names `config.timeout` and
        // every engine call site falls back to that figure.
        self::assertSame(
            1,
            preg_match('/`\$task->timeout \?\? config\.timeout \?\? subagentTimeoutSeconds` seconds \(0, no bound, when all three are unset\), `\$(?:task|verifier)->retries \?\? (\d+)`/', $workflowsDoc, $m),
            'the per-task fallback sentence moved',
        );

        $engine = self::sourceOf('Workflows/WorkflowEngine.php');
        preg_match_all('/timeout: \$this->agentTimeout\(\$(?:task|verifier)->timeout, ([^)]+)\),/', $engine, $engineTimeouts);
        // P1-4 (verifier panels) added the sixth site: each panel vote is
        // dispatched with the verifier's own timeout fallback. The review-fix
        // reviewer wave is the seventh.
        self::assertCount(7, $engineTimeouts[1], 'the engine no longer has seven SubAgent dispatch sites carrying the $task->timeout fallback the docs describe');
        self::assertSame(
            ['$stageTimeout', '$workflow->timeout'],
            array_values(array_unique($engineTimeouts[1])),
            'an engine call site falls back to something other than the workflow\'s per-stage budget',
        );
        self::assertSame(
            3,
            // C2 (wave-R, 2026-11-09) widened 9000 -> 10000: the `when:` guard
            // block sits ahead of the three dispatch arms, shifting them ~1k
            // bytes; C6 (2026-11-09) widened 10000 -> 10600: the stage-lifecycle
            // announce lines inside the same dispatch region shifted the third
            // arm's '$workflow->timeout);' to +10,066. The file carries exactly
            // three spellings tree-wide, so no fourth can enter the window.
            // wf-impl (2026-11-12) widened 10600 -> 20000: the map/minSuccess/
            // agent-ceiling/budget arms ahead of the dispatch shifted the
            // verification arm past +14,300, and P1-4 gave that arm a trailing
            // `, null, $votes`. The other `$workflow->timeout` spellings in the
            // file never close on `);`, so the wider window still admits three.
            // 2026-12-21 widened 20000 -> 24000: the record written as each
            // stage starts, the looped queue map's round slot and the loop's
            // merged row shifted the last arm. 2026-12-22 widened 24000 ->
            // 40000: the capture files, the gathered answers and the stages
            // that run after a failure sit ahead of the arms.
            preg_match_all('/\$workflow->timeout(?:, null, \$votes)?\);/', self::bodyExcerpt($engine, 'runGuardedFromWorkflow', 40_000)),
            'runGuardedFromWorkflow() no longer hands Workflow::$timeout to the stage, pipeline and verification executors',
        );
        preg_match_all('/maxRetries: \$\w+->retries \?\? (\d+)/', $engine, $engineRetries);
        self::assertNotEmpty($engineRetries[1], 'no engine call site carries the retries fallback');
        self::assertSame([(int) $m[1]], array_values(array_unique(array_map('intval', $engineRetries[1]))), 'engine retry fallbacks are no longer uniformly the documented figure');
        self::assertStringContainsString(
            '(`config.timeout`, no default:' . "\n" . 'unset is no budget)',
            $workflowsDoc,
            'the per-stage default in the domain note no longer says an unset budget is none',
        );
    }

    /**
     * E686 tranche-2 (H): docs/ARCHITECTURE.md figures are either LIVE
     * re-counts (built-in tool files, slash commands, subcommand names) or
     * gone. The two size figures this page carried (bin/candy-code lines;
     * Bootstrap lines+methods) had both rotted and were de-digitalised this
     * tranche — the corrections are pinned as prose and the surviving
     * all-static property is checked by reflection, because that is the claim
     * the paragraph actually rests on.
     */
    public function testArchitecturePageCountersAreLiveOrDigitless(): void
    {
        $arch = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ARCHITECTURE.md');

        self::assertSame(
            1,
            preg_match('/Tools\\\\\*\s+(\d+) built-ins \+ MCP bridges/', $arch, $m),
            'the component tree no longer counts the built-in tools in its Tools row',
        );
        $builtIns = glob(\dirname(__DIR__, 2) . '/src/Tools/BuiltIn/*.php');
        self::assertIsArray($builtIns);
        self::assertCount((int) $m[1], $builtIns, 'the tree\'s built-in count is stale against src/Tools/BuiltIn/');

        self::assertStringNotContainsString('219 lines', $arch, 'the stale bin/candy-code line count is back — it moves every round (E686)');
        self::assertStringNotContainsString('4,253', $arch, 'the stale Bootstrap size figures are back — de-digitalised because they rotted (E686)');
        self::assertStringNotContainsString('70 methods', $arch, 'the stale Bootstrap method count is back — de-digitalised because it rotted (E686)');
        self::assertStringContainsString('quotes none on', $arch, 'the bin/candy-code corrective sentence moved');
        self::assertStringContainsString('thousands of lines, every one of its methods static', $arch, 'the Bootstrap corrective sentence moved');

        $methods = (new \ReflectionClass(Bootstrap::class))->getMethods();
        self::assertNotEmpty($methods);
        foreach ($methods as $method) {
            self::assertTrue($method->isStatic(), "Bootstrap::{$method->getName()}() is no longer static — the page still claims every method is");
        }

        self::assertSame(
            1,
            preg_match('/dispatch arms for (\d+)\s+built-in slash commands/s', $arch, $m),
            'the Chat paragraph no longer states its slash-command count',
        );
        self::assertCount((int) $m[1], CommandRegistry::slashCommands(), 'the documented slash-command count is stale against CommandRegistry::slashCommands()');

        self::assertSame(
            1,
            preg_match('/and the (eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen)\s+subcommands \(([^)]*)\)/s', $arch, $m),
            'the pre-flight paragraph no longer spells its subcommand word-count and list together',
        );
        preg_match_all('/`([^`]+)`/', $m[2], $listed);
        // ParsedArgs shares src/Cli/ArgvParser.php and is not PSR-4 loadable on its
        // own; touching ArgvParser first is what makes the sibling class real.
        self::assertTrue(class_exists(ArgvParser::class), 'ArgvParser vanished — ParsedArgs has no loader without it');
        $names = constant('SugarCraft\Code\Cli\ParsedArgs::SUBCOMMANDS');
        self::assertCount(count($names), $listed[1], 'the prose subcommand list no longer has one entry per ParsedArgs::SUBCOMMANDS name');
        foreach ($names as $name) {
            $matched = false;
            foreach ($listed[1] as $entry) {
                if ($entry === $name || str_starts_with($entry, $name . ' ')) {
                    $matched = true;
                    break;
                }
            }
            self::assertTrue($matched, "ParsedArgs::SUBCOMMANDS gained '{$name}' but the pre-flight sentence's list did not");
        }
        $wordNumbers = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18];
        self::assertSame(count($names), $wordNumbers[$m[1]] ?? -1, 'the spelled word no longer counts the live SUBCOMMANDS list — flip both together (census-trio lesson)');
    }

    /**
     * E686 tranche-3 (I): EnvironmentBlock's cap prose is pure cross-constant
     * arithmetic — 24,576 of fields, the 45,056/36,864 every-bound totals named
     * in exact KiB, the 25,600 whole-block promise, and four neighbor figures
     * cited as sizing anchors. Every digit here re-derives from the constants
     * it names; even the caption length (which rotted once, 100 → 91) is
     * re-counted live.
     */
    public function testContextBlockCapArithmeticSurvivesItsConstants(): void
    {
        $class = new \ReflectionClass(EnvironmentBlock::class);
        $diff = (int) $class->getConstant('DIFF_MAX_BYTES');
        $summary = (int) $class->getConstant('SUMMARY_MAX_BYTES');
        $branch = (int) $class->getConstant('BRANCH_MAX_BYTES');
        $memory = new \ReflectionClass(MemoryBlock::class);
        $memoryBytes = (int) $memory->getConstant('MAX_BYTES');
        $memoryEntries = (int) $memory->getConstant('MAX_ENTRIES');
        $repoMap = (int) (new \ReflectionClass(RepoMapBlock::class))->getConstant('MAX_SECTION_BYTES');
        $tool = (int) (new \ReflectionClass(TruncatesOutput::class))->getConstant('DEFAULT_MAX_OUTPUT_BYTES');
        $caveat = (string) $class->getConstant('GIT_STATE_CAVEAT');

        $fields = 2 * $diff + 2 * $summary;
        $diffDoc = self::docBlockOf(EnvironmentBlock::class, 'DIFF_MAX_BYTES');
        $summaryDoc = self::docBlockOf(EnvironmentBlock::class, 'SUMMARY_MAX_BYTES');
        $branchDoc = self::docBlockOf(EnvironmentBlock::class, 'BRANCH_MAX_BYTES');

        self::assertSame(
            1,
            preg_match("/this block's\s+\*\s+([\d,]+) B of capped fields \(below\), plus `MemoryBlock`'s ([\d,]+), plus/s", $diffDoc, $m),
            'the total sentence in the DIFF doc-block no longer names the fields ceiling and MemoryBlock\'s share together',
        );
        self::assertSame($fields, (int) str_replace(',', '', $m[1]), 'prose fields-total drifted from 2*DIFF + 2*SUMMARY');
        self::assertSame($memoryBytes, (int) str_replace(',', '', $m[2]), 'prose MemoryBlock figure drifted from MAX_BYTES');

        self::assertSame(
            1,
            preg_match("/`RepoMapBlock`'s 2 x ([\d,]+) — ([\d,]+) B, exactly (\d+) KiB/s", $diffDoc, $m),
            'the every-bound sentence no longer spells its section size, total and KiB unit together',
        );
        self::assertSame($repoMap, (int) str_replace(',', '', $m[1]), 'prose RepoMap section figure drifted from MAX_SECTION_BYTES');
        $everyBound = (int) str_replace(',', '', $m[2]);
        self::assertSame($fields + $memoryBytes + 2 * $repoMap, $everyBound, 'the every-bound total is no longer fields + memory + 2 repo-map sections');
        self::assertSame(0, $everyBound % 1024, 'the every-bound total is no longer an exact KiB count — the prose says "exactly"');
        self::assertSame(intdiv($everyBound, 1024), (int) $m[3], 'the "exactly N KiB" figure drifted from the byte total');

        self::assertSame(
            1,
            preg_match('/real ceiling is ([\d,]+) B, exactly (\d+) KiB/s', $diffDoc, $m),
            'the practical-ceiling sentence moved',
        );
        $realCeiling = (int) str_replace(',', '', $m[1]);
        self::assertSame($fields + $memoryBytes + $repoMap, $realCeiling, 'the practical ceiling is no longer fields + memory + ONE repo-map section');
        self::assertSame(0, $realCeiling % 1024, 'the practical ceiling is no longer an exact KiB count');
        self::assertSame(intdiv($realCeiling, 1024), (int) $m[2], 'the "exactly N KiB" figure drifted from the practical ceiling');

        self::assertSame(
            1,
            preg_match('/spells (\d+) and (\d+) as KiB/s', $diffDoc, $m),
            'the units-correction sentence no longer names both byte counts it spells correctly',
        );
        self::assertSame([$diff, $summary], [(int) $m[1], (int) $m[2]], 'the correction sentence\'s own figures drifted from DIFF/SUMMARY');

        self::assertSame(
            1,
            preg_match('/\{\@see MemoryBlock::MAX_BYTES\}\s+\*\s+is ([\d,]+) for ([a-z]+) (?:curated|indexed) notes/s', $diffDoc, $m),
            'the neighbour sentence no longer pairs the byte figure with its spelled entry count',
        );
        $wordNumbers = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'twenty' => 20, 'thirty' => 30, 'forty' => 40, 'fifty' => 50];
        self::assertSame($memoryBytes, (int) str_replace(',', '', $m[1]), 'prose Memory::MAX_BYTES cite drifted from the constant');
        self::assertSame($memoryEntries, $wordNumbers[$m[2]] ?? -1, 'the spelled "twelve curated notes" no longer counts MemoryBlock::MAX_ENTRIES — flip both together (census-trio lesson)');

        self::assertSame(
            1,
            preg_match('/default is ([\d,]+); a diff needs/s', $diffDoc, $m),
            'the TruncatesOutput anchor sentence moved',
        );
        self::assertSame($tool, (int) str_replace(',', '', $m[1]), 'prose tool-default figure drifted from TruncatesOutput::DEFAULT_MAX_OUTPUT_BYTES');

        self::assertSame(
            1,
            preg_match('/MAX_SECTION_BYTES\}\s+\*\s+is ([\d,]+) — the same figure as this one/s', $diffDoc, $m),
            'the coincidence sentence no longer claims the two section sizes are equal',
        );
        self::assertSame($repoMap, (int) str_replace(',', '', $m[1]), 'prose RepoMap figure drifted from MAX_SECTION_BYTES');
        self::assertSame($diff, $repoMap, 'the prose still reads "the same figure as this one" — RepoMap and DIFF no longer coincide, so the sentence must change HERE and in the doc-block together');

        self::assertSame(
            1,
            preg_match('/\+ 2 \* this = ([\d,]+) B/s', $summaryDoc, $m),
            'the SUM of the derivation sentence no longer resolves',
        );
        self::assertSame($fields, (int) str_replace(',', '', $m[1]), 'the SUMMARY doc-block\'s own 2*DIFF + 2*this sum drifted');
        self::assertSame(
            1,
            preg_match('/so the\s+\*\s+([\d,]+) is a true ceiling on the fields/s', $summaryDoc, $m),
            'the ceiling re-cite moved',
        );
        self::assertSame($fields, (int) str_replace(',', '', $m[1]), 'the re-cited fields ceiling drifted from the same arithmetic');
        self::assertSame(
            1,
            preg_match('/the (\d+)-byte \{\@see GIT_STATE_CAVEAT\} caption/s', $summaryDoc, $m),
            'the caption no longer carries a byte figure — keep the sentence and the string in step',
        );
        self::assertSame(strlen($caveat), (int) $m[1], 'prose caption bytes drifted from the GIT_STATE_CAVEAT string (it already rotted once: 100 → 91)');
        self::assertSame(
            1,
            preg_match('/under (\d+) KiB \(([\d,]+) B\) however dirty the tree is/s', $summaryDoc, $m),
            'the whole-block bound moved — EnvironmentBlockTest derives the same total',
        );
        self::assertSame($fields + 1024, (int) str_replace(',', '', $m[2]), '24,576 + the 1 KiB fixed part is no longer the stated whole-block bound');
        self::assertSame(intdiv((int) str_replace(',', '', $m[2]), 1024), (int) $m[1], 'the KiB word and the byte count disagree');

        self::assertSame(
            1,
            preg_match('/value (\d+) B \+ newlines is nowhere near ([\d,]+) B, so\s+\*\s+([\d,]+) \+ ([\d,]+) = ([\d,]+) continues to hold/s', $branchDoc, $m),
            'the fixed-part arithmetic sentence no longer states value, slack, and the sum in one breath',
        );
        self::assertSame($branch, (int) $m[1], 'prose branch-cap figure drifted from BRANCH_MAX_BYTES');
        self::assertSame($fields, (int) str_replace(',', '', $m[3]), 'the branch doc-block\'s fields figure drifted from the same arithmetic as SUMMARY\'s');
        self::assertSame(
            (int) str_replace(',', '', $m[3]) + (int) str_replace(',', '', $m[4]),
            (int) str_replace(',', '', $m[5]),
            'the branch doc-block\'s sum no longer adds up',
        );
        self::assertSame((int) str_replace(',', '', $m[2]), (int) str_replace(',', '', $m[4]), 'the "nowhere near" slack and the reserved slack are no longer the same figure');
        self::assertSame(
            1,
            preg_match("/takes `str_repeat\('([^']+)', (\d+)\)` whole/s", $branchDoc, $m),
            'the escaping premise sentence moved — the +3 B a tag arithmetic below cites it',
        );
        self::assertSame(
            1,
            preg_match('/at \+3 B a tag, growing those (\d+) bytes to (\d+)/s', $branchDoc, $b),
            'the escape-growth sentence no longer names its before and after together',
        );
        self::assertSame((int) $m[2] * strlen($m[1]), (int) $b[1], 'the pre-escape byte figure is no longer repeats x tag-length from the premise sentence');
        self::assertSame((int) $b[1] + (int) $m[2] * 3, (int) $b[2], 'the +3 B a tag growth no longer carries 250 to the stated 400');
    }

    /**
     * E686 tranche-3 (J): the hook runtime budgets — the 60s default quoted on
     * three pages, StatusLineCommand's 200ms drain slice (ScriptHook's own slice
     * left with its pump when the hook moved onto ChildRun), the 16,384 quartet whose 16,465 example
     * is re-derived from the ACTUAL clip marker re-extracted from clip(), the
     * 8 wrapped permission rows, the 10,000-byte note cap, and the
     * PAGE_SIZE * 32 env-entry cap — all live off their constants.
     */
    public function testHookRunBudgetsSurviveTheirConstants(): void
    {
        $hookClass = new \ReflectionClass(ScriptHook::class);
        $hooks = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');
        $trouble = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/TROUBLESHOOTING.md');

        $timeout = (float) $hookClass->getConstant('DEFAULT_TIMEOUT_SECONDS');
        self::assertSame(
            1,
            preg_match('/(\d+) seconds, because a hook legitimately/', self::docBlockOf(ScriptHook::class, 'DEFAULT_TIMEOUT_SECONDS'), $m),
            'the timeout justification no longer states its seconds figure',
        );
        self::assertSame((int) $timeout, (int) $m[1], 'prose timeout drifted from DEFAULT_TIMEOUT_SECONDS');
        self::assertSame(
            1,
            preg_match('/reap together\.\*\* (\d+) seconds by default/', $hooks, $m),
            'docs/HOOKS.md no longer states the hook-run bound',
        );
        self::assertSame((int) $timeout, (int) $m[1], 'docs/HOOKS.md timeout figure drifted from DEFAULT_TIMEOUT_SECONDS');
        self::assertSame(
            1,
            preg_match('/at (\d+) seconds by default\./', $trouble, $m),
            'docs/TROUBLESHOOTING.md no longer states the hook-run bound',
        );
        self::assertSame((int) $timeout, (int) $m[1], 'docs/TROUBLESHOOTING.md timeout figure drifted from DEFAULT_TIMEOUT_SECONDS');

        // cc1-b2b moved the hook's child onto ChildRun, which owns that select
        // loop and its slice, and ScriptHook's DRAIN_SLICE_SECONDS went with its
        // pump. StatusLineCommand keeps its own 200ms slice, and its doc-block
        // tells that history with the figure; pin the figure to the constant,
        // and pin that the hook still runs through ChildRun and claims no slice.
        self::assertFalse($hookClass->hasConstant('DRAIN_SLICE_SECONDS'), 'ScriptHook has a drain slice again, but StatusLineCommand\'s doc-block says ChildRun owns the hook\'s select loop');
        self::assertSame(
            1,
            preg_match('/ChildRun::(?:new|commandLine)\(/', self::sourceOf('Hooks/ScriptHook.php')),
            'ScriptHook no longer runs its child through ChildRun, so the drain-slice history in StatusLineCommand must be re-read',
        );
        $slice = (float) (new \ReflectionClassConstant(StatusLineCommand::class, 'DRAIN_SLICE_SECONDS'))->getValue();
        $sliceDoc = self::docBlockOf(StatusLineCommand::class, 'DRAIN_SLICE_SECONDS');
        self::assertSame(
            1,
            preg_match("/the (\\d+)ms slice ScriptHook's own pump used before the hook/", $sliceDoc, $m),
            'the StatusLine drain doc no longer states the slice it kept with its millisecond figure',
        );
        self::assertSame((int) round($slice * 1000), (int) $m[1], 'StatusLine prose milliseconds drifted from its DRAIN_SLICE_SECONDS');
        // runShellSubstitution waits through ChildRun, which owns its own slice; no
        // prose may claim it shares StatusLineCommand's.
        $specBody = self::bodyExcerpt(self::sourceOf('Commands/CommandSpec.php'), 'runShellSubstitution', 5000);
        self::assertSame(
            1,
            preg_match('/ChildRun::new\(/', $specBody),
            'runShellSubstitution no longer waits through ChildRun, so the drain-slice prose must be re-read',
        );
        self::assertStringNotContainsString(
            'CommandSpec::runShellSubstitution',
            $sliceDoc,
            'StatusLineCommand must not claim CommandSpec waits at its slice: ChildRun owns that wait',
        );

        $deny = (int) $hookClass->getConstant('MAX_DENY_REASON_BYTES');
        $ask = (int) $hookClass->getConstant('MAX_ASK_PROMPT_BYTES');
        $rewrite = (int) $hookClass->getConstant('MIN_REWRITE_BYTES');
        self::assertSame($deny, $ask, 'the deny and ask clips were the same figure in docs — one constant moved');
        self::assertSame($deny, $rewrite, 'the rewrite floor and the deny clip were the same figure — one moved');
        self::assertSame(
            $deny,
            (int) (new \ReflectionClass(CommandSpec::class))->getConstant('MAX_SUBSTITUTION_BYTES'),
            'the MIN_REWRITE prose cites CommandSpec::MAX_SUBSTITUTION_BYTES as "the figure it already uses" — one side moved',
        );
        self::assertSame(
            1,
            preg_match('/(\d+) KiB, the figure/', self::docBlockOf(ScriptHook::class, 'MIN_REWRITE_BYTES'), $m),
            'the rewrite-floor sentence no longer states its KiB figure',
        );
        self::assertSame(intdiv($deny, 1024), (int) $m[1], 'prose KiB drifted from the 16384 quartet');
        self::assertSame(
            3,
            preg_match_all('/clipped at (\d+) KiB/', $hooks, $m),
            'docs/HOOKS.md no longer states the 16 KiB clip on all three of its rows — re-pin with the prose',
        );
        foreach ($m[1] as $stated) {
            self::assertSame(intdiv($deny, 1024), (int) $stated, 'a prose "clipped at N KiB" figure drifted from the 16384 quartet');
        }
        $noteCap = (int) (new \ReflectionClass(HookResult::class))->getConstant('MAX_ADDITIONAL_CONTEXT_BYTES');
        preg_match_all('/\| ([\d,]+) bytes \|/', $hooks, $tableBytes);
        self::assertCount(
            3,
            $tableBytes[1],
            'the clipping-table byte column no longer has its three cells (note, ask, deny) — re-pin with the prose',
        );
        self::assertSame(
            [$noteCap, $deny, $deny],
            array_map(static fn (string $v): int => (int) str_replace(',', '', $v), $tableBytes[1]),
            'a "| N bytes |" cell in docs/HOOKS.md drifted from the constant it clips against',
        );
        self::assertSame(
            1,
            preg_match('/\*\*note\*\*, capped at ([\d,]+) bytes/', $hooks, $m),
            'the exit-code table no longer states the allow-note cap',
        );
        self::assertSame($noteCap, (int) str_replace(',', '', $m[1]), 'prose note cap drifted from MAX_ADDITIONAL_CONTEXT_BYTES');
        self::assertSame(
            1,
            preg_match('/\*\*([\d,]+) bytes\*\*, counted as bytes/', $hooks, $m),
            'the note-cap rationale sentence moved',
        );
        self::assertSame($noteCap, (int) str_replace(',', '', $m[1]), 'the rationale bold figure drifted from MAX_ADDITIONAL_CONTEXT_BYTES');

        $askDoc = self::docBlockOf(ScriptHook::class, 'MAX_ASK_PROMPT_BYTES');
        self::assertSame(
            1,
            preg_match('/A ([\d,]+)-byte question reaches\s+\*\s+`settleAsk\(\)` as ([\d,]+) bytes — ([\d,]+) plus a marker that names both/s', $askDoc, $m),
            'the 16,465 example sentence no longer spells question, total, and clip together',
        );
        self::assertSame($ask, (int) str_replace(',', '', $m[3]), 'the example\'s clip figure drifted from MAX_ASK_PROMPT_BYTES');
        $clipBody = self::bodyExcerpt(self::sourceOf('Hooks/ScriptHook.php'), 'clip');
        self::assertSame(
            1,
            preg_match("/sprintf\(\s*'([^']+)'/s", $clipBody, $f),
            'clip() no longer builds a single-quoted sprintf marker — the marker-length arithmetic behind the example lost its referent',
        );
        $questionLen = (int) str_replace(',', '', $m[1]);
        self::assertSame(
            $ask + strlen(sprintf($f[1], $ask, $questionLen)),
            (int) str_replace(',', '', $m[2]),
            'the stated clipped total is no longer the cap plus the marker the code actually formats',
        );
        self::assertSame(
            1,
            preg_match('/keeps\s+\*\s+`PROMPT_MAX_ROWS` = (\d+) wrapped rows/s', $askDoc, $m),
            'the modal-bound cite no longer names the permission-text constant with its digit',
        );
        self::assertSame(
            \SugarCraft\Code\Tui\PermissionModal\PermissionText::PROMPT_MAX_ROWS,
            (int) $m[1],
            'prose wrapped-rows figure drifted from PermissionText::PROMPT_MAX_ROWS',
        );

        $envMax = (int) $hookClass->getConstant('MAX_ENV_ENTRY_BYTES');
        self::assertSame(
            1,
            preg_match('/is `PAGE_SIZE \* 32` = ([\d,]+), and/', self::docBlockOf(ScriptHook::class, 'MAX_ENV_ENTRY_BYTES'), $m),
            'the kernel-limit derivation no longer spells PAGE_SIZE * 32 with its byte figure',
        );
        self::assertSame($envMax, (int) str_replace(',', '', $m[1]), 'prose env-entry figure drifted from MAX_ENV_ENTRY_BYTES');
        self::assertSame($envMax, 4096 * 32, 'MAX_ENV_ENTRY_BYTES is documented as 4 KiB pages times 32 — the page premise or the constant moved');
        self::assertSame(
            1,
            preg_match('/usual 4 KiB pages that is \*\*([\d,]+) bytes\*\*/', $hooks, $m),
            'docs/HOOKS.md no longer states the E2BIG ceiling',
        );
        self::assertSame($envMax, (int) str_replace(',', '', $m[1]), 'docs/HOOKS.md env-entry figure drifted from MAX_ENV_ENTRY_BYTES');
    }

    /**
     * E686 tranche-3 (K): SglangProvider's contextWindow() docblock quotes the
     * CompactorConfig tiers and derives twelve token figures from them and the
     * three context windows — every "~N" here re-evaluates as
     * intdiv(pct x window, 100) off the constants, including the historical
     * correction triple (the sentence exists precisely to prove derived figures
     * move when their input does).
     */
    public function testSglangContextTierFiguresSurviveTheirConstants(): void
    {
        $sglang = new \ReflectionClass(SglangProvider::class);
        $windows = [
            (int) $sglang->getConstant('DEEPSEEK_V4_CONTEXT_WINDOW'),
            (int) $sglang->getConstant('QWEN3_NEXT_CONTEXT_WINDOW'),
            (int) $sglang->getConstant('LEGACY_DEFAULT_CONTEXT_WINDOW'),
        ];
        $tiers = [
            self::promotedParamDefault(CompactorConfig::class, 'reminderThreshold'),
            self::promotedParamDefault(CompactorConfig::class, 'backgroundCompactionThreshold'),
            self::promotedParamDefault(CompactorConfig::class, 'foregroundBlockingThreshold'),
        ];
        $doc = self::methodDocOf(SglangProvider::class, 'contextWindow');

        self::assertSame(
            1,
            preg_match('/the (\d+)% reminder, (\d+)% automatic compaction,\s+\*\s+(\d+)% blocking refusal and the idle-compaction prompt/s', $doc, $m),
            'the four-tier sentence no longer spells all three percentages with the idle prompt',
        );
        self::assertSame($tiers, [(int) $m[1], (int) $m[2], (int) $m[3]], 'prose tier percentages drifted from the CompactorConfig defaults');

        self::assertSame(
            1,
            preg_match('/arm those fire at ~([\d,]+) \/ ~([\d,]+) \/ ~([\d,]+) estimated tokens; on\s+\*\s+the Qwen3\.8 arm at ~([\d,]+) \/ ~([\d,]+) \/ ~([\d,]+); on the legacy arm\s+\*\s+at ~([\d,]+) \/ ~([\d,]+) \/ ~([\d,]+), unchanged/s', $doc, $m),
            'the three-arm token table no longer reads as one sentence — re-pin it with the prose',
        );
        $stated = [];
        for ($i = 1; $i <= 9; ++$i) {
            $stated[] = (int) str_replace(',', '', $m[$i]);
        }
        $derived = [];
        foreach ($windows as $window) {
            foreach ($tiers as $pct) {
                $derived[] = intdiv($pct * $window, 100);
            }
        }
        self::assertSame(
            $derived,
            $stated,
            'a window or tier constant moved and one of the nine "~tokens" figures did not follow — the docblock\'s own words make recomputing them the duty',
        );

        self::assertSame(
            1,
            preg_match('/are (\d+)\/(\d+)\/(\d+)% of ([\d,]+), of ([\d,]+) and\s+\*\s+of ([\d,]+) respectively and of nothing else/s', $doc, $m),
            'the "of nothing else" sentence no longer ties the percentages to all three windows',
        );
        self::assertSame($tiers, [(int) $m[1], (int) $m[2], (int) $m[3]], 'the second percentages cite drifted from CompactorConfig');
        self::assertSame(
            $windows,
            array_map(static fn (string $v): int => (int) str_replace(',', '', $v), [$m[4], $m[5], $m[6]]),
            'the three windows named in prose drifted from the provider constants',
        );

        self::assertSame(
            1,
            preg_match('/written as\s+\*\s+~([\d,]+) \/ ~([\d,]+) \/ ~([\d,]+) - the same percentages of the superseded\s+\*\s+([\d,]+)/s', $doc, $m),
            'the correction sentence moved — it is the cautionary tale this pin exists for',
        );
        $superseded = (int) str_replace(',', '', $m[4]);
        foreach ($tiers as $index => $pct) {
            self::assertSame(
                intdiv($pct * $superseded, 100),
                (int) str_replace(',', '', $m[1 + $index]),
                'the historical triple is no longer the stated percentages of the stated superseded window — arithmetic rot in a correction is how these sentences die',
            );
        }

        $qwenDoc = self::docBlockOf(SglangProvider::class, 'QWEN3_NEXT_CONTEXT_WINDOW');
        self::assertSame(
            1,
            preg_match('/min\(1_000_000, ([\d_]+) − ([\d_]+)\)` = \*\*([\d_]+)\*\*/s', $qwenDoc, $m),
            'the Qwen window derivation no longer reads as the pinned min/minus sentence',
        );
        $inputLen = (int) $sglang->getConstant('QWEN3_NEXT_MAX_REQUEST_INPUT_LEN');
        self::assertSame($inputLen, (int) str_replace('_', '', $m[1]), 'prose input-length drifted from QWEN3_NEXT_MAX_REQUEST_INPUT_LEN');
        self::assertSame($windows[1], (int) str_replace('_', '', $m[3]), 'the bold result drifted from QWEN3_NEXT_CONTEXT_WINDOW');
        self::assertSame($windows[1], min(1_000_000, $inputLen - (int) str_replace('_', '', $m[2])), 'the derivation sentence no longer evaluates to the window it names');
    }

    /**
     * E686 tranche-3 (L): RuleLoader's aggregate-arithmetic header states the
     * walk as (directories x MAX_FILES) with a live-call-site count, the +1
     * root file, and the splice ceiling it hands to Runtime. The pre-FU5
     * derived absolutes ("12,724,235 raw") stay held as history-of-the-bug.
     */
    public function testRuleLoaderAggregateArithmeticSurvivesItsConstants(): void
    {
        $loader = self::sourceOf('Context/RuleLoader.php');
        $loaderClass = new \ReflectionClass(RuleLoader::class);

        self::assertSame(
            9,
            substr_count($loader, '$this->loadFromDirectory('),
            'RuleLoader no longer walks exactly nine directories (five native including the two styles walks, four INT-2 imports) — flip the header sentence\'s first factor and this probe in-step',
        );
        self::assertSame(
            1,
            preg_match('/\(directories walked x MAX_FILES\) = (\d+) x (\d+)\s+\*\s+= (\d+) reads/s', $loader, $m),
            'the aggregate-arithmetic sentence no longer spells directories, cap and product in one breath',
        );
        self::assertSame(9, (int) $m[1], 'prose directory count drifted from the live call-site count');
        self::assertSame((int) $loaderClass->getConstant('MAX_FILES'), (int) $m[2], 'prose per-directory cap drifted from MAX_FILES');
        self::assertSame((int) $m[1] * (int) $m[2], (int) $m[3], 'the stated product is no longer directories x cap');
        self::assertSame(
            1,
            preg_match('/all ([\d,]+) files this sum can name/s', $loader, $m2),
            'the +1 root sentence moved',
        );
        self::assertSame((int) $m[3] + 1, (int) str_replace(',', '', $m2[1]), 'the walk total plus the root RULES.md no longer equals the stated sum');
        self::assertSame(
            1,
            preg_match('/prices the standing loops at ([\d,]+)\s+\*\s+framed post-escape bytes/s', $loader, $m3),
            'the splice-ceiling sentence no longer names Runtime\'s figure',
        );
        self::assertSame(
            (int) (new \ReflectionClass(Runtime::class))->getConstant('MAX_STANDING_RULE_BYTES'),
            (int) str_replace(',', '', $m3[1]),
            'prose splice ceiling drifted from Runtime::MAX_STANDING_RULE_BYTES',
        );
    }

    /**
     * E686 tranche-3 (M): the operator-facing sizing notes — the /memory
     * troubleshooting bounds, the MEMORY.md truncation demo's cap, the
     * status-line byte cap in prose and settings docs, and the agent pool's
     * default width (whose Claude Code clause stays labeled external).
     */
    public function testOperatorVisibleSizingDefaultsSurviveTheirSymbols(): void
    {
        $memory = new \ReflectionClass(MemoryBlock::class);
        $trouble = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/TROUBLESHOOTING.md');
        self::assertSame(
            1,
            preg_match('/Two more bounds: (\d+) entries, newest first, and ([\d,]+) bytes of rendered note/s', $trouble, $m),
            'the /memory bounds sentence no longer spells entries and bytes together',
        );
        self::assertSame((int) $memory->getConstant('MAX_ENTRIES'), (int) $m[1], 'prose entry bound drifted from MemoryBlock::MAX_ENTRIES');
        self::assertSame((int) $memory->getConstant('MAX_BYTES'), (int) str_replace(',', '', $m[2]), 'prose byte bound drifted from MemoryBlock::MAX_BYTES');

        $memoryDoc = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MEMORY.md');
        self::assertSame(
            1,
            preg_match('/comes back at \*\*exactly ([\d,]+) bytes\*\*/', $memoryDoc, $m),
            'the truncation demo no longer states its byte figure — the MEASURED label stays, the cap it names is pinned here',
        );
        self::assertSame((int) $memory->getConstant('MAX_ENTRY_BYTES'), (int) str_replace(',', '', $m[1]), 'prose per-note cap drifted from MemoryBlock::MAX_ENTRY_BYTES');

        $statusCap = (int) (new \ReflectionClass(StatusLineCommand::class))->getConstant('MAX_OUTPUT_BYTES');
        $settings = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SETTINGS.md');
        self::assertSame(
            1,
            preg_match('/MAX_OUTPUT_BYTES` \((\d+) KiB\)/', $settings, $m),
            'docs/SETTINGS.md no longer states the status-line cap in KiB beside the symbol',
        );
        self::assertSame(intdiv($statusCap, 1024), (int) $m[1], 'docs/SETTINGS.md KiB figure drifted from MAX_OUTPUT_BYTES');
        self::assertSame(
            1,
            preg_match('/(\d+) KiB, which is/s', self::docBlockOf(StatusLineCommand::class, 'MAX_OUTPUT_BYTES'), $m),
            'the status-line justification sentence moved',
        );
        self::assertSame(intdiv($statusCap, 1024), (int) $m[1], 'prose KiB drifted from MAX_OUTPUT_BYTES');

        $maxConcurrent = new \ReflectionProperty(AgentPoolConfig::class, 'maxConcurrent');
        $poolDoc = (string) $maxConcurrent->getDocComment();
        self::assertSame(
            1,
            preg_match('/null for NO cap/', $poolDoc),
            'the pool-width docblock no longer names null as the no-cap value the signature agrees to',
        );
        // The live default is null, which promotedParamDefault() cannot carry
        // (it casts to int, folding null to 0), so read the raw value here.
        self::assertNull(self::rawPromotedDefault(AgentPoolConfig::class, 'maxConcurrent'), 'the promoted default is no longer the uncapped null the docblock describes');
        self::assertStringContainsString(
            'Claude Code',
            $poolDoc,
            'the external-provenance label must stay labeled — an external premise may not be silently internalized into a pinned in-repo fact (E686)',
        );
        // The 5 survives only as the figure this shipped AT, never as a default.
        self::assertSame(
            1,
            preg_match('/shipped at (\d+) \(Claude Code\'s default\)/', $poolDoc, $m),
            'the retired width must stay stated as history beside its external source',
        );
        self::assertNull(self::rawPromotedDefault(AgentPoolConfig::class, 'maxConcurrent'), 'the historical figure must not double as the live default');
    }

    /**
     * E686 tranche-3 (N), RE-POINTED BY AUDIT MCP-3: the Claude-Code MCP
     * client's read wait, and the write-idle cite that names a constant with
     * its decimal.
     *
     * WHAT THIS PINNED: a retry sentence over two literal loops — "(100
     * attempts, 10 ms apart)", "~1.0s of waiting" — derived from a
     * `while ($attempts < 100)` / `usleep(10000)` pair in exchange(). That pair
     * WAS the defect: a total budget of about one second on every exchange,
     * so any tool working longer failed with its answer still on the way.
     * WHAT IS PINNED NOW: that no counted poll comes back. exchange() waits on
     * readFrame() with a DEADLINE ARGUMENT; callTool() passes none (a tool
     * call is real work and has no total budget), listTools() passes the
     * handshake budget, and that budget DERIVES from the stdio sibling's start
     * ceiling rather than restating a number. callTool() and listTools() must
     * both still reach exchange(), which is what keeps the lock and the strict
     * id match on every leg.
     */
    public function testMcpWritePumpRetryProseSurvivesItsLiterals(): void
    {
        $mcp = self::sourceOf('ClaudeCodeMcpClient.php');

        foreach (['callTool', 'listTools'] as $driver) {
            self::assertStringContainsString('return $this->exchange(', self::bodyExcerpt($mcp, $driver), "{$driver}() no longer drives the shared exchange");
        }
        self::assertStringContainsString(
            '$this->exchange($request, null,',
            self::bodyExcerpt($mcp, 'callTool'),
            'callTool() gave its read a deadline again — a tool call has no total budget (audit MCP-3)',
        );

        $exchange = self::bodyExcerpt($mcp, 'exchange');
        $exchange = substr($exchange, 0, (int) (strpos($exchange, "\n    private function ", 1) ?: strlen($exchange)));
        self::assertStringContainsString('$this->readFrame($deadline)', $exchange, 'exchange() no longer waits through readFrame() with its deadline');
        self::assertSame(0, preg_match('/\$attempts|usleep\(/', $exchange), 'exchange() grew a counted poll again — the ~1s total budget audit MCP-3 removed');

        $reflected = new \ReflectionClass(ClaudeCodeMcpClient::class);
        self::assertSame(
            StdioMcpServer::DEFAULT_START_TIMEOUT_SECONDS,
            $reflected->getConstant('HANDSHAKE_TIMEOUT_SECONDS'),
            'the handshake budget drifted from the stdio start ceiling it is documented to share',
        );
        self::assertStringContainsString(
            'HANDSHAKE_TIMEOUT_SECONDS = \\SugarCraft\\Code\\MCP\\StdioMcpServer::DEFAULT_START_TIMEOUT_SECONDS;',
            $mcp,
            'the handshake budget is restated as a literal instead of derived',
        );

        self::assertSame(
            1,
            preg_match('/\{\@see WRITE_IDLE_SECONDS\} = ([\d.]+);/', $mcp, $m),
            'the write-idle cite no longer names the constant with its decimal — update both sides',
        );
        self::assertSame(
            (float) $reflected->getConstant('WRITE_IDLE_SECONDS'),
            (float) $m[1],
            'the cited decimal drifted from WRITE_IDLE_SECONDS',
        );
    }

    /**
     * E686 tranche-4 (O): HOOKS.md's roster sentence — "**eight** `CRUSH_*`
     * keys — six, on the one run where the temp directory will not take a
     * file" — re-derives live off the arrays that build the child environment
     * (`$fixed` in `executeStaged()`, the payloads handed to `stagePayloads()`,
     * and the `_FILE` pointer each payload gains), because a hand-typed env
     * roster is exactly the disease E583 names for symbol citations. The grid
     * fence that names the keys must equal the same set, and the paragraph's
     * closer "Those eight are what the hook sets" must still be counting it.
     */
    public function testHookEnvRosterProseSurvivesTheLiveEnvArrays(): void
    {
        $roster = self::hookEnvRoster();
        $hooks = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');
        $words = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10];

        self::assertSame(
            1,
            preg_match('/\*\*(\w+)\*\* `CRUSH_\*` keys — (\w+), on the one run where the temp directory/', $hooks, $m),
            'the roster sentence no longer spells both word-counts with its degraded-run premise — rewrite the pin with the prose, do not delete it',
        );
        $full = count($roster['all']);
        $degraded = count($roster['fixed']) + count($roster['payloads']);
        self::assertSame($full, $words[$m[1]] ?? -1, 'the spelled total no longer counts the live $fixed + payload + _FILE arrays — flip both together (census-trio lesson)');
        self::assertSame($degraded, $words[$m[2]] ?? -1, 'the spelled degraded count no longer equals the live arrays minus their _FILE pointers');
        self::assertSame(count($roster['pointers']), $full - $degraded, 'the degraded case must be exactly the _FILE pointers dropping out');

        self::assertSame(
            1,
            preg_match_all('/```\n(CRUSH_[^\n]*(?:\nCRUSH_[^\n]*)+)\n```/', $hooks, $grid),
            'exactly one fence may open with the CRUSH_* key grid — a second grid is drift, its absence is deletion',
        );
        preg_match_all('/CRUSH_[A-Z_]+/', $grid[1][0], $listed);
        self::assertSame($full, count($listed[0]), 'the grid fence no longer lists one entry per live roster key');
        self::assertEqualsCanonicalizing($roster['all'], $listed[0], 'the grid fence and the live environment arrays name different keys');

        self::assertSame(
            1,
            preg_match('/Those (\w+) are what the hook \*sets\*/', $hooks, $m),
            'the paragraph closer moved — it is the sentence that retires the grid in prose',
        );
        self::assertSame($full, $words[$m[1]] ?? -1, 'the spelled closer no longer counts the live roster');
    }

    /**
     * E686 tranche-4 (P), re-cut for audit F-E1: the `env | sort` table is
     * roster arithmetic, not a remembered measurement — each run's line count
     * is its `CRUSH_*` count plus the forced fail-fast block plus the
     * inherited survivors plus `PWD`; the empty-`toolOutput` run hides exactly
     * the payload variable the listing marks `← only in the second run`; and
     * the pointer-before-empty-skip order inside `stagePayloads()` is what
     * makes the output pointer "appear in both runs". The forced lines must be
     * {@see ProcessContainment::NONINTERACTIVE_ENV} verbatim, and no listed
     * name may be one {@see ProcessContainment::scrubbedEnv()} removes.
     *
     * This arm used to pin an 8/9-line table of `CRUSH_*` + `PWD` alone — the
     * "replaces the environment" build. The hook had inherited the whole
     * launch environment for a long time when F-E1 counted 129 lines; the
     * LIVE re-measurement now lives in
     * {@see \SugarCraft\Code\Tests\Hooks\HookEnvironmentDocumentationDriftTest}.
     */
    public function testHookSeenEnvTableSurvivesTheRosterArithmetic(): void
    {
        $roster = self::hookEnvRoster();
        $hooks = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');
        $words = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10];
        $row = "/\\| %s \\| \\*\\*(\\d+)\\*\\* \\| (\\d+) × `CRUSH_\\*` \\+ (\\d+) forced \\+ (\\d+) inherited \\+ `PWD` \\|/";

        self::assertSame(
            1,
            preg_match(sprintf($row, "`\'\'` \\(empty\\)"), $hooks, $empty),
            'the empty-toolOutput table row no longer states lines, CRUSH, forced and inherited counts together',
        );
        self::assertSame(
            1,
            preg_match(sprintf($row, "`\'RESULT-TEXT\'`"), $hooks, $full),
            'the full-payload table row no longer states lines, CRUSH, forced and inherited counts together',
        );
        self::assertSame(
            1,
            preg_match('/```\n((?:[A-Z_]+=[^\n]*\n)+)```/', $hooks, $run, 0, (int) strpos($hooks, '| `\'RESULT-TEXT\'` |')),
            'the sorted env listing no longer follows the table — re-pin with the table',
        );
        preg_match_all('/^([A-Z_]+)=(.*)$/m', $run[1], $lines, PREG_SET_ORDER);
        $names = array_column($lines, 1);
        $sorted = $names;
        sort($sorted, SORT_STRING);
        self::assertSame($sorted, $names, 'the listing is labelled `env | sort` and must be in sort order');

        $crush = array_values(array_filter($names, static fn (string $n): bool => str_starts_with($n, 'CRUSH_')));
        self::assertEqualsCanonicalizing($roster['all'], $crush, 'the listing and the live environment arrays diverged');

        $forced = [];
        foreach ($lines as [, $name, $value]) {
            if (array_key_exists($name, ProcessContainment::NONINTERACTIVE_ENV)) {
                $forced[$name] = $value;
            }
        }
        ksort($forced);
        $expectedForced = ProcessContainment::NONINTERACTIVE_ENV;
        ksort($expectedForced);
        self::assertSame($expectedForced, $forced, 'the forced lines are no longer NONINTERACTIVE_ENV verbatim');

        self::assertContains('PWD', $names, 'the listing lost the PWD line sh exports');
        $inherited = array_values(array_diff($names, $crush, array_keys($forced), ['PWD']));
        foreach ($names as $name) {
            self::assertFalse(
                ProcessContainment::isSecretEnvName($name) || in_array($name, ProcessContainment::STRIPPED_ENV_NAMES, true),
                "the listing shows {$name}, a variable scrubbedEnv() removes",
            );
        }

        self::assertSame(
            1,
            preg_match('/^(CRUSH_[A-Z_]+)=.*← only in the second run/m', $run[1], $hidden),
            'the listing marks exactly one variable as second-run-only — that single hiding is what the empty row subtracts',
        );
        self::assertContains($hidden[1], $roster['payloads'], 'the hidden variable is not a payload — stagePayloads() passes it empty, not absent');

        $total = count($roster['all']);
        foreach ([$empty, $full] as $r) {
            self::assertSame(count(ProcessContainment::NONINTERACTIVE_ENV), (int) $r[3], 'a row\'s forced count drifted from NONINTERACTIVE_ENV');
            self::assertSame(count($inherited), (int) $r[4], 'a row\'s inherited count drifted from the listing');
            self::assertSame((int) $r[2] + (int) $r[3] + (int) $r[4] + 1, (int) $r[1], 'a row\'s line count is no longer CRUSH + forced + inherited + PWD');
        }
        self::assertSame($total - 1, (int) $empty[2], 'the empty-run CRUSH-count drifted from the roster less the hidden payload');
        self::assertSame($total, (int) $full[2], 'the full-run CRUSH-count drifted from the live roster');
        self::assertSame(count($names), (int) $full[1], 'the full-run line count drifted from the listing');

        self::assertSame(1, preg_match('/appears in \*\*both\*\* runs/', $hooks), 'the both-runs pointer claim moved — it is why the empty row keeps its pointer line');
        $stager = self::bodyExcerpt(self::sourceOf('Hooks/ScriptHook.php'), 'stagePayloads', 2000);
        $pointerWrite = strpos($stager, "\$env[\$pathVariable] = \$path;");
        $emptySkip = strpos($stager, "if (\$value === '') {");
        self::assertNotFalse($pointerWrite, 'stagePayloads() no longer commits the _FILE pointer the way the docs name it — the both-runs claim lost its referent');
        self::assertNotFalse($emptySkip, 'stagePayloads() no longer keeps the empty-payload file the way the docs cite it — the both-runs claim lost its referent');
        self::assertLessThan($emptySkip, $pointerWrite, 'the pointer is no longer committed before the empty-value skip — an empty payload would lose its _FILE and the table row is false');

        self::assertStringNotContainsString('coincidentally shows six lines', $hooks, 'the pre-pointer stale parenthetical is back');
        self::assertStringNotContainsString('it **replaces** the environment', $hooks, 'the replaced-environment claim F-E1 disproved is back');
        self::assertSame(
            1,
            preg_match('/prints (\w+) fewer `CRUSH_\*` line than it\s+has keys/', $hooks, $m),
            'the corrected parenthetical moved — this pin and the sentence retire together',
        );
        self::assertSame($total - (int) $empty[2], $words[$m[1]] ?? -1, 'the spelled hide-count no longer equals the CRUSH-count gap the table states');
    }

    /**
     * E686 tranche-4 (Q): the boundary pair tranche-3 HELD as measured is in
     * fact derivable — the doc-block over MAX_ENV_ENTRY_BYTES spells the
     * kernel's own formula (`NAME=VALUE\0` costs two bytes on top of the name
     * and the value) — so 131,054 and 131,053 recompute from the live key
     * names, and the claim that `CRUSH_TOOL_OUTPUT` sits "one byte lower"
     * "because its name is one byte longer" checks as a strlen difference over
     * those same names. The "~128 KB" rounding stays held: it paraphrases a
     * figure that is now pinned exactly.
     */
    public function testPayloadBoundaryPairDerivesFromTheLiveKeyNames(): void
    {
        $hook = self::sourceOf('Hooks/ScriptHook.php');
        $hooks = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');
        $roster = self::hookEnvRoster();
        $words = ['one' => 1, 'two' => 2, 'three' => 3];

        self::assertSame(
            1,
            preg_match_all("/strlen\\('(CRUSH_[A-Z_]+)'\\) \\+ (\\d+) \\+ value \\+ (\\d+) <= (\\d+)/", $hook, $f),
            'exactly one doc-block may state the env-entry formula — a second spelling is drift',
        );
        $overhead = (int) $f[2][0] + (int) $f[3][0];
        $cap = (int) $f[4][0];
        self::assertSame($cap, (int) (new \ReflectionClass(ScriptHook::class))->getConstant('MAX_ENV_ENTRY_BYTES'), 'the formula and the constant it bounds no longer agree');
        self::assertContains($f[1][0], $roster['payloads'], 'the formula cites a key that is no longer a staged payload');

        self::assertSame(
            1,
            preg_match('/([\d,]+) bytes\s+of value allowed, ([\d,]+) denied/', $hooks, $in),
            'the measured payload boundary pair no longer reads as one sentence — re-pin with the prose',
        );
        $allowed = $cap - strlen($f[1][0]) - $overhead;
        self::assertSame($allowed, (int) str_replace(',', '', $in[1]), 'the allowed figure no longer equals cap minus name minus overhead for the cited key');
        self::assertSame((int) str_replace(',', '', $in[1]) + 1, (int) str_replace(',', '', $in[2]), 'the denied boundary is no longer one past the allowed figure');

        $other = null;
        foreach ($roster['payloads'] as $name) {
            if ($name !== $f[1][0]) {
                $other = $name;
            }
        }
        self::assertNotNull($other, 'the payload roster needs a second entry before a one-byte-lower sentence can mean anything');
        self::assertSame(
            1,
            preg_match('/behaves the same way (\w+) byte lower,\s+at ([\d,]+)\/([\d,]+)/', $hooks, $out),
            'the second payload boundary sentence no longer ties its word-gap to its pair — re-pin with the prose',
        );
        self::assertSame(strlen($other) - strlen($f[1][0]), $words[$out[1]] ?? -1, 'the spelled byte-gap no longer matches the live key names — flip prose and arrays together');
        $lower = $cap - strlen($other) - $overhead;
        self::assertSame($lower, (int) str_replace(',', '', $out[2]), 'the lower pair no longer derives from the second payload name');
        self::assertSame((int) str_replace(',', '', $out[2]) + 1, (int) str_replace(',', '', $out[3]), 'the lower denied boundary is no longer one past its allowed figure');
        self::assertSame((int) str_replace(',', '', $out[3]), $allowed, 'one byte lower must put the denied figure exactly on the first pair\'s allowed figure — the two sentences drifted apart');
    }

    /**
     * E686 tranche-4 (R): the retry marker is a wire contract in three places
     * — `OVERSIZE_ENV_MARKER` in src, the fenced example, and the `case` arm
     * of the guard snippet — and they must spell one literal. The example's
     * shape re-evaluates through the sprintf `stagePayloads()` itself formats
     * (extracted from the live body, never retyped), its "read $" target must
     * be a live pointer key, and the snippet may only name keys the live
     * arrays set. The example's size digit stays held: it is that call's
     * payload length, not a constant. "Not a prefix" and "an absent `CRUSH_*`
     * already means empty" are the contract's semantics and stay pinned.
     */
    public function testOversizeMarkerContractSurvivesItsConstant(): void
    {
        $marker = (string) (new \ReflectionClass(ScriptHook::class))->getConstant('OVERSIZE_ENV_MARKER');
        $roster = self::hookEnvRoster();
        $hooks = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');

        self::assertSame(
            2,
            substr_count($hooks, $marker),
            'the marker must be spelled identically in exactly its two places (example + guard snippet) — a third spelling is drift, a fourth is a fork',
        );

        $stager = self::bodyExcerpt(self::sourceOf('Hooks/ScriptHook.php'), 'stagePayloads', 2600);
        self::assertSame(
            1,
            preg_match("/sprintf\\(\\s*'([^']*bytes; read [^']*)',/s", $stager, $fmt),
            'stagePayloads() no longer builds the marker with a "bytes; read $..." sprintf — the docs example lost its generator',
        );
        self::assertSame(
            1,
            preg_match('/' . preg_quote($marker, '/') . ' (\d+) bytes; read \$(CRUSH_[A-Z_]+)/', $hooks, $m),
            'the fenced marker example moved — the retry contract the page teaches needs it',
        );
        self::assertSame(
            sprintf($fmt[1], $marker, (int) $m[1], $m[2]),
            $m[0],
            'the docs example is no longer what the live sprintf produces — one side moved',
        );
        self::assertContains($m[2], $roster['pointers'], 'the marker tells the hook to read a variable that is not in the live _FILE roster');

        self::assertSame(
            1,
            preg_match('/if \[ -n "\$\{(CRUSH_[A-Z_]+):-\}" \] && \[ -r "\$\1" \]; then\n\s+input="\$\(cat "\$\1"\)"\nelse\n\s+input="\$(CRUSH_[A-Z_]+)"/', $hooks, $snip),
            'the guard snippet no longer reads as probe-file-else-variable — the fallback contract this page exists to teach moved',
        );
        self::assertContains($snip[1], $roster['pointers'], 'the guard snippet probes a variable that is not a live _FILE pointer');
        self::assertContains($snip[2], $roster['payloads'], 'the guard snippet falls back to a variable the live payload roster no longer sets');
        self::assertSame(
            1,
            preg_match("/''\\|'" . preg_quote($marker, '/') . "'\\*\\)/", $hooks),
            'the guard snippet no longer fails closed on the marker — the contract is the marker, not an empty string',
        );
        self::assertStringContainsString('Not a prefix of the JSON', $hooks, 'the marker-rationale prose moved (E686: corrections are pinned in both directions)');
        self::assertStringContainsString('an absent `CRUSH_*` already means "empty" here', $hooks, 'the absent-means-empty premise moved — the whole guard teaches on it');
    }

    /**
     * E686 tranche-4 (S): cross-page roster integrity. TROUBLESHOOTING.md
     * spelled the hook environment six `CRUSH_*` variables — the pre-pointer
     * count — contradicting HOOKS.md's eight off the same arrays; it now
     * spells the live total and this arm keeps the two pages counting ONE
     * roster with ONE number. The launch configuration stays outside the hook
     * environment: the page names the parallel-calls disable variable by the
     * very string EngineBackend reads, no quoted `CANDY_CODE_*` key appears
     * in the environment assembly. The "nothing from your shell survives"
     * sentence this arm used to keep standing was false — audit F-E1 measured
     * the hook inheriting the whole launch environment — so it is now pinned
     * ABSENT, and the inherit list that replaced it is pinned present.
     */
    public function testCrossPageRosterAndLaunchVarBoundarySurviveTheRoster(): void
    {
        $roster = self::hookEnvRoster();
        $hooks = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');
        $trouble = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/TROUBLESHOOTING.md');
        $words = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10];

        self::assertSame(
            1,
            preg_match('/sets (\w+) `CRUSH_\*` variables over\s+your launch environment/', $trouble, $m),
            'the TROUBLESHOOTING roster sentence moved — re-pin with the prose, do not delete it',
        );
        self::assertSame(count($roster['all']), $words[$m[1]] ?? -1, 'TROUBLESHOOTING.md and HOOKS.md must spell one roster with one number — the spelled count drifted from the live arrays');
        self::assertStringNotContainsString('with six `CRUSH_*`', $trouble, 'the stale pre-pointer count is back — it contradicts the live $fixed + payload + _FILE arrays (E686 tranche-4 fixed it HERE)');

        self::assertSame(
            1,
            preg_match('/`(\w*DISABLE_PARALLEL\w*)=1`/', $hooks, $m),
            'HOOKS.md no longer names the parallel-calls disable variable in a code span',
        );
        self::assertSame(
            (string) (new \ReflectionClass(EngineBackend::class))->getConstant('PARALLEL_TOOL_CALLS_DISABLE_ENV'),
            $m[1],
            'the documented disable variable drifted from the name EngineBackend reads',
        );

        // Audit F-E1 reversed this sentence: the launch's `CANDY_CODE_*`
        // variables ARE inherited (scrubbedEnv() is a getenv() copy), and the
        // page said they were not. The code-side half below still holds —
        // ScriptHook never SETS one — so the pin now reads the inherit list.
        // (The page sentence names the pre-rename brand spellings on purpose:
        // a hook author's old exports are inherited through the same copy.)
        self::assertSame(
            1,
            preg_match('/the `CANDY_CODE_\*` variables that configured the launch — with\s+three changes/', $hooks),
            'the launch-vars-are-inherited sentence moved — hook authors program against it',
        );
        self::assertStringNotContainsString('Nothing from your shell survives', $hooks, 'the replaced-environment claim F-E1 disproved is back in HOOKS.md');
        self::assertStringNotContainsString('Nothing from your shell survives', $trouble, 'the replaced-environment claim F-E1 disproved is back in TROUBLESHOOTING.md');
        self::assertSame(
            0,
            preg_match_all("/['\"]SUGARCRUSH_[A-Z_]+['\"]/", self::bodyExcerpt(self::sourceOf('Hooks/ScriptHook.php'), 'executeStaged', 7000)), // @rename-keep
            'a quoted SUGARCRUSH_* key joined the hook environment assembly — the page promises launch configuration never reaches a hook',
        );
    }

    /**
     * E686 tranche-5 (T): the oversize-entry narrative in HOOKS.md. "~128 KB"
     * is the KiB rounding of the entry cap; "200,000 and 1,000,000 denied
     * identically" and the marker example's "200011 bytes" are size claims
     * whose contract is that they exceed the live allowed boundary — the same
     * ScriptHook formula arm Q re-derives the 131,054/131,055 pair from. The
     * digits stay free (they are example payloads, not constants); what is
     * pinned is the boundary relation, so the doc cannot quietly start
     * illustrating the marker with a size that would never have earned it
     * (dl's two carried HELDs, judged live here).
     */
    public function testOversizePayloadNarrativeStaysPastTheLiveEntryBoundary(): void
    {
        $hooks = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');
        $hook = self::sourceOf('Hooks/ScriptHook.php');

        self::assertSame(
            1,
            preg_match('/exceeded ~(\d+) KB could not run at all/', $hooks, $kb),
            'the ~128 KB framing sentence moved — it is why the payload now travels both ways',
        );
        self::assertSame(
            1,
            preg_match("/strlen\\('(CRUSH_[A-Z_]+)'\\) \\+ (\\d+) \\+ value \\+ (\\d+) <= (\\d+)/", $hook, $f),
            'the MAX_ENV_ENTRY_BYTES doc-block no longer spells the NAME=VALUE formula — arm Q and this arm lost their referent together',
        );
        $cap = (int) $f[4];
        self::assertSame($cap, (int) (new \ReflectionClass(ScriptHook::class))->getConstant('MAX_ENV_ENTRY_BYTES'), 'the formula and the constant it bounds no longer agree');
        self::assertSame(intdiv($cap, 1024), (int) $kb[1], 'the "~N KB" rounding is no longer the KiB rounding of MAX_ENV_ENTRY_BYTES — move the paraphrase with the cap');

        $allowed = $cap - strlen($f[1]) - ((int) $f[2] + (int) $f[3]);

        self::assertSame(
            1,
            preg_match('/([\d,]+) and ([\d,]+) denied identically/', $hooks, $denied),
            'the denied-identically sentence moved — it is the anecdote the file-backed route exists to close',
        );
        foreach ([1, 2] as $i) {
            self::assertGreaterThan(
                $allowed,
                (int) str_replace(',', '', $denied[$i]),
                'a payload cited as denied is no longer oversize — "denied identically" reads false on its face',
            );
        }

        $marker = (string) (new \ReflectionClass(ScriptHook::class))->getConstant('OVERSIZE_ENV_MARKER');
        self::assertSame(
            1,
            preg_match('/' . preg_quote($marker, '/') . ' (\d+) bytes; read \$(CRUSH_[A-Z_]+)_FILE/', $hooks, $example),
            'the fenced marker example moved — arm R pins its shape, this arm its size claim',
        );
        self::assertSame($f[1], $example[2], 'the marker example names a payload other than the formula key — the boundary computed here is not the one that example crossed');
        self::assertGreaterThan(
            $allowed,
            (int) $example[1],
            'the example is no longer oversize for its own key — the marker it displays could not have fired for a payload that small',
        );
    }

    /**
     * E686 tranche-5 (U): the EnvironmentBlock fixture paragraph declares its
     * own falsifiability — "NO TEST BUILDS THIS FIXTURE, so nothing downstream
     * can falsify the absolutes; only the delta below is checkable, and the
     * derivable part of it checks out" — so this arm checks exactly that
     * derivable part: the spelled 5 x (7+1+1500+1) = 7,545 formula and its
     * 4,528 omission, the headroom that must land the absolute on the live
     * derived 25,600 ceiling, the +93/+102 two-era caption law against the
     * live GIT_STATE_CAVEAT, the 74 B unexplained gap as stated, and the
     * ceil(4096 x 120 / 1779) = 277 hedge the prose itself computes. The
     * fixture absolutes stay free — this is arm K's self-consistency idiom on
     * a measured narrative (cb's held row, promoted).
     */
    public function testEnvironmentBlockFixtureArithmeticChecksItsOwnDerivablePart(): void
    {
        $doc = self::docBlockOf(EnvironmentBlock::class, 'SUMMARY_MAX_BYTES');
        $class = new \ReflectionClass(EnvironmentBlock::class);
        $ceiling = 2 * (int) $class->getConstant('DIFF_MAX_BYTES') + 2 * (int) $class->getConstant('SUMMARY_MAX_BYTES') + 1024;
        $caveat = strlen((string) $class->getConstant('GIT_STATE_CAVEAT'));

        self::assertSame(
            1,
            preg_match('/five ([\d,]+)-byte\s+\*\s+subjects are (\d+) \* \((\d+) \+ (\d+) \+ (\d+) \+ (\d+)\) = ([\d,]+) B, of which two whole lines\s+\*\s+minus the trailing newline are kept, giving the ([\d,]+) B omitted/s', $doc, $m),
            'the self-described derivable sentence no longer spells formula and omission together — rewrite the pin with the prose, do not delete it',
        );
        self::assertSame((int) $m[5], (int) str_replace(',', '', $m[1]), 'the spelled subject size and the formula\'s 1500 term are no longer the same premise');
        $perLine = (int) $m[3] + (int) $m[4] + (int) $m[5] + (int) $m[6];
        $total = (int) str_replace(',', '', $m[7]);
        self::assertSame((int) $m[2] * $perLine, $total, 'the stated total is no longer count x the formula sum');
        $omitted = (int) str_replace(',', '', $m[8]);
        self::assertSame($total - (2 * $perLine - 1), $omitted, 'the omitted figure is no longer total minus two whole lines without their trailing newline');

        self::assertSame(
            1,
            preg_match('/`log` \(([\d,]+) of ([\d,]+) B omitted\)/', $doc, $pair),
            'the first mention of the log omission moved — the prose cites the same pair twice and they must not fork',
        );
        self::assertSame([$omitted, $total], [(int) str_replace(',', '', $pair[1]), (int) str_replace(',', '', $pair[2])], 'the two statements of the omitted/total pair diverged');

        self::assertSame(
            1,
            preg_match('/the block came to \*\*([\d,]+) B\*\*, i\.e\. ([\d,]+) B\s+\*\s+of headroom under the derived ceiling/s', $doc, $head),
            'the absolute-plus-headroom sentence moved',
        );
        self::assertSame(
            $ceiling,
            (int) str_replace(',', '', $head[1]) + (int) str_replace(',', '', $head[2]),
            'absolute plus stated headroom is no longer the derived 24,576+1,024 ceiling the same doc-block pins',
        );

        self::assertSame(
            1,
            preg_match('/(\d+) porcelain lines at ~(\d+) B is a ([\d,]+) B body against\s+\*\s+SUMMARY_MAX_BYTES = (\d+), and clipping it would take about (\d+) such\s+\*\s+lines, more than twice this fixture.s (\d+)/s', $doc, $porcelain),
            'the Status-cannot-clip hedge no longer spells its lines, body, cap and needed count together',
        );
        self::assertSame((int) $class->getConstant('SUMMARY_MAX_BYTES'), (int) $porcelain[4], 'the prose cap drifted from SUMMARY_MAX_BYTES');
        self::assertSame((int) $porcelain[1], (int) $porcelain[6], 'the fixture size is stated as two different porcelain counts');
        self::assertSame((int) $porcelain[2], (int) round((int) str_replace(',', '', $porcelain[3]) / (int) $porcelain[1]), 'the "~15 B" per-line premise no longer rounds from the stated body');
        self::assertSame((int) $porcelain[5], (int) ceil(((int) $porcelain[4] * (int) $porcelain[1]) / (int) str_replace(',', '', $porcelain[3])), 'the needed-lines figure is no longer the ceiling divided through the stated body');
        self::assertGreaterThan(2 * (int) $porcelain[1], (int) $porcelain[5], 'the prose still says "more than twice this fixture\'s 120" — the figures stopped supporting it');

        self::assertSame(
            1,
            preg_match('/rendered ([\d,]+) B\s+\*\s+against master/s', $doc, $master),
            'the rebuild-against-master figure moved',
        );
        self::assertSame(
            1,
            preg_match('/The delta is \+(\d+) B — the (\d+)-byte caption plus its blank line/s', $doc, $delta),
            'the +93 delta sentence moved — the prose calls it the part that reproduces on any fixture',
        );
        self::assertSame(
            (int) str_replace(',', '', $head[1]) - (int) str_replace(',', '', $master[1]),
            (int) $delta[1],
            'the stated delta is no longer current absolute minus the master rebuild',
        );
        self::assertSame($caveat + 2, (int) $delta[1], 'the caption-plus-blank-line arithmetic (strlen(GIT_STATE_CAVEAT) + 2) no longer produces the stated delta');
        self::assertSame($caveat, (int) $delta[2], 'the prose\'s caption byte count drifted from the live GIT_STATE_CAVEAT');

        self::assertSame(
            1,
            preg_match('/recorded ([\d,]+) B for the fixture it\s+\*\s+described in these same words — (\d+) B above what the rebuild/s', $doc, $gap),
            'the unexplained 74 B gap sentence moved — the prose deliberately leaves it standing',
        );
        self::assertSame(
            (int) str_replace(',', '', $gap[1]) - (int) str_replace(',', '', $master[1]),
            (int) $gap[2],
            'the historical record minus the rebuild is no longer the stated gap',
        );

        self::assertSame(
            1,
            preg_match('/recorded ([\d,]+) \/ ([\d,]+) \/ \+(\d+) B here; those are of the (\d+)-byte caption/s', $doc, $older),
            'the 100-byte-caption-era sentence moved',
        );
        self::assertSame(
            (int) str_replace(',', '', $older[1]) - (int) str_replace(',', '', $older[2]),
            (int) $older[3],
            'the earlier revision\'s three figures no longer add up',
        );
        self::assertSame((int) $older[4] + 2, (int) $older[3], 'the +2 caption-plus-blank-line law broke across eras — the prose pins "the same +93 B on any fixture" to the same arithmetic');
        self::assertStringContainsString('"ALL FOUR capped fields', $doc, 'the retracted claim must stay quoted where it is retracted (E633: corrections are pinned in both directions)');
        self::assertStringContainsString('corrected here rather than dropped', $doc, 'the correction premise moved');
    }

    /**
     * E686 tranche-5 (V): the FU5 splice-history pair — 12,724,235 raw,
     * 20,313,188 after escape — is stated twice, in RuleLoader's class doc and
     * in Runtime's MAX_STANDING_RULE_BYTES justification, and Runtime adds a
     * multiplier claim ("the 1.6x lesson") about the pair itself. Neither
     * digit has an in-repo generator (the escape ratio is data-dependent), but
     * the two sites quoting ONE history must not fork, the one-decimal ratio
     * must survive its own pair, and RuleLoader's file-count/walk-ceiling sum
     * must stay the live product of the caps. INT-2 flipped this arm's last
     * leg, and C-CTX-4.e widened it again: with the seven walked directories
     * INT-2 left, the cap product (449 x MAX_FILE_BYTES
     * = 29,425,664) already EXCEEDED the historical 12,724,235; with the nine
     * the styles brought (577 x MAX_FILE_BYTES = 37,814,272) it does so by more,
     * so the "can no
     * longer emit" claim rests on the splice budget, not the walk — which is
     * exactly what the reworded sentence says, and what the re-polarised
     * assertion pins (cb's held row, promoted, re-derived).
     */
    public function testSpliceHistoryPairAgreesAcrossItsTwoSites(): void
    {
        $loader = self::sourceOf('Context/RuleLoader.php');
        $runtimeDoc = self::docBlockOf(Runtime::class, 'MAX_STANDING_RULE_BYTES');

        self::assertSame(
            1,
            preg_match('/the (\d+)-file worst case can no longer emit its own ([\d,]+)-byte\s+\*\s+walk ceiling, let alone the ([\d,]+) raw bytes\s+\*\s+\(([\d,]+) after escape\)/s', $loader, $m),
            'the RuleLoader sentence no longer ties the file count to the walk ceiling and the historical byte pair — re-pin with the prose, do not delete it',
        );
        $raw = (int) str_replace(',', '', $m[3]);
        $escaped = (int) str_replace(',', '', $m[4]);

        self::assertSame(
            1,
            preg_match('/unbounded splice at ([\d,]+) emitted bytes becoming ([\d,]+) after escape,\s+\*\s+and a budget priced pre-escape would be the ([\d.]+)x lesson/s', $runtimeDoc, $r),
            'the Runtime side of the pair or its multiplier sentence moved — both sites quote ONE measured history',
        );
        self::assertSame($raw, (int) str_replace(',', '', $r[1]), 'the splice history forked: RuleLoader and Runtime quote different raw figures');
        self::assertSame($escaped, (int) str_replace(',', '', $r[2]), 'the splice history forked: RuleLoader and Runtime quote different after-escape figures');
        self::assertSame((float) $r[3], round($escaped / $raw, 1), 'the stated multiplier is no longer the one-decimal ratio of the pair it names');

        $loaderClass = new \ReflectionClass(RuleLoader::class);
        // The walked-directory count is derived LIVE from the number of
        // loadFromDirectory() call sites in the class's own source (INT-2: three
        // native tiers plus four foreign imports), so adding or removing a tier
        // walk reddens this arm until the prose sum is recomputed with it.
        $walkDirs = preg_match_all('/\$this->loadFromDirectory\(/', $loader);
        $files = $walkDirs * (int) $loaderClass->getConstant('MAX_FILES') + 1;
        self::assertSame($files, (int) $m[1], "the sentence's file count drifted from the live walk ({$walkDirs} dirs x MAX_FILES + root) — do not touch one side alone");
        self::assertSame(
            number_format($files * (int) $loaderClass->getConstant('MAX_FILE_BYTES'), 0, '.', ','),
            $m[2],
            'the stated walk ceiling is no longer the product of the caps the prose claims to be multiplying — recompute HERE and in the sentence together',
        );
        self::assertGreaterThan(
            $raw,
            $files * (int) $loaderClass->getConstant('MAX_FILE_BYTES'),
            'INT-2 re-polarity: the walk ceiling must EXCEED the historical emission for the sentence to mean what it now says — the SPLICE budget (Runtime), not the caps, is what "can no longer emit" rests on; if the product falls back below the pair, the prose comparison ("let alone") stopped being the stronger claim and both sites need rereading',
        );
    }

    /**
     * E686 tranche-5 (W): EnhancedSessionStore's "What this buys, measured"
     * block is honest about being measured — so no absolute here is pinned to
     * a constant — but the block also states ARITHMETIC: 14 plus 38 is 52,
     * 49.72 against 37.89 leaves 11.8, and retain minus discard is the ~7 ms
     * the paragraph calls "real work". Those relations are what a partial
     * re-measurement breaks, so they are what gets pinned; the multipliers
     * 18x/46x/77% stay held because the prose itself says "the factor moves
     * with both turn count and message size", and "~10 s over the session"
     * stays held because the halving it rests on is left implicit.
     */
    public function testSessionStoreMeasuredBlockKeepsItsOwnSums(): void
    {
        $doc = (string) (new \ReflectionProperty(EnhancedSessionStore::class, 'messageHashes'))->getDocComment();
        self::assertNotSame('', $doc, '$messageHashes lost its doc-block — the measured block this pins was deleted, not fixed');

        self::assertSame(
            1,
            preg_match('/that measured (\d+) ms of `json_encode` plus\s+\*\s*(\d+) ms of `sha256` — (\d+) ms of dead time/s', $doc, $sum),
            'the headline sum sentence no longer spells encode, sha and total together — re-pin with the prose',
        );
        self::assertSame((int) $sum[1] + (int) $sum[2], (int) $sum[3], 'the two component measurements no longer add to the stated dead time');

        self::assertSame(
            1,
            preg_match('/encode-and-discard[\s*]+([\d.]+)[\s*]+ms,[\s*]+encode-and-retain[\s*]+([\d.]+)[\s*]+ms,[\s*]+and[\s*]+the[\s*]+faithful[\s*]+encode\+`sha256`\+retain[\s*]+loop[\s*]+([\d.]+)[\s*]+ms[\s*]+against[\s*]+`sha256`[\s*]+alone[\s*]+at[\s*]+([\d.]+)[\s*]+ms[\s*]+—[\s*]+([\d.]+)[\s*]+ms[\s*]+of[\s*]+encode[\s*]+attributable/s', $doc, $ways),
            'the three-ways re-measurement no longer spells all five figures in one breath — the prose restructured, rewrite the pin with it',
        );
        self::assertSame((int) $sum[1], (int) round((float) $ways[2]), 'the detailed encode-and-retain figure no longer rounds to the headline json_encode figure — "the figures above stand" is now false');
        self::assertSame((int) $sum[2], (int) round((float) $ways[4]), 'the detailed sha256-alone figure no longer rounds to the headline sha256 figure');
        self::assertSame((float) $ways[5], round((float) $ways[3] - (float) $ways[4], 1), 'the stated one-decimal attribution is no longer loop minus sha-alone (rounded)');

        self::assertSame(
            1,
            preg_match('/is the other ~(\d+) ms/', $doc, $retain),
            'the retain-costs-more sentence moved',
        );
        self::assertSame((int) $retain[1], (int) round((float) $ways[2] - (float) $ways[1]), 'the "~N ms" retention gap is no longer retain minus discard');
    }

    /**
     * E686 tranche-5 (X): the 0.47s alt-screen window is pure host timing — no
     * constant owns it — so the digit stays free, exactly as the 64-KiB
     * family's host labels do, while every SITE that quotes it must quote the
     * SAME one: two docs pages state the delay to the user, and the two
     * src sites that carry the MEASURED label are its provenance. Half an
     * update (PERMISSIONS moved, ARCHITECTURE didn't) is the failure this
     * catches (be's held row, judged: TRUE-as-family).
     */
    public function testAltScreenPaintDelayFamilyQuotesOneDigit(): void
    {
        $arch = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ARCHITECTURE.md');
        $perm = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/PERMISSIONS.md');

        self::assertSame(
            1,
            preg_match('/paints over stderr ([\d.]+)s later/', $arch, $a),
            'ARCHITECTURE.md no longer states the alt-screen paint delay beside the transcript-row rationale',
        );
        self::assertSame(
            1,
            preg_match('/paints over stderr ([\d.]+)s later/', $perm, $p),
            'PERMISSIONS.md no longer states the alt-screen paint delay beside the never-silent-refusal bullet',
        );
        self::assertSame($p[1], $a[1], 'the two docs pages quote different paint delays — the family must move together or split its premise explicitly');

        $prompt = self::sourceOf('Cli/HeadlessPermissionPrompt.php');
        $boot = self::sourceOf('Cli/Bootstrap.php');
        self::assertSame(1, preg_match('/\(MEASURED at ([\d.]+)s on a/', $prompt, $m1), 'HeadlessPermissionPrompt lost the MEASURED label the docs cite through it — the digit may move, the labeling may not');
        self::assertSame(1, preg_match('/\(MEASURED: ([\d.]+)s on a real pty run\)/', $boot, $m2), 'Bootstrap::warnPermissionConfigInTranscript lost its MEASURED provenance sentence');
        self::assertSame($a[1], $m1[1], 'the docs paint-delay digit no longer matches the src MEASURED site');
        self::assertSame($a[1], $m2[1], 'the docs paint-delay digit no longer matches Bootstrap\'s MEASURED site');
    }

    /**
     * E686 tranche-5 (Y): the ARCHITECTURE Chat paragraph is this campaign's
     * own correction idiom in the wild — it de-digitalised a rotted figure and
     * points at `wc -l` as the instrument. So the surviving claims are the
     * ones that ARE derivable: "well past ten thousand lines" checks the
     * spelled word against the live count, "the largest file in the package"
     * checks a live scan of src/, and the retraction must stay quoted — its
     * "was stale by the time anyone read it" additionally asserts the quoted
     * figure is STILL not the live one (be row 22's other half, anchors
     * re-derived at this base).
     */
    public function testArchitectureChatParagraphStaysLive(): void
    {
        $arch = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ARCHITECTURE.md');
        $chat = \dirname(__DIR__, 2) . '/src/Chat.php';

        self::assertSame(
            1,
            preg_match('/well past ([a-z]+) thousand lines; run\s+`wc -l src\/Chat\.php` rather than trusting a figure here/s', $arch, $m),
            'the Chat-size sentence no longer pairs its spelled floor with the wc -l instrument it names — rewrite the pin with the prose, do not delete it',
        );
        $wordNumbers = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10];
        self::assertArrayHasKey($m[1], $wordNumbers, "the spelled floor '{$m[1]}' is outside the pinned word map — extend the map deliberately, never let a reworded sentence pass this arm by accident");
        $statedFloor = $wordNumbers[$m[1]] * 1000;
        $lines = count((array) file($chat));
        self::assertGreaterThan($statedFloor, $lines, 'Chat.php no longer sits well past the spelled thousand-line floor — flip the spelled word together with the code');

        self::assertSame(
            1,
            preg_match('/used to carry \("([\d,]+) lines, measured on this checkout"\) was stale by/', $arch, $quote),
            'the retraction quote must stay standing — an unpinned correction rots back into the claim it corrected (E633)',
        );
        self::assertNotSame((int) str_replace(',', '', $quote[1]), $lines, 'the "was stale" retraction quotes a figure that is EXACTLY the current count — either the count stopped moving or this sentence needs its own retraction');

        $largest = '';
        $largestSize = -1;
        $walk = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS));
        foreach ($walk as $file) {
            if ($file->isFile() && $file->getExtension() === 'php' && $file->getSize() > $largestSize) {
                $largestSize = $file->getSize();
                $largest = $file->getPathname();
            }
        }
        self::assertSame($chat, $largest, 'the page still calls Chat the largest file in the package — either the claim or the code moved (E686)');
    }

    /**
     * E686 tranche-6 (Z): the live-pane timing family. THREE sites — the
     * ProcessExecutor simulation paragraph, the AgentWorkerPool forkedExecutor
     * rationale, and the WorkflowLivePaneTest comment above the probe — quote
     * the same two numbers: "7 runs in 20" and "20ms". The tick has a live
     * referent the carry said it lacked: the test file's single
     * `addPeriodicTimer(0.02, ...` painter, which the three prose digits must
     * keep matching, and "over about a second — roughly fifty ticks" closes
     * the loop at fifty × 20 ms = 1,000 ms. A failure count is measured, so
     * its digits are free to be RE-TAKEN — but only everywhere at once; half
     * the family moving is the corruption this catches (ed#12 hold promoted).
     */
    public function testLivePaneTimingFamilyQuotesOneTickAndOneFailureRate(): void
    {
        $worker = self::proseOf(self::sourceOf('Agents/ProcessExecutor.php'));
        $pool = self::proseOf(self::sourceOf('Agents/AgentWorkerPool.php'));
        $pane = self::proseOf((string) file_get_contents(\dirname(__DIR__, 2) . '/tests/Workflows/WorkflowLivePaneTest.php'));

        self::assertSame(1, preg_match('/made it fail (\d+) runs in (\d+), because/', $worker, $w), 'ProcessExecutor no longer states the measured failure rate beside the tick that explains it');
        self::assertSame(1, preg_match('/inside one (\d+)ms sampling tick/', $worker, $wt), 'ProcessExecutor no longer names the sampling tick beside the failure rate');
        self::assertSame(1, preg_match('/two `streaming` frames spaced by `usleep\(\)`, about a second end to end/', $worker, $wf), 'the fixed-known-shape sentence moved — "about a second" is half of the fifty-ticks arithmetic the pane test states');

        self::assertSame(1, preg_match('/suite failed (\d+) runs in (\d+);/', $pool, $p), 'AgentWorkerPool::forkedExecutor no longer carries the same 7-in-20 history');
        self::assertSame(1, preg_match('/on a (\d+)ms timer and that accessor goes empty/', $pool, $pt), 'the pool rationale no longer names the tick its window collapses under');

        self::assertSame(1, preg_match('/on a (\d+)ms timer and that accessor empties/', $pane, $l), 'WorkflowLivePaneTest no longer names the tick its probe runs on');
        self::assertSame(1, preg_match('/this test failed (\d+) runs in (\d+)/', $pane, $lt), 'the pane test comment no longer quotes its own measured flake rate');
        self::assertSame((int) $w[1], (int) $p[1], 'the simulated-worker history forked: ProcessExecutor and AgentWorkerPool quote different failure counts');
        self::assertSame((int) $p[1], (int) $lt[1], 'the simulated-worker history forked again: the suite quoting the failure moved away from both src rationales');
        self::assertSame((int) $w[2], (int) $p[2], 'the three sites quote different denominators for the same measured run-count');
        self::assertSame((int) $wt[1], (int) $pt[1], 'the tick forked between the two src doc-blocks');
        self::assertSame((int) $pt[1], (int) $l[1], 'the tick in the src rationales no longer matches the one the probe\'s own file states');

        self::assertSame(1, preg_match('/addPeriodicTimer\(\s*([0-9.]+),/', $pane, $lit), 'WorkflowLivePaneTest no longer passes its painter interval as a plain decimal — the prose tick lost its live referent');
        self::assertSame((int) $wt[1], (int) round((float) $lit[1] * 1000), 'the prose tick and the live addPeriodicTimer interval diverged — either the painter moved (rewrite all three sentences together) or the prose drifted (fix the prose)');

        self::assertSame(1, preg_match('/over about a second — roughly (\w+) ticks/', $pane, $ft), 'the fifty-ticks sentence moved — its product with the tick is the arithmetic this pins');
        $wordNumbers = ['forty' => 40, 'fifty' => 50, 'sixty' => 60, 'eighty' => 80, 'hundred' => 100];
        self::assertArrayHasKey($ft[1], $wordNumbers, "the spelled tick count '{$ft[1]}' is outside the pinned word map — extend the map deliberately, never let a reworded sentence pass this arm by accident (the ?? -1 vacuity trap, ref lane ed)");
        self::assertSame(1000, $wordNumbers[$ft[1]] * (int) $wt[1], '"roughly N ticks over about a second" no longer multiplies out to a second — move the spelled word and the tick together or not at all');
    }

    /**
     * E686 tranche-6 (AA): SkillRegistry's byte tables carry the campaign's
     * rarest beast — a paragraph that EXPLICITLY refuses to let its totals be
     * pinned ("a byte count is an allocator's answer") — while stating
     * arithmetic that pins cleanly regardless of allocator: every per-entry
     * figure is the total it names over the entry count in the same breath,
     * the generator is a product, the retraction's subtraction lands on its
     * own microsecond quotient, and the honest "roughly 7x and 10x" band must
     * still contain every ratio printed above it. The retracted totals follow
     * arm Y's stale-vs-live law: neither may ever equal its replacement, or
     * "Neither byte figure reproduces" rots into a lie. ed#15's whole-table
     * hold splits here the way arm W split ESS's measured block. The
     * 20,000-mod-cap entry counts are deliberately NOT repeated —
     * CompiledPatternCacheBoundTest already derives them from the live cap.
     */
    public function testSkillRegistryMeasuredBlockKeepsItsOwnQuotients(): void
    {
        $cap = (int) (new \ReflectionClass(SkillRegistry::class))->getConstant('MAX_COMPILED_PATTERNS');
        $tables = self::proseOf(self::docBlockOf(SkillRegistry::class, 'MAX_COMPILED_PATTERNS'));

        self::assertSame(1, preg_match('/20,000 entries cost ([\d,]+) B \(([\d.]+) B\/entry\) and ([\d,]+) cost ([\d,]+) B \(([\d.]+) B\/entry\)/', $tables, $cur), 'the current byte pair no longer spells totals and per-entry figures in one breath');
        self::assertSame($cap, (int) str_replace(',', '', $cur[3]), 'the prose\'s capped entry count is no longer the live MAX_COMPILED_PATTERNS');
        self::assertSame((float) $cur[2], round((int) str_replace(',', '', $cur[1]) / 20000, 1), 'the 20,000-entry per-entry figure is no longer the one-decimal quotient of its own total');
        self::assertSame((float) $cur[5], round((int) str_replace(',', '', $cur[4]) / $cap, 1), 'the capped per-entry figure is no longer the quotient of its own total');
        self::assertLessThan((float) $cur[2], (float) $cur[5], 'the prose claims per-entry cost "goes UP with n" — the current pair no longer obeys its own conclusion');

        self::assertSame(1, preg_match('/hashtable alone \(same keys and values, pre-built outside the measured window\) is ([\d.]+) B\/entry at 1,024 and ([\d.]+) B\/entry at 20,000/', $tables, $ht), 'the hashtable-only sentence moved — its two figures are the same direction claim in smaller magnitudes');
        self::assertLessThan((float) $ht[2], (float) $ht[1], 'the hashtable per-entry figures no longer rise with n either — the stated generator explanation needs re-reading');

        self::assertSame(1, preg_match('/"Uncapped … ([\d,]+) bytes of PHP heap \((\d+) B\/entry\); capped … ([\d,]+) bytes \((\d+) B\/entry/s', $tables, $old), 'the retracted quotation no longer stands intact — corrections are pinned in both directions (E633)');
        self::assertSame((int) $old[2], (int) round((int) str_replace(',', '', $old[1]) / 20000), 'the retracted uncapped figure is no longer the integer quotient of the total it quotes');
        self::assertSame((int) $old[4], (int) round((int) str_replace(',', '', $old[3]) / $cap), 'the retracted capped figure is no longer the integer quotient of the total it quotes');
        self::assertGreaterThan((int) $old[2], (int) $old[4], 'the retraction calls the old explanation "inverted" — the quoted pair no longer contradicts the current direction');
        self::assertNotSame((int) str_replace(',', '', $old[1]), (int) str_replace(',', '', $cur[1]), '"Neither byte figure reproduces" now quotes the CURRENT total — the retraction went stale and needs its own retraction');
        self::assertNotSame((int) str_replace(',', '', $old[3]), (int) str_replace(',', '', $cur[4]), 'the retracted capped total equals the current one — same rot on the capped side');

        $perf = self::proseOf((string) (new \ReflectionClass(SkillRegistry::class))->getProperty('compiledPathPatterns')->getDocComment());
        self::assertNotSame('', $perf, '$compiledPathPatterns lost its doc-block — the perf paragraph this pins was deleted, not fixed');

        self::assertSame(1, preg_match('/(\d+) patterns x (\d+) paths x (\d+) trials = ([\d,]+) pairs/', $perf, $gen), 'the generator sentence no longer spells its factors and product together');
        $pairs = (int) str_replace(',', '', $gen[4]);
        self::assertSame($pairs, (int) $gen[1] * (int) $gen[2] * (int) $gen[3], 'the stated pair count is no longer the product of the stated generator dimensions');

        self::assertSame(1, preg_match('/([\d.]+)s minus ([\d.]+)s over ([\d,]+) pairs is ([\d.]+) us per translation/', $perf, $sub), 'the retraction\'s subtraction sentence moved — it is the arithmetic proof that the OLD microsecond pair could not share a run');
        self::assertSame($pairs, (int) str_replace(',', '', $sub[3]), 'the subtraction now divides by a pair count the generator sentence does not state — the two figures cite different runs');
        self::assertSame((float) $sub[4], round(((float) $sub[1] - (float) $sub[2]) * 1000000 / $pairs, 2), 'the per-translation microseconds are no longer the difference of the two wall figures over the stated pairs');

        preg_match_all('/(\d+\.\d+)x \/ (\d+\.\d+)x \/ (\d+\.\d+)x/', $perf, $rows);
        $ratios = [];
        foreach ([1, 2, 3] as $group) {
            foreach ($rows[$group] as $r) {
                $ratios[] = (float) $r;
            }
        }
        self::assertSame(6, count($ratios), 'the ratio table no longer states two runs-triples — re-read the block before changing this pin');
        self::assertSame(1, preg_match('/give ([\d.]+)x-([\d.]+)x and ([\d.]+)x-([\d.]+)x/', $perf, $alt), 'the distinct-patterns re-take sentence moved — its four endpoints ride in the same band the conclusion claims');
        foreach ([1, 2, 3, 4] as $group) {
            $ratios[] = (float) $alt[$group];
        }
        self::assertSame(1, preg_match('/between roughly (\d+)x and (\d+)x/', $perf, $band), 'the honest-band conclusion moved — containing the stated ratios IS its claim');
        self::assertGreaterThanOrEqual((float) $band[1], min($ratios), 'a stated ratio now sits BELOW the "between roughly" floor the same paragraph concludes');
        self::assertLessThanOrEqual((float) $band[2], max($ratios), 'a stated ratio now sits ABOVE the "between roughly" ceiling the same paragraph concludes');
    }

    /**
     * E686 tranche-6 (AB): SkillPathNudge's cost table and margin sentences
     * were carried as fixture-domain — and the byte ABSOLUTES stay exactly
     * that, free — but the multiplier LABELS the prose hangs on them are
     * quotients (returned bytes over the cap named in the same sentence, one
     * decimal; the Read case integer-rounds), the "Linear in" conclusion is a
     * slope claim over the four table rows, and the shipped-margin sentence is
     * fully live: at MAX_ENTRIES the ceiling is maxBytes() against
     * Grep::DEFAULT_MAX_OUTPUT_BYTES divided by CALLER_BUDGET_DIVISOR — 8,192
     * — with 3.1x the one-decimal quotient of the last two. The two prose
     * ceilings bracket that budget (the 20-era price under it, the 27-era
     * ceiling over it), which is exactly what "20 does not red / the first
     * value that reds is 27" claims. The tipping count itself is derived live
     * by SkillPathScopingWiringTest and deliberately not repeated here.
     */
    public function testNudgeCostTableLabelsDivideTheirOwnFigures(): void
    {
        $entry = self::proseOf(self::docBlockOf(SkillPathNudge::class, 'MAX_ENTRY_BYTES'));

        preg_match_all('/(\d+) skills? x ([\d,]+)-byte descriptions? -> ([\d,]+) bytes/', $entry, $rows);
        self::assertCount(4, $rows[0], 'the four-row cost table changed shape — re-read the block (fixture absolutes stay free, but this arm\'s slopes and labels index its rows)');
        $points = [];
        for ($i = 0; $i < 4; ++$i) {
            $points[] = [(int) $rows[1][$i] * (int) str_replace(',', '', $rows[2][$i]), (int) str_replace(',', '', $rows[3][$i])];
        }
        for ($i = 1; $i < 4; ++$i) {
            $slope = ($points[$i][1] - $points[$i - 1][1]) / ($points[$i][0] - $points[$i - 1][0]);
            self::assertGreaterThan(1.0, $slope, "table rows {$i}/".($i + 1)." went backwards — the nudge no longer grows with (matching skills x description length) while the prose still claims it does");
            self::assertLessThan(1.02, $slope, "the marginal cost per description byte exceeded 1.02 between rows {$i}/".($i + 1)." — \"linear in (matching skills x description length)\" needs re-deriving with the framing it prices");
        }

        self::assertSame(1, preg_match('/cap ([\d,]+) with 1 skill x 200 returned ([\d,]+) bytes \(([\d.]+)x\)/', $entry, $q1), 'the Grep end-to-end first case no longer states cap, returned bytes, and margin together');
        self::assertSame((float) $q1[3], round((int) str_replace(',', '', $q1[2]) / (int) str_replace(',', '', $q1[1]), 1), 'the 1.3x label is no longer the one-decimal quotient of its own returned bytes over its own cap');
        self::assertSame(1, preg_match('/5 x 5,000 returned ([\d,]+) \(([\d.]+)x\)/', $entry, $q2), 'the second Grep case moved');
        self::assertSame((float) $q2[2], round((int) str_replace(',', '', $q2[1]) / (int) str_replace(',', '', $q1[1]), 1), 'the 26.2x label no longer divides by the cap the paragraph named one sentence earlier');
        self::assertSame(1, preg_match('/20 x 20,000 returned ([\d,]+) \(([\d.]+)x\)/', $entry, $q3), 'the third Grep case moved');
        self::assertSame((float) $q3[2], round((int) str_replace(',', '', $q3[1]) / (int) str_replace(',', '', $q1[1]), 1), 'the 401.4x label no longer divides by the stated cap');
        self::assertSame(1, preg_match('/Read\} at maxBytes (\d+) returned ([\d,]+) bytes on the last of those — ([\d,]+)x/', $entry, $q4), 'the Read over-read sentence moved');
        self::assertSame((int) str_replace(',', '', $q4[3]), (int) round((int) str_replace(',', '', $q4[2]) / (int) $q4[1]), 'the 2,002x label is no longer the integer-rounded quotient of returned bytes over maxBytes');

        $cap = self::proseOf(self::docBlockOf(SkillPathNudge::class, 'MAX_ENTRIES'));
        self::assertSame(1, preg_match('/at (\d+) the ceiling is ([\d,]+) bytes against a Grep\/Glob budget of ([\d,]+), a ([\d.]+)x margin/', $cap, $ship), 'the shipped-margin sentence no longer spells count, ceiling, budget and margin in one breath');
        self::assertSame((int) (new \ReflectionClass(SkillPathNudge::class))->getConstant('MAX_ENTRIES'), (int) $ship[1], 'the prose entry count drifted from live MAX_ENTRIES');
        self::assertSame(SkillPathNudge::maxBytes(), (int) str_replace(',', '', $ship[2]), 'the prose ceiling drifted from live maxBytes()');
        $budget = (int) ((new \ReflectionClassConstant(Grep::class, 'DEFAULT_MAX_OUTPUT_BYTES'))->getValue() / SkillPathNudge::CALLER_BUDGET_DIVISOR);
        self::assertSame($budget, (int) str_replace(',', '', $ship[3]), 'the prose budget is no longer the live Grep cap over the live CALLER_BUDGET_DIVISOR');
        self::assertSame((float) $ship[4], round($budget / (int) str_replace(',', '', $ship[2]), 1), 'the stated margin is no longer the one-decimal quotient of the two figures it names');

        self::assertSame(1, preg_match('/it is (\d+) — the first value that reds the guard is (\d+), where the ceiling reaches ([\d,]+)/', $cap, $tip), 'the tipping-pair sentence moved — the red/not-red bracketing IS its claim');
        self::assertSame((int) $tip[1] + 1, (int) $tip[2], '"the first value that reds" is no longer one past the stated tipping point');
        self::assertSame(1, preg_match('/It does not: (\d+) prices the ceiling at ([\d,]+), comfortably/', $cap, $era), 'the round-43 retraction sentence moved — its figure is the other half of the bracket');
        self::assertLessThan((int) $tip[1], (int) $era[1], 'the retracted 20-era count is no longer below the tipping point the prose just established');
        self::assertLessThan($budget, (int) str_replace(',', '', $era[2]), 'the prose still says the 20-era ceiling does NOT red the guard, but its figure now reaches the live budget');
        self::assertGreaterThan($budget, (int) str_replace(',', '', $tip[3]), 'the prose still says 27 reds the guard, but its ceiling figure no longer clears the live budget');
    }

    /**
     * E686 tranche-7 (AC, closing E353's decision by FOLD): the HOOKS.md tables
     * that restate code — the name()/event() table, the built-ins table, the
     * refusal grid, the registration roster, and the six-mode clause — are
     * re-derived from the BuiltIn classes, registerBuiltIns(), and the
     * PermissionMode enum. Every row's property becomes a live lookup: names,
     * events and matchers come from each class's return literal, the
     * registered/NOT-registered split from the registrar body against the
     * directory roster, and the grid's refused/accepted verdicts recomputed
     * from the live (name, event) pair-set (ref: E353, docs/HOOKS.md).
     */
    public function testBuiltInHookTablesSurviveRegistrationAndNaming(): void
    {
        $hooksRaw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');
        $hooks = self::markdownProse($hooksRaw);
        $words = ['two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12];

        $live = [];
        // The wildcard rides as its own literal on purpose: a single-quoted
        // '/…/*Hook.php' string is glob-shaped and would leak into the
        // GlobDialectDifferentialTest corpus figure (lane-dd/-fj lesson, -70).
        foreach (glob(\dirname(__DIR__, 2) . '/src/Hooks/BuiltIn/' . '*' . 'Hook.php') ?: [] as $path) {
            $class = 'SugarCraft\\Code\\Hooks\\BuiltIn\\' . basename($path, '.php');
            $text = (string) file_get_contents($path);
            $live[basename($path, '.php')] = [
                'name' => self::hookMethodLiteral($text, $class, 'name'),
                'event' => self::hookMethodLiteral($text, $class, 'event'),
                'matcher' => self::hookMethodLiteral($text, $class, 'matcher'),
            ];
        }
        ksort($live);
        self::assertCount(15, $live, 'the BuiltIn hook roster changed — the name table, the built-ins table, and BOTH bullet halves of the registration claim move together');

        self::assertSame(
            1,
            preg_match('/registers (\w+) unconditionally, ahead of anything from a file and ahead of the permission gate/', $hooks, $three),
            'the registration sentence no longer names its count and both ordering claims in one breath — re-pin with the prose, do not delete it',
        );
        $registrar = self::bodyExcerpt(self::sourceOf('Hooks/HookManager.php'), 'registerBuiltIns', 900);
        $registerNeedle = '$this->registry->register(new BuiltIn\\';
        self::assertSame($words[$three[1]] ?? -1, substr_count($registrar, $registerNeedle), 'the spelled register count no longer matches registerBuiltIns()');
        // Constructor ARITY is not this arm's claim — the registered ROSTER is.
        // Since CL-1 the two guard hooks take a lazy $modeReader, so a
        // `\(\)`-closed match pinned the call spelling instead of the set
        // (lane cl-1b re-derivation): capture the class name behind every
        // register(new BuiltIn\ prefix and let the doc-word leg above stay the
        // single source of the count.
        preg_match_all('/register\(new BuiltIn\\\\(\w+)\s*\(/', $registrar, $registered);
        self::assertSame(substr_count($registrar, $registerNeedle), count($registered[1]), 'a `$this->registry->register(new BuiltIn\…` line in the registrar body yields no captured class name — every table/grid leg below is derived from these captures');
        self::assertNotEmpty($registered[1], 'the registrar body no longer builds its hooks with new BuiltIn\X(...) — re-derive this pin');

        // Built-ins table: the three rows, their event cells, and whichever
        // matchers they spell out.
        $tableStart = strpos($hooksRaw, '## The built-in hooks');
        self::assertSame(1, preg_match('/^\w+ more exist and are \*\*not\*\* registered/m', $hooksRaw, $moreAt, PREG_OFFSET_CAPTURE), 'the not-registered sentence that closes the built-ins table is gone');
        $tableEnd = $moreAt[0][1];
        self::assertIsInt($tableStart);
        self::assertIsInt($tableEnd);
        $table = substr($hooksRaw, $tableStart, $tableEnd - $tableStart);
        preg_match_all('/^\| `(\w+)` \| `(\w+)`[^\n]*/m', $table, $rows, PREG_SET_ORDER);
        self::assertEqualsCanonicalizing($registered[1], array_column($rows, 1), 'docs/HOOKS.md built-ins rows no longer name exactly the classes registerBuiltIns() registers');
        foreach ($rows as $row) {
            self::assertSame($live[$row[1]]['event'], $row[2], "the built-ins table still gives {$row[1]} event {$row[2]} — its live event() moved");
            if (str_contains($row[0], ' on `') || str_contains($row[0], 'matcher `')) {
                self::assertStringContainsString('`' . str_replace('|', '\|', $live[$row[1]]['matcher']) . '`', $row[0], "the row that spells {$row[1]}'s matcher no longer carries its live matcher() literal");
            }
        }
        self::assertSame(1, preg_match('/`AuditHook::(\w+)\(\)`/', $table, $audits), 'the audit row no longer cites a method instead of restating the path — that citation IS the E353 mitigation');
        self::assertTrue(method_exists('SugarCraft\\Code\\Hooks\\BuiltIn\\AuditHook', $audits[1]), "AuditHook::{$audits[1]}() is gone but the table still cites it");

        // name()/event() table: every cell equals its class's return literal.
        $nameRowsStart = strpos($hooksRaw, '### A loaded hook may only add');
        $nameRowsEnd = strpos($hooksRaw, 'So `name: confirm-remove`');
        self::assertIsInt($nameRowsStart);
        self::assertIsInt($nameRowsEnd);
        $namesTable = substr($hooksRaw, $nameRowsStart, $nameRowsEnd - $nameRowsStart);
        preg_match_all('/^\| `BuiltIn\\\\(\w+)` \| \*{0,2}`([^`]+)`\*{0,2} \| \*{0,2}`(\w+)`\*{0,2} \|/m', $namesTable, $nameRows, PREG_SET_ORDER);
        self::assertEqualsCanonicalizing($registered[1], array_column($nameRows, 1), 'the name table no longer covers exactly the registered three');
        foreach ($nameRows as $row) {
            self::assertSame($live[$row[1]]['name'], $row[2], "the table still says BuiltIn\\{$row[1]} is named {$row[2]} — its name() moved (E353's exact failure mode)");
            self::assertSame($live[$row[1]]['event'], $row[3], "the table still says BuiltIn\\{$row[1]} fires on {$row[3]} — its event() moved");
        }

        // Refusal grid: verdicts RECOMPUTED from the live (name, event) pairs.
        $gridStart = strpos($hooksRaw, 'Measured on this tree, with `registerBuiltIns()`');
        $gridEnd = strpos($hooksRaw, 'is the row worth reading twice');
        self::assertIsInt($gridStart);
        self::assertIsInt($gridEnd);
        $grid = substr($hooksRaw, $gridStart, $gridEnd - $gridStart);
        self::assertSame(1, preg_match('/\| `name:` \| on `event: (\w+)` \| on `event: (\w+)` \|/', $grid, $head), 'the grid header no longer names its two event coordinates');
        preg_match_all('/^\| `([a-z-]+)` \| \*{0,2}(\w+)\*{0,2} \| \*{0,2}(\w+)\*{0,2} \|/m', $grid, $cells, PREG_SET_ORDER);
        self::assertNotEmpty($cells, 'the refusal grid lost its rows');
        $pairs = array_map(static fn (string $class): string => $live[$class]['name'] . '|' . $live[$class]['event'], $registered[1]);
        foreach ($cells as $cell) {
            self::assertSame(\in_array($cell[1] . '|' . $head[1], $pairs, true) ? 'refused' : 'accepted', $cell[2], "grid row {$cell[1]} vs {$head[1]}: the registered pairs say otherwise");
            self::assertSame(\in_array($cell[1] . '|' . $head[2], $pairs, true) ? 'refused' : 'accepted', $cell[3], "grid row {$cell[1]} vs {$head[2]}: the registered pairs say otherwise");
        }
        $liveNames = array_map(static fn (string $class): string => $live[$class]['name'], $registered[1]);
        $extras = array_values(array_diff(array_column($cells, 1), $liveNames));
        $confirmRemove = (string) current(array_filter($registered[1], static fn (string $c): bool => str_contains($c, 'Confirm')));
        self::assertSame(
            [strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', substr($confirmRemove, 0, -4)))],
            $extras,
            'the grid gained or lost its class-name-sounding example — `name()` vs class-name confusion IS the row\'s claim (census-trio lesson: flip the grid with the naming)',
        );

        // The two bullets = the roster minus the registered three, set-equal.
        self::assertSame(1, preg_match('/(\w+) more exist and are/', $hooks, $two), 'the not-registered sentence lost its spelled count');
        self::assertSame(count(array_diff(array_keys($live), $registered[1])), $words[strtolower($two[1])] ?? -1, 'the unregistered half of the roster no longer matches BuiltIn-minus-registered');
        $bulletStart = $moreAt[0][1];
        $bullets = substr($hooksRaw, $bulletStart);
        self::assertSame(1, preg_match('/`(\w+)` — registered by `Bootstrap::(\w+)\(\)` when a gate exists,\s*which is every CLI launch\. It is what makes the (\w+)-mode gate/', $bullets, $gateRow), 'the gate bullet no longer names its class, its Bootstrap seam, and the gate mode count together');
        self::assertSame(1, preg_match('/`(\w+)` — constructed with a jail root, and NOT part of\s*`registerBuiltIns\(\)`/', $bullets, $jailRow), 'the jail-bullet moved (ISS-121: its registrant is EngineBackend on worktree-isolated runs, not a user opt-in)');
        self::assertSame(1, preg_match('/`(\w+)` and `(\w+)` — the repeat-call loop guard,\s*registered per turn by `EngineBackend::(\w+)\(\)`/', $bullets, $guardRow), 'the loop-guard bullet no longer names its pair and the EngineBackend seam that registers them');
        self::assertSame(1, preg_match('/`(\w+)` — the delegated run\'s own tool declaration, registered\s*by `EngineBackend::(\w+)\(\)`/', $bullets, $grantRow), 'the sub-agent grant bullet no longer names its class and the EngineBackend seam that registers it (step 4.2)');
        self::assertSame(1, preg_match('/`(\w+)` — the post-edit lint, registered by `Bootstrap::(\w+)\(\)`\s*on every launch, after the three above and ahead of the hook files/', $bullets, $lintRow), 'the post-edit lint bullet no longer names its class, its Bootstrap seam and its place in the chain (step 3.E)');
        self::assertSame(1, preg_match('/`(\w+)` — the post-edit format, registered by\s*`Bootstrap::(\w+)\(\)`\s*when `formatCommands` names a command, or\s*`formatAuto` arms the built-in table\s*for a trusted project, after the three above and ahead of\s*the post-edit lint/', $bullets, $formatRow), 'the post-edit format bullet no longer names its class, its Bootstrap seam, its auto-table arm and its place ahead of the lint (EDT-1, C-TOOL-5.b)');
        self::assertSame(1, preg_match('/`(\w+)` — the post-edit diagnostics, registered by `Bootstrap::(\w+)\(\)`\s*when a language server is configured under `lsp` and started, right after the\s*post-edit lint and ahead of the hook files/', $bullets, $diagnosticsRow), 'the post-edit diagnostics bullet no longer names its class, its Bootstrap seam and its place in the chain (step 3.F)');
        self::assertSame(1, preg_match('/`(\w+)` — the auto-commit of each edit, registered by `Bootstrap::(\w+)\(\)`\s*when `autoCommit` is `edit`, after the post-edit diagnostics and ahead of the\s*hook files/', $bullets, $commitRow), 'the auto-commit bullet no longer names its class, its Bootstrap seam and its place in the chain (step 3.G)');
        self::assertSame(1, preg_match('/`(\w+)` and `(\w+)` — auto-test reflection, registered by `Bootstrap::(\w+)\(\)`\s*when `autoTest` is on and `testCommand` is set, after the auto-commit and ahead of the\s*hook files/', $bullets, $testRow), 'the auto-test bullet no longer names its two classes, its Bootstrap seam and its place in the chain (step 3.H)');
        self::assertSame(1, preg_match('/`(\w+)` — shared-board notices, registered by `Bootstrap::(\w+)\(\)`\s*on every launch, after the hooks above and ahead of the hook files/', $bullets, $boardRow), 'the board-notice bullet no longer names its class, its Bootstrap seam and its place in the chain (step 4.5)');
        self::assertEqualsCanonicalizing(array_keys(array_diff_key($live, array_flip($registered[1]))), [$gateRow[1], $jailRow[1], $guardRow[1], $guardRow[2], $grantRow[1], $formatRow[1], $lintRow[1], $diagnosticsRow[1], $commitRow[1], $testRow[1], $testRow[2], $boardRow[1]], 'the bullets no longer name exactly the unregistered BuiltIn classes');
        self::assertSame(HookEvent::PostToolUse->value, $live[$boardRow[1]]['event'], "the board-notice bullet says {$boardRow[1]} rides PostToolUse — its event() moved");
        $boardSeam = self::bodyExcerpt(self::sourceOf('Cli/Bootstrap.php'), $boardRow[2], 12000);
        $boardAt = strpos($boardSeam, 'Hooks\\BuiltIn\\' . $boardRow[1] . '(');
        self::assertIsInt($boardAt, "Bootstrap::{$boardRow[2]}() no longer constructs {$boardRow[1]} — the bullet names the wrong seam");
        self::assertGreaterThan((int) strpos($boardSeam, 'Hooks\\BuiltIn\\AutoTestHook('), $boardAt, 'the board notices are no longer registered after the hooks above them, as the bullet says');
        self::assertLessThan((int) strpos($boardSeam, 'loadEntries('), $boardAt, 'the board notices are no longer registered ahead of the hook files, as the bullet says');
        self::assertSame(HookEvent::Stop->value, $live[$testRow[1]]['event'], "the auto-test bullet names {$testRow[1]} first as the hook that runs the tests — it no longer fires on Stop");
        self::assertSame(HookEvent::PostToolUse->value, $live[$testRow[2]]['event'], "the auto-test bullet names {$testRow[2]} as the edit half — it no longer fires on PostToolUse");
        $testSeam = self::bodyExcerpt(self::sourceOf('Cli/Bootstrap.php'), $testRow[3], 9500); // C-TOOL-4.d widened 9000 -> 9500: the sandboxScope pairing block added ~9 lines ahead of these seams (same law as the 5.b widening above)
        foreach ([$testRow[1], $testRow[2]] as $testClass) {
            $testAt = strpos($testSeam, 'Hooks\\BuiltIn\\' . $testClass);
            self::assertIsInt($testAt, "Bootstrap::{$testRow[3]}() no longer names {$testClass} — the bullet names the wrong seam");
            self::assertGreaterThan((int) strpos($testSeam, 'Hooks\\BuiltIn\\' . $commitRow[1] . '('), $testAt, "{$testClass} is no longer registered after the auto-commit, as the bullet says");
            self::assertLessThan((int) strpos($testSeam, 'loadEntries('), $testAt, "{$testClass} is no longer registered ahead of the hook files, as the bullet says");
        }
        $commitSeam = self::bodyExcerpt(self::sourceOf('Cli/Bootstrap.php'), $commitRow[2], 9500); // C-TOOL-4.d window widening — see the $testSeam note
        $commitAt = strpos($commitSeam, 'Hooks\\BuiltIn\\' . $commitRow[1] . '(');
        self::assertIsInt($commitAt, "Bootstrap::{$commitRow[2]}() no longer constructs {$commitRow[1]} — the bullet names the wrong seam");
        self::assertGreaterThan((int) strpos($commitSeam, 'Hooks\\BuiltIn\\PostEditDiagnosticsHook('), $commitAt, 'the auto-commit is no longer registered after the post-edit diagnostics, as the bullet says');
        self::assertLessThan((int) strpos($commitSeam, 'loadEntries('), $commitAt, 'the auto-commit is no longer registered ahead of the hook files, as the bullet says');
        $diagnosticsSeam = self::bodyExcerpt(self::sourceOf('Cli/Bootstrap.php'), $diagnosticsRow[2], 9500); // C-TOOL-4.d window widening — see the $testSeam note
        $diagnosticsAt = strpos($diagnosticsSeam, 'Hooks\\BuiltIn\\' . $diagnosticsRow[1] . '(');
        self::assertIsInt($diagnosticsAt, "Bootstrap::{$diagnosticsRow[2]}() no longer constructs {$diagnosticsRow[1]} — the bullet names the wrong seam");
        self::assertGreaterThan((int) strpos($diagnosticsSeam, 'Hooks\\BuiltIn\\' . $lintRow[1] . '('), $diagnosticsAt, 'the post-edit diagnostics are no longer registered right after the lint, as the bullet says');
        self::assertLessThan((int) strpos($diagnosticsSeam, 'loadEntries('), $diagnosticsAt, 'the post-edit diagnostics are no longer registered ahead of the hook files, as the bullet says');
        $lintSeam = self::bodyExcerpt(self::sourceOf('Cli/Bootstrap.php'), $lintRow[2], 9500); // C-TOOL-4.d window widening — see the $testSeam note
        $lintAt = strpos($lintSeam, 'Hooks\\BuiltIn\\' . $lintRow[1] . '(');
        self::assertIsInt($lintAt, "Bootstrap::{$lintRow[2]}() no longer constructs {$lintRow[1]} — the bullet names the wrong seam");
        self::assertGreaterThan((int) strpos($lintSeam, 'registerBuiltIns()'), $lintAt, 'the post-edit lint is no longer registered after the three built-ins, as the bullet says');
        self::assertLessThan((int) strpos($lintSeam, 'loadEntries('), $lintAt, 'the post-edit lint is no longer registered ahead of the hook files, as the bullet says');
        $formatAt = strpos($lintSeam, 'Hooks\\BuiltIn\\' . $formatRow[1] . '(');
        self::assertIsInt($formatAt, "Bootstrap::{$formatRow[2]}() no longer constructs {$formatRow[1]} — the bullet names the wrong seam");
        self::assertGreaterThan((int) strpos($lintSeam, 'registerBuiltIns()'), $formatAt, 'the post-edit format is no longer registered after the three built-ins, as the bullet says');
        self::assertLessThan($lintAt, $formatAt, 'the post-edit format is no longer registered ahead of the lint, so the linter would not see the formatted bytes (EDT-1)');
        self::assertLessThan((int) strpos($lintSeam, 'loadEntries('), $formatAt, 'the post-edit format is no longer registered ahead of the hook files, as the bullet says');
        self::assertSame(HookEvent::PostToolUse->value, $live[$formatRow[1]]['event'], "the post-edit format bullet says {$formatRow[1]} rides PostToolUse — its event() moved");
        $grantSeam = self::bodyExcerpt(self::sourceOf('Backend/EngineBackend.php'), $grantRow[2], 3000);
        self::assertStringContainsString('$grant = $this->subAgentGrant ?? $this->primaryGrant', $grantSeam, 'the grant of a sub-agent, else of the primary agent, is what the bullet says is registered');
        self::assertStringContainsString('register($grant)', $grantSeam, "EngineBackend::{$grantRow[2]}() no longer registers the sub-agent grant — the bullet names the wrong seam");
        self::assertStringContainsString('new \\SugarCraft\\Code\\Hooks\\BuiltIn\\' . $grantRow[1] . '(', self::sourceOf('Tools/BuiltIn/TaskTool.php'), 'TaskTool no longer binds the sub-agent grant hook — the bullet\'s "TaskTool binds it" lost its referent');
        $guardSeam = self::bodyExcerpt(self::sourceOf('Backend/EngineBackend.php'), $guardRow[3], 3000);
        foreach ([$guardRow[1], $guardRow[2]] as $guardClass) {
            self::assertStringContainsString('register(new ' . $guardClass . '(', $guardSeam, "EngineBackend::{$guardRow[3]}() no longer registers {$guardClass} — the bullet names the wrong seam");
        }
        self::assertTrue(method_exists(Bootstrap::class, $gateRow[2]), "Bootstrap::{$gateRow[2]}() no longer exists — the bullet names the wrong seam");
        // C-TOOL-5.b widened 9000 -> 12000: the formatAuto arm added ~14 lines
        // to hooks(), and the gate-hook needle sits at the tail of the body.
        // PLG-1 P1 step 6 widened 12000 -> 16000: the trusted-bundle hooks loop
        // (D1 reversal) added ~45 lines ahead of the same tail needle; the body is
        // now 15898 bytes with the gate-hook call at 15253.
        $hooksBody = self::bodyExcerpt(self::sourceOf('Cli/Bootstrap.php'), $gateRow[2], 16000);
        foreach (['registerBuiltIns()', 'loadEntries(', 'new ' . $gateRow[1] . '('] as $needle) {
            self::assertStringContainsString($needle, $hooksBody, "Bootstrap::{$gateRow[2]}() no longer contains {$needle} — the ordering and gate claims lost their referent");
        }
        self::assertLessThan((int) strpos($hooksBody, 'loadEntries('), (int) strpos($hooksBody, 'registerBuiltIns()'), 'built-ins are no longer registered AHEAD of file entries — the page says the order is the point');
        self::assertLessThan((int) strpos($hooksBody, 'new ' . $gateRow[1] . '('), (int) strpos($hooksBody, 'loadEntries('), 'the gate hook no longer lands after file entries either — the precedence sentence inverted');
        self::assertSame(count(PermissionMode::cases()), $words[$gateRow[3]] ?? -1, 'the spelled gate-mode count no longer matches PermissionMode::cases()');
        self::assertStringNotContainsString('new ' . $jailRow[1] . '(', self::sourceOf('Hooks/HookManager.php'), 'the jail-root hook is now constructed inside the registrar — the page says an embedder must register it explicitly');
    }

    /**
     * E686 tranche-7 (AD, closing E353's decision by FOLD): the events table and
     * its dormancy paragraph. The spelled enum count, the one-dispatch-method-per
     * case claim, the wired attribution column (every cited `Class::method()` and
     * nothing else reaches each wired event in src/), the dash-row partition, the
     * no-call-site quartet versus the guarded trio, `src/ constructs that class
     * nowhere`, the lone `new TaskList(…)` leaving the dispatcher defaulted, and
     * `submit()` as the sole turn-hook caller — all re-derived from live code
     * (ref: E353, docs/HOOKS.md *Events*).
     */
    public function testHookEventsTableSurvivesTheLiveEnumAndDispatchSites(): void
    {
        $hooksRaw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');
        $words = ['three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'sixteen' => 16];
        $cases = HookEvent::cases();
        $caseNames = array_map(static fn (HookEvent $case): string => $case->name, $cases);

        $sectionStart = strpos($hooksRaw, '## Events');
        $sectionEnd = strpos($hooksRaw, 'The three team rows are');
        self::assertIsInt($sectionStart);
        self::assertIsInt($sectionEnd);
        $section = substr($hooksRaw, $sectionStart, $sectionEnd - $sectionStart);

        self::assertSame(1, preg_match('/defines (\w+):/', $section, $eleven), 'the enum count sentence moved — the table lost its head number');
        self::assertSame(count($cases), $words[$eleven[1]] ?? -1, 'the spelled event count no longer counts HookEvent::cases() — flip the word and the enum together (census-trio lesson)');
        foreach ($cases as $case) {
            self::assertTrue(
                method_exists(HookDispatcher::class, 'dispatch' . $case->name),
                'HookDispatcher no longer carries dispatch' . $case->name . '() — the page says it carries one for each',
            );
        }

        preg_match_all('/^\|(.+)\|\s*$/m', $section, $tableLines);
        $citations = [];
        $dashes = [];
        foreach ($tableLines[1] as $line) {
            $cells = array_map('trim', explode('|', $line));
            if (!str_starts_with($cells[0], '`')) {
                continue; // header
            }
            preg_match_all('/`(\w+)`/', $cells[0], $rowEvents);
            if (($cells[2] ?? '') === '—') {
                array_push($dashes, ...$rowEvents[1]);
                continue;
            }
            preg_match_all('/`([A-Za-z]+)::([a-zA-Z]+)\(\)`/', $cells[2], $pairs, PREG_SET_ORDER);
            self::assertNotEmpty($pairs, 'a non-dash row cites no Class::method() symbol — the attribution column changed shape');
            foreach ($rowEvents[1] as $event) {
                foreach ($pairs as $pair) {
                    $citations[$event][] = $pair[1] . '::' . $pair[2];
                }
            }
        }
        self::assertEqualsCanonicalizing($caseNames, array_merge(array_keys($citations), $dashes), 'the table no longer covers every HookEvent case exactly once');

        // Wired rows: the cited methods are EXACTLY where each event is reached.
        // An event HookManager has no method for is reached only through a
        // HookDispatcher (roadmap 4.6-2's team events and C6's workflow
        // quartet), so its origin is the dispatcher call rather than a
        // HookEvent case handed to the manager.
        foreach ($citations as $event => $cited) {
            $toolScoped = str_contains($event, 'ToolUse');
            $viaDispatcher = !method_exists(\SugarCraft\Code\Hooks\HookManager::class, lcfirst($event));
            $token = match (true) {
                $toolScoped => '->' . lcfirst($event) . '(',
                $viaDispatcher => '->dispatch' . $event . '(',
                default => 'HookEvent::' . $event,
            };
            $found = [];
            foreach (self::srcTexts() as $relative => $text) {
                if (str_starts_with($relative, 'src/Hooks/')) {
                    continue; // Hooks/ internals are the wiring the table describes, not the origin it cites
                }
                $cursor = 0;
                while (false !== ($pos = strpos($text, $token, $cursor))) {
                    $cursor = $pos + 1;

                    $found[] = self::citedDispatchScope($relative, $text) . '::' . self::enclosingMethodName($relative, $text, $pos);
                }
            }
            self::assertNotEmpty($found, "the table dispatches {$event} from cited code, but {$token} occurs nowhere in src/ any more");
            self::assertEqualsCanonicalizing($cited, $found, "docs/HOOKS.md's Dispatched-from column for {$event} no longer matches where {$token} is actually called in src/");
        }

        // The dispatcher paragraph (roadmap 4.6-2 wired the team events; C6
        // wired the workflow quartet the same way): every row is cited, the
        // seven it names are exactly the rows HookManager has no method for,
        // and each dispatch is guarded by a null check on its owner's
        // dispatcher. The team chain is the launch's — built from
        // HookManager::dispatcher() inside Bootstrap::hooks() and installed on
        // TeamManager there, nowhere else; the workflow chain is whatever the
        // engine's host handed it.
        $paraEnd = strpos($hooksRaw, 'What a **block**');
        self::assertIsInt($paraEnd);
        $para = self::markdownProse(substr($hooksRaw, $sectionEnd, $paraEnd - $sectionEnd));
        self::assertSame([], $dashes, 'a `—` row is back — the page says every event is dispatched, and the dispatcher paragraph has no dormant half any more');
        $viaDispatcherEvents = array_values(array_filter(
            $caseNames,
            static fn (string $event): bool => !str_contains($event, 'ToolUse') && !method_exists(\SugarCraft\Code\Hooks\HookManager::class, lcfirst($event)),
        ));
        preg_match_all('/`(\w+)`/', (string) strstr($section, '| `TeammateIdle`'), $teamRowEvents);
        self::assertSame(1, preg_match('/The three team rows are the ones raised outside a tool call/', $para), 'the team-rows sentence of the dispatcher paragraph moved');
        self::assertSame(1, preg_match('/The four workflow rows are raised by `(\w+)` on the same guarded-dispatch/', $para, $workflowRows), 'the workflow-rows sentence of the dispatcher paragraph moved');
        self::assertSame('WorkflowEngine', $workflowRows[1], 'the page names a different class as what raises the stage lifecycle events');
        self::assertTrue(class_exists(\SugarCraft\Code\Workflows\WorkflowEngine::class), 'WorkflowEngine vanished — the page still says it raises the four workflow rows');
        self::assertCount(7, $viaDispatcherEvents, 'the paragraph says SEVEN events bypass HookManager — three team rows and four workflow rows');
        foreach ($viaDispatcherEvents as $event) {
            self::assertArrayHasKey($event, $citations, "{$event} reaches only a HookDispatcher but its table row cites nothing");
            $fromWorkflowEngine = array_reduce(
                $citations[$event],
                static fn (bool $carry, string $pair): bool => $carry && str_starts_with($pair, 'WorkflowEngine::'),
                true,
            );
            if (!$fromWorkflowEngine) {
                self::assertContains($event, $teamRowEvents[1], "{$event} bypasses HookManager but is neither a team row nor a workflow row the paragraph is about");
            }
            foreach (self::srcOccurrences('$this->hookDispatcher->dispatch' . $event . '(') as [$relative, $pos]) {
                self::assertSame($fromWorkflowEngine ? 'WorkflowEngine.php' : 'TaskList.php', basename($relative), "{$event} is dispatched from somewhere other than the class the page names as raising it");
                self::assertMatchesRegularExpression('/hookDispatcher [!=]== null/', self::enclosingFunctionSlice($relative, $pos), "the {$event} dispatch lost its null-dispatcher guard — an owner built without a chain must raise nothing");
            }
        }
        self::assertSame(1, preg_match('/`(\w+)::(\w+)\(\)` hands\s+`HookManager::dispatcher\(\)` to `TeamManager::(\w+)\(\)`/', $para, $install), 'the install sentence of the dispatcher paragraph moved');
        self::assertTrue(method_exists(\SugarCraft\Code\Hooks\HookManager::class, 'dispatcher'), 'HookManager::dispatcher() vanished — the page says the team chain is built from it');
        self::assertTrue(method_exists(\SugarCraft\Code\Agents\TeamManager::class, $install[3]), "TeamManager::{$install[3]}() vanished — the page says the launch installs its chain there");
        $installs = self::srcOccurrences('TeamManager::' . $install[3] . '(');
        $installs = array_values(array_filter($installs, static fn (array $hit): bool => !str_contains(substr(self::srcTexts()[$hit[0]], max(0, $hit[1] - 6), 6), '@see')));
        self::assertCount(1, $installs, 'the launch chain is installed from more than one place, or from none — the page names exactly one');
        self::assertSame($install[1] . '::' . $install[2], basename($installs[0][0], '.php') . '::' . self::enclosingMethodName($installs[0][0], self::srcTexts()[$installs[0][0]], $installs[0][1]), 'the launch chain is installed from somewhere other than the method the page names');
        self::assertStringContainsString('->dispatcher()', self::enclosingFunctionSlice($installs[0][0], $installs[0][1]), 'the installed chain is no longer the launch manager\'s own dispatcher');
        self::assertSame(1, preg_match('/`HookDispatcher` also carries a method for `(\w+)`,\s+`(\w+)` and `(\w+)`; nothing calls those/', $para, $wiredAside), 'the aside on the dispatcher\'s methods for the HookManager events moved');
        foreach ([$wiredAside[1], $wiredAside[2], $wiredAside[3]] as $event) {
            self::assertArrayHasKey($event, $citations, "{$event} is named as wired through HookManager, but its table row is a dash");
            self::assertSame([], self::srcOccurrences('->dispatch' . $event . '('), "{$event} gained a HookDispatcher call site — the aside says nothing calls it");
        }
        $taskListHits = self::srcOccurrences('new TaskList(');
        self::assertCount(1, $taskListHits, 'a second production new TaskList appeared — the page says every Team passes the chain to ITS TaskList');
        self::assertSame('src/Agents/Team.php', $taskListHits[0][0], 'the lone new TaskList(…) moved off Team');
        $argText = self::balancedArguments(self::srcTexts()[$taskListHits[0][0]], $taskListHits[0][1] + \strlen('new TaskList('));
        self::assertStringContainsString('$hookDispatcher', $argText, 'Team no longer hands its TaskList the dispatcher — the team events would be raised through nothing');

        // Turn events: one dispatcher, reached from exactly the two methods the page
        // names — submitDraft()'s tail (C-SEC-8.d split it from submit()) and the
        // parked 85% route (audit 15b-01) — one call each.
        self::assertSame(1, preg_match('/`Chat::dispatchTurnHooks\(\)` is the only production dispatcher for both, reached\s+from `(\w+)\(\)` on every prompt, or from `(\w+)\(\)` instead/', $hooksRaw, $turn), 'the sole-dispatcher sentence no longer names its two reaching methods');
        $turnHits = self::srcOccurrences('->dispatchTurnHooks(');
        self::assertCount(2, $turnHits, 'dispatchTurnHooks() gained or lost a production call site — the page names exactly two');
        $turnCallers = array_map(
            static fn(array $hit): string => self::enclosingMethodName($hit[0], self::srcTexts()[$hit[0]], $hit[1]),
            $turnHits,
        );
        self::assertEqualsCanonicalizing([$turn[1], $turn[2]], $turnCallers, 'the turn hooks are no longer reached from the two methods the page names');

        // The documented divergence cites a real method; pin the symbol (E353 shape).
        self::assertSame(1, preg_match('/the strict\s*`HookEvent::(\w+)\(\)`\s*reading/', self::markdownProse($hooksRaw), $diverge), 'the divergence sentence no longer cites the HookEvent method it diverges from');
        self::assertTrue(method_exists(HookEvent::class, $diverge[1]), "HookEvent::{$diverge[1]}() vanished but the page still reads against it");
    }

    /**
     * E686 tranche-7 (AE, closing E353's decision by FOLD): the file-format and
     * exit-code sections of HOOKS.md. The seven entry keys against
     * HookConfig::ENTRY_KEYS, the delimiter alphabet against DELIMITERS, and the
     * four worked matcher results against REAL HookConfig::pattern() calls; the
     * four-arm match, its digits, and the exit table against the ScriptHook
     * constants and the live match block; plus the line-number retraction's own
     * staleness law (arm Y idiom).
     */
    public function testHookEntryAndExitSectionsSurviveTheirSources(): void
    {
        $hooksRaw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');
        $hooks = self::markdownProse($hooksRaw);
        $words = ['four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13];

        self::assertSame(1, preg_match('/Those (\w+) are the \*\*only\*\* keys an entry may carry/', $hooks, $six), 'the entry-key sentence lost its spelled count');
        $entryKeys = (new \ReflectionClassConstant(HookConfig::class, 'ENTRY_KEYS'))->getValue();
        self::assertSame(\count($entryKeys), $words[$six[1]] ?? -1, 'the spelled key count no longer counts HookConfig::ENTRY_KEYS — flip both together');
        $formatStart = strpos($hooksRaw, '## The file format');
        self::assertIsInt($formatStart);
        self::assertSame(1, preg_match('/```yaml\n(.*?)```/s', substr($hooksRaw, $formatStart), $fence), 'the format example lost its fenced block');
        preg_match_all('/^ {4,6}(?:- )?(\w+):/m', $fence[1], $shown);
        self::assertSame([], array_values(array_diff($shown[1], $entryKeys)), 'the YAML example demonstrates a key ENTRY_KEYS would refuse — "unrecognised key is refused" is a lie or the example moved');
        $firstEntryStart = strpos($fence[1], 'PreToolUse:');
        $secondEntryStart = strpos($fence[1], 'PostToolUse:');
        self::assertIsInt($firstEntryStart);
        self::assertIsInt($secondEntryStart);
        $exampleGroup = substr($fence[1], $firstEntryStart, $secondEntryStart - $firstEntryStart);
        preg_match_all('/^ {4,6}(?:- )?(\w+):/m', $exampleGroup, $full);
        // C-EXT-6.c: the keys an entry may carry turned into keys an entry may
        // carry PER TYPE, so one entry can no longer demonstrate all of them —
        // an `http` row that also wrote `command` is refused by the loader. The
        // example is therefore THREE `PreToolUse` entries (C-EXT-6.d added the
        // `prompt` kind and its two keys), and the claim stays as strong as it
        // was: the union of what they demonstrate is exactly the accepted set,
        // and the example is exactly those three entries. A third key added to
        // ENTRY_KEYS without the page showing it still lands here.
        self::assertSame(
            3,
            substr_count($exampleGroup, "\n    - "),
            'the format example no longer carries exactly the three entries (one per type) it demonstrates with',
        );
        self::assertEqualsCanonicalizing(
            $entryKeys,
            array_values(array_unique($full[1])),
            'the example entries no longer demonstrate every key the sentence counts',
        );
        self::assertStringContainsString('type: http', $exampleGroup, 'the example stopped showing the second entry type');
        self::assertStringContainsString('type: command', $exampleGroup, 'the example stopped showing the default entry type');
        self::assertStringContainsString('type: prompt', $exampleGroup, 'the example stopped showing the third entry type');

        self::assertSame(1, preg_match('/picks the first of `([^`]+)` that your pattern does not contain/', $hooks, $alphabet), 'the delimiter sentence no longer spells the alphabet in one code span');
        $delimiters = (new \ReflectionClassConstant(HookConfig::class, 'DELIMITERS'))->getValue();
        self::assertSame($delimiters, explode(' ', $alphabet[1]), 'the delimiter alphabet drifted from HookConfig::DELIMITERS — content AND order are the claim');

        // The four worked results, each side live: doc needle vs pattern() call.
        self::assertSame(1, preg_match("/holds no delimiter either, so it compiles to `([^`]+)`/", $hooks, $matchAll), 'the empty-matcher sentence moved — its worked result is the claim');
        self::assertSame($matchAll[1], HookConfig::pattern(''), "the page still says '' compiles to {$matchAll[1]}, but pattern() answers otherwise");
        self::assertSame(1, preg_match('/`matcher: \x27([^\x27]+)\x27` works/', $hooks, $slashed), 'the Read|Write/Edit example moved');
        $firstAbsent = null;
        foreach ($delimiters as $delimiter) {
            if (!str_contains($slashed[1], $delimiter)) {
                $firstAbsent = $delimiter;
                break;
            }
        }
        self::assertIsString($firstAbsent, 'the example matcher now contains every delimiter in the alphabet — the walk needs a new worked case');
        self::assertSame($firstAbsent . $slashed[1] . $firstAbsent . 'i', HookConfig::pattern($slashed[1]), 'pattern() no longer wraps in the first delimiter the matcher lacks');
        self::assertSame(1, preg_match('/Under a fixed `\/` delimiter it compiled to `([^`]+)`/', $hooks, $broken), 'the historical broken form vanished from the sentence that explains WHY the alphabet exists');
        self::assertNotSame(HookConfig::pattern($slashed[1]), $broken[1], 'the page still narrates the fixed-delimiter form as the bug, yet pattern() now produces exactly it');
        self::assertSame(1, preg_match('/`matcher: \x27(\S)\x27` becomes `([^`]+)`, PCRE refuses it/', $hooks, $globStar), 'the glob-instinct sentence moved');
        self::assertSame($globStar[2], HookConfig::pattern($globStar[1]), 'the wrapped glob form no longer equals pattern() of the single character the example names');
        self::assertFalse(@preg_match($globStar[2], 'anytool'), 'the page still says PCRE refuses the wrapped glob — but the pattern compiles now');
        self::assertSame(1, preg_match('/it lands on `([^`]+)`, which matches everything/', $hooks, $omission), 'the omitted-key sentence moved');
        self::assertSame(1, preg_match("/\[(\x27matcher\x27)\] \?\? \x27([^\x27]*)\x27/", self::bodyExcerpt(self::sourceOf('Hooks/HookConfig.php'), 'parse', 12000), $fallback), 'parse() no longer defaults a missing matcher with a ?? literal — the omission route changed shape');
        self::assertSame($omission[1], $fallback[2], 'the page still says an omitted matcher lands on ' . $omission[1] . ' — the live default moved');

        // The exit-code contract: match block, constants, and table rows.
        $scriptText = self::sourceOf('Hooks/ScriptHook.php');
        self::assertSame(1, preg_match('/with a (\w+)-arm `match`: `(\d+)`, `(\d+)`, `(\d+)`, and `default`/', $hooks, $arms), 'the four-arm sentence no longer names the count and all three digits in one breath');
        self::assertSame(1, preg_match('/return match \(\$exitCode\) \{(.*?)default =>/s', $scriptText, $block), 'ScriptHook no longer resolves the exit code through a match that defaults to deny');
        preg_match_all('/self::(EXIT_\w+) =>/', $block[1], $armNames);
        self::assertSame($words[$arms[1]] ?? -1, \count($armNames[1]) + 1, 'the spelled arm count no longer matches the live match block (EXIT_ arms plus default)');
        $armValues = array_map(static fn (string $name) => (string) (new \ReflectionClassConstant(ScriptHook::class, $name))->getValue(), $armNames[1]);
        self::assertSame([$arms[2], $arms[3], $arms[4]], $armValues, 'the digits in the four-arm sentence no longer ride the EXIT_ constants, in the order the match lists them');
        preg_match_all('/^\| `(\d+)` \| \*\*(allow|ask|modify)\*\*/m', $hooksRaw, $exitRows, PREG_SET_ORDER);
        self::assertCount(3, $exitRows, 'the exit table lost a verdict row — its digits and the constants are pinned pairwise');
        foreach ($exitRows as $row) {
            self::assertSame((int) $row[1], (int) (new \ReflectionClassConstant(ScriptHook::class, 'EXIT_' . strtoupper($row[2])))->getValue(), "the exit table still gives {$row[2]} code {$row[1]} — ScriptHook::EXIT_{$row[2]} moved");
        }
        self::assertStringContainsString('$this->executeStaged(', self::bodyExcerpt($scriptText, 'execute', 1500), 'the page attributes the verdict to execute(), which no longer delegates to the staging run where the match lives');
        self::assertSame(1, preg_match('/be printed, `line (\d+)`, had drifted by more than a hundred/', $hooks, $staleLine), 'the no-line-numbers-here retraction moved — its own staleness claim is the pin');
        $matchStart = strpos($scriptText, 'match ($exitCode)');
        self::assertIsInt($matchStart);
        self::assertGreaterThan((int) $staleLine[1] + 100, substr_count(substr($scriptText, 0, $matchStart), "\n") + 1, 'the retraction still claims the printed line had drifted by MORE than a hundred — the match moved back near it and the sentence now rots');
    }

    /**
     * E686 tranche-7 (AF, closing E353's decision by FOLD): the three runtime
     * sentences in HOOKS.md that restate constants or whole-tree absence — the
     * stream_select retry budget against ChildPump::SELECT_RETRIES (the hook's
     * child drains through ChildRun::run(), which pumps at ChildPump's default
     * budget since cc1-b2b), the sweep's
     * bare-temp prefix list against ToolIpcFiles::sweep()'s own constant list
     * (why sc-hook-ctx/ can never be swept, re-derived from the same values),
     * and the [exit-1] non-blocking marker against every src/ line outside the
     * dispatcher that reads it.
     */
    public function testHookDrainSweepAndMarkerSentencesSurviveTheirSources(): void
    {
        $hooksRaw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/HOOKS.md');
        $hooks = self::markdownProse($hooksRaw);
        $words = ['three' => 3, 'four' => 4, 'five' => 5, 'six' => 6];

        self::assertSame(1, preg_match('/retried up to (\d+) consecutive times/', $hooks, $retries), 'the EINTR ride-out sentence no longer states its budget');
        // ScriptHook's own retry budget left with its pump (cc1-b2b): the hook's
        // child drains through ChildRun::run(), which builds a ChildPump and
        // never overrides its select budget, so the figure is ChildPump's.
        $childRun = (string) file_get_contents((string) (new \ReflectionClass(\SugarCraft\Async\ChildRun::class))->getFileName());
        self::assertSame(1, preg_match('/ChildPump::new\(/', $childRun), 'ChildRun no longer drains through ChildPump, so the EINTR sentence must be re-read');
        self::assertStringNotContainsString('withSelectRetries(', $childRun, 'ChildRun now sets its own select budget, so the retry figure is no longer ChildPump::SELECT_RETRIES');
        self::assertSame((int) $retries[1], (int) (new \ReflectionClassConstant(\SugarCraft\Async\ChildPump::class, 'SELECT_RETRIES'))->getValue(), 'the retry figure drifted from ChildPump::SELECT_RETRIES');

        self::assertSame(1, preg_match('/matches only its (\w+) bare-temp prefixes \(([^)]+)\)/', $hooks, $sweep), 'the never-swept argument no longer counts and names the prefixes in one breath');
        $sweepBody = self::bodyExcerpt(self::sourceOf('Support/ToolIpcFiles.php'), 'sweep', 2400);
        self::assertSame(1, preg_match('/\$prefixes = \[(.*?)\n        \];/s', $sweepBody, $list), 'sweep() no longer builds a `$prefixes` map of constants — the prose cannot name what the code does not enumerate');
        preg_match_all('/(\w+)::(\w+)\s*=>/', $list[1], $constNames, PREG_SET_ORDER);
        $owners = [
            'self' => ToolIpcFiles::class,
            'ClaudeCodeInvocation' => 'SugarCraft\\Code\\Providers\\ClaudeCodeInvocation',
            'CodexInvocation' => 'SugarCraft\\Code\\Providers\\CodexInvocation',
        ];
        $prefixes = array_map(static function (array $pair) use ($owners): string {
            self::assertArrayHasKey($pair[1], $owners, "sweep() keys a prefix by {$pair[1]}:: — teach this guard the owner");

            return (string) (new \ReflectionClassConstant($owners[$pair[1]], $pair[2]))->getValue();
        }, $constNames);
        $cells = array_map(static fn (string $cell): string => trim($cell, " `\t"), explode(',', $sweep[2]));
        self::assertSame($words[$sweep[1]] ?? -1, \count($cells), 'the spelled prefix count no longer matches the live sweep() list');
        self::assertSame(\count($prefixes), \count($cells), 'the doc list and the sweep constant list stopped having one entry each');
        foreach ($prefixes as $i => $prefix) {
            self::assertSame($prefix . '*', $cells[$i], "prefix cell {$cells[$i]} no longer equals a ToolIpcFiles constant plus the star the sweep globs with");
            self::assertStringNotContainsString('/', $cells[$i], 'a sweep prefix gained a directory separator — "bare-temp" and the never-crossed-separator argument both rot');
        }
        self::assertSame(1, preg_match('/live in a `([^`]+)` directory inside the system temp/', $hooks, $ctxDir), 'the retained-overflow directory sentence moved');
        $dirName = (string) (new \ReflectionClassConstant(HookContextFiles::class, 'DIR_NAME'))->getValue();
        self::assertSame($dirName . '-<euid>/', $ctxDir[1], 'the page names a directory HookContextFiles no longer creates');
        foreach ($prefixes as $prefix) {
            self::assertFalse(str_starts_with($dirName, $prefix), 'the retained directory now shares a prefix with a swept temp family — nothing under it is safe from the sweep any more');
        }

        self::assertSame(1, preg_match('/no shipped `HookInterface` implementation emits that prefix/', $hooks, $marker), 'the [exit-1] absence claim moved — the whole non-blocking-path paragraph rests on it');
        $needle = '[exit-' . '1]';
        $commentMentions = 0;
        foreach (self::srcTexts() as $relative => $text) {
            if ($relative === 'src/Hooks/HookDispatcher.php') {
                continue; // the dispatcher RECOGNIZES the marker; that is its job
            }
            foreach (explode("\n", $text) as $line) {
                if (!str_contains($line, $needle)) {
                    continue;
                }
                $trimmed = ltrim($line);
                if (str_starts_with($trimmed, '*') || str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '#')) {
                    ++$commentMentions;
                    continue;
                }
                self::fail("{$relative} emits the {$needle} marker outside a comment — the dispatcher docblock and docs/HOOKS.md both claim no shipped implementation does");
            }
        }
        self::assertGreaterThan(0, $commentMentions, 'nothing in src/ even NAMES the marker in prose any more — the absence claim lost its witnesses and needs re-derivation, not silence');
    }

    /**
     * E686 tranche-7 (AG): SKILLS.md's paths-cell restates figures the src
     * already owns — the entry cap and byte cap against SkillPathNudge's private
     * constants, the class ceiling against live maxBytes() AND the docblock that
     * spells the same digit (cross-page family, dl arm S idiom), the eighth
     * against CALLER_BUDGET_DIVISOR, and the stated 1.375x against the exact
     * cap + cap/4 + cap/8 the Read and TruncatesOutput comments derive. The
     * inside-the-cap versus beside-the-cap split is pinned mechanically: Grep and
     * Glob subtract $nudgeCost, Read appends.
     */
    public function testSkillsPageNudgeSentenceDividesTheSameBudgetsAsTheTools(): void
    {
        $skillsRaw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SKILLS.md');
        self::assertSame(1, preg_match('/^\| `paths` \|.*$/m', $skillsRaw, $line), 'the paths row moved out of the frontmatter table — the nudge sentence lost its home');
        $cell = self::markdownProse($line[0]);
        $ordinals = ['quarter' => 4, 'third' => 3, 'half' => 2, 'eighth' => 8];

        self::assertSame(1, preg_match('/at most (\d+) entries, each at most (\d+) bytes/', $cell, $shape), 'the bounded-nudge sentence no longer states both caps in one breath');
        self::assertSame((int) (new \ReflectionClassConstant(SkillPathNudge::class, 'MAX_ENTRIES'))->getValue(), (int) $shape[1], 'the page still says at most this many entries — live MAX_ENTRIES moved');
        self::assertSame((int) (new \ReflectionClassConstant(SkillPathNudge::class, 'MAX_ENTRY_BYTES'))->getValue(), (int) $shape[2], 'the page still says this many bytes per entry — live MAX_ENTRY_BYTES moved');

        self::assertSame(1, preg_match('/the class ceiling of ([\d,]+) bytes is the whole bound/', $cell, $ceiling), 'the Edit/Write half of the depends-on-the-tool sentence lost its figure');
        $live = SkillPathNudge::maxBytes();
        self::assertSame($live, (int) str_replace(',', '', $ceiling[1]), 'SKILLS.md restates a class ceiling the live maxBytes() no longer computes');
        $nudgeSource = self::sourceOf('Skills/SkillPathNudge.php');
        self::assertSame(1, preg_match('/the ceiling is ([\d,]+) bytes against/', $nudgeSource, $sibling), 'the SkillPathNudge docblock no longer states the same ceiling — the two pages drift apart silently');
        self::assertSame((int) str_replace(',', '', $sibling[1]), $live, 'the src ceiling and the SKILLS.md ceiling no longer equal live maxBytes()');

        self::assertSame(1, preg_match('/`Grep` and `Glob` subtract it from their own `maxOutputBytes`, so it is spent INSIDE the cap/', $cell, $inside), 'the inside-the-cap half of the split moved');
        foreach (['Tools/BuiltIn/Grep.php', 'Tools/BuiltIn/Glob.php'] as $tool) {
            self::assertStringContainsString('maxOutputBytes - $nudgeCost', self::sourceOf($tool), basename($tool) . ' no longer subtracts the nudge cost from its own cap — INSIDE the cap is now a lie');
        }
        self::assertSame(1, preg_match('/`Read` takes an (\w+) BESIDE its cap \(hence its stated ([\d.]+)x/', $cell, $beside), 'the beside-the-cap half moved — word and digit are one claim');
        self::assertSame(SkillPathNudge::CALLER_BUDGET_DIVISOR, $ordinals[$beside[1]] ?? -1, 'the spelled share no longer equals the live CALLER_BUDGET_DIVISOR — flip word and constant together');
        $readSource = self::sourceOf('Tools/BuiltIn/Read.php');
        self::assertStringContainsString('$content .= "\n\n" . $nudge;', $readSource, 'Read no longer appends the nudge BESIDE the capped content — the beside-vs-inside split the page draws is gone');
        foreach (['Tools/BuiltIn/Edit.php', 'Tools/BuiltIn/Write.php'] as $tool) {
            self::assertStringContainsString('No budget passed, so', self::sourceOf($tool), basename($tool) . ' now passes a nudge budget — the page says the class ceiling is the whole bound there');
        }

        $truncateText = self::sourceOf('Tools/Concerns/TruncatesOutput.php');
        self::assertSame(1, preg_match('/intdiv\(\$maxOutputBytes, (\d+)\)/', self::bodyExcerpt($truncateText, 'instructionBudget', 400), $quarter), 'instructionBudget() no longer divides by a literal — the quarter the 1.375x sums over lost its referent');
        $cap = (int) (new \ReflectionClassConstant(TruncatesOutput::class, 'DEFAULT_MAX_OUTPUT_BYTES'))->getValue();
        $total = $cap + intdiv($cap, (int) $quarter[1]) + intdiv($cap, SkillPathNudge::CALLER_BUDGET_DIVISOR);
        self::assertSame(8 * $total, 11 * $cap, 'cap + quarter + eighth is no longer exactly 11/8 of the cap — every 1.375x on two pages rots at once');
        self::assertSame((float) $beside[2], $total / $cap, 'the SKILLS.md multiple is no longer the quotient of the three shares it names');
        self::assertSame(1, preg_match('/bounded at ([\d.]+)x \$maxBytes/', $readSource, $stated), 'the Read comment no longer states the total multiple');
        self::assertSame((float) $stated[1], (float) $beside[2], 'the src-stated multiple and the SKILLS.md restatement drifted apart');
        self::assertSame(1, preg_match('/so the stated total is \$maxBytes \+ (\d+)\/(\d+)/', $readSource, $fraction), 'the Read derivation no longer names its fraction');
        self::assertSame(1 / (int) $quarter[1] + 1 / SkillPathNudge::CALLER_BUDGET_DIVISOR, (int) $fraction[1] / (int) $fraction[2], 'the stated fraction is no longer the sum of the two shares the code divides by');
    }

    /**
     * E686 tranche-7 (AH): ENVIRONMENT.md's streaming table reports a measured
     * before/after, and the measured absolutes (36 ticks, 50 ms, the first
     * offset) stay free — but the preamble itself states the table's shape:
     * SIX tokens, 300 ms apart. Both columns are re-counted and their
     * successive deltas re-differenced against that spacing, so a half-updated
     * table reds instead of quietly lying (arm W's measured-sums idiom).
     */
    public function testEnvironmentPageStreamingTableKeepsItsOwnSpacing(): void
    {
        $env = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ENVIRONMENT.md'));
        self::assertSame(1, preg_match('/a wrapper emitting (\w+) tokens (\d+)ms apart/', $env, $claim), 'the probe preamble no longer states the token count and spacing the table rests on');
        $words = ['four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8];
        $tokens = $words[$claim[1]] ?? -1;
        self::assertGreaterThan(0, $tokens, "the spelled token count '{$claim[1]}' sits outside the pinned word map — extend it deliberately");
        $spacing = (float) $claim[2];

        self::assertSame(1, preg_match('/callback invocations \| (\d+, at [^|]+) \| (\d+, at [^|]+) \|/', $env, $row), 'the callback-invocations row changed shape — the before/after pair is what the preamble measures');
        self::assertStringContainsString('Measured on this tree', $env, 'the table lost its measurement label — free absolutes are licensed by it (arm AB law)');
        foreach ([$row[1], $row[2]] as $column => $cell) {
            self::assertSame(1, preg_match('/^(\d+), at /', $cell, $head), 'a column no longer leads with its invocation count');
            preg_match_all('/([0-9]+\.[0-9]+)s/', $cell, $stamps);
            $times = array_map('floatval', $stamps[1]);
            self::assertSame($tokens, (int) $head[1], 'the stated invocation count no longer equals the digit leading the list');
            self::assertCount($tokens, $times, 'the timestamp list no longer holds one entry per emitted token the preamble names');
            for ($i = 1; $i < \count($times); $i++) {
                self::assertLessThanOrEqual(10.0, abs(($times[$i] - $times[$i - 1]) * 1000 - $spacing), "consecutive stamps in column {$column} drifted more than 10 ms from the {$spacing}ms spacing the prose itself states");
            }
        }
    }

    /**
     * E686 tranche-8 (AI): the ARCHITECTURE maxSteps-ownership paragraph. This
     * tranche's first FALSE — every line-number anchor the paragraph carried
     * had rotted (and Runtime.php had grown a second doc-comment mention), so
     * the prose was corrected symbol-only per this page's own E686 rule. What
     * survives is checkable: every `maxSteps` mention in Runtime.php is a
     * comment, its constructor has no such parameter, the EngineBackend
     * default is 8, and the armed loop and the max(1, ...) clamp are literal
     * code the page quotes verbatim.
     */
    public function testArchitectureMaxStepsOwnershipParagraphSurvivesItsSymbols(): void
    {
        $arch = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ARCHITECTURE.md'));

        self::assertSame(
            1,
            preg_match('/It has no step counter — every\s+`maxSteps` mention inside `src\/Runtime\.php` sits in a doc-comment, and\s+`Runtime::__construct` takes no such parameter/', $arch),
            'the corrected no-counter sentence moved — rewrite the pin with it, and remember WHY the old line-numbered form was deleted (E686)',
        );
        foreach (['line 1433', 'lines 101-107', '(line 126)', 'EngineBackend.php:462'] as $rottenAnchor) {
            self::assertStringNotContainsString($rottenAnchor, $arch, "the rotted line-number anchor '{$rottenAnchor}' is back — this page cites symbols by name, never by line (E686)");
        }
        self::assertStringContainsString('every line-number anchor this paragraph carried had rotted', $arch, 'the corrective clause that licenses the de-anchored paragraph moved — an unpinned correction rots back (E633)');

        self::assertSame(
            1,
            preg_match('/`private readonly \?int \$maxSteps = (\d+)` is a constructor parameter of\s+`src\/Backend\/EngineBackend\.php`, and the bound it arms is the loop\s+`for \(\$step = 0; \$this->maxSteps === null \|\| \$step < \$this->maxSteps; \$step\+\+\)`/', $arch, $owner),
            'the ownership sentence no longer quotes the promoted parameter and its loop verbatim in one breath',
        );
        self::assertSame(
            (int) $owner[1],
            self::promotedParamDefault(EngineBackend::class, 'maxSteps'),
            'the page still states this default for EngineBackend::$maxSteps — the promoted default moved',
        );

        $engine = self::sourceOf('Backend/EngineBackend.php');
        self::assertStringContainsString('for ($step = 0; $this->maxSteps === null || $step < $this->maxSteps; $step++)', $engine, 'the quoted armed loop is no longer EngineBackend code — ownership moved back to Runtime?');
        self::assertStringContainsString('max(1, $maxSteps)', self::bodyExcerpt($engine, 'withMaxSteps'), 'withMaxSteps() no longer clamps with the literal the page quotes');
        self::assertStringContainsString('clamps its argument with `max(1, $maxSteps)`', $arch, 'the clamp sentence moved — its quoted literal and the code are pinned above');

        $runtimeText = self::sourceOf('Runtime.php');
        $all = substr_count($runtimeText, 'maxSteps');
        self::assertGreaterThan(0, $all, 'Runtime.php no longer mentions maxSteps at all — the doc-comment-only claim is vacuous, delete or rewrite the sentence');
        $inComments = 0;
        foreach (\PhpToken::tokenize($runtimeText) as $token) {
            if ($token->is(T_DOC_COMMENT) || $token->is(T_COMMENT)) {
                $inComments += substr_count($token->text, 'maxSteps');
            }
        }
        self::assertSame($all, $inComments, 'a maxSteps mention escaped into RUNTIME CODE in Runtime.php — the page says every mention is a comment and Runtime has no step counter');
        foreach ((new \ReflectionClass(Runtime::class))->getConstructor()->getParameters() as $param) {
            self::assertNotSame('maxSteps', $param->getName(), 'Runtime::__construct gained a maxSteps parameter — the step-less premise is gone');
        }
    }

    /**
     * E686 tranche-8 (AJ): the dependencies page counts its SugarCraft
     * siblings in a spelled word and names each one. The count and the name
     * set are re-derived from composer.json's require block.
     *
     * The second half used to pin a runtime/dev split - "sugar-pty's exclusion
     * is not an oversight" - and asserted the dev side was non-empty. It WAS
     * the oversight (crush_libs.md sugar-pty #5): `CapturesProcessOutput`
     * opened sugar-pty's (since deleted) `Pty` facade from `src/`, so a `--no-dev` install
     * leaned on sugar-core's transitive pin to keep interactive capture
     * working. The property that actually matters is the one that split was
     * standing in for, so that is what is pinned now: every sibling namespace
     * `src/` names in code (not comments, not strings) belongs to a package in
     * `require`. Measured: with sugar-pty back in require-dev this arm goes red
     * on `sugarcraft/sugar-pty`. Any sibling still in require-dev stays
     * barred from the page's runtime list.
     */
    public function testArchitectureSiblingRosterMatchesRuntimeRequiresAndSrcReach(): void
    {
        $arch = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ARCHITECTURE.md'));
        self::assertSame(
            1,
            preg_match('/([\w-]+) SugarCraft siblings: (.*?)\. `ext-sqlite3` is declared/s', $arch, $m),
            'the siblings sentence no longer runs from a spelled count through the named list into the ext-sqlite3 paragraph that follows',
        );
        $words = ['nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'twenty-one' => 21, 'twenty-two' => 22, 'twenty-three' => 23, 'twenty-four' => 24, 'twenty-five' => 25, 'twenty-eight' => 28];
        self::assertArrayHasKey($m[1], $words, "the spelled count '{$m[1]}' is outside the pinned word map — extend it deliberately");

        preg_match_all('/`(candy-[a-z]+|sugar-overlay|sugar-[a-z-]+)`/', $m[2], $named);
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        $required = array_values(array_map(
            static fn (string $package): string => substr($package, \strlen('sugarcraft/')),
            array_keys(array_filter($composer['require'], static fn (string $key): bool => str_starts_with($key, 'sugarcraft/'), \ARRAY_FILTER_USE_KEY)),
        ));

        self::assertCount($words[$m[1]], $required, 'the spelled sibling count no longer matches composer.json require entries');
        self::assertSame(count($required), count($named[1]), 'the page names a different number of siblings than composer requires');
        self::assertEqualsCanonicalizing($required, $named[1], 'the page\'s named sibling list and composer.json require no longer describe the same set');

        $devPackages = array_map(
            static fn (string $package): string => substr($package, \strlen('sugarcraft/')),
            array_keys(array_filter($composer['require-dev'] ?? [], static fn (string $key): bool => str_starts_with($key, 'sugarcraft/'), \ARRAY_FILTER_USE_KEY)),
        );
        foreach ($devPackages as $package) {
            self::assertNotContains($package, $named[1], "a require-dev sibling is now listed among the runtime siblings — either the page moved it or composer did");
        }

        // Namespace prefix => package, from every installed sibling's own
        // manifest — the same psr-4 map Composer's autoloader resolves by.
        $owners = [];
        foreach (glob(\dirname(__DIR__, 2) . '/vendor/sugarcraft/*/composer.json') ?: [] as $manifestPath) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, \JSON_THROW_ON_ERROR);
            foreach (array_keys($manifest['autoload']['psr-4'] ?? []) as $prefix) {
                $owners[rtrim((string) $prefix, '\\')] = (string) $manifest['name'];
            }
        }
        self::assertArrayHasKey('SugarCraft\\Core', $owners, 'no installed sibling manifest declares SugarCraft\\Core — the namespace→package map came back empty, so the reach arm below would be vacuous');

        $reached = [];
        $unowned = [];
        foreach (self::srcTexts() as $relative => $text) {
            foreach (\PhpToken::tokenize($text) as $token) {
                if (!$token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    continue;
                }
                if (preg_match('/^SugarCraft\\\\([A-Za-z0-9]+)\\\\/', ltrim($token->text, '\\'), $ns) !== 1 || $ns[1] === 'Code') {
                    continue;
                }
                $prefix = 'SugarCraft\\' . $ns[1];
                if (!isset($owners[$prefix])) {
                    $unowned[$prefix][$relative] = true;

                    continue;
                }
                $reached[$owners[$prefix]][$relative] = true;
            }
        }
        self::assertSame([], array_map(static fn (array $files): array => array_keys($files), $unowned), 'src/ names a SugarCraft namespace no installed sugarcraft/* package declares');
        self::assertArrayHasKey('sugarcraft/sugar-core', $reached, 'src/ no longer names SugarCraft\\Core in code — the token walk is broken, not the dependency');

        foreach ($reached as $package => $files) {
            self::assertArrayHasKey(
                $package,
                $composer['require'],
                "src/ (" . implode(', ', array_keys($files)) . ") uses {$package} but composer.json does not `require` it — a --no-dev or split-repo install would lose it",
            );
        }
    }

    /**
     * E686 tranche-8 (AK): the Sessions-and-state table, the `/bg` `/fork`
     * sentence, and this tranche's SECOND FALSE: "ext-sqlite3 is called by
     * nothing in src/" was refuted by TaskList's own `new \SQLite3` task
     * database, so the sentence was corrected to name the one real user. The
     * corrected shape is what gets pinned: code-level SQLite3 use, the store's
     * PDO type declaration, the composer declaration, doctor's pdo_sqlite
     * probe, and every table cell against its literal.
     *
     * ISS-083 grew a SECOND constructor on purpose: doctor's extension probe
     * builds an in-memory `new \SQLite3(':memory:')` so the CLI can SAY
     * ext-sqlite3 works rather than infer it from a name check. The roster
     * names both files, and the sentence pin became a two-spelling alternation
     * - the OLD (one-place) wording and the NEW (probe) wording - because the
     * docs page flips in closeout, not mid-lane. CLOSEOUT: when the page
     * carries the new sentence, collapse the alternation to the new arm alone.
     */
    public function testArchitectureSessionsTableAndSqliteSentenceSurviveTheirSources(): void
    {
        $archRaw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ARCHITECTURE.md');
        $arch = self::markdownProse($archRaw);

        self::assertStringNotContainsString('called by nothing in', $arch, 'the refuted claim is back — TaskList constructs \\SQLite3; see the corrected sentence this arm pins');
        $newSentence = '/`ext-sqlite3` is declared, and `src\/` constructs it in two places: `Agents\\\\TaskList`\'s task database and `doctor`\'s in-memory extension probe\. The session store reaches SQLite through\s+\*\*PDO\*\*; `doctor` reports `pdo_sqlite` and `ext-sqlite3` separately because the task list does not go through PDO./';
        self::assertSame(
            1,
            (int) preg_match($newSentence, $arch),
            'the corrected sqlite sentence moved a third way — the ISS-083 wording is the only shape allowed; pin the replacement here rather than deleting the guard',
        );

        $users = [];
        foreach (self::srcTexts() as $relative => $text) {
            $tokens = \PhpToken::tokenize($text);
            foreach ($tokens as $index => $token) {
                if (!$token->is(T_NEW)) {
                    continue;
                }
                $next = $tokens[$index + 1] ?? null;
                if ($next !== null && $next->is(T_WHITESPACE)) {
                    $next = $tokens[$index + 2] ?? null;
                }
                if ($next !== null && ($next->text === '\\SQLite3' || $next->text === 'SQLite3')) {
                    $users[$relative] = true;
                }
            }
        }
        self::assertSame(
            ['src/Agents/TaskList.php', 'src/Cli/DoctorChecks.php'],
            array_keys($users),
            'code-level `new \\SQLite3` moved beyond TaskList + doctor\'s ISS-083 probe — the sentence\'s "two places" counts this roster',
        );

        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('ext-sqlite3', $composer['require'], 'the page still says ext-sqlite3 is declared — composer stopped declaring it');
        self::assertStringContainsString("'pdo_sqlite'", self::sourceOf('Cli/DoctorChecks.php'), 'doctor no longer probes pdo_sqlite — the page\'s rationale sentence is a lie');
        self::assertSame('PDO', (new \ReflectionProperty(EnhancedSessionStore::class, 'pdo'))->getType()->getName(), 'the session store no longer reaches SQLite through PDO — which is what makes the doctor probe the right one');

        $tableStart = strpos($arch, '## Sessions and state');
        // Wildcard split deliberately: a glued `*` literal here would be
        // harvested as glob-shaped and drift the PathGlob corpus figure
        // (E686 tranche-7's M7 lesson).
        $tableEnd = strpos($arch, '`Background\Background' . '*' . '`');
        self::assertIsInt($tableStart);
        self::assertIsInt($tableEnd);
        $segment = substr($arch, $tableStart, $tableEnd - $tableStart);
        preg_match_all('/\| `([^`]+)` \| `([^`]+)`/', $segment, $rows, \PREG_SET_ORDER);
        self::assertCount(12, $rows, 'the sessions table no longer has its twelve directory/class rows');
        $orderedDirs = [
            '~/.candy-code/session.db',
            '~/.candy-code/session.db',
            '~/.candy-code/session.db',
            '~/.candy-code/memory/',
            '~/.candy-code/memory/.compaction-journal-<key>.jsonl',
            '~/.candy-code/teams/',
            '<root>/.candy-code/worktrees/',
            '~/.candy-code/subagents/',
            '~/.candy-code/mailboxes/',
            '<tmp>/sc_runtime_tool_<id>.board',
            '<workflowsPath>/.running/',
            '<tmp>/candy_code_bg_<uid>_index/',
        ];
        self::assertSame($orderedDirs, array_column($rows, 1), 'the table\'s directory column changed — re-derive each referent below before re-pinning');
        foreach ($rows as $row) {
            self::assertTrue(class_exists('SugarCraft\\Code\\' . $row[2]), "the table cites SugarCraft\\Code\\{$row[2]} which does not exist");
        }
        $bootstrap = self::sourceOf('Cli/Bootstrap.php');
        self::assertStringContainsString("configDir() . '/session.db'", $bootstrap, 'session.db is no longer the store file under the config dir — table cell drifted');
        self::assertStringContainsString("configDir() . '/memory'", $bootstrap, 'memory/ is no longer the store directory under the config dir — table cell drifted');
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS context_ledgers', self::sourceOf('Session/EnhancedSessionStore.php'), 'the session store no longer keeps a context_ledgers table — table row drifted');
        self::assertStringContainsString('->withTasks($todos->toArray())', self::sourceOf('Host/TranscriptStore.php'), 'the todo list is no longer saved into session_meta.tasks — table row drifted');
        self::assertStringContainsString("'/.compaction-journal-' . (\$home->projectKey() ?? 'shared') . '.jsonl'", self::sourceOf('Memory/CompactionJournal.php'), 'the compaction journal is no longer .compaction-journal-<key>.jsonl in the memory directory — table row drifted');
        self::assertStringContainsString("'~/.candy-code/teams'", self::sourceOf('Agents/TeamManager.php'), 'TeamManager no longer defaults to ~/.candy-code/teams — table cell drifted');
        self::assertStringContainsString("string \$basePath = '.candy-code/worktrees/'", self::sourceOf('Agents/WorktreeConfig.php'), 'WorktreeConfig no longer defaults to .candy-code/worktrees/ — table cell drifted');
        self::assertStringContainsString("\$path = rtrim(\$this->repoRoot, '/') . '/' . \$path;", self::sourceOf('Agents/WorktreeManager.php'), 'WorktreeManager no longer anchors a relative base at the project root — the table\'s <root> drifted');
        // Re-armed W7-E 2026-10-21 (S1b composition split): the tools() body
        // moved to LaunchContext (Bootstrap keeps the public delegate), so the
        // worktree-manager build it does now lives with the body.
        self::assertStringContainsString('WorktreeManager::new($taskRoot)', self::sourceOf('Cli/LaunchContext.php'), 'the tools builder no longer builds the launch\'s worktree manager on the tools\' root — table row drifted');
        self::assertSame('subagents', \SugarCraft\Code\Agents\Live\SubAgentTranscriptLog::DIR_NAME, 'the transcript log directory no longer spells subagents — table cell drifted');
        self::assertStringContainsString("'/.candy-code/' . self::DIR_NAME", self::sourceOf('Agents/Live/SubAgentTranscriptLog.php'), 'SubAgentTranscriptLog no longer roots its logs under ~/.candy-code — table cell drifted');
        self::assertSame('mailboxes', \SugarCraft\Code\Agents\Live\AgentInbox::DIR_NAME, 'the agent mailbox directory no longer spells mailboxes — table cell drifted');
        self::assertStringContainsString('\\dirname($logs) . \'/\' . self::DIR_NAME', self::sourceOf('Agents/Live/AgentInbox.php'), 'AgentInbox no longer keeps its mailboxes beside the transcript logs under ~/.candy-code — table cell drifted');
        self::assertStringContainsString("'/inbox.jsonl'", self::sourceOf('Agents/Mailbox.php'), 'a mailbox is no longer <agent>/inbox.jsonl — table cell drifted');
        self::assertSame(
            'sc_runtime_tool_<id>.board',
            \SugarCraft\Code\Support\ToolIpcFiles::RUNTIME_PREFIX . '<id>.' . \SugarCraft\Code\Agents\Board\Board::EXTENSION,
            'a batch board is no longer an sc_runtime_tool_<id>.board file — table cell drifted',
        );
        self::assertStringContainsString('ToolIpcFiles::reserve(ToolIpcFiles::RUNTIME_PREFIX, self::EXTENSION)', self::sourceOf('Agents/Board/Board.php'), 'a board is no longer reserved in the system temp dir under the runtime prefix the sweep reaps — table row drifted');
        self::assertStringContainsString('Board::forMembers(', self::bodyExcerpt(self::sourceOf('Runtime.php'), 'executeConcurrently', 40000), 'executeConcurrently() no longer creates the batch board — the row\'s "created before the batch forks" lost its referent');
        self::assertSame('.running', (new \ReflectionClassConstant('SugarCraft\Code\Workflows\WorkflowEngine', 'PAUSE_DIR'))->getValue(), 'the pause directory constant no longer spells .running — table cell drifted');
        self::assertSame(
            'candy_code_bg_<uid>_index',
            \SugarCraft\Code\Background\BackgroundSupervisor::IPC_DIR_PREFIX . '<uid>' . \SugarCraft\Code\Background\BackgroundSupervisor::INDEX_DIR_SUFFIX,
            'the session index directory no longer spells candy_code_bg_<uid>_index — table cell drifted',
        );

        self::assertSame(
            1,
            preg_match('/runs a task in a detached session \(`\/bg`, `\/fork`\)/', $arch),
            'the background-session sentence no longer names its two slash commands — check the registry below',
        );
        $slashNames = array_map(static fn (CommandSpec $spec): string => $spec->name, CommandRegistry::slashCommands());
        self::assertContains('bg', $slashNames, 'the page still cites /bg — the command left the registry');
        self::assertContains('fork', $slashNames, 'the page still cites /fork — the command left the registry');
    }

    /**
     * E686 tranche-8 (AL): the retention row quotes its own output sentence and
     * its own cap. The sentence is the cli.noticerow.retention_summary_other
     * catalogue row filled with the row's example figures, and 36500 is exactly 100×365. Three sites, one truth
     * (arm X's family idiom).
     */
    public function testEnvironmentRetentionRowQuotesTheLiveFormatAndCap(): void
    {
        $env = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ENVIRONMENT.md'));

        self::assertSame(
            1,
            preg_match('/The one-line summary \(`([^`]+)`\) is seeded into the transcript/', $env, $quote),
            'the retention row no longer quotes its transcript summary — the format it copies may have moved',
        );
        self::assertSame(
            1,
            preg_match('/^retention removed (\d+) unnamed (\w+) untouched for (\d+)\+ days \(ids on stderr\)$/', $quote[1], $parts),
            'the quoted summary no longer matches the shape the live format produces — update the example with the format',
        );
        self::assertSame(
            \SugarCraft\Code\Lang::t('cli.noticerow.retention_summary_other', ['count' => (int) $parts[1], 'days' => (int) $parts[3]]),
            $quote[1],
            'the row\'s example is no longer the live catalogue row filled with its own figures',
        );

        self::assertSame(
            1,
            preg_match('/values are capped at `(\d+)` \((\d+) years\)/', $env, $cap),
            'the cap sentence no longer states days and years together',
        );
        $maxDays = (int) (new \ReflectionClassConstant('SugarCraft\Code\Session\SessionStore', 'MAX_RETENTION_DAYS'))->getValue();
        self::assertSame($maxDays, (int) $cap[1], 'the row still caps at this many days — live MAX_RETENTION_DAYS moved');
        self::assertSame((int) $cap[2] * 365, $maxDays, "the '(N years)' gloss is no longer the day cap divided by 365");

        self::assertSame(
            1,
            preg_match('/`CANDY_CODE_SESSION_RETENTION_DAYS` \| `(\d+)` — retention is/', $env, $off),
            'the unset-default cell no longer states the off value',
        );
        self::assertSame(0, (int) $off[1], 'the row still says 0 means off — if the default moved, so did this claim\'s referent');
    }

    /**
     * E686 tranche-8 (AM): ENVIRONMENT's per-var rows for the two HTTP bounds
     * and ARCHITECTURE's parenthetical restatement of the parallel deadline.
     * 15.0/0.001 belong to HttpClientDefaults (arm A only ever pinned the SRC
     * sentences), and the 90 on both doc pages must equal Runtime's constant.
     */
    public function testEnvironmentTimeoutRowsQuoteTheirOwnConstants(): void
    {
        $env = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ENVIRONMENT.md'));
        $arch = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ARCHITECTURE.md'));

        self::assertSame(
            1,
            preg_match('/`CANDY_CODE_CONNECT_TIMEOUT` \| `([\d.]+)` seconds/', $env, $connect),
            'the connect-timeout row no longer leads with its default seconds figure',
        );
        self::assertSame(
            (float) (new \ReflectionClassConstant('SugarCraft\Code\Providers\Concerns\HttpClientDefaults', 'CONNECT_TIMEOUT_SECONDS'))->getValue(),
            (float) $connect[1],
            'the row still defaults to this many seconds — live CONNECT_TIMEOUT_SECONDS moved',
        );

        self::assertSame(
            1,
            preg_match('/anything below `([\d.]+)`, fall back to the default/', $env, $floor),
            'the fractional-floor sentence moved — the floor it names guards MIN_CONNECT_TIMEOUT_SECONDS',
        );
        self::assertSame(
            (float) (new \ReflectionClassConstant('SugarCraft\Code\Providers\Concerns\HttpClientDefaults', 'MIN_CONNECT_TIMEOUT_SECONDS'))->getValue(),
            (float) $floor[1],
            'the row\'s floor is no longer MIN_CONNECT_TIMEOUT_SECONDS',
        );

        self::assertSame(
            1,
            preg_match('/`CANDY_CODE_PARALLEL_TOOL_DEADLINE` \| `(\d+)` seconds/', $env, $deadlineRow),
            'the parallel-deadline row no longer states its default in seconds',
        );
        self::assertSame(
            1,
            preg_match('/`CANDY_CODE_PARALLEL_TOOL_DEADLINE` \((\d+)s\)/', $arch, $deadlineArch),
            'the parallel-dispatch paragraph no longer restates the deadline in parentheses',
        );
        $live = (int) (new \ReflectionClassConstant(Runtime::class, 'PARALLEL_TOOL_DEADLINE_SECONDS'))->getValue();
        self::assertSame($live, (int) $deadlineRow[1], 'the ENVIRONMENT row\'s deadline drifted from Runtime::PARALLEL_TOOL_DEADLINE_SECONDS');
        self::assertSame($live, (int) $deadlineArch[1], 'the ARCHITECTURE restatement drifted from the constant the env row also quotes — cross-page family (arm S idiom)');
        self::assertStringContainsString("'parallelToolDeadlineSeconds'", self::sourceOf('Backend/EngineBackend.php'), 'the config-key fallback the row promises is no longer read at launch');
    }

    /**
     * m12 (DEF-B): the SETTINGS.md dead-seat sentence for `chatToolTimeoutSeconds`
     * says the key's only reader sits on a dispatch production never enters. The
     * census below is the keystone — it re-derives the dormancy live, so wiring
     * `Chat::registerTool()` anywhere reddens this arm alongside the disclosure it
     * polices, instead of letting the page quietly go false.
     */
    public function testTheChatToolTimeoutRowDisclosesItsDeadSeat(): void
    {
        $key = (new \ReflectionClassConstant('SugarCraft\Code\Tools\ToolLimits', 'PARALLEL_TIMEOUT_KEY'))->getValue();
        self::assertSame('chatToolTimeoutSeconds', $key, 'the key the dead-seat disclosure names is no longer the one src registers');

        $settings = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SETTINGS.md'));
        self::assertMatchesRegularExpression(
            '/One roster key now sits at a dead seat: `' . preg_quote((string) $key, '/') . '` is read only by `Chat::waitForToolChildrenAsync\(\)`/',
            $settings,
            'SETTINGS.md lost the dead-seat sentence for `' . $key . '` — the row now overstates what the key does'
        );
        self::assertStringContainsString(
            'the live bound for parallel tools is `parallelToolDeadlineSeconds`',
            $settings,
            'the dead-seat sentence no longer names the live lever beside it — readers are left without a way out'
        );

        $callers = [];
        foreach (self::everySourceFileIn(\dirname(__DIR__, 2), ['src', 'bin']) as $relative => $path) {
            $code = self::codeOnly((string) file_get_contents($path));
            if (str_contains($code, '->registerTool(') || str_contains($code, '::registerTool(')) {
                $callers[] = $relative;
            }
        }
        self::assertSame(
            [],
            $callers,
            'Chat::registerTool() gained a production caller (' . implode(', ', $callers) . ') — the chat-native dispatch is alive, and the SETTINGS.md dead-seat disclosure must be re-derived'
        );
    }

    public function testTheParallelDeadlineCeilingIsDisclosedInNumbers(): void
    {
        $turnIdle = (int) (new \ReflectionClassConstant(EngineBackend::class, 'COMPLETE_TIMEOUT_SECONDS'))->getValue();
        $deadline = (int) (new \ReflectionClassConstant(Runtime::class, 'PARALLEL_TOOL_DEADLINE_SECONDS'))->getValue();

        $settings = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SETTINGS.md'));
        self::assertSame(1, preg_match(
            '/re-read without always being honoured: it applies only strictly below `turnIdleTimeoutSeconds` \((\d+) seconds by default\), and a configured value at or past that ceiling is neither refused at save nor announced — the reader falls back to the documented default of (\d+) seconds/',
            $settings,
            $pair
        ), 'SETTINGS.md lost the ceiling-pairing disclosure for `parallelToolDeadlineSeconds` — the fallback the reader performs would be silent again');
        self::assertSame($turnIdle, (int) $pair[1], 'the disclosed turn-idle ceiling drifted from EngineBackend::COMPLETE_TIMEOUT_SECONDS');
        self::assertSame($deadline, (int) $pair[2], 'the disclosed fallback drifted from Runtime::PARALLEL_TOOL_DEADLINE_SECONDS');

        self::assertStringContainsString(
            'honourableDeadline',
            self::sourceOf('Backend/EngineBackend.php'),
            'the rejecter the disclosure describes is gone from the reader — the pairing sentence would then overstate the mechanism'
        );
    }

    /**
     * E686 tranche-8 (AN): three ENVIRONMENT roster sentences. The deprecated
     * aliases table counts itself against the two legacy names src still
     * pairs; the permission-mode cell enumerates exactly the live enum values;
     * and the DEBUG_COMMANDS row's "five ... the two ... the per-file ... and
     * the control-plane" decomposition is re-counted from CommandLoader's own
     * report sites.
     */
    public function testEnvironmentAliasAndModeListsDivideTheirRosters(): void
    {
        $envRaw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ENVIRONMENT.md');
        $env = self::markdownProse($envRaw);
        $words = ['two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8];

        self::assertSame(1, preg_match('/for the (\w+) that briefly differed/', $env, $pair1), 'the app-variables preamble no longer previews the alias count');
        self::assertSame(1, preg_match('/^(\w+) app variables originally carried an underscore/m', $envRaw, $pair2), 'the aliases section no longer opens with its own count');
        preg_match_all('/^\| `(SUGAR_CRUSH_[A-Z_]+)` \| `(SUGARCRUSH_[A-Z_]+)` \|/m', $envRaw, $table, \PREG_SET_ORDER); // @rename-keep
        self::assertCount($words[$pair1[1]] ?? -1, $table, 'the spelled "briefly differed" count no longer matches the table — flip word and rows together');
        self::assertSame($words[$pair1[1]] ?? -1, $words[strtolower($pair2[1])] ?? -2, 'the preamble and the section header state different alias counts');
        self::assertCount(2, $table, 'the alias table grew — this arm\'s word maps cover it, but the src pairing scan below must gain the pair too');
        foreach ($table as $row) {
            self::assertSame('SUGAR' . substr($row[1], \strlen('SUGAR_')), $row[2], 'the canonical column is no longer the legacy name with CRUSH_ folded out');
        }

        $legacy = [];
        foreach (self::srcTexts() as $text) {
            preg_match_all("/'(SUGAR_CRUSH_[A-Z_]+)'/", $text, $hits); // @rename-keep
            $legacy = array_merge($legacy, $hits[1]);
        }
        $legacy = array_values(array_unique($legacy));
        self::assertEqualsCanonicalizing(array_column($table, 1), $legacy, 'src\'s legacy SUGAR_CRUSH_* spellings and the table\'s deprecated column drifted apart');
        foreach ($table as $row) {
            self::assertNotEmpty(self::srcOccurrences("'{$row[2]}', '{$row[1]}'"), "src no longer reads {$row[1]} as a fallback beside {$row[2]} — the alias stopped working or moved shape");
        }

        self::assertSame(
            1,
            preg_match('/The launch\'s permission mode: (.+?)\. Same vocabulary/', $env, $modes),
            'the permission row no longer enumerates the mode vocabulary inline',
        );
        preg_match_all('/`([a-z-]+)`/', $modes[1], $listed);
        $live = array_map(static fn (PermissionMode $mode): string => $mode->value, PermissionMode::cases());
        self::assertEqualsCanonicalizing($live, $listed[1], 'the permission row\'s vocabulary is no longer exactly PermissionMode::cases()');

        self::assertSame(
            1,
            preg_match('/`CommandLoader`\'s (\w+) refusal and announcement lines back on stderr: the (\w+) tier-directory refusals, the per-file containment skip, the per-file parse failure, the per-file unnamed-bundle skip, the control-plane name refusal, the refused built-in shadow, and the accepted built-in override/', $env, $refusals),
            'the DEBUG_COMMANDS row no longer decomposes its eight lines in one breath',
        );
        $loader = self::sourceOf('Commands/CommandLoader.php');
        $reported = substr_count($loader, '$this->report(');
        self::assertSame($words[$refusals[1]] ?? -1, $reported, 'the row\'s spelled total no longer counts CommandLoader\'s report() sites');
        $perFile = substr_count($loader, '$this->skippedFiles[');
        self::assertSame(3, $perFile, 'the three per-file refusals are no longer the three skippedFiles sinks — recount the decomposition');
        self::assertSame(2, substr_count($loader, '$this->refusedDirectories['), 'the tier-directory half is no longer the two refusedDirectories sinks');
        self::assertSame($words[$refusals[2]] ?? -2, substr_count($loader, '$this->refusedDirectories['), 'the row\'s spelled tier-directory count no longer matches the refusedDirectories sinks');
        self::assertSame(
            1,
            preg_match('/(\w+) of the eight are paired with a collector.*?more are per-file/s', $env, $splitDoc),
            'the collector/per-file split sentence moved — its numbers ride the same eight sites',
        );
        $announced = substr_count($loader, '$this->overrides[$name] = ');
        self::assertSame(1, $announced, 'the override announcement is the eighth report site and the row names it as such');
        self::assertSame($reported - $perFile - $announced, $words[strtolower($splitDoc[1])] ?? -3, 'the drained count is no longer report sites minus per-file minus the uncollected announcement');
        self::assertSame(1, preg_match('/(\w+) more are per-file.*?and are collected on `CommandLoader::skippedFiles\(\)`/s', $env, $perFileDoc), 'the per-file half no longer states its count beside its sink');
        self::assertSame($perFile, $words[strtolower($perFileDoc[1])] ?? -2, 'the spelled per-file count drifted from the skippedFiles sinks');
        self::assertStringContainsString('Four of the eight', $loader, 'the class docblock\'s own "four of the eight" agreement with the row is gone');
    }

    /**
     * E686 tranche-8 (AO): ENVIRONMENT's provider row restates the repo's own
     * shipped dev fixture — name, URL, model, no-auth, effort vocabulary and
     * templateKwargs policy — every one of them readable from
     * .candy-code/config.dev.json and SglangProvider's sanitizer constants.
     */
    public function testEnvironmentDevSglangRowMatchesTheShippedConfigFile(): void
    {
        $env = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ENVIRONMENT.md'));
        $config = json_decode((string) file_get_contents(\dirname(__DIR__, 2) . '/.candy-code/config.dev.json'), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame(
            1,
            preg_match('/declared in the `\.candy-code\/config\.dev\.json` that ships inside the candy-code package \(the repo\'s copy declares `([^`]+)`\)\. That block points at `([^`]+)` serving `([^`]+)` with no auth/', $env, $row),
            'the row no longer names the shipped provider, its URL and its model in one breath',
        );
        $name = $row[1];
        self::assertSame('sglang', $config['providers'][$name]['type'] ?? null, "the row's block {$name} is no longer an sglang provider in the shipped file");
        self::assertSame($row[2], $config['providers'][$name]['baseUrl'] ?? null, 'ENVIRONMENT restates a baseUrl the shipped config.dev.json no longer holds');
        self::assertSame($row[3], $config['providers'][$name]['model'] ?? null, 'ENVIRONMENT restates a served model the shipped config.dev.json no longer names');
        self::assertArrayHasKey('apiKey', $config['providers'][$name], 'the row still says "with no auth" — the shipped file dropped the explicit null the no-auth reading rests on');
        self::assertNull($config['providers'][$name]['apiKey'], 'the row still says "with no auth" — the shipped file gained a key');
        self::assertSame($name, $config['defaultProvider'] ?? null, 'the row presents this block as the repo\'s shipped default provider — defaultProvider moved');

        self::assertSame(
            1,
            preg_match('/sanitized per request into the template\'s exact vocabulary — `xhigh` \(default\), `medium`, `low`, nothing else/', $env),
            'the effort-vocabulary sentence moved — it ties the page to the sanitizer\'s accepted set and default',
        );
        $templateEfforts = (new \ReflectionClassConstant(SglangProvider::class, 'QWEN3_NEXT_TEMPLATE_EFFORTS'))->getValue();
        self::assertEqualsCanonicalizing(['xhigh', 'medium', 'low'], $templateEfforts, 'the template vocabulary the page spells is no longer the sanitizer\'s accepted set');
        $shippedEffort = $config['providers'][$name]['reasoningEffort'] ?? null;
        self::assertSame(
            (new \ReflectionClassConstant(SglangProvider::class, 'QWEN3_NEXT_REASONING_EFFORT'))->getValue(),
            $shippedEffort,
            'the row calls xhigh the default on both sides — shipped file and sanitizer constant no longer agree',
        );

        self::assertSame(
            1,
            preg_match('/shipped policy is `\{"preserve_thinking": (true|false)\}`/', $env, $policy),
            'the preserve_thinking sentence lost its figure — it restates the shipped templateKwargs verbatim',
        );
        self::assertSame($policy[1] === 'true', ($config['providers'][$name]['templateKwargs']['preserve_thinking'] ?? null), 'the page\'s shipped policy is no longer the shipped file\'s');
    }

    /**
     * E686 tranche-8 (AP): the eleven-slot system-prompt list. The live method
     * appends conditionally ("a session that qualifies none of the optional
     * ones assembles fewer" — the page itself refuses to pin 11 to a runtime
     * count), so what IS pinned is the list's own arithmetic — spelled word,
     * item count, sequential ordinals — and the layer roster is DERIVED FROM
     * THE PROSE, not hand-typed beside it: every class-shaped backtick cite in
     * the list must resolve to a declared type, and every roster symbol must
     * still be cited (r71 review M10: a prose rename survived the hand-typed
     * existence checks — the doc could lie about a layer and nothing reddened).
     */
    public function testArchitectureSystemPromptSlotsCountTheirOwnList(): void
    {
        $archRaw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ARCHITECTURE.md');
        $start = strpos($archRaw, '### The system prompt, in assembly order');
        self::assertIsInt($start, 'the assembly-order heading moved — the eleven-slot paragraph lost its home');
        $end = strpos($archRaw, 'Item 11 is what makes', $start);
        self::assertIsInt($end, 'the follow-up paragraphs moved — the ordinals they cite stop being checkable');
        $segment = substr($archRaw, $start, $end - $start);

        self::assertSame(1, preg_match('/sections — (\w+) slots/', $segment, $word), 'the paragraph no longer spells its slot count beside the word "slots"');
        $words = ['nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13];
        self::assertArrayHasKey($word[1], $words, "the spelled slot count '{$word[1]}' is outside the pinned word map — extend it deliberately");

        preg_match_all('/^(\d+)\. /m', $segment, $ordinals);
        self::assertSame(range(1, $words[$word[1]]), $ordinals[1] === [] ? [] : array_map('intval', $ordinals[1]), 'the numbered list is no longer exactly 1..N with N the spelled slot count');
        self::assertSame(1, preg_match('/^' . $words[$word[1]] . '\. `EnvironmentBlock` LAST/m', $segment), 'the last item is no longer EnvironmentBlock LAST — the volatility-last ordering claim rots with it');

        // The roster is the doc's own vocabulary: the short symbol as the list
        // backticks it => the declared type it must resolve to. Every
        // class-shaped cite (optional ::method and () included) is checked both
        // ways below — cited-but-unknown is a prose rename, roster-but-uncited
        // is a prose deletion; either one stops the arm by name.
        $layers = [
            'Runtime' => 'SugarCraft\Code\Runtime',
            'MaximsSection' => 'SugarCraft\Code\Context\Sections\MaximsSection',
            'PromptGuidance' => 'SugarCraft\Code\Tools\PromptGuidance',
            'RepoMapBlock' => 'SugarCraft\Code\Context\RepoMapBlock',
            'SymbolMapBlock' => 'SugarCraft\Code\Context\SymbolMapBlock',
            'EngineBackend' => 'SugarCraft\Code\Backend\EngineBackend',
            'RuleLoader' => 'SugarCraft\Code\Context\RuleLoader',
            'InstructionFileLoader' => 'SugarCraft\Code\Context\InstructionFileLoader',
            'PromptFence' => 'SugarCraft\Code\Context\PromptFence',
            'MemoryBlock' => 'SugarCraft\Code\Context\MemoryBlock',
            'SkillMatcher' => 'SugarCraft\Code\Skills\SkillMatcher',
            'PlanModeSection' => 'SugarCraft\Code\Context\Sections\PlanModeSection',
            'EnvironmentBlock' => 'SugarCraft\Code\Context\EnvironmentBlock',
        ];

        preg_match_all('/`([A-Z][A-Za-z0-9]*)((?:::[A-Za-z_][A-Za-z0-9_]*)?)(?:\(\))?`/', $segment, $cites, PREG_SET_ORDER);
        self::assertNotEmpty($cites, 'the assembly list backticks not one class-shaped symbol — the derive-from-text binding has nothing left to check');
        $cited = [];
        foreach ($cites as $cite) {
            self::assertArrayHasKey($cite[1], $layers, "the assembly list cites `{$cite[1]}` as a layer — no declared type answers to that name (the prose renamed it, or invented it)");
            self::assertTrue(
                interface_exists($layers[$cite[1]]) || class_exists($layers[$cite[1]]),
                "a layer the assembly list names by symbol ({$layers[$cite[1]]}) no longer exists"
            );
            if ($cite[2] !== '') {
                $citedMethod = ltrim($cite[2], ':');
                self::assertTrue(method_exists($layers[$cite[1]], $citedMethod), "the assembly list cites {$cite[1]}::{$citedMethod}() — the code declares no such method");
            }
            $cited[$cite[1]] = true;
        }
        foreach (array_keys($layers) as $symbol) {
            self::assertArrayHasKey($symbol, $cited, "the assembly list stopped naming {$symbol} — the roster the arm derives from the prose lost a layer");
        }
        self::assertTrue(method_exists('SugarCraft\Code\Skills\SkillMatcher', 'listForPrompt'), 'item 11 cites SkillMatcher::listForPrompt() which is gone');
        self::assertTrue(method_exists(Runtime::class, 'basePrompt'), 'item 1 is the base instructions — Runtime::basePrompt() is gone');
        self::assertTrue(class_exists('SugarCraft\Code\Tools\BuiltIn\SkillTool'), 'the Skill tool that item 11 exists to advertise no longer exists');
    }

    /**
     * E686 tranche-8 (AR): three ARCHITECTURE engine/TUI digits the earlier
     * arms left standing free of doc-page pins — the 64 MiB frame cap, the
     * 100 ms reap window, and the 80-column split threshold — plus the split
     * doc-block's own division arithmetic (its 26/53 are quoted from the
     * constants in that same comment).
     */
    public function testArchitectureEngineAndSplitDigitsSurviveTheirConstants(): void
    {
        $arch = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ARCHITECTURE.md'));

        self::assertSame(1, preg_match('/A frame is capped at (\d+) MiB/', $arch, $frame), 'the frame-cap bullet no longer states its MiB figure');
        $frameCap = (int) (new \ReflectionClassConstant(EngineBackend::class, 'MAX_FRAME_BYTES'))->getValue();
        self::assertSame((int) $frame[1] * 1024 * 1024, $frameCap, 'the page still caps a frame at this many MiB — live MAX_FRAME_BYTES moved');
        self::assertSame(
            $frameCap,
            (int) (new \ReflectionClassConstant('SugarCraft\McpClient\StdioMcpServer', 'MAX_FRAME_BYTES'))->getValue(),
            'the library transport no longer restates the ceiling EngineBackend owns — the family the docblock promises split',
        );

        self::assertSame(1, preg_match('/bounded (\d+) ms `WNOHANG` poll/', $arch, $reap), 'the reap bullet no longer states its millisecond budget');
        $attempts = (int) (new \ReflectionClassConstant(Runtime::class, 'REAP_ATTEMPTS'))->getValue();
        $micros = (int) (new \ReflectionClassConstant(Runtime::class, 'REAP_POLL_MICROSECONDS'))->getValue();
        self::assertSame((int) $reap[1], intdiv($attempts * $micros, 1000), 'the stated WNOHANG ceiling is no longer Runtime REAP_ATTEMPTS × REAP_POLL_MICROSECONDS');

        self::assertSame(1, preg_match('/the terminal is at least (\d+)\s+columns/', $arch, $split), 'the split sentence no longer states its minimum width');
        $renderer = new \ReflectionClass('SugarCraft\Code\Tui\Renderer');
        self::assertSame((int) $split[1], (int) $renderer->getConstant('SPLIT_MIN_TOTAL_COLS'), 'the documented split threshold drifted from SPLIT_MIN_TOTAL_COLS');
        $tui = self::sourceOf('Tui/Renderer.php');
        self::assertSame(
            1,
            preg_match('/intdiv\(80, 3\) = (\d+)` for the agent column.*?80 - (\d+) - 1 = (\d+)/s', $tui, $math),
            'the split doc-block no longer works its own division arithmetic — the 80 inside it is a second quote of the constant',
        );
        self::assertSame(80, (int) $renderer->getConstant('SPLIT_MIN_TOTAL_COLS'), 'the doc-block still computes with a literal 80 while the constant is something else');
        self::assertSame(intdiv(80, 3), (int) $math[1], 'the doc-block quotient is no longer intdiv(80, 3)');
        self::assertSame((int) $math[1], (int) $math[2], 'the subtraction repeats a different agent-column width than the division above it');
        self::assertSame(80 - (int) $math[1] - 1, (int) $math[3], 'the shell band is no longer total minus agent minus one gutter');
        self::assertGreaterThanOrEqual((int) $renderer->getConstant('SPLIT_MIN_AGENT_COLS'), (int) $math[1], 'the agent column fell under SPLIT_MIN_AGENT_COLS — the doc-block asserts the split fits at 80 and it no longer does');
        self::assertGreaterThanOrEqual((int) $renderer->getConstant('SPLIT_MIN_BAND_COLS'), (int) $math[3], 'the band fell under SPLIT_MIN_BAND_COLS — same premise, other side');
    }

    /**
     * E686 tranche-9 (AS): the SKILLS.md tier counts and the merge orders the
     * page's precedence paragraphs state are re-counted from the walks they
     * cite — three native directory calls in priority order in
     * {@see SkillLoader::manifestTiers()} (folded by loadAllManifests()), seven
     * foreign tree suffixes across the three discoverers in
     * {@see ForeignSkillDiscovery}, the tier-first, then
     * spec/claude/opencode/native registration order in
     * {@see SkillManager::loadAll()} (audit 15d-03(b)),
     * and the user-after-project append inside tiers().
     */
    public function testSkillsPageTierCountsMatchTheWalksTheyCite(): void
    {
        $skills = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SKILLS.md'));
        $bold = \chr(42) . \chr(42);

        self::assertSame(
            1,
            preg_match('/walks ' . \preg_quote($bold, '/') . 'three' . \preg_quote($bold, '/') . ' native locations; a separate discovery class walks ' . \preg_quote($bold, '/') . 'seven' . \preg_quote($bold, '/') . ' foreign ones/', $skills),
            'the opening sentence no longer states both tier counts in one breath — re-pin with the prose, do not delete it',
        );
        $wordNumbers = ['three' => 3, 'seven' => 7];

        $loader = self::sourceOf('Skills/SkillLoader.php');
        $tiersBody = self::bodyExcerpt($loader, 'manifestTiers', 1500);
        self::assertSame(
            3,
            preg_match_all('/\$this->(\w+SkillsDir)\(/', $tiersBody, $native),
            'the native walk no longer calls its three directory methods through $this — the pin lost its ground',
        );
        self::assertSame(3, $wordNumbers['three'] ?? -1, 'the sentence spelled its native count as something other than three');
        self::assertSame(7, $wordNumbers['seven'] ?? -1, 'the sentence spelled its foreign count as something other than seven');
        self::assertSame(
            ['builtInSkillsDir', 'projectSkillsDir', 'userSkillsDir'],
            $native[1],
            'manifestTiers() changed its native tier order or arity — the page names these three calls in this order',
        );
        self::assertStringContainsString('foreach (SkillOrigin::precedence() as $origin)', $tiersBody, 'manifestTiers() no longer orders its tiers by SkillOrigin::precedence() — the page says that is where the order is stated');
        // mergeTier(), not array_merge(), since audit 15d-03 (a): the same
        // later-wins merge, but one that records each shadowed skill — folded
        // over manifestTiers() since 15d-03 (b).
        $mergeBody = self::bodyExcerpt($loader, 'loadAllManifests', 400);
        self::assertSame(1, preg_match('/foreach \(\$this->manifestTiers\(\$projectRoot\) as \$tier\) \{\s*\$manifests = \$this->mergeTier\(\$manifests, \$tier\);/', $mergeBody), 'loadAllManifests() no longer folds manifestTiers() through mergeTier() — the "merges them lowest-priority-first by mergeTier()" sentence describes a different shape');
        self::assertStringContainsString('`SkillLoader::loadAllManifests()` merges them lowest-priority-first by `mergeTier()`, in the order `SkillOrigin::precedence()` states', $skills, 'the page no longer names the merge the pin above checks');
        self::assertSame(
            1,
            preg_match('/The three are the three calls `SkillLoader::manifestTiers\(\)` makes/', $skills),
            'the sentence stopped naming the method whose calls it counts',
        );
        self::assertSame(
            [SkillOrigin::BuiltIn, SkillOrigin::Project, SkillOrigin::User],
            SkillOrigin::precedence(),
            'the tier order changed — the page\'s table rows, its "built-in < project < user" diagram and the "user beats the project" rule all state this one',
        );
        self::assertSame(
            1,
            preg_match('/\| built-in \|.*\| project \|.*\| user \|/', $skills),
            'the tier table no longer lists built-in, project, user top to bottom — lowest precedence first, as SkillOrigin::precedence() orders them',
        );
        self::assertStringContainsString('built-in < project: spec < claude < opencode < native < user: spec < claude < opencode < native', $skills, 'the precedence diagram no longer matches the tier-then-format order SkillManager::loadAll() registers in');

        $foreign = self::sourceOf('Skills/ForeignSkillDiscovery.php');
        self::assertSame(
            3,
            preg_match_all('/self::tiers\(([^)]*)\)/', $foreign, $tierCalls),
            'ForeignSkillDiscovery no longer builds its trees through tiers() — the seven-suffix count lost its ground',
        );
        self::assertCount(3, $tierCalls[0], 'a fourth foreign convention arrived — the page names exactly three discoverers');
        $suffixes = [];
        foreach ($tierCalls[1] as $arguments) {
            preg_match_all("/'([^']+)'/", $arguments, $quoted);
            foreach ($quoted[1] as $suffix) {
                $suffixes[] = $suffix;
            }
        }

        self::assertSame(7, count($suffixes), 'the three discoverers no longer pass seven tree suffixes between them — "seven foreign ones" went stale');
        self::assertSame(
            1,
            preg_match('/' . \preg_quote($bold, '/') . 'seven' . \preg_quote($bold, '/') . ' foreign ones/', $skills),
            'the foreign count left the opening sentence',
        );
        self::assertStringContainsString('`<root>/.agents/skills`, `~/.agents/skills`, `<root>/.claude/skills`, `~/.claude/skills`, `<root>/.opencode/skills`, `~/.opencode/skills`, `~/.config/opencode/skills`', $skills, 'the page no longer enumerates the seven foreign trees the discoverers walk, lowest cross-convention priority first');
        self::assertStringContainsString('`src/Skills/ForeignSkillDiscovery.php`', $skills, 'the page lost its pointer to the discovery class');

        $managerBody = self::bodyExcerpt(self::sourceOf('Skills/SkillManager.php'), 'loadAll');
        $tierLoopAt = strpos($managerBody, 'foreach (SkillOrigin::precedence() as $tier)');
        $agentsAt = strpos($managerBody, '$agents[$tier->value]');
        $claudeAt = strpos($managerBody, '$claude[$tier->value]');
        $opencodeAt = strpos($managerBody, '$opencode[$tier->value]');
        $nativeAt = strpos($managerBody, 'registerFromManifest(');
        self::assertIsInt($tierLoopAt, 'loadAll() no longer walks SkillOrigin::precedence() tier by tier — "the tier decides first" is that loop');
        self::assertIsInt($agentsAt);
        self::assertIsInt($claudeAt);
        self::assertIsInt($opencodeAt);
        self::assertIsInt($nativeAt);
        self::assertTrue($tierLoopAt < $agentsAt, 'the foreign trees are no longer registered inside the tier loop — the tier would no longer decide first');
        self::assertTrue($agentsAt < $claudeAt, 'loadAll() no longer registers the .agents/skills spec tree before Claude inside a tier — the page says the fixed order is spec < claude < opencode, which needs this order');
        self::assertTrue($claudeAt < $opencodeAt, 'loadAll() no longer registers Claude before opencode inside a tier — the page says opencode wins cross-convention, which needs this order');
        self::assertTrue($opencodeAt < $nativeAt, 'the native manifests no longer land AFTER a tier\'s foreign trees — "inside one tier, native wins" is this order');

        $tiersBody = self::bodyExcerpt($foreign, 'tiers');
        $projectAt = strpos($tiersBody, '$projectRoot . $projectSuffix =>');
        $userAt = strpos($tiersBody, '$tiers[$home . $userSuffix] = [');
        self::assertIsInt($projectAt);
        self::assertIsInt($userAt);
        self::assertTrue($projectAt < $userAt, 'tiers() no longer appends the user tree after the project tree — the page says project LOSES to user within one convention');
    }

    /**
     * Audit 15d-27: the two read ceilings SKILLS.md quotes ("1 MiB",
     * "64 KiB") are the constants {@see SkillFileReader} enforces, and the
     * page names both constants — a figure in prose that no test derives rots.
     */
    public function testSkillsPageReadCeilingsAreTheReaderConstants(): void
    {
        $skills = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SKILLS.md'));
        $bold = \chr(42) . \chr(42);

        self::assertSame(1024 * 1024, SkillFileReader::MAX_FILE_BYTES, 'the whole-file ceiling is no longer 1 MiB — the page quotes 1 MiB');
        self::assertSame(64 * 1024, SkillFileReader::MAX_FRONTMATTER_BYTES, 'the frontmatter window is no longer 64 KiB — the page quotes 64 KiB');
        self::assertStringContainsString("over {$bold}1 MiB{$bold} (`SkillFileReader::MAX_FILE_BYTES`)", $skills, 'the page lost the whole-file ceiling or its constant');
        self::assertStringContainsString("first {$bold}64 KiB{$bold} (`MAX_FRONTMATTER_BYTES`)", $skills, 'the page lost the frontmatter window or its constant');
    }

    /**
     * E686 tranche-9 (AT), flipped in-step by C-EXT-2.c: the auto-match
     * chain that "reach[es] no production path" stays dormant and pinned,
     * but the `context: fork` half of this arm moved with it — the field is
     * LIVE now. Every call-site count below is a live token scan of src/
     * plus bin/, definitions excluded by the `->` needle.
     */
    public function testDormantSkillPathsStayUnreachableThroughTheWholeChain(): void
    {
        $skills = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SKILLS.md'));
        self::assertSame(
            1,
            preg_match('/implements the test and the live path consults/', $skills),
            'the context paragraph no longer states its consulting claim — C-EXT-2.c made the field live',
        );
        self::assertStringContainsString('and **reach no production path.**', $skills, 'the dormancy claim the pin polices left the page');
        self::assertStringContainsString('zero production call sites', $skills, 'the wrapper sentence left the page');

        $src = self::srcTexts();
        $binTexts = '';
        foreach (glob(\dirname(__DIR__, 2) . '/bin/' . '*') ?: [] as $path) {
            if (is_file($path)) {
                $binTexts .= (string) file_get_contents($path);
            }
        }

        $fork = [];
        foreach (self::srcOccurrences('->isContextFork(') as [$relative, $offset]) {
            $fork[] = self::enclosingMethodName($relative, $src[$relative], $offset);
        }
        sort($fork);
        self::assertCount(5, $fork, 'the number of methods consulting isContextFork() changed — the page names five live consulters (C-EXT-2.c)');
        self::assertSame(['applySkillsToSystemPrompt', 'dispatchSkill', 'execute', 'handleSelectSkill', 'resolve'], $fork, 'the page names these exact consulters of isContextFork(): the Skill tool fork branch, the mention directive, and the three App seams');

        foreach (['->applySkillsToSystemPrompt(', '->dispatchSkill('] as $needle) {
            self::assertCount(0, self::srcOccurrences($needle), $needle . ' gained a caller in src/ — the page still says the method has none');
            self::assertSame(0, substr_count($binTexts, $needle), $needle . ' gained a caller under bin/ — the page still says src/ or bin/ has none');
        }

        $wrappers = [];
        foreach (self::srcOccurrences('->findForPrompt(') as [$relative, $offset]) {
            $wrappers[] = self::enclosingMethodName($relative, $src[$relative], $offset);
        }
        sort($wrappers);
        self::assertSame(
            ['findSkillsForTask', 'skillsForTask'],
            $wrappers,
            'findForPrompt() gained or lost a caller — the page says its only callers are exactly the two wrappers',
        );
        self::assertTrue(method_exists(SkillRegistry::class, 'findForPrompt'), 'SkillRegistry::findForPrompt() vanished — the dormant chain lost a link');
        self::assertTrue(method_exists('SugarCraft\Code\Skills\Skill', 'matchesPrompt'), 'Skill::matchesPrompt() vanished — the page still names it');
        $matcher = self::srcOccurrences('->matchesPrompt(');
        self::assertCount(1, $matcher, 'matchesPrompt() call sites drifted — the page chains it under findForPrompt() only');
        self::assertSame(
            'findForPrompt',
            self::enclosingMethodName($matcher[0][0], $src[$matcher[0][0]], $matcher[0][1]),
            'the one remaining matchesPrompt() caller is no longer findForPrompt() — the sentence describing the chain went stale',
        );
        self::assertCount(0, self::srcOccurrences('->getSkillsForTask('), 'getSkillsForTask() gained a caller — its zero-production-call-site sentence (and this pin) must flip together');
        self::assertCount(0, self::srcOccurrences('->findSkillsForTask('), 'findSkillsForTask() gained a caller — its zero-production-call-site sentence (and this pin) must flip together');
    }

    /**
     * E686 tranche-9 (AU): the glob page's MEASURED lines are replayed, not
     * quoted — each `pattern` vs `path` → true pair parsed out of SKILLS.md is
     * re-answered through the live {@see SkillRegistry::pathMatches()}, and
     * each was/is pair through the private legacyPathMatch() the page says the
     * fallback still runs. The leading-** built-in roster is re-scanned from
     * the shipped SKILL.md frontmatter.
     */
    public function testSkillsGlobPageMeasuresMatchTheLiveMatcher(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SKILLS.md');
        $blocks = preg_split('/\n\n/', $raw) ?: [];
        $measured = null;
        $oldVersusNew = null;
        foreach ($blocks as $block) {
            if (!str_contains($block, 'MEASURED on PHP')) {
                continue;
            }

            if (str_contains($block, 'was ') && str_contains($block, 'and is ')) {
                $oldVersusNew = $block;
            } else {
                $measured ??= $block;
            }
        }

        self::assertIsString($measured, 'the four-way MEASURED paragraph left SKILLS.md — the pin against the live matcher lost its claim');
        self::assertSame(
            1,
            preg_match('/through `SkillRegistry::pathMatches\(\)`/', $measured),
            'the paragraph stopped naming the matcher it was measured through',
        );
        preg_match_all('/`([^`]+)` vs `([^`]+)` → true/', self::markdownProse($measured), $pairs, PREG_SET_ORDER);
        self::assertCount(4, $pairs, 'the MEASURED paragraph no longer lists four true verdicts — re-pin with the prose');
        foreach ($pairs as $pair) {
            self::assertTrue(
                SkillRegistry::pathMatches($pair[1], $pair[2]),
                "SKILLS.md claims pathMatches({$pair[1]}, {$pair[2]}) is true and the live matcher disagrees",
            );
        }

        self::assertIsString($oldVersusNew, 'the old-predicate paragraph left SKILLS.md — the was/is polarity pin lost its claim');
        preg_match_all('/`([^`]+)` vs `([^`]+)` was (true|false) and is (true|false)/', self::markdownProse($oldVersusNew), $flips, PREG_SET_ORDER);
        self::assertCount(2, $flips, 'the old-versus-new paragraph no longer states two was/is pairs');
        $legacy = new \ReflectionMethod(SkillRegistry::class, 'legacyPathMatch');
        $legacy->setAccessible(true);
        foreach ($flips as $flip) {
            self::assertSame(
                'false' === $flip[3],
                !$legacy->invoke(null, $flip[1], $flip[2]),
                "SKILLS.md says {$flip[1]} vs {$flip[2]} was {$flip[3]} under the legacy predicate and the shipped legacyPathMatch() disagrees",
            );
            self::assertSame(
                'true' === $flip[4],
                SkillRegistry::pathMatches($flip[1], $flip[2]),
                "SKILLS.md says {$flip[1]} vs {$flip[2]} is {$flip[4]} now and the live matcher disagrees",
            );
        }

        self::assertStringContainsString('self::legacyPathMatch($pattern, $path)', self::bodyExcerpt(self::sourceOf('Skills/SkillRegistry.php'), 'pathMatches'), 'pathMatches() no longer routes uncompileable patterns to the legacy predicate — the page calls the fallback reachable');

        $star = \chr(42);
        $leading = $star . $star;
        $builtInRoot = \dirname(__DIR__, 2) . '/src/Skills/BuiltIn';
        $declaring = [];
        foreach (scandir($builtInRoot) ?: [] as $entry) {
            $file = $builtInRoot . '/' . $entry . '/SKILL.md';
            if (!is_dir($builtInRoot . '/' . $entry) || !is_file($file)) {
                continue;
            }
            $lines = file($file);
            $inside = false;
            $paths = [];
            foreach ($lines ?: [] as $line) {
                $rtrimmed = rtrim($line);
                if ('---' === $rtrimmed) {
                    if (!$inside) {
                        $inside = true;

                        continue;
                    }
                    break;
                }
                if (!$inside) {
                    continue;
                }
                if (preg_match('/^paths:$/', $rtrimmed)) {
                    continue;
                }
                if (preg_match('/^  - "(.+)"$/', $rtrimmed, $m)) {
                    $paths[] = $m[1];
                }
            }
            foreach ($paths as $path) {
                if (str_starts_with($path, $leading . '/')) {
                    $declaring[$entry][] = $path;
                }
            }
        }

        self::assertSame(
            1,
            preg_match('/Three shipped built-in skills declare a leading/', $raw),
            'the leading-** paragraph no longer states its count',
        );
        self::assertCount(3, $declaring, 'the number of shipped built-ins with a leading-** path changed — flip the page sentence and this pin together');
        ksort($declaring);
        self::assertSame(['php-best-practices', 'phpunit-master', 'security-audit'], array_keys($declaring), 'a different built-in now leads with ** — the page names security-audit, php-best-practices and phpunit-master');
        foreach ($declaring as $name => $patterns) {
            self::assertStringContainsString('`' . $name . '`', $raw, "the page stopped naming {$name} in the leading-** paragraph");
            self::assertStringContainsString('(`paths: ' . json_encode($patterns, \JSON_UNESCAPED_SLASHES) . '`)', $raw, "the page no longer quotes {$name}'s shipped paths value verbatim");
        }
    }

    /**
     * E686 tranche-9 (AV): the staging section and the containment section of
     * SKILLS.md against SkillLoader — stage methods exist, the asset whitelist
     * equals its constant, and the two numeric bounds read
     * MAX_DEPTH/MAX_DIRECTORIES; the foreign user-tier door reads the
     * HomeDirectory::owned() guard tiers() opens it on.
     */
    public function testSkillsStagingAndContainmentBoundsReadTheirOwnConstants(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SKILLS.md');
        $skills = self::markdownProse($raw);
        $bold = \chr(42) . \chr(42);

        self::assertStringContainsString('## The three loading stages', $raw, 'the staging heading moved or reworded its count');
        foreach (['loadSkillManifest', 'loadSkillBody', 'loadSkillAsset'] as $stage) {
            self::assertTrue(method_exists(SkillLoader::class, $stage), "SkillLoader::{$stage}() vanished — the loading-stages section of SKILLS.md names it");
        }
        $loader = new \ReflectionClass(SkillLoader::class);
        self::assertSame(
            ['scripts', 'references', 'assets'],
            $loader->getConstant('ASSET_SUBDIRS'),
            'the asset whitelist changed — the page names scripts/, references/ and assets/ as the only stage-3 roots',
        );
        self::assertStringContainsString('one file from `scripts/`, `references/` or `assets/`', $skills, 'the stage-3 sentence no longer enumerates the whitelist');
        self::assertStringContainsString(
            '!in_array($firstComponent, self::ASSET_SUBDIRS, true)',
            self::bodyExcerpt(self::sourceOf('Skills/SkillLoader.php'), 'loadSkillAsset'),
            'loadSkillAsset() no longer refuses non-whitelisted first components — the page says any other is refused',
        );

        self::assertSame(
            1,
            preg_match('/the walk is bounded in four separate ways \(`SkillLoader::skillFilesIn\(\)`\)/', $skills),
            'the containment sentence no longer states its bound count with its method cite',
        );
        $containment = self::markdownProse((string) preg_replace('/^.*## Containment\n/s', '', $raw));
        $containment = (string) explode('## Diagnostics', $containment)[0];
        self::assertSame(4, preg_match_all('/- ' . \preg_quote($bold, '/') . '/', $containment), 'the containment bullet count changed — the sentence above it says four separate ways');

        self::assertSame(
            1,
            preg_match('/Depth is capped at (\d+)\*\* and \*\*breadth at (\d+) directories/', $skills, $walkCaps),
            'the depth/breadth sentence no longer carries both digits in one breath',
        );
        self::assertSame((int) $walkCaps[1], (int) $loader->getConstant('MAX_DEPTH'), 'the page depth figure drifted from SkillLoader::MAX_DEPTH');
        self::assertSame((int) $walkCaps[2], (int) $loader->getConstant('MAX_DIRECTORIES'), 'the page breadth figure drifted from SkillLoader::MAX_DIRECTORIES');
        self::assertSame(7, (int) $loader->getConstant('MAX_DEPTH'), 'MAX_DEPTH moved — the page still caps the walk at 7');
        self::assertSame(2000, (int) $loader->getConstant('MAX_DIRECTORIES'), 'MAX_DIRECTORIES moved — the page still caps breadth at 2000');

        $tiersBody = self::bodyExcerpt(self::sourceOf('Skills/ForeignSkillDiscovery.php'), 'tiers');
        self::assertStringContainsString('HomeDirectory::owned()', $tiersBody, 'tiers() no longer asks who owns the home — the dropped-user-tier bullet lost its referent');
        self::assertStringContainsString('if ($home !== null) {', $tiersBody, 'the user-tier entry is no longer behind the owned() guard');
        self::assertStringContainsString('is dropped entirely**', $skills, 'the page stopped claiming the whole-tier drop — re-check against the guard above');
    }

    /**
     * E686 tranche-9 (AW): MCP.md's trust-gate table against the five
     * Bootstrap status constants (selected by their doc-block anchor to
     * mcpConfigDecision(), so message-format MCP_* constants cannot join),
     * the "contains no proc_open()" inventory claim against the method's own
     * token slice, the doctor verdict row against the closure that produces
     * it, and the "other three" cross-page count against PERMISSIONS.md's own
     * table.
     */
    public function testMcpTrustGateStatusesAndDoctorVerdictsReadTheirConstants(): void
    {
        $mcp = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md'));
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        self::assertSame(
            1,
            preg_match('/It returns one of five statuses:/', $mcp),
            'the trust-gate sentence no longer states its status count',
        );

        $bootstrap = new \ReflectionClass(Bootstrap::class);
        $statuses = [];
        foreach ($bootstrap->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
            if (preg_match('/^MCP_/', $constant->getName()) === 1 && str_contains((string) $constant->getDocComment(), 'mcpConfigDecision()')) {
                $statuses[$constant->getName()] = $constant->getValue();
            }
        }
        self::assertSame(
            ['absent', 'outside-tree', 'untrusted', 'trusted', 'disabled'],
            array_values($statuses),
            'the status constants (doc-block-anchored to mcpConfigDecision) no longer spell the page\'s five-row table — flip constant, table and this pin together',
        );
        self::assertCount(5, $statuses);

        $rows = (string) preg_replace('/^.*\| Status \| Meaning \| What happens \|\n\|---\|---\|---\|\n/s', '', $raw);
        $rows = (string) explode("\n\n", $rows)[0];
        preg_match_all('/^\| `([a-z-]+)` \|/m', $rows, $table);
        self::assertSame($statuses, array_combine(array_keys($statuses), $table[1]), 'the status table rows drifted from the constants in value or order');

        // The public surface is `Bootstrap::mcpServerInventory()`; its body is
        // `Cli/McpDecision.php`'s. Both halves are pinned: the entry point must
        // still route through the shared decision path, and NEITHER slice may
        // hold an exec sink — the delegate would gain a sink by accreting logic,
        // the real body by losing its containment.
        $bootstrapSource = self::sourceOf('Cli/Bootstrap.php');
        $decisionSource = self::sourceOf('Cli/McpDecision.php');
        $delegate = null;
        $body = null;
        foreach (self::functionSpans($bootstrapSource) as $span) {
            if ('mcpServerInventory' === $span['name']) {
                $delegate = $span;
            }
        }
        foreach (self::functionSpans($decisionSource) as $span) {
            if ('mcpServerInventory' === $span['name']) {
                $body = $span;
            }
        }
        self::assertIsArray($delegate, 'Bootstrap::mcpServerInventory() vanished — the no-proc_open claim lost its entry point');
        self::assertIsArray($body, 'McpDecision::mcpServerInventory() vanished — the no-proc_open claim lost its body');
        $slice = (string) substr($bootstrapSource, $delegate['begin'], $delegate['end'] - $delegate['begin']);
        self::assertStringContainsString('mcpConfigDecision(', $slice, 'the entry point no longer routes through the shared decision path — the zero-exec needles below would prove nothing without this anchor');
        $bodySlice = (string) substr($decisionSource, $body['begin'], $body['end'] - $body['begin']);
        foreach (['proc_open(', 'popen(', 'shell_exec(', 'passthru(', 'system(', 'exec('] as $sink) {
            self::assertSame(0, substr_count($slice, $sink), "Bootstrap::mcpServerInventory() now calls {$sink} — the page claims the listing contains NO proc_open and starts nothing");
            self::assertSame(0, substr_count($bodySlice, $sink), "McpDecision::mcpServerInventory() now calls {$sink} — the page claims the listing contains NO proc_open and starts nothing");
        }
        self::assertStringContainsString(
            'contains ' . \chr(42) . \chr(42) . 'no `proc_open()`' . \chr(42) . \chr(42),
            $mcp,
            'the inventory claim sentence reworded — the zero-sink pin above needs to keep citing it',
        );

        $probes = null;
        foreach (self::functionSpans(self::sourceOf('Cli/DoctorChecks.php')) as $span) {
            if ('probes' === $span['name']) {
                $probes = $span;
            }
        }
        self::assertIsArray($probes, 'DoctorChecks::probes() vanished — the doctor verdict row lost its closure');
        $probeText = (string) substr(self::sourceOf('Cli/DoctorChecks.php'), $probes['begin'], $probes['end'] - $probes['begin']);
        self::assertSame(
            4,
            preg_match_all('/Bootstrap::(MCP_[A-Z_]+)\s*\n\s*=> \[.status. => .(OK|WARN|FAIL)./', $probeText, $verdicts),
            'the mcp config row no longer matches its four named status constants to verdicts arm by arm',
        );
        self::assertSame(
            ['MCP_DISABLED' => 'OK', 'MCP_ABSENT' => 'OK', 'MCP_OUTSIDE_TREE' => 'FAIL', 'MCP_UNTRUSTED' => 'WARN'],
            array_combine($verdicts[1], $verdicts[2]),
            'a named status changed its doctor verdict — the page sentence and this pin must flip together',
        );
        self::assertSame(
            1,
            preg_match('/default\s*\n\s*=> \[.status. => .OK./', $probeText),
            'the trusted/default verdict is no longer OK',
        );
        self::assertSame(
            1,
            preg_match('/\[.error.\] !== null\s*\n\s*=> \[.status. => .FAIL./', $probeText),
            'the undecodable-config verdict is no longer FAIL',
        );
        self::assertStringContainsString(
            '`OK` for absent, disabled or trusted, `WARN` for untrusted, `FAIL` for out-of-tree or',
            $mcp,
            'the doctor verdict sentence reworded while the closure above still answers — re-pin with the prose',
        );

        // docs-fix-1023 m3: docs/TROUBLESHOOTING.md headlines the doctor's
        // total ("fifteen checks; exits 1 if any FAILs") and nothing pinned
        // the count. The probe labels are the top-level keys of the array
        // DoctorChecks::probes() returns; the word for the count and the page's
        // numeral flip together.
        preg_match_all("/^            '(.+?)' => static/m", $probeText, $probeLabels);
        $doctorWords = [
            'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14,
            'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17,
            'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'twenty-one' => 21,
            'twenty-two' => 22, 'twenty-three' => 23,
        ];
        self::assertGreaterThan(0, \count($probeLabels[1]), 'the probe-label scrape sees none of DoctorChecks::probes()\'s rows — the pin below measures nothing');
        $doctorWord = array_search(\count($probeLabels[1]), $doctorWords, true);
        self::assertIsString(
            $doctorWord,
            'DoctorChecks::probes() changed size to a number with no word in $doctorWords — add the word and flip the page numeral in docs/TROUBLESHOOTING.md with it',
        );
        $troubleshooting = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/TROUBLESHOOTING.md');
        self::assertSame(
            1,
            preg_match('/#' . preg_quote(' ' . $doctorWord . ' checks; exits 1 if any FAILs', '/') . '/', $troubleshooting),
            'docs/TROUBLESHOOTING.md no longer headlines the doctor with its live check count — flip the numeral with DoctorChecks::probes()',
        );

        $permissions = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/PERMISSIONS.md');
        self::assertSame(
            1,
            preg_match('/^## The four `trustedProject[^`]*` keys$/m', $permissions),
            'the PERMISSIONS.md heading no longer states its four-key count',
        );
        preg_match_all('/^\| `trustedProject([A-Za-z]+)` \|/m', $permissions, $keys);
        self::assertSame(['Hooks', 'Mcp', 'Commands', 'Settings'], $keys[1], 'the trustedProject* table rows changed — this family feeds two pages');
        self::assertCount(4, $keys[1]);
        foreach ($keys[1] as $suffix) {
            $literal = "'trustedProject" . $suffix . "'";
            $found = false;
            foreach (self::srcTexts() as $text) {
                if (str_contains($text, $literal)) {
                    $found = true;
                    break;
                }
            }
            self::assertTrue($found, "PERMISSIONS.md lists trustedProject{$suffix} but no src/ literal reads that config key any more");
        }
        self::assertSame(
            1,
            preg_match('/the other three `trustedProject[^`]*` keys/', $mcp),
            'MCP.md stopped claiming exactly three REMAINING keys — the count is the PERMISSIONS table minus the MCP row',
        );
        self::assertSame(\count($keys[1]) - 1, 3, 'the cross-page arithmetic broke: "other three" must equal the PERMISSIONS table count minus one');
    }

    /**
     * E686 tranche-9 (AX): MCP.md's type table against the factory that
     * builds it — match arms, classes, per-type config keys, the absent-type
     * default and the throw for anything else — plus the env-interpolation
     * section: the two resolveEnv call sites, the interpolation pattern quoted
     * byte-for-byte, and the getenv ?: default form.
     */
    public function testMcpServerTypesKeysAndEnvInterpolationMatchTheFactory(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $mcp = self::markdownProse($raw);
        self::assertSame(
            1,
            preg_match('/Five types, and they are the five `McpClient::startServer\(\)` constructs/', $mcp),
            'the type-table lead-in no longer states the count with its factory cite',
        );

        $clientSource = self::sourceOf('MCP/McpClient.php');
        $build = null;
        $start = null;
        $resolve = null;
        foreach (self::functionSpans($clientSource) as $span) {
            $build ??= 'buildServer' === $span['name'] ? $span : null;
            $start ??= 'startServer' === $span['name'] ? $span : null;
            $resolve ??= 'resolveEnv' === $span['name'] ? $span : null;
        }
        self::assertIsArray($build);
        self::assertIsArray($start);
        self::assertIsArray($resolve);
        $buildText = (string) substr($clientSource, $build['begin'], $build['end'] - $build['begin']);
        $startText = (string) substr($clientSource, $start['begin'], $start['end'] - $start['begin']);

        self::assertStringContainsString('$this->buildServer(', $startText, 'startServer() no longer delegates to buildServer() — the page credits it with the constructs');
        self::assertSame(
            1,
            preg_match("/\\\$type = \\\$config\['type'\] \?\? 'stdio'/", $startText),
            'the absent-type default is no longer stdio — the table row says it is',
        );
        self::assertStringContainsString('(the default when `type` is absent)', $mcp, 'the stdio row lost its default note');

        // E708: opencode spellings are renamed BEFORE the match, never as new
        // arms — the five-construct census above stays five precisely because
        // the alias map runs first. Both sides are pinned: re-planting the
        // pre-E708 `startServer()` (literal `?? 'stdio'` line, no substitution,
        // no canonicalisation) reddens the presence legs, and a page/table
        // that drifts from the constant reddens the roster — bidirectionally.
        // E710 moved the vocabulary itself into McpForeignTranslate — the ONE
        // table the importer and this loader share — so the pins name the call
        // into the shared table; the renames the page records still happen
        // HERE, before the match, exactly as the prose promises.
        self::assertStringContainsString(
            '$type = McpForeignTranslate::TYPE_ALIASES[$type] ?? $type;',
            $startText,
            'startServer() no longer renames foreign types before dispatch — the page promises the aliases are read there, before the factory',
        );
        self::assertStringContainsString(
            'McpForeignTranslate::normalizeEntry(',
            $startText,
            'startServer() no longer canonicalises the entry before buildServer() — the shape table lost its ground',
        );
        $aliasMap = (new \ReflectionClass(\SugarCraft\Code\MCP\McpForeignTranslate::class))->getConstant('TYPE_ALIASES');
        self::assertIsArray($aliasMap, 'McpForeignTranslate::TYPE_ALIASES vanished — the alias rows lost their ground');
        preg_match_all('/^\| `"type": "([a-z-]+)"` \| `([a-z-]+)` \|/m', $raw, $aliasRows, \PREG_SET_ORDER);
        $documentedAliases = [];
        foreach ($aliasRows as $aliasRow) {
            $documentedAliases[$aliasRow[1]] = $aliasRow[2];
        }
        self::assertSame(
            $documentedAliases,
            $aliasMap,
            "the page's alias rows and McpForeignTranslate::TYPE_ALIASES no longer agree — a row added or a map entry dropped both redden here",
        );

        $normalize = null;
        // E710: the canonicaliser's BODY moved to the shared table; the span
        // scan follows it there — the shape-key legs below still read the
        // same literals, just from the file that now owns them.
        $translateSource = self::sourceOf('MCP/McpForeignTranslate.php');
        foreach (self::functionSpans($translateSource) as $span) {
            $normalize ??= 'normalizeEntry' === $span['name'] ? $span : null;
        }
        self::assertIsArray($normalize, 'normalizeEntry() vanished from McpForeignTranslate — the shape rows of the foreign-spellings table lost their ground');
        $normalizeText = (string) substr($translateSource, $normalize['begin'], $normalize['end'] - $normalize['begin']);
        foreach (['enabled', 'environment', 'env', 'command', 'args'] as $shapeKey) {
            self::assertStringContainsString(
                "'{$shapeKey}'",
                $normalizeText,
                "normalizeEntry() stopped reading `{$shapeKey}` — the foreign-spellings table says it canonicalises it",
            );
        }
        self::assertStringContainsString(
            'used only when `env` is absent',
            $mcp,
            'the env-over-environment precedence row left the page while normalizeEntry() still implements it',
        );
        self::assertStringContainsString(
            'skipped and named in the launch report',
            $mcp,
            'the enabled row left the page while startServer() still collects and reports skips',
        );

        self::assertSame(
            4,
            preg_match_all("/'(stdio|http|git|sse)' => new ([A-Za-z]+)/", $buildText, $arms, PREG_SET_ORDER),
            'buildServer() no longer constructs one named class per match arm — the pin lost its ground',
        );
        self::assertCount(4, $arms, 'the four new-constructing arms moved — the page counts them plus the gated fifth');
        $built = [];
        foreach ($arms as $arm) {
            $built[$arm[1]] = $arm[2];
        }
        // E699: the fourth arm constructs THROUGH the adapter's gated factory
        // method, never via a bare `new` — fromGrant is the gate, so the
        // grammar the pin accepts is exactly what the safety story claims.
        self::assertSame(
            1,
            preg_match("/'claude-mcp' => (ClaudeCodeMcpServer)::fromGrant\(/", $buildText, $claudeArm),
            'the claude-mcp arm stopped constructing through the gated fromGrant factory — the fourth table row lost its ground',
        );
        $built['claude-mcp'] = $claudeArm[1];

        preg_match_all('/^\| `(stdio|http|git|claude-mcp|sse)`(?: \(the default when `type` is absent\))? \| `([A-Za-z]+)` \| ([^|]+) \|$/m', $raw, $rows, PREG_SET_ORDER);
        self::assertCount(5, $rows, 'the type table no longer carries five parseable rows — re-pin with the prose');
        $documented = [];
        $documentedKeys = [];
        foreach ($rows as $row) {
            $documented[$row[1]] = $row[2];
            preg_match_all('/`([a-zA-Z]+)`/', $row[3], $cells);
            $documentedKeys[$row[1]] = $cells[1];
        }
        self::assertSame($documented, $built, 'the factory classes and the table disagree — the page says the types ARE the constructs');
        foreach ($documented as $type => $class) {
            self::assertTrue(
                class_exists(self::serverClassNamespace($class) . $class),
                "the table row for {$type} names {$class}, which no longer exists (P3-7 S5: the HTTP transport family moved to sugar-mcp-client)",
            );
        }

        $armPositions = [];
        foreach (['stdio', 'http', 'sse', 'git', 'claude-mcp'] as $type) {
            $armPositions[$type] = strpos($buildText, "'{$type}' =>");
            self::assertIsInt($armPositions[$type]);
        }
        $defaultAt = strpos($buildText, 'default =>');
        self::assertIsInt($defaultAt);
        $order = $armPositions;
        $order['default'] = $defaultAt;
        asort($order);
        $boundary = array_values($order);
        foreach (array_slice($boundary, 0, 5) as $index => $begin) {
            $type = array_keys($order)[$index];
            $armSlice = substr($buildText, $begin, $boundary[$index + 1] - $begin);
            preg_match_all("/\\\$config\['(\w+)'\]/", $armSlice, $reads);
            self::assertEqualsCanonicalizing(
                $documentedKeys[$type],
                array_values(array_unique($reads[1])),
                "the {$type} row's key cell and the factory's \$config reads for that arm disagree",
            );
        }
        self::assertStringContainsString('$this->resolveEnv(', $buildText, 'buildServer() no longer interpolates at all — the two-key claim lost its ground');
        preg_match_all('/resolveEnv\(\$config\[.([a-z]+).\]/', $buildText, $interpolated);
        self::assertSame(['env', 'headers', 'headers'], $interpolated[1], 'resolveEnv call sites moved — the page counts two keys (stdio `env`, the http/sse `headers`) across three call sites');
        self::assertStringContainsString('applied to ' . \chr(42) . \chr(42) . 'two keys only' . \chr(42) . \chr(42), $mcp, 'the two-keys claim reworded while the call-site census above still answers — re-pin together');
        self::assertStringContainsString(
            'applied to `command`, `args`, `url` or `path`',
            $mcp,
            'the negative half of the interpolation claim left the page',
        );
        self::assertSame(
            1,
            preg_match('/default =>\s*throw new \\\\RuntimeException\(/', $buildText),
            'an unknown type no longer throws — the page says any other type throws',
        );
        self::assertStringContainsString(\chr(42) . \chr(42) . 'throws' . \chr(42) . \chr(42), $mcp, 'the throw claim reworded — this pin and the default arm must move together');

        $resolveText = (string) substr($clientSource, $resolve['begin'], $resolve['end'] - $resolve['begin']);
        self::assertSame(
            1,
            preg_match('/preg_replace_callback\(\s*.(\/[^\/]+\/).,/', $resolveText, $walked),
            'resolveEnv() no longer walks with one quoted pattern — the page quotes it verbatim',
        );
        self::assertSame(
            1,
            preg_match('/One quoted pattern \(`([^`]+)`\) walks/', $mcp, $quoted),
            'the page stopped quoting the interpolation pattern',
        );
        self::assertSame($walked[1], $quoted[1], 'the pattern in resolveEnv() and the one MCP.md quotes no longer match byte for byte');
        self::assertSame(
            1,
            preg_match('/getenv\(\$m\[1\]\) \?: \(/', $resolveText),
            'the resolution is no longer the getenv-then-?: form the page paraphrases as `getenv($name) ?: $default` — flip paraphrase and code together',
        );
        self::assertStringContainsString('`getenv($name) ?: $default`', $mcp, 'the page stopped quoting the resolution form');
    }

    /**
     * E686 tranche-9 (AY): the bridge-name convention and the permission
     * matrix the MCP.md page summarizes — NAME_PREFIX and its concatenation,
     * the McpToolBridge class doc-block's own six-row table against the
     * PermissionMode enum, exactly two divergences (plan, and auto since
     * audit F-P3(b) made it ask before every mcp__ call), and the isWriteTool
     * mcp__ clause the plan divergence runs through. The page sentence and
     * the regex below move together with the bridge note's "Four of six".
     */
    public function testBridgeNamingAndPermissionMatrixCoincideWithThePage(): void
    {
        $mcp = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md'));
        $bridgeSource = self::sourceOf('Tools/McpToolBridge.php');
        self::assertSame('mcp__', constant('SugarCraft\Code\Tools\McpToolBridge::NAME_PREFIX'));
        self::assertStringContainsString('`mcp__<server>__<tool>`', $mcp, 'the naming-convention claim left the page');
        $rawPage = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        self::assertTrue(
            str_contains($rawPage, '`mcp__git__' . \chr(42) . '`'),
            'the page stopped citing a mcp__git__ rule pattern alongside the convention',
        );
        self::assertSame(
            1,
            preg_match('/self::NAME_PREFIX\s*\n?\s*\. self::sanitize\(/', $bridgeSource),
            'the bridge no longer builds its name by prefix + sanitize(server) — the convention the page quotes is this concatenation',
        );
        self::assertStringContainsString(". '__'", $bridgeSource, 'the double-underscore separator between server and tool is gone');

        self::assertSame(
            1,
            preg_match("/coincides with `Bash`'s in four of the six permission modes and diverges under `plan` and `auto`/", $mcp),
            'the coincidence sentence no longer states four-of-six with its two diverging modes',
        );
        $wordNumbers = ['four' => 4, 'six' => 6];
        $cases = PermissionMode::cases();
        self::assertCount($wordNumbers['six'], $cases, 'PermissionMode gained or lost a case — every mode matrix on the page and in the bridge doc-block must move together');

        $bridgeDoc = (string) (new \ReflectionClass('SugarCraft\Code\Tools\McpToolBridge'))->getDocComment();
        preg_match_all('/^\s*\* {5}([a-z][a-z-]*) {2,}(\S+) {2,}(\S+)(.*)$/m', $bridgeDoc, $rows, PREG_SET_ORDER);
        $values = array_map(static fn ($case): string => $case->value, $cases);
        $byMode = [];
        foreach ($rows as $row) {
            if (in_array($row[1], $values, true)) {
                $byMode[$row[1]] = [$row[2], $row[3], trim($row[4])];
            }
        }
        self::assertCount(6, $byMode, 'the bridge doc-block matrix no longer carries one row per permission mode (its header row never counts)');
        self::assertEqualsCanonicalizing($values, array_keys($byMode), 'the matrix rows and PermissionMode::cases() values disagree — this is the same enum-equality gate the permission page carries, now also under the bridge note');
        $divergent = array_keys(array_filter($byMode, static fn (array $row): bool => str_contains($row[2], 'diverges')));
        sort($divergent);
        self::assertSame(['auto', 'plan'], $divergent, 'exactly plan and auto may diverge — the bridge note says four of six coincide');
        self::assertSame(['DENIED', 'ALLOWED'], array_slice($byMode['plan'], 0, 2), 'plan no longer denies the mcp__ name while allowing Bash — the conservative-direction paragraph depends on this shape');
        self::assertSame(['ASKS', 'allowed'], array_slice($byMode['auto'], 0, 2), 'auto no longer asks before the mcp__ name while allowing Bash — the conservative-direction paragraph depends on this shape');
        $coincident = 0;
        foreach ($byMode as $row) {
            if ($row[0] === $row[1]) {
                ++$coincident;
            }
        }
        self::assertSame($wordNumbers['four'], $coincident, 'the column count of coinciding verdicts stopped matching the bridge note ("Four of six coincide.")');
        self::assertStringContainsString('Four of six coincide.', self::proseOf($bridgeDoc), 'the bridge note\'s own count sentence drifted from its table — flip note and page together');

        $gate = self::bodyExcerpt(self::sourceOf('Permissions/PermissionGate.php'), 'isWriteTool');
        self::assertStringContainsString("'mcp__'", $gate, 'isWriteTool() no longer treats mcp__ names as writes — the plan-row divergence and the page sentence both run through this clause');
        self::assertStringContainsString('str_starts_with($call->name', $gate, 'isWriteTool() stopped prefix-matching the tool name');
    }

    /**
     * E686 tranche-9 (AZ): the commands surface — /mcp's sub-commands
     * against the command's own match, the help-listed subcommands against
     * ParsedArgs::SUBCOMMANDS (every roster verb is help-listed since
     * C-TOOL-5.d added `lsp`; the second-class-in-file ParsedArgs is
     * touched through ArgvParser, per the lane-be autoload law), the server
     * halves the page enumerates, `serve` named as not an MCP server (O-3a
     * replaced the old no-`serve` negative), and `run` as the extra word
     * argv treats specially — the page's roster overrun (with the line-number
     * anchor the page carried until this tranche deleted).
     */
    public function testMcpCommandsSurfaceCountsHelpRowsAndTheRunArm(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $mcp = self::markdownProse($raw);
        $wordNumbers = ['three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19];

        self::assertSame(
            1,
            preg_match('/with seven\s+sub-commands, backed by `McpAuthStore` and `OAuthClientRegistration`/', $mcp),
            'the /mcp lead-in no longer states its count with both backing classes',
        );
        $authSource = self::sourceOf('Commands/McpAuthCommand.php');
        $execute = self::bodyExcerpt($authSource, 'execute', 1200);
        preg_match_all("/'(list|add|remove|login|reconnect|enable|disable)' =>/", $execute, $subs);
        self::assertSame(['list', 'add', 'remove', 'login', 'reconnect', 'enable', 'disable'], $subs[1], 'the /mcp match arms changed — the page fence and this order pin move together');
        // VIS-3b grew the fifth arm (reconnect) and the page fence carries it
        // since the docs-fix-1023 wave — the lead-in's count, the fenced rows
        // and the match arms are one roster pinned in both directions. C-MCP-4.b
        // grew the sixth and seventh (enable/disable session routing).
        self::assertStringContainsString("'reconnect' =>", $execute, 'the /mcp reconnect arm left the command — the page fence still advertises it');
        preg_match_all('/^\/mcp (list|add|remove|login|reconnect|enable|disable)\b/m', $raw, $fence);
        self::assertSame(['list', 'add', 'remove', 'login', 'reconnect', 'enable', 'disable'], $fence[1], 'the page fence no longer lists the seven commands in code order');
        // The message is catalogue text since audit 15b-14: the source routes the
        // key, and the English the key resolves to enumerates the roster.
        self::assertStringContainsString("Lang::t('cmd.mcp-auth.unknown'", $authSource, 'the unknown-sub-command arm stopped printing its message');
        self::assertStringContainsString('Use: list, add, remove, login, reconnect, enable, disable', \SugarCraft\Code\Lang::inLocale('en', static fn (): string => \SugarCraft\Code\Lang::t('cmd.mcp-auth.unknown')), 'the unknown-sub-command message stopped enumerating the roster');
        self::assertTrue(class_exists('SugarCraft\Code\MCP\McpAuthStore'), 'McpAuthStore vanished — the page credits it as backing');
        self::assertTrue(class_exists('SugarCraft\McpClient\OAuthClientRegistration'), 'OAuthClientRegistration vanished — the page credits it as backing');

        $bold = \chr(42) . \chr(42);
        self::assertTrue(class_exists(ArgvParser::class), 'ArgvParser vanished — ParsedArgs has no loader without it');
        $commands = constant('SugarCraft\Code\Cli\ParsedArgs::SUBCOMMANDS');
        sort($commands);
        self::assertCount($wordNumbers['eighteen'], $commands, 'the subcommand roster changed size — help block, page sentence and this count move together');

        // The screen's ENGLISH text (15b-14-2 moved it into the catalogue):
        // the page quotes English, so the lookup pins the locale.
        \SugarCraft\Core\I18n\T::register('code', \dirname(__DIR__, 2) . '/lang');
        $helpSource = \SugarCraft\Core\I18n\T::translate('code.cli.help.screen', [], 'en');
        self::assertSame((require \dirname(__DIR__, 2) . '/lang/en.php')['cli.help.screen'], $helpSource, 'the help screen is not the cli.help.screen catalogue entry');
        self::assertSame(
            1,
            preg_match('/lists exactly eighteen under its ' . \preg_quote($bold . 'Subcommands' . $bold, '/') . ' heading/', $mcp),
            'the exactly-fifteen sentence reworded — the help block below must keep carrying its row per verb',
        );
        $block = (string) preg_replace('/^.*Subcommands \(/s', '', $helpSource);
        $block = explode("\n\n", $block)[0];
        preg_match_all('/^  ([a-z][a-z-]*)\b/m', $block, $helpRows);
        $helpWords = array_values(array_unique($helpRows[1]));
        sort($helpWords);
        self::assertSame($commands, $helpWords, 'the help Subcommands block and ParsedArgs::SUBCOMMANDS diverged — the page quotes both agreeing');
        // E710 grew the mcp row a second verb and audit MCP-5 a third (`mcp
        // trust`): session held two second words, mcp three, completion one
        // line of three shells — eight leaf rows. P-A3 grew session to five
        // rows (list, show, rename, delete, and one pin|unpin|archive|unarchive
        // line) — eleven. C-MCP-5.b grew mcp to four (`mcp serve`) — twelve.
        // M9 grew session to six (`session import`) and mcp to five
        // (`mcp auth login`) — fourteen.
        self::assertSame(14, preg_match_all('/^  (doctor|models|session|mcp|completion)\b/m', $block), 'the block no longer carries the fourteen leaf rows the code dispatches (session and mcp hold their own second words)');
        foreach (['doctor', 'models', 'session list', 'session import', 'session delete', 'mcp list', 'mcp auth', 'mcp serve', 'lsp install', 'lsp list', 'serve', 'completion bash|zsh|fish'] as $row) {
            self::assertStringContainsString('  ' . $row, $block, "the help block lost the `{$row}` row the page's list quotes");
        }
        self::assertStringContainsString('none of them opens the TUI or needs a provider, an API key or a terminal; each answers and exits except serve and mcp serve, which run until stopped', self::markdownProse($block), 'the help heading lost the promise the page repeats ("none of those six needs a provider, an API key or a terminal; five answer and exit")');

        // O-3a: `serve` arrived, and it is the web UI's WebSocket server, not an
        // MCP one — the page says which, rather than the old "there is none".
        self::assertTrue(in_array('serve', $commands, true), 'the serve subcommand left the roster — the page still describes it');
        self::assertStringContainsString('`candy-code serve` is not one of them', $mcp, 'the serve-is-not-MCP claim left the page');
        self::assertStringContainsString('fifteen answer and exit, and `serve` runs until it is stopped', $mcp, 'the page lost the count of subcommands that exit before the one that does not');
        foreach (['McpServer', 'GitMcpServer', 'GitCommandHandlers', 'HttpMcpServer', 'SseMcpServer', 'StdioMcpServer'] as $class) {
            self::assertTrue(
                interface_exists(self::serverClassNamespace($class) . $class) || class_exists(self::serverClassNamespace($class) . $class),
                "the page enumerates {$class} among the server halves and it is gone",
            );
        }

        self::assertSame(
            1,
            preg_match('/`run` is a nineteenth \(the `\$arg === .run.` arm in `Cli\\\\ArgvParser`/', $mcp),
            'the run-is-a-sixteenth sentence no longer cites the argv arm by symbol — the drifted line-number anchor it used to carry is the reason this pin exists',
        );
        self::assertSame(0, preg_match('/ArgvParser` line \d+/', $mcp), 'a bare line-number anchor came back into the page — E686 law: symbols by name, never by line');
        self::assertStringContainsString("\$arg === 'run' && !\$promptRequested", self::sourceOf('Cli/ArgvParser.php'), 'the bare-run arm the sentence cites is no longer shaped this way');
        self::assertFalse(in_array('run', $commands, true), 'run joined the subcommand roster — the answer-and-exit vs serve split the page draws collapses');
        self::assertSame(
            1,
            preg_match('/candy-code run "<prompt>".*Alias for -p/s', $helpSource),
            'the Usage block stopped labelling run as an alias for -p',
        );
        self::assertStringContainsString('it is an alias for `-p`', $mcp, 'the alias half of the page sentence drifted from the help block');
        self::assertCount($wordNumbers['nineteen'], array_merge($commands, ['run']), 'the roster-overrun arithmetic broke against the live roster');

        // E695 in-step: the auth section's new attachment truth, bound to the
        // code that makes it true — the page may only claim what the request
        // path actually does.
        self::assertSame(
            1,
            preg_match('/carries the stored\s+access token as a bearer `Authorization` header/', $mcp),
            'the page stopped stating that http requests carry the stored bearer token — E695 made the store read-bearing, keep prose and wiring moving together',
        );
        $httpSource = self::libSourceOf('HttpMcpServer.php');
        // P3-7 S5: the transport consults the desk seam BY URL — the product
        // resolver on the other side of the seam is what calls the store's
        // validAuthFor. Both halves named: the page's exact-URL key claim
        // rides the pair, not one literal.
        self::assertStringContainsString('($this->bearerResolver)($this->url)', $httpSource, 'the request path no longer consults the bearer seam by server URL — the page exact-URL key claim is unfounded');
        self::assertStringContainsString('validAuthFor($url)', self::sourceOf('MCP/McpClient.php'), 'the host side of the seam stopped routing the URL to validAuthFor — the store is no longer keyed by the exact URL');
        self::assertTrue(
            method_exists(\SugarCraft\McpClient\OAuthClientRegistration::class, 'validAuthFor'),
            'validAuthFor vanished — the page names validAuth as the refresh leg it rides',
        );
        self::assertStringContainsString(
            'return $this->validAuth(',
            self::libSourceOf('OAuthClientRegistration.php'),
            'the store stopped delegating to validAuth — the page refresh-before-attach sentence drifts',
        );
        self::assertSame(
            1,
            preg_match('/wins — the store is then not\s+consulted/', $mcp),
            'the precedence sentence reworded — pin both doc and the case-insensitive guard beside it',
        );
        self::assertStringContainsString('strcasecmp((string) $headerName, \'Authorization\')', $httpSource, 'the static-header precedence guard changed shape — the page precedence sentence needs re-measuring');
    }

    /**
     * E701 (BI): the discovery key roster. The loopback flow reads exactly
     * three metadata keys, and docs/MCP.md may only name what the flow
     * actually asks for. The roster is DERIVED from the flow's own source —
     * `$metadata['...']` reads — not copied, so renaming a key in code and
     * not in prose goes red at the prose leg, and adding a fourth key goes
     * red at the count leg the same step.
     */
    public function testLoginDiscoveryNamesExactlyTheKeysTheFlowReads(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $mcp = self::markdownProse($raw);
        $flowSource = self::libSourceOf('OAuthLoopbackFlow.php');

        preg_match_all("/\\\$metadata\['([a-z_]+)'\]/", $flowSource, $reads);
        $keys = array_values(array_unique($reads[1]));
        sort($keys);
        self::assertSame(
            ['authorization_endpoint', 'registration_endpoint', 'token_endpoint'],
            $keys,
            'the discovery roster moved — the page and this pin ride the same three keys',
        );

        foreach ($keys as $key) {
            self::assertStringContainsString('`' . $key . '`', $mcp, "the page stopped naming the endpoint key `{$key}` the flow reads");
        }

        // Audit MCP-6: the well-known literals live in the ONE discovery
        // helper both `add` and `login` call, and the flow must call it.
        $discoverySource = self::libSourceOf('OAuthDiscovery.php');
        self::assertStringContainsString('new OAuthDiscovery(', $flowSource, 'the flow stopped discovering through the shared helper — the page sentence about discovery must move with it');
        foreach (['/.well-known/oauth-authorization-server', '/.well-known/oauth-protected-resource'] as $suffix) {
            self::assertStringContainsString("'{$suffix}'", $discoverySource, "the well-known literal {$suffix} left the discovery helper — the page sentence about discovery must move with it");
            self::assertStringContainsString($suffix, $mcp, "the page no longer states the discovery path {$suffix} the helper uses");
        }
    }

    /**
     * E701 (BJ): the wait budget. The 300 s figure the page prints is the
     * class constant the flow defaults to, and the `-- --timeout N` form the
     * page shows is the exact usage hint the verb emits — one number, three
     * surfaces, zero copies.
     */
    public function testLoginWaitBudgetIsTheConstantTheProsePrints(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $mcp = self::markdownProse($raw);

        $budget = constant('SugarCraft\McpClient\OAuthLoopbackFlow::DEFAULT_TIMEOUT_SECONDS');
        self::assertSame(300.0, $budget, 'the default wait moved — the page figure moves with it');
        self::assertSame(1, preg_match('/bounded by 300 s/', $mcp), 'the page no longer prints the 300 s the constant holds');

        self::assertStringContainsString('[-- --timeout N]', $raw, 'the page fence stopped showing the separator-qualified flag form');
        $hint = "Usage: candy-code mcp auth login <server> [token-url] [authorize-url] [registration-url] [-- --timeout N]";
        // 15b-14-2: the hint is one catalogue entry the three doors share.
        self::assertSame($hint, (require \dirname(__DIR__, 2) . '/lang/en.php')['cli.mcp.auth.usage'], 'the verb usage hint no longer states the same invocation the page fence shows');
        self::assertSame(3, substr_count(self::sourceOf('Cli/Subcommands.php'), "Lang::t('cli.mcp.auth.usage')"), 'the three login doors no longer all print the one usage hint');
    }

    /**
     * E701 (BK): the command word itself. The page prints
     * `candy-code mcp auth login` as THE way to log in; this pins that the
     * dispatch actually reaches an auth verb (gate literals), that the
     * completion roster carries the noun under mcp, and that the chat arm
     * stays pure guidance — a flow call from the chat surface would mean the
     * page and the terminal contract both lied.
     */
    public function testTheLoginCommandWordRoutesThroughTheVerbGateAndGuidanceArm(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $mcp = self::markdownProse($raw);
        self::assertSame(2, substr_count($mcp, 'candy-code mcp auth login <server>'), 'the page shell form changed count (fence + the re-login instruction) — re-measure this arm beside Subcommands and the page');

        $subcommands = self::sourceOf('Cli/Subcommands.php');
        self::assertStringContainsString("if (\$verb === 'auth') {", $subcommands, 'the auth verb gate left mcp() — the page command word reaches nothing');
        self::assertStringContainsString("if (\$action !== 'login') {", $subcommands, 'the verb gate stopped demanding login — an unknown action could reach the flow');

        $roster = (new \ReflectionClass(\SugarCraft\Code\Cli\Subcommands::class))->getConstant('SUBCOMMAND_ACTIONS');
        self::assertSame(['list', 'auth', 'import', 'trust', 'serve'], $roster['mcp'], 'the completion roster for mcp drifted from the verbs the gate implements');

        $authSource = self::sourceOf('Commands/McpAuthCommand.php');
        self::assertStringContainsString("'login' => \$this->printLoginGuidance(),", $authSource, 'the chat arm no longer routes login to guidance');
        self::assertStringNotContainsString('new OAuthLoopbackFlow(', $authSource, 'the chat surface must only MENTION the flow, never construct it');
        self::assertStringContainsString("Lang::t('cmd.mcp-auth.login-guidance')", $authSource, 'the guidance arm stopped printing its catalogue text');
        self::assertStringContainsString('candy-code mcp auth login <server>', \SugarCraft\Code\Lang::inLocale('en', static fn (): string => \SugarCraft\Code\Lang::t('cmd.mcp-auth.login-guidance')), 'the guidance stopped printing the very form the page names');
    }

    /**
     * E686 tranche-9 (BA): the $onEvent roster of src/Backend.php. Four
     * sources of truth collapse to one set — the class doc-block's
     * {@see Events\...} cites, complete()'s literal `@param` union,
     * EngineBackend::encodeEvent()'s parameter union (which the page itself
     * names as the authority) and decodeEvent()'s return union — each short
     * name resolved through EngineBackend's use-imports and checked to exist.
     * encodeEvent admits the ToolStarted/ToolFinished pair PLUS SpendCapBreached
     * and the SubAgentActivity beat channel, so the FULL quartet is bound here;
     * the narrower tool-pair unions in Runtime::emit()/Chat::enqueueToolEvent()
     * are emission sites, not the channel authority, and are deliberately NOT
     * what this arm compares. (Widened in-step when the subagent frame kind
     * landed — the quartet is what the forked child can now actually send.
     * Widened again in-step for WEB-4: the roster is now the seven the
     * encoder admits, ToolProgress's live tail frames included.)
     */
    public function testOnEventRosterIsTheWireEncodersOwnUnion(): void
    {
        $backendSource = self::sourceOf('Backend.php');
        $engineSource = self::sourceOf('Backend/EngineBackend.php');
        $wordNumbers = ['five' => 5, 'six' => 6, 'seven' => 7];

        self::assertSame(
            1,
            preg_match('/\*\*Turn-lifecycle events:\*\*/', self::markdownProse($backendSource)),
            'the class doc-block section the roster claim lives in was reworded — re-pin with it',
        );
        $section = (string) preg_replace('/^.*\*\*Turn-lifecycle events:\*\*/s', '', $backendSource);
        $section = explode(\chr(42) . \chr(42) . 'Reasoning:' . \chr(42) . \chr(42), $section)[0];
        preg_match_all('/\{\@see Events\\\\([A-Za-z]+)\}/', $section, $cited);
        self::assertCount(7, $cited[1], 'the doc-block section stopped naming exactly seven event classes');
        self::assertSame(
            ['ToolStarted', 'ToolFinished', 'SpendCapBreached', 'SubAgentActivity', 'ContextLedgerChanged', 'MediaProgress', 'ToolProgress'],
            array_values(array_unique($cited[1])),
            'the prose quartet in the class doc-block drifted — the encoder union below is the authority the page itself names',
        );
        self::assertStringContainsString('not a prose list, is the authority', self::markdownProse($section), 'the sentence naming the encoder as authority left — this arm exists to make it true');

        $param = (string) preg_replace('/^.*?\@param callable\|null \$onEvent/s', '', $backendSource);
        $param = (string) explode('public function complete(', $param)[0];
        self::assertSame(
            1,
            preg_match('/`function\(Events\\\\([A-Za-z]+)\|Events\\\\([A-Za-z]+)\|Events\\\\([A-Za-z]+)\|Events\\\\([A-Za-z]+)\|Events\\\\([A-Za-z]+)\|Events\\\\([A-Za-z]+)\|Events\\\\([A-Za-z]+) \$event\): void`/', $param, $union),
            'complete()\'s @param no longer states a seven-class union inline — the page promise this arm guards is that union',
        );
        $documentedUnion = [$union[1], $union[2], $union[3], $union[4], $union[5], $union[6], $union[7]];
        self::assertStringContainsString('type-matches these seven covers the channel', self::markdownProse($section), 'the "these seven" count word left the section — flip it with the roster, census-trio law');
        self::assertCount($wordNumbers['seven'], $documentedUnion);

        $encode = null;
        $decode = null;
        foreach (self::functionSpans($engineSource) as $span) {
            $encode ??= 'encodeEvent' === $span['name'] ? $span : null;
            $decode ??= 'decodeEvent' === $span['name'] ? $span : null;
        }
        self::assertIsArray($encode, 'EngineBackend::encodeEvent() vanished — the interface names it as the roster authority');
        self::assertIsArray($decode, 'EngineBackend::decodeEvent() vanished — the replay side of the same channel');
        $encodeText = (string) substr($engineSource, $encode['begin'], $encode['end'] - $encode['begin']);
        $decodeText = (string) substr($engineSource, $decode['begin'], $decode['end'] - $decode['begin']);
        self::assertSame(
            1,
            preg_match('/function encodeEvent\(([A-Za-z|]+) \$event\)/', $encodeText, $encodeUnion),
            'encodeEvent() no longer takes a bare class union — the authority stopped being a type',
        );
        $admitted = explode('|', $encodeUnion[1]);
        self::assertSame(
            1,
            preg_match('/function decodeEvent\([^)]*\): ([A-Za-z|]+)\|null/', $decodeText, $decodeUnion),
            'decodeEvent() no longer returns the union-or-null shape the interface documents',
        );
        $decoded = explode('|', $decodeUnion[1]);

        preg_match_all('/^use SugarCraft\\\\Code\\\\Events\\\\([A-Za-z]+);$/m', $engineSource, $imports);
        foreach (array_merge($admitted, $decoded) as $short) {
            self::assertTrue(in_array($short, $imports[1], true), "encode/decode union names {$short} without a matching Events import — the resolution below would be a guess");
            self::assertTrue(class_exists('SugarCraft\Code\Events\\' . $short), "SugarCraft\\Code\\Events\\{$short} no longer exists — the wire channel's roster lost a member");
        }

        self::assertEqualsCanonicalizing($admitted, $decoded, 'the encoder admits one roster and the decoder replays another');
        self::assertEqualsCanonicalizing($admitted, $documentedUnion, 'complete()\'s @param union drifted from what encodeEvent() admits — the parameter type, not prose, is the authority');
        self::assertEqualsCanonicalizing($admitted, array_values(array_unique($cited[1])), 'the class doc-block cites stopped matching the encoder union — the page names encodeEvent() as authority');

        $observers = preg_match_all('/@param callable\|null \$onEvent [a-z]+ turn-lifecycle observer/i', $backendSource);
        self::assertSame(2, $observers, 'the two $onEvent @param lines no longer BOTH read turn-lifecycle — completeAsync carried the stale "tool-lifecycle" wording this tranche fixed IN-STEP');
        $async = (string) preg_replace('/^.*\@param callable\|null \$onEvent Optional turn-lifecycle/s', '', $backendSource);
        self::assertStringContainsString('{@see complete()}', $async, 'completeAsync() no longer defers its union to complete() — the single-source property this pin asserts');
    }

    /**
     * E686 tranche-10 (BB): MEMORY.md's index bounds and scope vocabulary. The
     * page went unguarded for nine tranches because its figures are private —
     * MAX_INDEX_LINES/MAX_INDEX_BYTES are private consts, the scope mapping is
     * the body of a private method, and the `local` sentence is an absence
     * claim. All three re-derive cleanly: the constants through reflection,
     * the mapping by invoking normalizeScope() itself, and the absence through
     * a comment-stripped literal scan over every src/ file.
     */
    public function testMemoryIndexBoundsAndScopeVocabularyNameTheStoreTheyDescribe(): void
    {
        $doc = self::markdownProse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/MEMORY.md'));
        $store = new \ReflectionClass('SugarCraft\Code\Memory\MemoryStore');

        self::assertSame(
            1,
            preg_match('/`MAX_INDEX_LINES = (\d+)` and `MAX_INDEX_BYTES = (\d+) \* (\d+)`/', $doc, $bounds),
            'MEMORY.md no longer states the index bounds pair in the sentence this arm pins',
        );
        self::assertSame(
            (int) $bounds[1],
            (int) $store->getReflectionConstant('MAX_INDEX_LINES')->getValue(),
            'MAX_INDEX_LINES drifted from the figure the page quotes without the page following',
        );
        self::assertSame(
            (int) $bounds[2] * (int) $bounds[3],
            (int) $store->getReflectionConstant('MAX_INDEX_BYTES')->getValue(),
            'MAX_INDEX_BYTES no longer equals the product the page itself spells out',
        );

        self::assertSame(
            1,
            preg_match('/enum.s cases are ((?:`\w+`, )+`\w+`) — but/', $doc, $casesCite),
            'the MemoryScope cases sentence left its pinned shape — re-point the arm, do not delete the claim',
        );
        preg_match_all('/`(\w+)`/', $casesCite[1], $documentedCases);
        self::assertSame(
            array_map(static fn (\UnitEnum $case): string => $case->name, MemoryScope::cases()),
            $documentedCases[1],
            'the documented case roster no longer matches MemoryScope::cases() in word or order',
        );

        $normalize = $store->getMethod('normalizeScope');
        $normalize->setAccessible(true);
        $bare = $store->newInstanceWithoutConstructor();
        $derivedDirs = [];
        foreach (MemoryScope::cases() as $case) {
            $derivedDirs[$case->name] = (string) $normalize->invoke($bare, $case);
        }

        self::assertSame(
            1,
            preg_match('/string-based caller says ((?:`\w+`, )+`\w+`), and/', $doc, $stringCallers),
            'the string-vocabulary half of the naming note is gone',
        );
        preg_match_all('/`(\w+)`/', $stringCallers[1], $documentedDirs);
        self::assertSame(
            array_values($derivedDirs),
            $documentedDirs[1],
            'the documented caller strings no longer match what normalizeScope() answers per case',
        );

        self::assertSame(
            1,
            preg_match('/store has (\w+) scopes — ((?:`\w+`(?:, | and )?)+)\./u', $doc, $tiers),
            'the three-tier sentence left its pinned shape',
        );
        $wordNumbers = ['three' => 3];
        self::assertArrayHasKey($tiers[1], $wordNumbers, 'the spelled scope count is now a word this arm cannot judge — re-read it into the map deliberately');
        preg_match_all('/`(\w+)`/', $tiers[2], $documentedTiers);
        self::assertCount($wordNumbers[$tiers[1]], $documentedTiers[1], 'the spelled scope count and the listed directory names no longer agree');
        self::assertEqualsCanonicalizing(
            array_values($derivedDirs),
            $documentedTiers[1],
            'the tier section lists directories normalizeScope() no longer answers',
        );

        self::assertSame(
            1,
            preg_match('/and `(\w+)` appears nowhere\s+else in the codebase/u', $doc, $absence),
            'the absence claim lost its sentence — the naming note needs re-arming, not silence',
        );
        // r81-rv MAJOR-1: the sentence must stay SCOPED. E708 put a live
        // `'local'` outside the memory vocabulary, so the un-scoped tree-wide
        // reading of this claim is false — and without this leg a revert to
        // that wording survived the whole arm (the regex ends at 'codebase',
        // matching both shapes; the roster scan reads code, not prose).
        self::assertStringContainsString(
            'as a memory spelling',
            $doc,
            'the absence claim shed its memory-vocabulary scope while this arm kept judging it as if scoped — the tree-wide sentence is false since E708',
        );
        $needle = $absence[1];
        $sites = [];
        foreach (self::srcTexts() as $relative => $text) {
            foreach (\PhpToken::tokenize($text) as $token) {
                if ($token->is(T_COMMENT) || $token->is(T_DOC_COMMENT)) {
                    continue;
                }
                if ($token->is(T_CONSTANT_ENCAPSED_STRING) && trim($token->text, "'\"") === $needle) {
                    $sites[$relative] = true;
                }
            }
        }
        // E708 moved this from a one-name list to a two-name roster WITH
        // reasons, not a widening of tolerance: the page's claim still holds
        // over the memory vocabulary, and the one other live `'local'` in
        // src/ is the MCP transport alias — the same word in an unrelated
        // vocabulary (opencode spells stdio `local`). A THIRD carrier of any
        // kind redds here until it is judged into this roster or the claim
        // is re-argued.
        // E710 is the first exercise of the message's second half — the
        // judged carrier MOVED: the alias table left McpClient for
        // McpForeignTranslate, the shared vocabulary the importer reads
        // through. Same carrier count, same unrelated vocabulary, new file.
        // W4 gate (crush-media) is the third carrier the message warned of,
        // judged IN rather than the claim re-argued: ImportPng::VIA_LOCAL is
        // a PNG-parameters import CHANNEL label ('local' chunk vs the gated
        // server png-info helper) — a third unrelated vocabulary, neither
        // memory nor transport. The page's memory-scoped claim still holds.
        // C-EXT-1.b is the fourth: ClaudeSettingsHooks::SCOPE_LOCAL names the
        // Claude settings TIER a row was generated from (settings.local.json)
        // — the vendor's own word for its per-checkout override, a fourth
        // unrelated vocabulary. The page's memory-scoped claim still holds.
        // ScopedBashGrant is the fifth: `local` the shell builtin, in its list
        // of builtins that change the shell's own state; ShellAssignments, the
        // sixth, lists the same builtin among those that set a variable.
        self::assertSame(
            ['src/Agents/MemoryScope.php', 'src/Agents/ScopedBashGrant.php', 'src/Hooks/ClaudeSettingsHooks.php', 'src/MCP/McpForeignTranslate.php', 'src/Permissions/ShellAssignments.php', 'src/Tui/MediaForm/ImportPng.php'],
            array_keys($sites),
            sprintf('the page enumerates every live `%s` carrier by name — a new one appeared, or a judged one moved', $needle),
        );
        self::assertStringContainsString(
            "'local' => 'stdio'",
            self::sourceOf('MCP/McpForeignTranslate.php'),
            'the roster exempts the transport-alias carrier ONLY as the E708 vocabulary — the exemption must name its own ground (E710 moved that ground to McpForeignTranslate)',
        );
        self::assertSame($needle, MemoryScope::Local->value, 'MemoryScope::Local no longer backs onto the string the absence claim quotes');
    }

    /**
     * E686 tranche-10 (BC): MEMORY.md's entry vocabulary and folding policy —
     * the scope union signature, the no-scope pair, the four entry types, the
     * `type: pattern` no-tags add shape, the `/memory add` default, and the
     * project-only fold are each re-derived from reflection or the call sites
     * themselves, and the two wiring tests the page cites must still exist.
     */
    public function testMemoryPromptFoldingPolicyReadsTheCallShapesItStates(): void
    {
        $doc = self::markdownProse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/MEMORY.md'));
        $store = new \ReflectionClass('SugarCraft\Code\Memory\MemoryStore');

        self::assertSame(
            1,
            preg_match('/takes a scope accepts `(\w+)\|(\w+)`/', $doc, $union),
            'the union-signature sentence is gone from the naming note',
        );
        $enumClass = 'SugarCraft\Code\Agents\\' . $union[2];
        self::assertTrue(class_exists($enumClass), sprintf('the quoted union names %s, which no longer resolves under SugarCraft\Code\Agents — the cite rotted, not (just) the doc', $union[2]));
        $scopeMethods = [];
        foreach ($store->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getParameters() as $parameter) {
                if ($parameter->getName() !== 'scope') {
                    continue;
                }
                $scopeMethods[] = $method->getName();
                $declared = explode('|', (string) $parameter->getType());
                sort($declared);
                $quoted = [$union[1], $enumClass];
                sort($quoted);
                self::assertSame(
                    $quoted,
                    $declared,
                    sprintf('%s() no longer takes the union the page quotes', $method->getName()),
                );
            }
        }
        self::assertNotEmpty($scopeMethods, 'no public MemoryStore method takes a scope parameter at all — the naming note became fiction');

        self::assertSame(
            1,
            preg_match('/`(\w+)\(\)` and `(\w+)\(\)` take no scope at all/u', $doc, $noScope),
            'the no-scope pair sentence is gone',
        );
        foreach ([$noScope[1], $noScope[2]] as $method) {
            foreach ($store->getMethod($method)->getParameters() as $parameter) {
                self::assertNotSame('scope', $parameter->getName(), sprintf('the page says %s() takes no scope, yet it grew a scope parameter', $method));
            }
        }

        self::assertSame(
            1,
            preg_match('/supports ((?:`\w+`(?:, | and )?)+), but/u', $doc, $typesCite),
            'the MemoryEntry type-roster sentence left its pinned shape',
        );
        preg_match_all('/`(\w+)`/', $typesCite[1], $documentedTypes);
        $entryDoc = (string) (new \ReflectionClass('SugarCraft\Code\Memory\MemoryEntry'))->getConstructor()->getDocComment();
        self::assertSame(
            1,
            preg_match("/Entry type: ('(?:\w+)',(?: '(?:\w+)',?)*(?: or '(?:\w+)')?)/", $entryDoc, $rosterLine),
            'MemoryEntry no longer lists its four types in the @param the page derives from',
        );
        preg_match_all("/'(\w+)'/", $rosterLine[1], $derivedTypes);
        self::assertSame($derivedTypes[1], $documentedTypes[1], 'the page roster and MemoryEntry\'s @param roster no longer match in word or order');

        self::assertSame(
            1,
            preg_match('/creates the entry with `type: (\w+)`/u', $doc, $addShape),
            'the add-shape sentence is gone',
        );
        self::assertSame(
            $derivedTypes[1][0],
            $addShape[1],
            'the page says the chat command writes only the FIRST roster type, yet the quoted type is no longer first',
        );
        $addBody = self::bodyExcerpt(self::sourceOf('Memory/MemoryStore.php'), 'add');
        self::assertStringContainsString("type: '" . $addShape[1] . "'", $addBody, 'MemoryStore::add() no longer stamps the type the page quotes');

        // The `/memory` arms left Chat for Host\Commands\MemoryCommand (roadmap
        // O-2h), where a headless session runs them too; read them there.
        $chatAdd = self::bodyExcerpt(self::sourceOf('Host/Commands/MemoryCommand.php'), 'add');
        // 5.1-2: the chat command saves through MemoryWriter, whose save()
        // defaults are the add() shape the page states — type pattern, no tags.
        self::assertStringContainsString('->save($content, $scope)', $chatAdd, 'the chat command no longer calls MemoryWriter::save() in the two-argument no-tags shape the page states');
        self::assertStringContainsString(
            "string \$scope = 'project', string \$type = '" . $addShape[1] . "', array \$tags = []",
            self::sourceOf('Memory/MemoryWriter.php'),
            'MemoryWriter::save() no longer defaults to the type the page quotes with no tags',
        );
        self::assertStringNotContainsString('->add($content, $scope,', $chatAdd, 'the chat command started passing tags — the "and no tags" sentence needs rewriting in the same change');

        self::assertSame(
            1,
            preg_match('/`\/memory add` defaults to `(\w+)`/u', $doc, $default),
            'the add-default sentence is gone',
        );
        // The CHAT command's default, read off its own body: roadmap 0.6 moved
        // `/memory add` to `project` while `MemoryStore::add()` (a library
        // API with other callers) kept its own default.
        self::assertSame(
            1,
            preg_match("/\\\$scope = '(\\w+)';/", $chatAdd, $chatDefault),
            'MemoryCommand::add() no longer seeds its scope from one literal default',
        );
        self::assertSame($default[1], $chatDefault[1], '/memory add no longer defaults to the scope the page names');

        self::assertSame(
            1,
            preg_match('/\*\*`(\w+)` and `(\w+)` reach the prompt; `(\w+)` never does\.\*\*/u', $doc, $tiers),
            'the bolded two-prompt-tier policy sentence is gone',
        );
        $caseOf = static function (string $value): ?string {
            foreach (MemoryScope::cases() as $case) {
                // `agent` is the on-disk spelling of MemoryScope::Local.
                if ($case->value === $value || ($value === 'agent' && $case === MemoryScope::Local)) {
                    return $case->name;
                }
            }

            return null;
        };
        $foldCases = [$caseOf($tiers[1]), $caseOf($tiers[2])];
        $neverCase = $caseOf($tiers[3]);
        self::assertNotContains(null, $foldCases, sprintf('a prompt scope the page names (%s, %s) is no longer an enum value', $tiers[1], $tiers[2]));
        self::assertNotNull($neverCase, sprintf('the never-prompted scope the page names (%s) is no longer an enum value', $tiers[3]));
        $captureBody = self::bodyExcerpt(self::sourceOf('Context/MemoryBlock.php'), 'capture');
        foreach ($foldCases as $foldCase) {
            self::assertStringContainsString('list(MemoryScope::' . $foldCase . ')', $captureBody, 'capture() no longer reads a scope list the policy sentence names');
        }
        // E25 piece 2 grew capture() a SECOND read of the project scope (the
        // repo-local store alongside the home one), so the census is of
        // DISTINCT scopes, not of call shapes — the two prompt tiers stay the
        // policy the page states, and any foreign scope joining the fold
        // still reddens here.
        preg_match_all('/MemoryScope::(\w+)/', $captureBody, $foldScopes);
        $distinct = array_values(array_unique($foldScopes[1]));
        sort($distinct);
        $expected = $foldCases;
        sort($expected);
        self::assertSame(
            $expected,
            $distinct,
            'capture() reads a scope set other than the two prompt tiers the page names — the policy prose must say so',
        );
        self::assertNotContains($neverCase, $distinct, 'the scope the page says never reaches the prompt is folded by capture()');

        self::assertSame(
            1,
            preg_match('/`Runtime::(\w+)\(\)` folds in a `MemoryBlock`/u', $doc, $fold),
            'the folding sentence left its pinned shape',
        );
        $runtimeText = self::sourceOf('Runtime.php');
        self::assertSame(
            1,
            preg_match('/assemblePrompt\(\$this->(\w+)\(/', self::bodyExcerpt($runtimeText, $fold[1]), $hop),
            sprintf('%s() no longer assembles through a single sections generator — the page attributes the fold to it by name', $fold[1]),
        );
        $runtimeSpans = [];
        foreach (self::functionSpans($runtimeText) as $runtimeSpan) {
            $runtimeSpans[$runtimeSpan['name']] = $runtimeSpan;
        }
        self::assertArrayHasKey($hop[1], $runtimeSpans, 'the sections generator the prompt assembly delegates to no longer exists on Runtime');
        $sectionsText = (string) substr($runtimeText, $runtimeSpans[$hop[1]]['begin'], $runtimeSpans[$hop[1]]['end'] - $runtimeSpans[$hop[1]]['begin']);
        self::assertStringContainsString('memorySnapshot(', $sectionsText, 'the sections generator no longer folds the memoized snapshot — the attribution of the fold to the named entry point runs through exactly this hop');
        $onceNumbers = ['once' => 1];
        self::assertSame(
            1,
            preg_match('/captured (\w+) per \*\*session\*\* through/u', $doc, $memo),
            'the once-per-session memo sentence left its shape — ISS-116 healed this page from "per Runtime" to the session granularity SessionPromptMemo actually implements; the two contrast halves below are pinned as sentence shape only',
        );
        self::assertStringContainsString('not once per step', $doc, 'the step-granularity rejection left its shape');
        self::assertStringContainsString('not once per `Runtime`', $doc, 'the per-Runtime rejection left its shape — the memo census below IS its refutation');
        self::assertArrayHasKey($memo[1], $onceNumbers, 'the memo count is now a word this arm cannot judge');
        self::assertSame($onceNumbers[$memo[1]], substr_count($runtimeText, '$this->memoryBlock ??='), 'the memo count the page spells no longer matches the memoization sites in src');

        preg_match_all('/`(MemoryPromptWiringTest)::(\w+)`/u', $doc, $wiringCites, PREG_SET_ORDER);
        self::assertNotEmpty($wiringCites, 'the wiring-test cites vanished from the folding section');
        foreach ($wiringCites as $cite) {
            self::assertTrue(
                method_exists('SugarCraft\Code\Tests\Integration\\' . $cite[1], $cite[2]),
                sprintf('%s::%s no longer exists — the page names a test that never runs', $cite[1], $cite[2]),
            );
        }
    }

    /**
     * E694 slice-A (AQ): MEMORY.md's store-ops sentences must keep reading the
     * `/memory` arms they state. Every referent is derived LIVE from the
     * `Host/Commands/MemoryCommand.php` bodies (in Chat.php until roadmap
     * O-2h) — no hand-typed roster beside the prose (the gg2 MAJOR's failure
     * mode): precedence is the forRoot-before-home-get order inside
     * locate()'s span; delete/edit route THROUGH locate(); list/search
     * consult the repo resolver and group under the shared banner builder;
     * clear keeps EXACTLY ONE store-mutating call (the home one) behind a
     * refusal that carries no '--force'-shaped escape — the r76 ruling's
     * "unconditional" in code shape.
     */
    public function testMemoryStoreOpsSentenceReadsTheChatArmsItStates(): void
    {
        $doc = self::markdownProse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/MEMORY.md'));
        self::assertSame(
            1,
            preg_match('/Since r75 `\/memory delete` and `\/memory edit` claim the same precedence — an id resolves in the repo store first, so the entry the prompt shows is the entry the command removes/u', $doc),
            'the store-precedence sentence left MEMORY.md — this arm and the doc-debt sentence land or revert together',
        );
        self::assertSame(
            1,
            preg_match('/read both stores and group their rows under a banner naming the store each row lives in/u', $doc),
            'the grouped-listing sentence left its pinned shape',
        );
        self::assertSame(
            1,
            preg_match('/bulk clear remains a home-store command and REFUSES, touching nothing, while the repo store holds project notes/u', $doc),
            'the bulk-clear refusal sentence left its pinned shape',
        );

        // The arms live in Host\Commands\MemoryCommand since roadmap O-2h.
        $chatText = self::sourceOf('Host/Commands/MemoryCommand.php');
        // locate() routes through MemoryWriter::locate(), the router the
        // Memory tool shares, so the repo-first walk is pinned there.
        self::assertStringContainsString(
            'writer($home, $root)->locate(',
            self::bodyExcerpt($chatText, 'locate', 300),
            'MemoryCommand::locate() no longer resolves through MemoryWriter::locate() — the "resolves in the repo store first" clause lost its code home',
        );
        $locate = self::bodyExcerpt(self::sourceOf('Memory/MemoryWriter.php'), 'locate', 600);
        $repoAt = strpos($locate, '$this->repository()');
        $homeAt = strpos($locate, '$this->home()');
        self::assertNotFalse($repoAt, 'MemoryWriter::locate() no longer consults the repo store — the "resolves in the repo store first" clause lost its code home');
        self::assertNotFalse($homeAt, 'MemoryWriter::locate() no longer reads the home store — the precedence sentence names a two-store walk');
        self::assertLessThan($homeAt, $repoAt, 'MemoryWriter::locate() flipped to home-first — the page and the fold law both say repo-first');

        foreach (['delete', 'edit'] as $arm) {
            self::assertStringContainsString(
                'self::locate(',
                self::bodyExcerpt($chatText, $arm),
                sprintf('the page says the per-id commands claim the shared precedence, yet %s() stopped routing through locate()', $arm),
            );
        }
        foreach (['list', 'search'] as $arm) {
            $body = self::bodyExcerpt($chatText, $arm);
            // The repo resolver directly, or through MemoryWriter::repository()
            // (the router the Memory tool shares; memorySearch moved there in 5.3-1).
            self::assertTrue(
                str_contains($body, 'forRoot') || str_contains($body, '->repository()'),
                sprintf('the page says list and search read both stores, yet %s() stopped consulting the repo resolver', $arm),
            );
            self::assertStringContainsString('storeBanner(', $body, sprintf('%s() no longer groups rows under the store banners the page names', $arm));
        }

        $clear = self::bodyExcerpt($chatText, 'clear');
        self::assertStringContainsString('forRoot', $clear, 'MemoryCommand::clear() no longer probes the repo store — the refusal the page promises has no code home');
        // The wording lives in the catalogue since 15b-14-4a: the arm names the
        // entry, and the entry's English carries the loud refusal.
        self::assertStringContainsString("'host.memory.clear.refused'", $clear, 'the refusal wording left the arm — the page still promises a loud, total refusal');
        self::assertStringContainsString(
            'Not cleared',
            \SugarCraft\Code\Lang::t('host.memory.clear.refused', ['dir' => '.candy-code/memory']),
            'the refusal entry stopped saying it refused — the page still promises a loud, total refusal',
        );
        self::assertSame(
            1,
            substr_count($clear, '->clear('),
            'MemoryCommand::clear() grew a second clear() call site — the page promises bulk clear touches ONLY the home store',
        );
        self::assertStringNotContainsString('--force', $clear, 'a force-shaped escape hatch appeared — the r76 ruling records the project-clear refusal as unconditional');
    }

    /**
     * E686 tranche-10 (BD): MEMORY.md's three-bounds table and the marker
     * arithmetic hanging off it. The rows are matched by the live class's own
     * public MAX_* names — no hand-typed roster — and the "exactly 512 bytes,
     * not 527" sentence is re-derived from MAX_ENTRY_BYTES plus the byte length
     * of the private TRUNCATION_MARKER.
     */
    public function testMemoryBoundsTableRowsAndMarkerArithmeticMatchTheConstants(): void
    {
        $doc = self::markdownProse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/MEMORY.md'));
        $block = new \ReflectionClass(MemoryBlock::class);

        self::assertSame(
            1,
            preg_match('/(\w+) bounds, not (\w+) — all three are `public const`/u', $doc, $countClaim),
            'the bounds preamble lost its count claim',
        );
        $wordNumbers = ['three' => 3, 'two' => 2];
        $boundsWord = strtolower($countClaim[1]);
        $counterWord = strtolower($countClaim[2]);
        self::assertArrayHasKey($boundsWord, $wordNumbers, 'the spelled bounds count is now a word this arm cannot judge — re-read it deliberately');
        self::assertArrayHasKey($counterWord, $wordNumbers, 'the spelled counter-claim ("not two") is now a word this arm cannot judge');
        $publicBounds = [];
        $privateBounds = [];
        foreach ($block->getReflectionConstants() as $constant) {
            if (!str_starts_with($constant->getName(), 'MAX_')) {
                continue;
            }
            if ($constant->isPublic()) {
                $publicBounds[$constant->getName()] = (int) $constant->getValue();
            } else {
                $privateBounds[] = $constant->getName();
            }
        }
        self::assertSame($wordNumbers[$boundsWord], count($publicBounds), sprintf('the page counts its bounds in words (%s), yet MemoryBlock now exposes %d public MAX_* constants', $countClaim[1], count($publicBounds)));
        self::assertNotSame($wordNumbers[$boundsWord], $wordNumbers[$counterWord], 'the preamble\'s two spelled counts collapsed onto each other');
        self::assertSame([], $privateBounds, 'a MAX_* bound went private — the page\'s "all three are public const" sentence is now false');

        $marker = (string) $block->getReflectionConstant('TRUNCATION_MARKER')->getValue();
        $rowValues = [];
        foreach (array_keys($publicBounds) as $name) {
            self::assertSame(
                1,
                preg_match('/`' . $name . '` \| (\d+) \|/u', $doc, $row),
                sprintf('the bounds table no longer carries the %s row this family pins', $name),
            );
            $rowValues[$name] = (int) $row[1];
            self::assertSame($publicBounds[$name], $rowValues[$name], sprintf('%s\'s table figure drifted from its public const', $name));
        }
        self::assertSame(1, substr_count($doc, '`' . $marker . '`'), sprintf('the visible %s marker is not quoted in the table exactly once (the table row carries it with its leading space)', var_export($marker, true)));
        self::assertSame(
            1,
            preg_match('/ends `XXXXX (\[…truncated\])`,? not/u', $doc, $ends),
            'the measured ends-with sentence is gone — the 512-vs-527 relation below needs a new home',
        );
        self::assertSame($marker, ' ' . $ends[1], 'the quoted marker no longer equals the byte-exact private const, leading space included');

        $entryName = null;
        $totalName = null;
        foreach (array_keys($publicBounds) as $name) {
            if (str_contains($name, '_ENTRY_BYTES')) {
                $entryName = $name;
            }
            if ($name === 'MAX_BYTES' || str_ends_with($name, '_BYTES')) {
                $totalName ??= $name;
            }
        }
        self::assertSame(
            1,
            preg_match('/`(\w+) <= (\w+)`/u', $doc, $relation),
            'the <= relation between the per-entry and total bounds left the prose',
        );
        self::assertArrayHasKey($relation[1], $rowValues, sprintf('the %s side of the quoted <= relation names %s, which is no longer one of this class\'s public bounds', $entryName, $relation[1]));
        self::assertArrayHasKey($relation[2], $rowValues, sprintf('the %s side of the quoted <= relation names %s, which is no longer one of this class\'s public bounds', $totalName, $relation[2]));
        self::assertLessThanOrEqual($rowValues[$totalName], $rowValues[$entryName], sprintf('%s <= %s stopped holding — the total bound is no longer a real ceiling with no first-entry exemption', $entryName, $totalName));

        self::assertSame(
            1,
            preg_match('/"(\d+), or one note, whichever is larger"/u', $doc, $fallback),
            'the quoted fallback-ceiling sentence is gone',
        );
        self::assertSame($rowValues[$totalName], (int) $fallback[1], 'the quoted fallback ceiling no longer names the total bound\'s value');

        self::assertSame(
            1,
            preg_match('/\*\*exactly (\d+) bytes\*\*/u', $doc, $cap),
            'the bolded exact-cap figure is gone from the marker paragraph',
        );
        self::assertSame($rowValues[$entryName], (int) $cap[1], 'the bolded cap no longer equals the per-entry bound');
        self::assertSame(
            1,
            preg_match('/not at the (\d+) it would be if the marker were added on top of the ceiling/u', $doc, $sum),
            'the 527-style counterfactual sentence is gone',
        );
        self::assertSame((int) $cap[1] + strlen($marker), (int) $sum[1], 'the stated counterfactual no longer equals cap + marker bytes — the paragraph\'s arithmetic is false');
        self::assertNotSame((int) $cap[1], (int) $sum[1], 'the paragraph now claims cap and cap+marker are the same number');
    }

    /**
     * E686 tranche-10 (BE): the `<project-memory>` fence section. The doc calls
     * PromptFence the single authority for the tag roster and makes three
     * behavioural promises about escape() — recognised tags rewrite only their
     * leading `<`, clean bodies pass through byte-for-byte, the function is
     * idempotent — all of which are replayed against the live class, while the
     * order-before-clip claim reads renderEntry()'s own nesting.
     */
    public function testProjectMemoryFenceRosterAndEscapePromiseHoldAgainstTheAuthority(): void
    {
        $doc = self::markdownProse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/MEMORY.md'));

        self::assertSame(
            1,
            preg_match('/roster — ((?:`[\w-]+`, )+`[\w-]+`) — and/u', $doc, $rosterCite),
            'the fence-tag roster sentence left its pinned shape',
        );
        preg_match_all('/`([\w-]+)`/', $rosterCite[1], $documentedTags);
        $tags = (array) (new \ReflectionClass(\SugarCraft\Plugins\Support\PromptFence::class))->getReflectionConstant('TAGS')->getValue();
        self::assertSame($tags, $documentedTags[1], 'the documented roster no longer matches PromptFence::TAGS in word or order — the page names PromptFence as the single authority');

        self::assertSame(
            1,
            preg_match('/### The `(<[\w-]+>)` fence/u', $doc, $heading),
            'the fence section heading stopped naming the tag it pins',
        );
        $blockText = self::sourceOf('Context/MemoryBlock.php');
        $fenceBody = self::bodyExcerpt($blockText, 'fence');
        self::assertSame(1, preg_match("/return '([^']+)'/", $fenceBody, $ret), 'MemoryBlock::fence() no longer answers a bare literal return');
        self::assertSame($heading[1], $ret[1], 'fence() answers a different tag than the section heading quotes');

        self::assertSame(
            1,
            preg_match('/leading `(<)` of a recognised open\/close tag to `([^`]+)`/u', $doc, $rewrite),
            'the rewrite promise lost its literal pair',
        );
        foreach ($tags as $tag) {
            self::assertSame($rewrite[2] . $tag . '>', PromptFence::escape($rewrite[1] . $tag . '>'), sprintf('an open %s<%s> no longer escapes to the documented form', $rewrite[1], $tag));
            self::assertSame($rewrite[2] . '/' . $tag . '>', PromptFence::escape($rewrite[1] . '/' . $tag . '>'), sprintf('a close %s</%s> no longer escapes to the documented form', $rewrite[1], $tag));
        }
        self::assertSame('plain note body where 3 < 4 holds', PromptFence::escape('plain note body where 3 < 4 holds'), 'a bare < inside a clean body is being rewritten — "touches nothing else" broke');

        $fenceTag = trim($heading[1], '<>');
        $forged = $rewrite[1] . '/' . $fenceTag . '>';
        self::assertSame(
            1,
            preg_match('/arrives as `([^`]+)` and cannot close/u', $doc, $arrival),
            'the forging sentence lost its arrival literal',
        );
        self::assertSame($arrival[1], PromptFence::escape($forged), 'a note forging its fence no longer arrives as the doc promises');
        self::assertSame(PromptFence::escape($forged), PromptFence::escape(PromptFence::escape($forged)), 'escape() stopped being idempotent — the page promises it plainly');

        self::assertSame(
            1,
            preg_match('/once each `<` costs (\w+) bytes/u', $doc, $cost),
            'the four-byte cost claim is gone from the escape-before-clip paragraph',
        );
        $costNumbers = ['four' => 4];
        self::assertArrayHasKey($cost[1], $costNumbers, 'the byte cost is now a word this arm cannot judge');
        self::assertSame($costNumbers[$cost[1]], strlen($rewrite[2]), 'the rewrite target no longer costs the bytes the page states per <');

        self::assertSame(1, preg_match('/runs \*before\* the clip/u', $doc), 'the order promise left the prose');
        $renderEntry = self::bodyExcerpt($blockText, 'renderEntry');
        self::assertSame(1, preg_match('/clip\(PromptFence::escape\(/', $renderEntry), 'renderEntry() no longer nests escape INSIDE the clip — the escape-before-clip sentence must be rewritten in the same change');

        preg_match_all('/`(MemoryBlockTest)::(\w+)`/u', $doc, $fenceCites, PREG_SET_ORDER);
        self::assertGreaterThanOrEqual(3, count($fenceCites), 'the fence section lost cites — the escape promises now stand untested-by-name');
        foreach ($fenceCites as $cite) {
            self::assertTrue(
                method_exists('SugarCraft\Code\Tests\Context\\' . $cite[1], $cite[2]),
                sprintf('%s::%s no longer exists — the page names a test that never runs', $cite[1], $cite[2]),
            );
        }
    }

    /**
     * E686 tranche-10 (BF): the foreign-import section. The `source:` tag, the
     * Local-scope-only write policy, the landing directory, the Chat sentinel
     * literal and the per-call UUID minting all re-derive from the importer,
     * the enum, the normalizer and the sentinel call site itself.
     */
    public function testForeignImportTagScopeAndSentinelNameTheLiveCode(): void
    {
        $doc = self::markdownProse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/MEMORY.md'));

        self::assertSame(
            1,
            preg_match('/tagged `(\w+:)<skill-source>` — the same `(\w+)` vocabulary/u', $doc, $tag),
            'the tagging sentence left its pinned shape',
        );
        self::assertTrue(class_exists('SugarCraft\Code\Skills\\' . $tag[2]), sprintf('%s no longer resolves — the vocabulary the page leans on moved', $tag[2]));
        $importer = self::sourceOf('Memory/ForeignMemoryImporter.php');
        self::assertStringContainsString("'" . $tag[1] . "' . \$source->value", $importer, sprintf('the importer no longer stamps the %s prefix the page quotes', $tag[1]));

        self::assertSame(
            1,
            preg_match('/defaulting to `MemoryScope::(\w+)`, which `MemoryStore::normalizeScope\(\)` lands\s+in the `(\w+)` directory/u', $doc, $scope),
            'the scope-landing sentence left its pinned shape',
        );
        $scopeWrites = preg_match_all('/\$this->note\(\s*\$(\w+),/s', $importer, $written);
        self::assertSame(2, $scopeWrites, 'the page describes two import routes filing one note each; the call sites moved');
        self::assertSame(['scope'], array_values(array_unique($written[1])), 'the importer notes are no longer all handed the caller\'s scope variable');
        preg_match_all('/MemoryScope \$(\w+) = MemoryScope::(\w+)/', $importer, $defaults);
        self::assertSame(2, count($defaults[0]), 'the page says both import entries default a handed scope; the signatures moved');
        self::assertSame(['scope'], array_values(array_unique($defaults[1])), 'the defaulted scope parameter is not the one the call sites pass');
        self::assertSame([$scope[1]], array_values(array_unique($defaults[2])), 'the default scope the signatures carry and the one the page states have come apart');
        self::assertStringContainsString('$this->writer->save($content,', $importer, 'the promoted path no longer files through the shared writer the page names');
        $scopeCase = null;
        foreach (MemoryScope::cases() as $case) {
            if ($case->name === $scope[1]) {
                $scopeCase = $case;
            }
        }
        self::assertNotNull($scopeCase, sprintf('MemoryScope::%s, spelled by the page, is no longer an enum case', $scope[1]));
        $store = new \ReflectionClass('SugarCraft\Code\Memory\MemoryStore');
        $normalize = $store->getMethod('normalizeScope');
        $normalize->setAccessible(true);
        self::assertSame(
            $scope[2],
            (string) $normalize->invoke($store->newInstanceWithoutConstructor(), $scopeCase),
            sprintf('normalizeScope() no longer lands %s in the `%s` directory the page states', $scope[1], $scope[2]),
        );

        self::assertSame(
            1,
            preg_match('/`\/memory list (\w+)` and `\/memory \w+`/u', $doc, $listable),
            'the list-and-search sentence is gone',
        );
        self::assertSame($scope[2], $listable[1], 'the directory the imports land in and the directory the page says /memory list can read have come apart');

        self::assertSame(
            1,
            preg_match('/mints a fresh (\w+) per call/u', $doc, $uuid),
            'the non-idempotence explanation is gone',
        );
        self::assertStringContainsString('generate' . ucfirst(strtolower($uuid[1])) . '(', self::bodyExcerpt(self::sourceOf('Memory/MemoryStore.php'), 'add'), 'MemoryStore::add() no longer mints per-call identifiers — the "imports are not idempotent" paragraph needs re-reading');

        self::assertSame(
            1,
            preg_match('/sentinel at `([^`]+)<target>` in the project/u', $doc, $sentinel),
            'the sentinel-path sentence left its pinned shape',
        );
        self::assertStringContainsString("'/" . $sentinel[1] . "'", self::sourceOf('Host/Commands/MemoryCommand.php'), 'the sentinel path the page quotes no longer matches the literal at the /memory import trigger site');

        preg_match_all('/`(MemoryImportCommandTest)::(\w+)`/u', $doc, $importCites, PREG_SET_ORDER);
        self::assertGreaterThanOrEqual(2, count($importCites), 'the import section lost its named-test cites');
        foreach ($importCites as $cite) {
            self::assertTrue(
                method_exists('SugarCraft\Code\Tests\Commands\\' . $cite[1], $cite[2]),
                sprintf('%s::%s no longer exists — the page names a test that never runs', $cite[1], $cite[2]),
            );
        }
    }

    /**
     * E686 tranche-10 (BG): the containment section's counted claim. The page
     * spells SIX sugar-core PathJail call sites "one per read decision" and names
     * five methods; the number is pinned three ways — the doc word, the token
     * census with comments stripped, and ContainedPathInventoryTest's public
     * roster row — and every census site must fall inside a method the sentence
     * names. The shared-set paragraph re-counts the four routes it lists.
     */
    public function testContainmentSitesAndSharedEmittedSetCountWhatThePageClaims(): void
    {
        $doc = self::markdownProse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/MEMORY.md'));

        self::assertSame(
            1,
            preg_match('/through sugar-core\'s `PathJail` — (\w+) call sites, one per read decision: (.*?)\. The gate closure/u', $doc, $contain),
            'the containment count sentence left its pinned shape',
        );
        $wordNumbers = ['nine' => 9, 'seven' => 7, 'eight' => 8, 'six' => 6, 'five' => 5, 'four' => 4];
        self::assertArrayHasKey($contain[1], $wordNumbers, 'the spelled call-site count is now a word this arm cannot judge — re-read it deliberately');
        preg_match_all('/`(\w+)\(\)`\'\w+/u', $contain[2], $named);
        self::assertNotEmpty($named[1], 'the containment sentence stopped naming its read decisions');
        self::assertSame(7, count($named[1]), 'the sentence names a different number of methods than the seven decisions this arm walks — re-read the sentence, do not bend the walk');

        $loaderText = self::sourceOf('Context/InstructionFileLoader.php');
        self::assertTrue(class_exists('SugarCraft\Code\Context\InstructionFileLoader'));
        $tokens = \PhpToken::tokenize($loaderText);
        $significant = [];
        foreach ($tokens as $index => $token) {
            if ($token->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE])) {
                continue;
            }
            $significant[] = ['token' => $token, 'index' => $index];
        }
        $sites = [];
        $count = count($significant);
        for ($i = 1; $i < $count - 2; $i++) {
            if (
                $significant[$i]['token']->is(T_STRING)
                && $significant[$i]['token']->text === 'within'
                && $i >= 2
                && $significant[$i - 1]['token']->is(T_DOUBLE_COLON)
                && $significant[$i - 2]['token']->is(T_NAME_FULLY_QUALIFIED)
                && $significant[$i - 2]['token']->text === '\\SugarCraft\\Core\\Util\\PathJail'
                && $significant[$i + 1]['token']->text === '('
            ) {
                $sites[] = $significant[$i]['token']->pos;
            }
        }
        $roster = (array) (new \ReflectionClass('SugarCraft\Code\Tests\Support\ContainedPathInventoryTest'))->getConstant('ROUTED_CALL_SITES');
        self::assertArrayHasKey('Context/InstructionFileLoader.php', $roster, 'the inventory roster lost this file\'s row — the sentence and the census need re-deriving together');
        self::assertSame($wordNumbers[$contain[1]], count($sites), sprintf('the page spells its containment count (%s), yet the comment-stripped census finds %d call sites', $contain[1], count($sites)));
        self::assertSame($wordNumbers[$contain[1]], $roster['Context/InstructionFileLoader.php'], 'the inventory roster row no longer agrees with the page\'s spelled count');

        $spans = self::functionSpans($loaderText);
        $byName = [];
        foreach ($spans as $span) {
            $byName[$span['name']] = $span;
        }
        $covered = 0;
        foreach ($named[1] as $method) {
            self::assertArrayHasKey($method, $byName, sprintf('the containment sentence names %s(), which no longer exists on the loader', $method));
            $inside = 0;
            foreach ($sites as $position) {
                if ($position >= $byName[$method]['begin'] && $position < $byName[$method]['end']) {
                    $inside++;
                }
            }
            self::assertGreaterThan(0, $inside, sprintf('%s() no longer performs a contained read the sentence credits it with', $method));
            $covered += $inside;
        }
        self::assertSame(count($sites), $covered, 'a containment call site now lives OUTSIDE every method the sentence names — the per-decision claim became false');

        self::assertSame(
            1,
            preg_match('/shared "already emitted" set covers all (\w+) routes — root, forced, `@import` inlining and on-touch/u', $doc, $routes),
            'the shared-set sentence left its pinned shape',
        );
        self::assertArrayHasKey($routes[1], $wordNumbers, 'the spelled route count is now a word this arm cannot judge');
        $routeMethods = 0;
        foreach (['loadRoot', 'loadForced', 'expandImports', 'loadForPath'] as $route) {
            self::assertArrayHasKey($route, $byName, sprintf('a route the shared-set sentence lists (%s) disappeared from the loader', $route));
            $slice = (string) substr($loaderText, $byName[$route]['begin'], $byName[$route]['end'] - $byName[$route]['begin']);
            if (str_contains($slice, 'emittedPaths')) {
                $routeMethods++;
            }
        }
        self::assertSame($wordNumbers[$routes[1]], $routeMethods, 'the routes touching the shared emitted-set no longer number what the sentence spells');

        $propertyDeclarations = 0;
        foreach ($significant as $j => $row) {
            if ($row['token']->is(T_VARIABLE) && $row['token']->text === '$emittedPaths' && $j > 0 && $significant[$j - 1]['token']->is(T_ARRAY)) {
                $propertyDeclarations++;
            }
        }
        self::assertSame(1, $propertyDeclarations, 'the "one loader ... share one dedup map" promise needs exactly one $emittedPaths property — a second appeared');

        self::assertSame(
            1,
            preg_match('/`(\w+)\(\)` is the pull-based seam/u', $doc, $seam),
            'the refusal-seam sentence is gone',
        );
        self::assertTrue(
            (new \ReflectionMethod('SugarCraft\Code\Context\InstructionFileLoader', $seam[1]))->isPublic(),
            sprintf('%s() went non-public — the page still presents it as the pull-based seam', $seam[1]),
        );
    }

    /**
     * E686 tranche-10 (BH): the loader-threading and `@import` sections. The
     * tool list the page prints must equal, in order, the constructor calls
     * inside Bootstrap::unfilteredTools() that actually pass the named
     * argument; every name must still resolve; and the import resolver's depth
     * cap plus the two regex-shape claims (`.md`-only, code-span-skipped)
     * re-derive from the live pattern.
     */
    public function testLoaderThreadingNamesEveryToolThatReceivesTheLoader(): void
    {
        $doc = self::markdownProse((string) file_get_contents(dirname(__DIR__, 2) . '/docs/MEMORY.md'));

        self::assertSame(
            1,
            preg_match('/`Bootstrap::(\w+)\(\)` threads \*\*one\*\* loader into ((?:`\w+`(?:, | and )?)+) so/u', $doc, $thread),
            'the threading sentence left its pinned shape',
        );
        preg_match_all('/`(\w+)`/', $thread[2], $documentedTools);
        $bootstrap = self::sourceOf('Cli/Bootstrap.php');
        self::assertTrue(method_exists(Bootstrap::class, $thread[1]), sprintf('Bootstrap::%s() no longer exists — the sentence naming it as the threader is stale', $thread[1]));

        // Re-armed W7-E (2026-10-21, S1b composition split): tools()'s body moved to
        // LaunchContext — the method_exists above still finds the delegate door, and the
        // threading excerpt (with the literal it uses to reach unfilteredTools) now lives
        // with the body.
        $threaderBody = self::bodyExcerpt(self::sourceOf('Cli/LaunchContext.php'), $thread[1], 6000);
        self::assertStringContainsString('self::unfilteredTools(', $threaderBody, sprintf('%s() no longer delegates to unfilteredTools() — the authority the wiring moved under needs re-reading', $thread[1]));

        // Re-armed again W7-E C2 (2026-10-21): unfilteredTools()'s body moved to
        // LaunchContext too (Bootstrap keeps the door AgentManager names), so the
        // loader-threading span is read from the body's file.
        $ctxSource = self::sourceOf('Cli/LaunchContext.php');
        $span = null;
        foreach (self::functionSpans($ctxSource) as $candidate) {
            if ($candidate['name'] === 'unfilteredTools') {
                $span = $candidate;
            }
        }
        self::assertNotNull($span, 'LaunchContext::unfilteredTools() no longer exists — this arm and the delegation above both lost their authority');
        $spanText = (string) substr($ctxSource, $span['begin'], $span['end'] - $span['begin']);
        // DH-TOOLS: unfilteredTools() puts ONE loader into the catalog's shared
        // build context, and each built-in's factory forwards it — so the
        // threaded set is the catalog tools (in wire order) whose factory
        // passes `instructionLoader: $context->loader`.
        self::assertMatchesRegularExpression('/ToolBuildContext\((?:(?!\)\);)[\s\S])*loader: \$loader/', $spanText, 'unfilteredTools() no longer hands its one loader to the tool catalog\'s build context — the page\'s whole threading paragraph became fiction');
        $wired = [];
        foreach (\SugarCraft\Code\Tools\Catalog\ToolCatalog::built() as $entry) {
            $factory = self::bodyExcerpt(self::sourceOf('Tools/BuiltIn/' . $entry->fileName()), 'fromCatalog', 400);
            if (str_contains($factory, 'instructionLoader: $context->loader')) {
                $wired[] = $entry->name;
            }
        }
        self::assertNotSame([], $wired, 'no catalog tool forwards the shared loader anymore — the page\'s whole threading paragraph became fiction');
        self::assertSame($documentedTools[1], $wired, 'the documented tool list and the tools whose factory receives the loader no longer agree in membership or order');
        self::assertSame(
            0,
            substr_count($bootstrap, 'instructionLoader: $loader'),
            'a site in Bootstrap started threading the loader into a tool directly instead of through the catalog context — the single-thread claim this arm pins needs re-reading',
        );
        self::assertSame(
            0,
            substr_count(self::sourceOf('Cli/LaunchContext.php'), 'instructionLoader: $loader'),
            'a site in the tools builder started threading the loader into a tool directly instead of through the catalog context — same claim, other side of the W7-E split',
        );

        self::assertSame(
            1,
            preg_match('/depth is capped at (\d+)/u', $doc, $depth),
            'the depth-cap bullet is gone',
        );
        $resolver = self::sourceOf('Context/ImportResolver.php');
        self::assertSame(
            (int) $depth[1],
            (int) (new \ReflectionClass('SugarCraft\Code\Context\ImportResolver'))->getReflectionConstant('MAX_DEPTH')->getValue(),
            'ImportResolver::MAX_DEPTH drifted from the digit the bullet states',
        );

        self::assertSame(
            1,
            preg_match('/Only `([^`]+)` targets are matched/u', $doc, $target),
            'the .md-only sentence is gone',
        );
        self::assertTrue(str_starts_with($target[1], '.'), 'the quoted target stopped being an extension — this arm derives the escaped-needle from a leading dot');
        self::assertStringContainsString('\\' . $target[1], $resolver, sprintf('the resolver pattern no longer anchors on the %s target the page states', $target[1]));
        self::assertStringContainsString('(?<!`', $resolver, 'the code-span skip vanished from the pattern — documenting the syntax would start triggering it');
        self::assertStringContainsString('(?!`', $resolver, 'the code-span skip vanished from the closing side — same hazard');
    }

    /**
     * PD-2a: TUTORIAL.md and FAQ.md once said a project outside git "has
     * nothing to step back to". A file-backed session store keeps a shadow
     * repository beside session.db for exactly that project, so the sentence
     * was false on a default install. Both halves are pinned: the source keeps
     * the shadow fallback and the in-memory refusal FAQ.md quotes, and both
     * pages state the fallback and no longer repeat the refuted claim.
     */
    public function testCheckpointPagesDescribeTheShadowFallbackForNonGitProjects(): void
    {
        $store = self::sourceOf('Session/EnhancedSessionStore.php');
        self::assertStringContainsString('self::SHADOW_DIRECTORY', $store, 'the file-backed session store no longer passes a shadow base — the non-git checkpoint fallback the docs describe is gone');
        self::assertStringContainsString('this session store keeps no shadow repositories', self::sourceOf('Workspace/WorkspaceCheckpointer.php'), 'the refusal the in-memory caveat in FAQ.md describes moved or was reworded');

        foreach (['TUTORIAL.md', 'FAQ.md'] as $page) {
            $text = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/' . $page);
            self::assertNotSame('', $text, "docs/{$page} vanished");
            self::assertStringContainsString('shadow repository', $text, "docs/{$page} does not say a non-git project gets a shadow checkpoint");
            foreach (['nothing to step back to', 'step-back point', 'have nothing to restore'] as $refuted) {
                self::assertStringNotContainsStringIgnoringCase($refuted, $text, "docs/{$page} repeats the refuted non-git checkpoint claim");
            }
        }
    }

    /**
     * PD-2a: GLOSSARY.md's SSRF row once said only "Why outbound fetches are
     * jail-checked", which names no guard. The row must name the WebFetch
     * check it cites and what that check refuses, and the check must still be
     * the one WebFetch's class doc describes (resolve once, refuse any answer
     * in a blocked range).
     */
    public function testGlossarySsrfRowNamesTheWebFetchGuardItCites(): void
    {
        $glossary = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/GLOSSARY.md');
        self::assertSame(1, preg_match('/^\| \x2a\x2aSSRF\x2a\x2a \| (.*) \|$/m', $glossary, $row), 'the SSRF glossary row is gone');
        self::assertStringContainsString('WebFetch', $row[1], 'the SSRF row no longer names the guard that answers it');
        self::assertStringContainsString('blocked range', $row[1], 'the SSRF row no longer says what the guard refuses');
        self::assertStringNotContainsString('jail-checked', $row[1], 'the content-free SSRF gloss came back');

        $fetch = self::sourceOf('Tools/BuiltIn/WebFetch.php');
        self::assertStringContainsString('resolves the hostname ONCE', $fetch, 'WebFetch no longer resolves once — the SSRF row describes a guard that moved');
        self::assertStringContainsString('checked against the blocked ranges', $fetch, 'WebFetch no longer checks every answer against the blocked ranges the row names');
    }

    /**
     * PD-2a: TUTORIAL.md once said its first four steps "work offline, with no
     * API key", but step 2 needs a key and steps 4 and 5 need tool calls, which
     * the offline echo provider makes only from scripted `::tool` lines. The
     * lead must not repeat the claim, and it must name the scripted form the
     * steps rely on, which EchoProvider's class doc defines.
     */
    public function testTutorialLeadNamesTheScriptedToolFormItsOfflineStepsNeed(): void
    {
        $tutorial = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/TUTORIAL.md');
        self::assertNotSame('', $tutorial, 'docs/TUTORIAL.md vanished');
        self::assertStringNotContainsStringIgnoringCase('four steps work offline', $tutorial, 'the TUTORIAL offline claim came back — step 2 needs a key and steps 4 and 5 need scripted tool calls');

        $lead = (string) strstr($tutorial, '## 1.', true);
        self::assertNotSame('', $lead, 'the TUTORIAL lead before step 1 is gone');
        self::assertStringContainsString('::tool', $lead, 'the TUTORIAL lead no longer names the scripted tool form its offline steps need');
        self::assertStringContainsString('::tool <Name> <json-object>', self::sourceOf('Providers/EchoProvider.php'), 'the scripted ::tool form the lead cites moved out of EchoProvider');
    }

    /**
     * PD-2a: the line numbers TUTORIAL.md, FAQ.md and SECURITY.md cite for the
     * behavior claims below must still land on code that says that behavior.
     * The bare-anchor guard only proves a number is inside its file, so a cite
     * that slid ten lines stayed green while it sent readers to the wrong code
     * (TUTORIAL.md's `ProviderFactory.php:581` named the line after the OpenAI
     * default). Each pin reads the number from the page, so a moved line is
     * healed by editing the page, never this test. A range must hold every
     * needle and stay short, so widening a cite cannot paper over a move.
     */
    public function testPdTwoACitedSourceLinesStillSayWhatThePagesSay(): void
    {
        $docs = \dirname(__DIR__, 2) . '/docs/';

        // [page, text the cite follows, cited file, full `src/` cite or the
        // page's short `:NNN` form for the same file, needles the cited lines
        // must hold, what the cite is for].
        $pins = [
            ['TUTORIAL.md', '`gpt-4o` (', 'Providers/ProviderFactory.php', 'full', ["'model' => 'gpt-4o'"], 'the OpenAI default model'],
            ['TUTORIAL.md', 'still quits while a reply is', 'Host/TurnController.php', 'full', ["'/exit'", 'ROUTE_QUIT'], 'the mid-turn /exit check'],
            ['TUTORIAL.md', 'still quits while a reply is', 'Chat/Handlers/HandlesPromptQueue.php', 'full', ['TurnController::ROUTE_QUIT => [$this, Cmd::quit()]'], 'the quit route in Chat'],
            ['TUTORIAL.md', 'stores the key in the `providers` block', 'Config/ProviderKeyStore.php', 'full', ['mutateUserConfig', "['providers' => \$providers], []"], 'the login key write'],
            ['TUTORIAL.md', 'an exact-call grant have no `p`', 'Commands/KeyBindingRegistry.php', 'full', ['offered only where a rule reproduces the grant'], 'the condition on the p key'],
            ['TUTORIAL.md', 'Refuses this call, so it does not run', 'Chat.php', 'full', ["'n' => PermissionReply::Reject"], 'the n key'],
            ['TUTORIAL.md', 'Refuses this call with words the model reads', 'Chat.php', 'full', ["\$rune === 'r'"], 'the r key'],
            ['TUTORIAL.md', 'Refuses this call with words the model reads', 'Commands/KeyBindingRegistry.php', 'full', ["'permission.note', 'r'"], 'the r key binding'],
            ['TUTORIAL.md', 'The user refused this call and stopped the turn."', 'Chat/Handlers/HandlesSessionSurface.php', 'full', ['The user refused this call and stopped the turn.'], 'the x key stop'],
            ['TUTORIAL.md', 'The user refused this call and stopped the turn."', 'Commands/KeyBindingRegistry.php', 'full', ["'permission.stop', 'x'"], 'the x key binding'],
            ['SECURITY.md', 'on every redirect hop', 'Tools/BuiltIn/WebFetch.php', 'short', ['guardedDialAddress($host, $redirected)'], 'the per-hop address check'],
            ['SECURITY.md', 'a rule that denies or would ask refuses the hop', 'Tools/BuiltIn/WebFetch.php', 'full', ['if ($redirected)', 'redirectRulePolicy'], 'the per-hop rule veto (SEC-3)'],
            ['SECURITY.md', 'Bubblewrap on every other', 'Tools/Sandbox/SandboxFactory.php', 'full', ["'Darwin'"], 'the sandbox OS split'],
            ['SECURITY.md', 'the public key pinned in', 'Cli/SelfUpdate.php', 'full', ['PUBLIC_KEY_BASE64'], 'the pinned release key'],
            ['FAQ.md', 'pass `--allow-bypass` or set `server.allowBypass`', 'Server/ServerConfig.php', 'full', ["'server.allowBypass'", "'--allow-bypass'"], 'the serve bypass gate'],
            ['FAQ.md', 'and the check at', 'Server/ServerConfig.php', 'short', ['admitsPermissionMode'], 'the serve bypass check'],
            ['FAQ.md', 'checks it against the pinned', 'Cli/SelfUpdate.php', 'full', ['PUBLIC_KEY_BASE64'], 'the pinned release key'],
            ['TUTORIAL.md', 'the provider cannot be built (', 'Cli/LaunchContext.php', 'full', ['catch (\Throwable)', 'return [new EchoProvider()'], 'the offline echo fallback'],
            ['TUTORIAL.md', 'a notice that no provider is configured', 'Cli/LaunchContext.php', 'full', ['return [new EchoProvider()'], 'the offline echo fallback'],
            ['TUTORIAL.md', '`Bootstrap::userConfigPath()` names it', 'Cli/Bootstrap.php', 'full', ['function userConfigPath'], 'the user config path'],
            ['FAQ.md', 'which quotes your prompt back', 'Cli/LaunchContext.php', 'full', ['return [new EchoProvider()'], 'the offline echo fallback'],
            ['FAQ.md', 'provider cannot be constructed, the run also falls back to echo', 'Cli/LaunchContext.php', 'full', ['catch (\Throwable)', 'return [new EchoProvider()'], 'the echo fallback on a failed provider'],
            ['FAQ.md', 'The server binds `127.0.0.1` by default', 'Server/ServerConfig.php', 'full', ["DEFAULT_HOST = '127.0.0.1'"], 'the default loopback bind'],
            ['FAQ.md', 'Any other bind address is refused unless', 'Server/ServerConfig.php', 'full', ['!$this->isLoopback() && !$this->allowRemote'], 'the --allow-remote refusal'],
            ['FAQ.md', 'project root is listed under `trustedProjectSettings`', 'Config/LayeredSettings.php', 'full', ["PROJECT_SETTINGS_TRUST_KEY = 'trustedProjectSettings'"], 'the project settings trust gate'],
            ['SECURITY.md', 'The server binds `127.0.0.1` by default', 'Server/ServerConfig.php', 'full', ["DEFAULT_HOST = '127.0.0.1'"], 'the default loopback bind'],
            ['SECURITY.md', 'Any other address needs `--allow-remote`', 'Server/ServerConfig.php', 'full', ['!$this->isLoopback() && !$this->allowRemote'], 'the --allow-remote refusal'],
            ['SECURITY.md', 'binds loopback by default, and any', 'Server/ServerConfig.php', 'full', ['!$this->isLoopback() && !$this->allowRemote'], 'the --allow-remote refusal'],
            ['SECURITY.md', 'is listed under `trustedProjectSettings`', 'Config/LayeredSettings.php', 'full', ["PROJECT_SETTINGS_TRUST_KEY = 'trustedProjectSettings'"], 'the project settings trust gate'],
            ['TUTORIAL.md', 'Sessions, transcripts and checkpoints (', 'Cli/Bootstrap.php', 'full', ["new EnhancedSessionStore(self::configDir() . '/session.db')"], 'the session.db open'],
            ['FAQ.md', 'holds sessions, transcripts and checkpoints', 'Cli/Bootstrap.php', 'full', ["new EnhancedSessionStore(self::configDir() . '/session.db')"], 'the session.db open'],
            ['SECURITY.md', 'can be read back from it (', 'Cli/Bootstrap.php', 'full', ["new EnhancedSessionStore(self::configDir() . '/session.db')"], 'the session.db open'],
            ['FAQ.md', 'then the provider saved by a previous model switch', 'Cli/LaunchContext.php', 'full', ["getenv('CANDY_CODE_PROVIDER')", "readUserConfig()['provider']"], 'the provider selection order'],
            ['FAQ.md', 'an empty list admits every address beside loopback', 'Server/ServerConfig.php', 'full', ['$allowedIps', 'empty admits every address'], 'the empty allowed-IPs list'],
            ['FAQ.md', 'so only your user can read it', 'Cli/Bootstrap.php', 'full', ['@chmod($target, 0600)'], 'the config.json mode'],
            ['SECURITY.md', 'The file is written at mode `0600` (', 'Cli/Bootstrap.php', 'full', ['@chmod($target, 0600)'], 'the config.json mode'],
        ];

        $pages = [];
        foreach ($pins as [$page, $lead, $relative, $form, $needles, $what]) {
            $pages[$page] ??= (string) file_get_contents($docs . $page);
            self::assertNotSame('', $pages[$page], "docs/{$page} vanished");

            $at = strpos($pages[$page], $lead);
            self::assertNotFalse($at, "docs/{$page} lost the sentence that cites {$what} ({$lead})");
            $prefix = $form === 'full' ? preg_quote('src/' . $relative . ':', '/') : '`:';
            $window = substr($pages[$page], $at + strlen($lead), 400);
            self::assertSame(1, preg_match('/' . $prefix . '([0-9]+)(?:-([0-9]+))?`/', $window, $cite), "docs/{$page} no longer cites src/{$relative} for {$what} after \"{$lead}\"");

            $from = (int) $cite[1];
            $to = isset($cite[2]) && $cite[2] !== '' ? (int) $cite[2] : $from;
            $span = ':' . $from . ($to === $from ? '' : '-' . $to);
            self::assertGreaterThanOrEqual($from, $to, "docs/{$page} cites a backward range {$span} for {$what}");
            self::assertLessThanOrEqual(50, $to - $from, "docs/{$page} cites {$span} for {$what}: a range that wide no longer points at the code");

            $lines = explode("\n", self::sourceOf($relative));
            self::assertArrayHasKey($to - 1, $lines, "src/{$relative} is shorter than the line {$to} docs/{$page} cites for {$what}");
            $cited = implode("\n", array_slice($lines, $from - 1, $to - $from + 1));
            foreach ($needles as $needle) {
                self::assertStringContainsString($needle, $cited, "{$what} moved: docs/{$page} cites src/{$relative}{$span}" . ($form === 'full' ? '' : ' (short form)') . ", which no longer holds {$needle}");
            }
        }

        // The OpenAI default is the `gpt-4o` under OPENAI_BASE_URL, not another
        // vendor's entry with the same model name.
        self::assertSame(1, preg_match('/`gpt-4o` \(`src\/Providers\/ProviderFactory\.php:([0-9]+)`\)/', $pages['TUTORIAL.md'], $openai), 'TUTORIAL.md no longer names the OpenAI default at its cite');
        $factory = explode("\n", self::sourceOf('Providers/ProviderFactory.php'));
        self::assertStringContainsString('OPENAI_BASE_URL', $factory[(int) $openai[1] - 2] ?? '', 'the gpt-4o line TUTORIAL.md cites is not the OpenAI entry');
        self::assertStringNotContainsString('`gpt-4o-mini` (`src/Providers/ProviderFactory.php:', $pages['TUTORIAL.md'], 'TUTORIAL.md again calls the auxiliary model the OpenAI default');

        // TUTORIAL step 9: the command that reproduces its captured output.
        self::assertStringContainsString('env -i HOME="$(mktemp -d)" PATH="$PATH" candy-code -p "say hello" --output-format json', $pages['TUTORIAL.md'], 'TUTORIAL.md dropped the command that reproduces its captured output');
    }


    /**
     * E686 tranche-11 (AI): a bare line anchor is the one doc figure that rots
     * in total silence — no guard resolves it and every reader trusts it. The
     * five ARCHITECTURE anchors this tranche healed had drifted by up to a
     * thousand lines with the suite green, so from now on every
     * `File.php:NNN`, `(line NNN)`/`at line NNN`/`on line NNN` and backticked
     * `line NNN` anywhere in docs/ must resolve against real source (file
     * found, number inside the file, and — when the same markdown line cites
     * a `Class::method` — that method declared within forty lines of the
     * number) or sit in the named exemption roster, which is itself checked
     * both ways so a licensed self-narrative that moves reddens here.
     */
    public function testEveryBareLineAnchorInTheDocsResolvesToItsSource(): void
    {
        $root = \dirname(__DIR__, 2);
        $exemptions = [
            'HOOKS.md' => ['`line 181`'],
        ];
        $seenExemptions = [];

        $pages = array_values(array_filter(scandir($root . '/docs') ?: [], static fn(string $f): bool => str_ends_with($f, '.md')));
        // 27 as of 2026-11-06: FLEET-DRIVING.md joins the docs/ census (the
        // headless-driver playbook), lifting 26 covered pages to 27.
        // 28 as of 2026-11-12: SECURITY.md joins the docs/ census.
        // 30 as of 2026-11-18: TUTORIAL.md and FAQ.md join the docs/ census.
        // 34 as of 2026-11-18: GC.md, BACKGROUND.md, OBSERVABILITY.md and LSP.md join the docs/ census.
        // 39 as of 2026-11-18: CREDENTIALS.md, SHARE.md, REPO-MAP.md, USAGE.md and ACP.md join the docs/ census.
        // 43 as of 2026-11-18: THEMES.md, KEYBINDINGS.md, PROVIDERS.md and GOAL-GRIND.md join the docs/ census.
        self::assertCount(43, $pages, 'the docs page census moved — this anchor guard would silently stop covering a page');

        // CCD-DOC-06: the root README.md joins the census. It was never on any
        // target list of this family, so a bare File.php:NNN cite planted there
        // rolled out unchallenged; the same three shapes now resolve it too
        // (zero hits today — the leg covers the future rot, not a present one).
        $walk = [];
        foreach ($pages as $page) {
            $walk['docs/' . $page] = $root . '/docs/' . $page;
        }
        $walk['README.md'] = $root . '/README.md';

        $patterns = [
            '/[A-Za-z0-9_\/\\\\.\-]+\.php:[0-9]+(?:-[0-9]+)?/',
            '/(?:\(|\bat |\bon )lines? [0-9]+(?:-[0-9]+)?/',
            '/`lines? [0-9]+(?:-[0-9]+)?`/',
        ];

        foreach ($walk as $label => $path) {
            $text = (string) file_get_contents($path);
            self::assertNotEmpty($text, "{$label} reads empty — the anchor census over it is void");
            $exemptionKey = \basename($label);
            foreach ($patterns as $pattern) {
                preg_match_all($pattern, $text, $hits, PREG_OFFSET_CAPTURE);
                foreach ($hits[0] as [$hit, $offset]) {
                    if (in_array($hit, $exemptions[$exemptionKey] ?? [], true)) {
                        $seenExemptions[$exemptionKey][] = $hit;
                        continue;
                    }
                    $line = substr_count(substr($text, 0, $offset), "\n");
                    $context = explode("\n", $text)[$line];
                    self::resolveBareAnchor($root, $label, $hit, $context, $line);
                }
            }
        }

        foreach ($exemptions as $page => $listed) {
            foreach ($listed as $entry) {
                self::assertContains($entry, $seenExemptions[$page] ?? [], "the anchor exemption roster still licenses {$entry} on {$page} — the self-narrative it describes is gone; delete the row");
            }
        }

        // r75-rv-ja MINOR-3: the forty-line method window was the one leg of
        // this guard no planted mismatch had ever proven. A synthetic file
        // (built here, committed nowhere) whose cited method is declared far
        // outside the window must be refused, and the SAME anchor re-pointed
        // inside it must resolve — the window discriminates, it does not wave
        // every in-file number through.
        $synthRoot = \sys_get_temp_dir() . '/ja2-anchors-' . \uniqid((string) \getmypid(), true);
        mkdir($synthRoot, 0700);
        file_put_contents(
            $synthRoot . '/Widget.php',
            "<?php\nclass Widget {\n" . implode('', array_fill(0, 57, "    // padding\n")) . "    public function late(): void\n    {\n    }\n}\n",
        );
        try {
            $windowRejection = null;
            try {
                self::resolveBareAnchor($synthRoot, 'synthetic', 'Widget.php:2', '`Widget::late()` at line 2', 1);
            } catch (\PHPUnit\Framework\ExpectationFailedException $failure) {
                $windowRejection = $failure->getMessage();
            }
            self::assertIsString($windowRejection, 'the resolver stopped rejecting an anchor whose cited method sits outside the forty-line window — the window leg went blind');
            self::assertStringContainsString('forty lines', (string) $windowRejection, 'the window rejection changed shape — update this planted leg along with it');
            self::resolveBareAnchor($synthRoot, 'synthetic', 'Widget.php:58', '`Widget::late()` at line 58', 1);
        } finally {
            unlink($synthRoot . '/Widget.php');
            rmdir($synthRoot);
        }
    }

    /**
     * Resolve one bare-anchor hit: name the file it points at (the path for a
     * `File.php:NNN` hit, the class-shaped backtick cite on the same markdown
     * line otherwise), require the number to sit inside that file, and when a
     * method is cited require its declaration within forty lines of the
     * number. Fail-closed with the page, the hit and the reason.
     */
    private static function resolveBareAnchor(string $root, string $page, string $hit, string $context, int $docLine): void
    {
        $numbers = [];
        preg_match_all('/([0-9]+)(?:-([0-9]+))?/', $hit, $numbers);
        $from = (int) ($numbers[1][count($numbers[1]) - 1] ?? 0);

        $relative = null;
        $method = null;
        if (preg_match('/([A-Za-z0-9_\/.\-]+)\.php:/', $hit, $path)) {
            $relative = $path[1] . '.php';
            if (!is_file($root . '/' . $relative)) {
                $relative = self::anchorFindFile($root, basename($relative), $page, $hit);
            }
        }
        preg_match('/`([A-Za-z0-9_\\\\]+)(?:::([a-zA-Z_][A-Za-z0-9_]*))?(?:\(\))?`/', $context, $cite);
        if ($relative === null && isset($cite[1]) && $cite[1] !== '') {
            $class = ltrim(str_replace('\\\\', '\\', $cite[1]), '\\');
            $short = substr(strrchr('\\' . $class, '\\'), 1);
            $relative = self::anchorFindFile($root, $short . '.php', $page, $hit);
            $method = $cite[2] ?? null;
        }
        if ($method === null && preg_match('/::([a-z][a-zA-Z0-9_]*)\(\)?`/', $context, $mx)) {
            $method = $mx[1];
        }

        self::assertNotNull($relative, "the bare anchor {$hit} on {$page} line " . ($docLine + 1) . ' names no file and no class-shaped cite around it — nothing can resolve it');

        $lines = file($root . '/' . $relative);
        self::assertIsArray($lines, "the bare anchor {$hit} points into {$relative}, which does not exist");
        self::assertGreaterThanOrEqual($from, count($lines), "the bare anchor {$hit} on {$page} points past the end of {$relative} (" . count($lines) . ' lines)');

        if ($method !== null) {
            $window = implode('', \array_slice($lines, max(0, $from - 1), 40));
            self::assertMatchesRegularExpression(
                '/function\s+' . preg_quote($method, '/') . '\s*\(/',
                $window,
                "the bare anchor {$hit} on {$page} claims {$method}() lives at line {$from} of {$relative} — no such declaration within forty lines"
            );
        }
    }

    private static function anchorFindFile(string $root, string $basename, string $page, string $hit): ?string
    {
        $found = [];
        foreach (array_keys(self::srcTexts()) as $relative) {
            if (basename($relative) === $basename) {
                $found[] = $relative;
            }
        }
        if (\count($found) === 1) {
            return $found[0];
        }
        self::fail("the bare anchor {$hit} on {$page} cannot resolve {$basename}: " . (\count($found) === 0 ? 'no such file under src/' : count($found) . ' same-named files — cite the path'));
    }

    /**
     * E686 tranche-11 (AJ): the Providers section's seven-name roster, its
     * type→Class table, the two "easy to get wrong" routing rows and the echo
     * degradation path are re-derived from ProviderFactory/Bootstrap sources —
     * the section this tranche found standing free of any guard while its
     * five numeric anchors rotted.
     */
    public function testProvidersSectionRosterDividesTheFactoryItDocuments(): void
    {
        $root = \dirname(__DIR__, 2);
        $raw = (string) file_get_contents($root . '/docs/ARCHITECTURE.md');
        $start = strpos($raw, '## Providers');
        self::assertIsInt($start, 'the Providers heading moved — the seven-name table lost its home');
        $end = strpos($raw, '## ', $start + 5);
        self::assertIsInt($end, 'no heading follows Providers — the window this arm reads became the page tail');
        $window = substr($raw, $start, $end - $start);
        $segment = self::markdownProse($window);

        $factory = self::sourceOf('Providers/ProviderFactory.php');
        $typesWindow = self::bodyExcerpt($factory, 'availableTypes', 400);
        self::assertSame(1, preg_match("/return \[([^\]]*)\];/", $typesWindow, $lits), 'availableTypes() no longer returns one literal array — the documented roster lost its single source');
        preg_match_all("/'([a-z-]+)'/", $lits[1], $live);
        $liveTypes = $live[1];

        self::assertSame(1, preg_match('/returns \*\*(\w+)\*\* selectable names/', $segment, $word), 'the paragraph no longer spells its count beside "selectable names"');
        $wordNumbers = ['five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'eleven' => 11];
        self::assertArrayHasKey($word[1], $wordNumbers, "the spelled count '{$word[1]}' is outside the pinned word map — extend it deliberately");
        self::assertCount($wordNumbers[$word[1]], $liveTypes, "the page still says the factory offers {$word[1]} selectable names — availableTypes() returns another count");

        preg_match_all('/^\| `([a-z-]+)` \| (.+?) \|\s*$/m', $window, $rows, PREG_SET_ORDER);
        self::assertNotEmpty($rows, 'the type→Class table is gone — the roster this arm derives from it has nothing left to read');
        $rows = array_values(array_filter($rows, static fn(array $r): bool => $r[1] !== 'type')); // the markdown header row cites `type` too
        $docTypes = array_map(static fn(array $r): string => $r[1], $rows);
        self::assertSame($liveTypes, $docTypes, 'the documented type column no longer matches availableTypes() in name or order — the page promises exactly what the factory returns');

        foreach ($rows as $row) {
            self::assertSame(
                1,
                preg_match('/`([A-Z][A-Za-z0-9]*)`/', $row[2], $cls),
                "the `{$row[1]}` row no longer names its built class in backticks — the table cell is the claim"
            );
            self::assertTrue(
                class_exists('SugarCraft\Code\Providers\\' . $cls[1]),
                "the `{$row[1]}` row cites {$cls[1]} — no class by that name lives in Providers"
            );
        }

        self::assertMatchesRegularExpression('/\| `anthropic` \| \*\*`AnthropicProvider`\*\*, native Messages wire \|/', $window, 'the anthropic row no longer states the ISS-023 native arm — the section exists to keep this row from being re-simplified back to the compat-shim spelling');
        $anthropic = self::bodyExcerpt($factory, 'createAnthropic', 3000);
        foreach (['x-api-key', 'anthropic-version', 'AnthropicProvider'] as $token) {
            self::assertStringContainsString($token, $anthropic, "createAnthropic() no longer touches {$token} — the paragraph flatly states this row builds that");
        }

        self::assertStringContainsString('a **separate, seventh** provider', $segment, 'the separate-seventh framing is gone — claude-code was repeatedly collapsed into anthropic');
        self::assertContains('claude-code', $liveTypes, 'the page still calls claude-code one of the seven — the factory no longer offers it');
        $claude = self::bodyExcerpt($factory, 'createClaudeCode', 1500);
        self::assertStringContainsString('new ClaudeCodeProvider', $claude, 'createClaudeCode() no longer returns the real ClaudeCodeProvider the row promises');
        self::assertStringContainsString('ClaudeCodeInvocation', $segment, 'the table no longer says the claude-code row rides over ClaudeCodeInvocation');
        self::assertTrue(class_exists('SugarCraft\Code\Providers\ClaudeCodeInvocation'), 'ClaudeCodeInvocation, cited as the claude-code row carrier, is gone');

        self::assertStringContainsString('**`echo` is not one of the eleven.**', $segment, 'the echo exclusion sentence moved — echo is a degradation path, never a selectable name');
        self::assertNotContains('echo', $liveTypes, 'echo joined availableTypes() — the exclusion this paragraph stakes out is no longer true');
        self::assertStringContainsString('Unknown provider type:', $factory, 'the factory no longer throws the named rejection the echo paragraph quotes');
        // W7-E C3 (v4:S1b, 2026-10-21): provider()'s body moved to
        // LaunchContext; the arm follows the construction it polices.
        $provider = self::bodyExcerpt(self::sourceOf('Cli/LaunchContext.php'), 'provider', 6000);
        self::assertStringContainsString('new EchoProvider()', $provider, 'LaunchContext::provider() no longer hands out EchoProvider on the degradation path the paragraph describes');
    }

    /**
     * E686 tranche-11 (AK): the preset page's tool claims are re-read against
     * the built-in directory and the delegation code. The pre-E675 sentence
     * ("no `Task` ... eleven ... none of them delegates") survived a whole
     * campaign because the page was never parsed; this arm pins the flipped
     * truth AND the absence of the old refusal wording, so a revert that
     * re-imports stale prose from history reddens here.
     */
    public function testAgentsAuthoringToolClaimsSurviveTheBuiltInDirectory(): void
    {
        $root = \dirname(__DIR__, 2);
        $raw = (string) file_get_contents($root . '/docs/AGENTS_AUTHORING.md');
        $start = strpos($raw, '## What you can actually do with a preset today');
        self::assertIsInt($start, 'the section heading moved — the Task bullet lost its home');
        $end = strpos($raw, "\n---", $start);
        self::assertIsInt($end, 'no rule closes the section — the bullet window this arm reads became the page tail');
        $segment = self::markdownProse(substr($raw, $start, $end - $start));

        self::assertSame(1, preg_match('/ships ([\w-]+) built-in tools and one of them — `Task` — is exactly the delegation seam/', $segment, $word), 'the Task bullet no longer spells its built-in count beside the delegation sentence');
        $wordNumbers = ['ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20];
        foreach (['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine'] as $i => $unit) {
            $wordNumbers['twenty-' . $unit] = 21 + $i;
        }
        $wordNumbers['thirty'] = 30;
        // PtyRun era, in-step census flip: the built-in directory grew to
        // thirty-one classes and the generator re-spelled both pages; the map
        // rides the same commit or the agreement leg reads a false miss.
        $wordNumbers['thirty-one'] = 31;
        // SHL-2 era (plan_comparison W1): Ls.php joined the directory — same
        // in-step rule, same generator re-spelling of both pages.
        $wordNumbers['thirty-two'] = 32;

        // SHL-1 era (plan_comparison W2): ShellOutput.php and ShellStop.php
        // joined the directory — same in-step rule, same generator
        // re-spelling of both pages.
        $wordNumbers['thirty-three'] = 33;
        $wordNumbers['thirty-four'] = 34;
        $wordNumbers['thirty-six'] = 36;
        // Lag from C-AGT-5.a (5cd68af7e): that commit grew src/Tools/BuiltIn
        // 36→37 with ScheduleTool and re-spelled both docs pages to
        // thirty-seven, but left this word map at thirty-six — the in-step
        // rule. Cured here; the (page + scandir) pair already agreed.
        $wordNumbers['thirty-seven'] = 37;
        // C-EXT-3.b era, in-step census flip: skills_search.php joined the
        // directory (38) and the generator re-spelled both pages again; the
        // map rides the same commit, per the rule the lag comment above names.
        $wordNumbers['thirty-eight'] = 38;
        // C-EXT-3.e era, in-step census flip: SkillWorkshop.php joined the
        // directory (39) and the generator re-spelled both pages again; the
        // map rides the same commit, per the rule the lag comment above names.
        $wordNumbers['thirty-nine'] = 39;
        // C-PRV-3.d era, in-step census flip: AdvisorTool.php joined the
        // directory (40) and the generator re-spelled both pages; the map
        // rides the same commit, per the same rule.
        $wordNumbers['forty'] = 40;
        // C-TOOL-6.f era, in-step census flip: CanvasTool.php joined the
        // directory (41) and the generator re-spelled both pages; the map
        // rides the same commit, per the same rule.
        $wordNumbers['forty-one'] = 41;
        // C-TOOL-6.d era, in-step census flip: ScriptTool.php joined the
        // directory (42) and the generator re-spelled both pages; the map
        // rides the same commit, per the same rule.
        $wordNumbers['forty-two'] = 42;
        // C-TOOL-6.k era, in-step census flip: ShellSend.php joined the
        // directory (43) and the generator re-spelled both pages; the map
        // rides the same commit, per the same rule.
        $wordNumbers['forty-three'] = 43;
        // C-TOOL-6.b era, in-step census flip: NotebookEdit.php joined the
        // directory (44) and the generator re-spelled both pages; the map
        // rides the same commit, per the same rule.
        $wordNumbers['forty-four'] = 44;
        // R4 in-step census flip: PlanQueueTool.php joined the directory (45)
        // and the generator re-spelled both pages; the map rides the same commit.
        $wordNumbers['forty-five'] = 45;
        self::assertArrayHasKey($word[1], $wordNumbers, "the spelled count '{$word[1]}' is outside the pinned word map — extend it deliberately");

        $files = array_values(array_filter(scandir($root . '/src/Tools/BuiltIn') ?: [], static fn(string $f): bool => str_ends_with($f, '.php')));
        self::assertCount($wordNumbers[$word[1]], $files, 'the page still counts this many built-in tools — src/Tools/BuiltIn/ moved');

        // r75-rv-ja MAJOR-1: this page flipped to twelve while ARCHITECTURE
        // still spelled the stale eleven two paragraphs over from its own tree
        // row (that row keeps its digit pin in tranche-2 H) — one directory,
        // two contradicting pages. The agreement leg derives EACH page's
        // spelled count from its own text and requires both to equal the
        // scandir, so neither page can drift alone again.
        $architecture = self::markdownProse((string) file_get_contents($root . '/docs/ARCHITECTURE.md'));
        self::assertSame(1, preg_match('/holds \*\*([\w-]+)\*\* concrete `Tool` classes/', $architecture, $archWord), 'the ARCHITECTURE Tools sentence no longer spells its directory count beside the class list — re-anchor this agreement leg');
        self::assertArrayHasKey($archWord[1], $wordNumbers, "the ARCHITECTURE spelled count '{$archWord[1]}' is outside the pinned word map — extend it deliberately");
        self::assertSame($wordNumbers[$archWord[1]], count($files), 'ARCHITECTURE spelled a count the built-in directory no longer holds — flip the page and the census together');
        self::assertSame($wordNumbers[$word[1]], $wordNumbers[$archWord[1]], 'AGENTS_AUTHORING and ARCHITECTURE count src/Tools/BuiltIn/ differently — the two pages drifted apart');
        self::assertContains('TaskTool.php', $files, 'the page says Task delegates — TaskTool.php is no longer in the built-in directory');
        self::assertTrue(class_exists('SugarCraft\Code\Tools\BuiltIn\TaskTool'), 'TaskTool, the one delegate the page credits, no longer exists');

        $task = self::sourceOf('Tools/BuiltIn/TaskTool.php');
        self::assertStringContainsString('AgentManager::executeAll()', $task, 'Task no longer dispatches through the governed path the closing paragraph promises');
        self::assertTrue(class_exists('SugarCraft\Code\Agents\AgentManager'), 'AgentManager, the refusal subject of the Task bullet, is gone');

        self::assertStringNotContainsString('none of them delegates', $segment, 'the pre-E675 refusal sentence is back — the model CAN delegate now, via Task');
        self::assertStringNotContainsString('There is no `Task`', $raw, 'a reworded copy of the stale no-Tool claim returned to the page');
        self::assertStringContainsString('`Chat::executeAgents()` drives', $segment, 'the closing paragraph no longer names the governed pool Task rides — that equivalence is the sentence');
        foreach (['AgentWorkerPool', 'ProcessExecutor', 'SubAgent'] as $executor) {
            self::assertTrue(class_exists('SugarCraft\Code\Agents\\' . $executor), "the paragraph still lists {$executor} among the executor paths src/Agents/ owns");
        }
    }

    /**
     * E686 tranche-11 (AK²): "which fields reach the roster" is stated per
     * value and this arm reads every number back from the two files it cites
     * — AgentPreset's promoted readonly count, the distinct fields
     * fromPreset() actually reads, the provenance gate on permissionMode, the
     * registry heading the phantom quote was healed to, and the six built-in
     * agent definitions.
     */
    public function testAgentsAuthoringPresetRosterDividesTheRegistryItNames(): void
    {
        $root = \dirname(__DIR__, 2);
        $flat = self::markdownProse((string) file_get_contents($root . '/docs/AGENTS_AUTHORING.md'));
        $words = ['six' => 6, 'seven' => 7, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'twenty-one' => 21, 'twenty-two' => 22];

        self::assertSame(1, preg_match('/carries ([\w-]+) fields and the path/', $flat, $w1), 'the intro no longer spells what AgentPreset carries');
        self::assertArrayHasKey($w1[1], $words, "spelled count '{$w1[1]}' outside the pinned map — extend it deliberately");

        $presetSrc = self::sourceOf('Agents/AgentPreset.php');
        preg_match_all('/public readonly [^;{]*?\$([a-zA-Z]+)\s*(?:=[^,;]*)?[,;]/', $presetSrc, $props);
        $fields = array_values(array_unique($props[1]));
        self::assertCount($words[$w1[1]], $fields, "the intro still says AgentPreset carries {$w1[1]} fields — the promoted readonly census moved");

        self::assertSame(1, preg_match('/\*\*every one of the ([\w-]+)\*\* `AgentPreset` fields is accounted for — ([\w-]+) carried onto the `Agent` row.*?:(.*?)Native and imported presets/s', $flat, $list), 'the per-field enumeration moved — the roster this arm derives from it has no home');
        self::assertSame($w1[1], $list[1], 'the intro count and the per-field count stopped agreeing with each other');
        preg_match_all('/`([a-z][a-zA-Z]+)`/', $list[3], $cited);
        self::assertEqualsCanonicalizing(
            [...$fields, 'inherit'],
            array_values(array_unique($cited[1])),
            'the enumerated fields no longer match what fromPreset() reads plus the parenthetical inherit vocabulary'
        );

        $body = self::bodyExcerpt(self::sourceOf('Agents/Agent.php'), 'fromPreset', 2200);
        preg_match_all('/\$preset->([a-zA-Z]+)/', $body, $reads);
        // C-AGT-4.a: `mode` is the enumerated field the bridge deliberately
        // does not read — the presenting filter stops at the preset, so the
        // reads census divides the fields minus that one, and the page's own
        // "inside the count but outside the crossing" sentence is the half
        // this exception licenses. A second uncarried field would still have
        // to be named here and on the page together.
        $uncarried = ['mode'];
        // Round-1 review MINOR-1 (in-step with the page rewrite): the page now
        // spells the divide itself — seventeen cross, the named uncarried ones
        // do not — so the word is derived, not just admired.
        self::assertArrayHasKey($list[2], $words, "the onto-the-row count '{$list[2]}' is outside the pinned word map — extend it deliberately");
        self::assertSame($words[$list[2]], count($fields) - count($uncarried), 'the page carries a different number of fields onto the row than the preset census minus the named uncarried ones — the divide moved without this arm');
        self::assertEqualsCanonicalizing(
            array_values(array_diff($fields, $uncarried)),
            array_values(array_unique($reads[1])),
            'fromPreset() no longer reads exactly the fields the page enumerates — the per-field account drifted from the wiring'
        );
        self::assertMatchesRegularExpression('/source === SkillSource::Native\s*\?\s*\$preset->permissionMode\s*:\s*PermissionMode::Default/', $body, 'the provenance gate on permissionMode is no longer one Native-check beside a Default collapse — the section stakes its exception on this shape');
        self::assertStringContainsString('source: $preset->source', $body, 'the page says source rides along — fromPreset() stopped copying it');
        self::assertStringContainsString('collapses to `PermissionMode::Default`', $flat, 'the gate paragraph no longer names the collapse target in backticks — the byte the code cites');

        self::assertStringContainsString('WHY THIS IS NOT COSMETIC', self::sourceOf('Agents/ForeignAgentPresetRegistry.php'), 'the registry heading the two-axes note cites is gone — heal the prose and this arm together');
        self::assertStringContainsString('headed WHY THIS IS NOT COSMETIC', $flat, 'the page no longer points at the registry heading by its own words — the phantom quote this heals must not return');

        self::assertSame(1, preg_match('/the (\w+) built-in definitions/', $flat, $w2), 'the roster-precedence fence no longer spells the built-in count inside the ordering claim');
        self::assertSame(1, preg_match('/The (\w+) built-in definitions \(`src\/Agents\/AgentDefinition\.php`\) are (.*?)\./s', $flat, $w3), 'the definitions sentence lost its per-name enumeration — the roster leg has nothing to divide');
        self::assertSame($w2[1], $w3[1], 'the fence word and the prose word for the built-in definitions disagree');
        $definitionSrc = self::sourceOf('Agents/AgentDefinition.php');
        preg_match_all("/public const TYPE_[A-Z_]+ = '([a-z-]+)';/", $definitionSrc, $types);
        preg_match_all('/`([a-z-]+)`/', $w3[2], $names);
        self::assertSame($words[$w2[1]], count($types[1]), "the page still calls them {$w2[1]} — AgentDefinition declares another number of TYPE_ constants");
        self::assertEqualsCanonicalizing($types[1], $names[1], 'the documented definition names no longer match the TYPE_ constant values in word');
    }

    /**
     * E686 tranche-11 (AL): the whole COMMANDS surface table is the roster —
     * every row, its S (slash) and P (palette) ticks, and the
     * "blank on new and docs alone" sentence are re-derived from
     * CommandRegistry::all() (the spec files, since DH-CMDS). The page carried zero test
     * citations for its entire existence (even the /notices row shipped
     * self-declaring as unguarded).
     */
    public function testCommandsSurfaceTableSurvivesTheLiveRegistry(): void
    {
        $root = \dirname(__DIR__, 2);
        $raw = (string) file_get_contents($root . '/docs/COMMANDS.md');
        preg_match_all('/^\| `\/([a-z-]+)` \| ?(✓)? ?\| ?(✓)? ?\|/m', $raw, $rows, PREG_SET_ORDER);
        self::assertNotEmpty($rows, 'the surface table shape changed — this arm parses name + S + P cells');

        // DH-CMDS: the rows are spec files under builtin-commands/ and the
        // table is generated from them, so the live registry is read rather
        // than a literal `CommandSpec::new(` walk over CommandRegistry.php.
        $live = [];
        foreach (\SugarCraft\Code\Commands\CommandRegistry::all() as $spec) {
            $live[$spec->name] = [
                'slash' => $spec->slashVisible,
                'plane' => \SugarCraft\Code\Commands\CommandRegistry::isControlPlane($spec->name),
            ];
        }
        self::assertCount(count($live), $rows, 'the surface table row count no longer equals CommandRegistry::all() — the registry grew untabulated; run php tools/gen-command-docs.php --write');
        self::assertSame(
            array_map(static fn(array $r): string => $r[1], $rows),
            array_keys($live),
            'the documented surface table no longer matches CommandRegistry::all() in name or order — a command was added, renamed or reordered without the table'
        );
        foreach ($rows as $row) {
            self::assertSame($live[$row[1]]['slash'], ($row[2] ?? '') === '✓', "the S column on /{$row[1]} disagrees with its slashVisible spec — the / and Ctrl+P columns ARE the two filters");
            self::assertSame($live[$row[1]]['plane'], ($row[3] ?? '') === '✓', "the CP column on /{$row[1]} disagrees with CommandRegistry::CONTROL_PLANE — the intro states CP marks exactly the reserved names");
        }
        self::assertSame(
            ['new-picker', 'close-other-tabs', 'setup-provider', 'docs', 'dismiss-finished-agents', 'detach-agents', 'pane-dock-left', 'pane-dock-right', 'generate-form'],
            array_keys(array_filter($live, static fn(array $spec): bool => !$spec['slash'])),
            'the page says S is blank on the new-picker/close-other-tabs/setup-provider/docs/dismiss-finished-agents/detach-agents/dock-pseudo/generate-form nine — the palette-only set changed shape (CC-UXD-03 closed the lifecycle trio)'
        );
        self::assertStringContainsString('(`slashVisible: false`)', self::markdownProse($raw), 'the asymmetry paragraph no longer quotes the spec flag the S column proves');
        self::assertStringContainsString('**CP** marks a reserved name', self::markdownProse($raw), 'the intro no longer states what the CP column marks — that derivation is the sentence');
        self::assertTrue((new \ReflectionClass('SugarCraft\Code\Commands\CommandSpec'))->hasProperty('slashVisible'), 'CommandSpec::$slashVisible, the property the table proves, is gone');
    }

    /**
     * E697: the /mcp palette row LISTS (its dispatch is `mcp auth list`; the
     * toggle WRITE was declined at E689 and that decline stands). The
     * registry label and the COMMANDS.md no-leading-slash paragraph are one
     * truth - the row carries the honest string, the page names the action by
     * that truth, and toggle wording may not return to either side without
     * reddening here. Before this arm neither side was pinned at all: every
     * existing palette guard derives from the registry and so survives any
     * relabel, truthful or not.
     */
    public function testCommandsMcpPaletteSentenceTracksTheTruthfulLabel(): void
    {
        $root = \dirname(__DIR__, 2);
        $raw = (string) file_get_contents($root . '/docs/COMMANDS.md');
        $start = strpos($raw, 'One name reaches a handler');
        self::assertIsInt($start, 'the no-leading-slash paragraph moved - this arm reads it by its opening words');
        $end = strpos($raw, "\n\n", $start);
        self::assertIsInt($end, 'the no-leading-slash paragraph now runs to the file tail - the window shape this arm reads changed');
        $paragraph = self::markdownProse(substr($raw, $start, $end - $start));

        $mcp = null;
        foreach (\SugarCraft\Code\Commands\CommandRegistry::all() as $spec) {
            if ($spec->name === 'mcp') {
                $mcp = $spec;
            }
        }
        self::assertNotNull($mcp, 'the /mcp registry row is gone - the palette action and the page sentence lost their subject together');
        self::assertSame(
            'List MCP servers',
            $mcp->label(),
            'E697: the palette row dispatches `mcp auth list` and nothing else - a relabel, back to a toggle or otherwise, must flip this figure, the registry row, and the page together',
        );
        self::assertStringContainsString(
            "the palette's MCP list action",
            $paragraph,
            'the page no longer names the palette action by its truthful list shape - E697 corrected this sentence together with the label',
        );
        self::assertStringNotContainsStringIgnoringCase(
            'toggle',
            $paragraph,
            'toggle wording returned to the no-leading-slash paragraph - the action has never toggled anything (E689 declined the write), so the sentence must not imply it again',
        );
    }

    /**
     * E686 tranche-11 (AM): the Template forms section counts itself against
     * CommandSpec::TEMPLATE_PATTERN — three top-level alternation branches,
     * the quoted first branch byte-for-byte, its three spells against the
     * five table rows — plus the acknowledged "all four template forms"
     * docblock erratum, the shared ten-second shell budget and its
     * sixty-forms arithmetic, and the /websearch flag row against the tool
     * schema it must match.
     */
    public function testCommandsTemplateSectionSurvivesThePatternItQuotes(): void
    {
        $root = \dirname(__DIR__, 2);
        $raw = (string) file_get_contents($root . '/docs/COMMANDS.md');
        $start = strpos($raw, '## Template forms');
        self::assertIsInt($start, 'the Template forms heading moved');
        $end = strpos($raw, "\n## ", $start + 5);
        self::assertIsInt($end, 'no level-2 section follows Template forms — the window (which spans its subsections to the wedge bullets) became the page tail');
        $window = substr($raw, $start, $end - $start);
        $segment = self::markdownProse($window);
        $words = ['two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'ten' => 10, 'sixty' => 60];

        $spec = self::sourceOf('Commands/CommandSpec.php');
        $patternAt = strpos($spec, 'const TEMPLATE_PATTERN');
        self::assertIsInt($patternAt, 'TEMPLATE_PATTERN is gone — every count in this section is derived from it');
        preg_match_all("/'((?:[^'\\\\]|\\\\.)*)'/", substr($spec, $patternAt, 420), $frags);
        $pattern = implode('', $frags[1] ?? []);
        self::assertGreaterThan(10, strlen($pattern), 'the pattern literal no longer parses as concatenated fragments');

        $depth = 0;
        $inClass = false;
        $escaped = false;
        $branches = 1;
        $firstBranchAlt = 0;
        $body = substr($pattern, 1, -1);
        for ($i = 0; $i < strlen($body); $i++) {
            $c = $body[$i];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($c === '\\') {
                $escaped = true;
                continue;
            }
            if ($inClass) {
                if ($c === ']') {
                    $inClass = false;
                }
                continue;
            }
            if ($c === '[') {
                $inClass = true;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif ($c === '|') {
                if ($depth === 0) {
                    $branches++;
                } elseif ($branches === 1) {
                    $firstBranchAlt++;
                }
            }
        }
        self::assertSame(1, preg_match('/the \*(\w+)\* alternation branches/', $segment, $w), 'the page no longer italic-spells its branch count');
        self::assertSame($words[$w[1]], $branches, "the page still says *{$w[1]}* alternation branches — TEMPLATE_PATTERN walks to another number");
        self::assertSame(1, preg_match('/\*\*([Ff]ive|[A-Za-z]+)\*\* substitutions/', $segment, $five), 'the opening sentence no longer bold-spells the substitution count');
        self::assertSame(1, preg_match('/spells (\w+) of the five/', $segment, $three), 'the first-branch sentence no longer states how many forms it spells');
        self::assertSame($words[$three[1]], $firstBranchAlt + 1, 'the first branch no longer spells this many forms by its inner alternation');
        self::assertSame($words[strtolower($five[1])], $firstBranchAlt + 1 + ($branches - 1), 'five substitutions must be the first branch spells plus one form per later branch');
        self::assertSame($words[strtolower($five[1])], substr_count($window, "\n| `"), 'the substitutions table stopped carrying one row per spelled substitution (window-local literal counts, not a roster)');
        self::assertSame(1, preg_match('/first branch, `(\$\(\\\\\$\|ARGUMENTS\|\[1-9\]\))`,/', $segment, $quote), 'the quoted first branch lost its backticked literal');
        self::assertStringContainsString($quote[1], $pattern, 'the doc-quoted branch literal is no longer a byte-for-byte piece of TEMPLATE_PATTERN');

        self::assertStringContainsString('all four template forms', $spec, 'the source docblock no longer carries the acknowledged-wrong count — and then the page sentence naming it as wrong goes stale with it');
        self::assertStringContainsString('that count is wrong in the source too', $segment, 'the page stopped flagging the source erratum it quotes');

        $budget = (int) (new \ReflectionClassConstant('SugarCraft\Code\Commands\CommandSpec', 'SHELL_BUDGET_SECONDS'))->getValue();
        self::assertSame(1, preg_match('/(\w+) `` !`sleep 30` `` forms with a (\w+)-second per-command timeout wedges the single-threaded TUI for (\w+) minutes/', $segment, $math), 'the wedge arithmetic lost its sentence shape');
        self::assertSame($budget, $words[$math[2]], "the page still narrates a {$math[2]}-second command bound — SHELL_BUDGET_SECONDS moved");
        self::assertSame(intdiv($words[$math[1]] * $budget, 60), $words[$math[3]], 'sixty forms at this budget no longer divide to the stated wedge duration');
        self::assertStringContainsString('budget is shared by ALL of an', $segment, 'the per-expansion framing this arithmetic defends has been reworded away');

        $tool = self::sourceOf('Tools/BuiltIn/WebSearch.php');
        self::assertSame(1, preg_match('/^\| `\/websearch` \|.*?\[--safesearch ([0-9\\\\|]+)\] \[--time-range ([a-z\\\\|]+)\]/m', $raw, $flag), 'the /websearch row lost its flag cells');
        $ladder = explode('\\|', $flag[1]);
        self::assertSame(['0', '1', '2'], $ladder, 'the safesearch ladder no longer spells 0|1|2');
        self::assertSame(1, preg_match("/'safesearch' => \[.*?'minimum' => (\d+), 'maximum' => (\d+)/s", $tool, $range), 'the WebSearch schema no longer bounds safesearch by minimum/maximum');
        self::assertSame([$ladder[0], $ladder[2]], [$range[1], $range[2]], 'the documented safesearch ends no longer match the schema minimum/maximum');
        self::assertSame(['day', 'month', 'year'], explode('\\|', $flag[2]), 'the time-range ladder changed spelling');
        self::assertSame(1, preg_match("/'time_range' => \[.*?'enum' => \[([^\]]+)\]/s", $tool, $enum), 'the WebSearch schema no longer declares a time_range enum');
        preg_match_all("/'([a-z]+)'/", $enum[1], $enumValues);
        self::assertSame(['day', 'month', 'year'], $enumValues[1], 'the documented time-range values no longer match the schema enum in word or order');
    }

    /**
     * E686 tranche-11 (AN): PROMPT_ENGINEERING's eleven-slot list is the
     * parallel copy of the ARCHITECTURE assembly order — same count word,
     * same ordinal range, matching item-for-item — and its Stability
     * partition sentence must still divide the list contiguously with three
     * enum cases behind it.
     */
    public function testPromptEngineeringSlotsMirrorTheArchitectureAssembly(): void
    {
        $root = \dirname(__DIR__, 2);
        $raw = (string) file_get_contents($root . '/docs/PROMPT_ENGINEERING.md');
        self::assertSame(1, preg_match('/^## The (\w+) slots, in order of record$/m', $raw, $heading, PREG_OFFSET_CAPTURE), 'the slots heading moved — the count word lives in its own text');
        $start = $heading[0][1];
        $end = strpos($raw, "\n## ", $start + 5);
        self::assertIsInt($end, 'no heading follows the slots section — the window became the page tail');
        $window = substr($raw, $start, $end - $start);

        self::assertSame(1, preg_match('/there are (\w+) slots:/', $window, $word), 'the intro no longer spells the slot count beside "slots:"');
        $words = ['nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13];
        self::assertArrayHasKey($word[1], $words, "spelled count '{$word[1]}' outside the pinned map — extend it deliberately");
        self::assertSame($word[1], $heading[1][0], 'the heading and the intro spell the slot count differently');
        preg_match_all('/^(\d+)\. \*\*/m', $window, $ordinals);
        self::assertSame(range(1, $words[$word[1]]), array_map('intval', $ordinals[1]), 'the numbered list stopped being exactly 1..N with N the spelled count');

        $archRaw = (string) file_get_contents($root . '/docs/ARCHITECTURE.md');
        $archStart = strpos($archRaw, '### The system prompt, in assembly order');
        self::assertIsInt($archStart, 'the ARCHITECTURE assembly heading moved — arm AP anchors on the same string and this cross-page leg anchors with it');
        $archEnd = strpos($archRaw, 'Item 11 is what makes', $archStart);
        self::assertIsInt($archEnd, 'the assembly follow-up paragraph moved — the cross-page item count lost its window');
        preg_match_all('/^(\d+)\. /m', substr($archRaw, $archStart, $archEnd - $archStart), $archOrdinals);
        self::assertCount(count($ordinals[1]), $archOrdinals[1], 'the two slot lists no longer carry the same number of items — one page was updated and the mirror left behind');

        // Step 1.A-1: the last slot (the static <env> half) is PerSession again,
        // so the partition is four contiguous bands, the fourth one slot wide.
        self::assertSame(1, preg_match('/Slots (\d+).*?(\d+) are the Static prefix; (\d+).*?(\d+) are PerSession; (\d+).*?(\d+) are PerTurn; (\d+) is PerSession again/s', $window, $split), 'the stability partition sentence lost its shape — the volatility story has no arithmetic left to check');
        self::assertSame(1, (int) $split[1], 'the Static prefix no longer starts at slot 1');
        self::assertSame((int) $split[2] + 1, (int) $split[3], 'the PerSession band does not open where the Static prefix closes');
        self::assertSame((int) $split[4] + 1, (int) $split[5], 'the PerTurn band does not open where PerSession closes');
        self::assertSame((int) $split[6] + 1, (int) $split[7], 'the trailing PerSession slot does not follow the PerTurn band');
        self::assertSame($words[$word[1]], (int) $split[7], 'the bands do not close on the spelled slot count');
        self::assertSame(
            \SugarCraft\Code\Context\Stability::PerSession,
            (new \SugarCraft\Code\Context\EnvironmentBlock('/tmp', 'm'))->withVolatile(false)->stability(),
            'the page calls the last slot (the static <env> half) PerSession — the block no longer reports it',
        );
        self::assertCount(3, \SugarCraft\Code\Context\Stability::cases(), 'Stability grew a tier — every per-item stability label in the list needs re-reading, starting with this partition');

        self::assertSame(1, preg_match('/^' . $words[$word[1]] . '\. \*\*Environment\*\* \(`EnvironmentBlock`\).*\*\*LAST\*\*/m', $window), 'the last item is no longer Environment LAST — the P3.S1 invariant this page exists to carry has moved');
        self::assertTrue(method_exists('SugarCraft\Code\Runtime', 'systemPromptSections'), 'the intro cites Runtime::systemPromptSections() — gone');
        foreach (['basePrompt', 'toolGuidanceSection'] as $method) {
            self::assertTrue(method_exists('SugarCraft\Code\Runtime', $method), "slot prose cites Runtime::{$method}() — gone");
        }
        self::assertTrue(method_exists('SugarCraft\Code\Skills\SkillMatcher', 'listForPrompt'), 'slot 11 cites SkillMatcher::listForPrompt() — gone');
        self::assertTrue(class_exists('SugarCraft\Code\Context\EnvironmentBlock'), 'slot 12 names EnvironmentBlock — gone');
    }

    /**
     * E686 tranche-11 (AO): the fence-tag roster, the breakpoint budget pair,
     * the "who consults CacheBreakpoints" census (was "nothing", until audit
     * A15 armed it on vertex), the six-item
     * prohibition register and the five-subprocess cost claim all divide
     * their sources. The prohibition count stays internal (this page's own
     * list); the §9.12 bullet census in the plan document keeps its dated
     * "at base" framing and is HELD-external by the campaign's own law.
     */
    public function testPromptEngineeringTagsBreakpointsAndRegisterReadTheirSources(): void
    {
        $root = \dirname(__DIR__, 2);
        $raw = (string) file_get_contents($root . '/docs/PROMPT_ENGINEERING.md');
        $flat = self::markdownProse($raw);
        $words = ['four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13];

        self::assertSame(1, preg_match('/The roster is the (\w+) tags `PromptFence::tags\(\)` returns/', $flat, $tagWord), 'the tags sentence no longer spells its count beside PromptFence::tags()');
        $tags = PromptFence::tags();
        self::assertCount($words[$tagWord[1]], $tags, "the page still says {$tagWord[1]} tags — PromptFence::tags() returns another count");
        self::assertSame(1, preg_match('/read at this base: (.*?)\. Two entries/s', $flat, $listed), 'the inline tag list lost its boundaries');
        preg_match_all('/`([^`]+)`/', $listed[1], $docTags);
        self::assertSame($tags, $docTags[1], 'the documented tag list no longer matches PromptFence::tags() in word or order — cross-page: MEMORY.md arm BD pins the same authority against its own page');

        self::assertSame(1, preg_match('/budget of `CacheBreakpoints::MAX_BREAKPOINTS` — (\w+) —/', $flat, $bp), 'the breakpoint budget no longer spells its number between em-dashes');
        $max = (int) (new \ReflectionClassConstant('SugarCraft\Code\Providers\CacheBreakpoints', 'MAX_BREAKPOINTS'))->getValue();
        self::assertSame($words[$bp[1]], $max, "the page still budgets {$bp[1]} breakpoints — MAX_BREAKPOINTS moved");
        $withAutomatic = (int) (new \ReflectionClassConstant('SugarCraft\Code\Providers\CacheBreakpoints', 'BUDGET_WITH_AUTOMATIC'))->getValue();
        self::assertSame($max - 1, $withAutomatic, 'BUDGET_WITH_AUTOMATIC is no longer the explicit budget minus one, which the same paragraph states');
        self::assertStringContainsString('explicit budget minus one', $flat, 'the minus-one framing the constant pair is pinned to has been reworded away');

        // Audit A15: the page now says WHERE the class is armed - the shared
        // Anthropic wire trait constructs it, and the provider factory
        // consults its environment switch. The census divides the same source
        // the old not-armed census did, so a new consumer (or a lost one)
        // reds here until the paragraph names it.
        $consumers = [];
        foreach (self::srcTexts() as $relative => $text) {
            if ($relative === 'src/Providers/CacheBreakpoints.php') {
                continue;
            }
            $bare = (string) preg_replace('#(/\*.*?\*/|//[^\n]*)#s', '', $text);
            if (str_contains($bare, 'CacheBreakpoints')) {
                $consumers[] = $relative;
            }
        }
        sort($consumers);
        // P10.S3: the turn loop's cache-health watch is the third consumer -
        // it holds an instance for observeCacheHealth() alone, and the page's
        // observeCacheHealth bullet names it.
        // ISS-023a: the constructing caller is the shared Anthropic wire
        // trait (Vertex assembled it inline until the lift, and ISS-023's
        // native arm rides the same single call site); the file the census
        // sees moved with the code, and one production call site still holds.
        self::assertSame(['src/Backend/CacheHealthWatch.php', 'src/Providers/Concerns/AnthropicMessagesWire.php', 'src/Providers/ProviderFactory.php'], $consumers, 'the armed-on-two-wires paragraph has the wire trait (both Anthropic arms, the one caller) building CacheBreakpoints, ProviderFactory reading the switch, and the observeCacheHealth bullet naming Backend\\CacheHealthWatch — the src/ census moved');
        self::assertStringContainsString('`Backend\\CacheHealthWatch`', $flat, 'the observeCacheHealth bullet no longer names the watch the census above counts');
        self::assertStringContainsString('It is armed on two wires: Claude on `vertex` and the native `anthropic` arm', $flat, 'the armed paragraph was reworded away from the census pinned above');
        $bin = (string) file_get_contents($root . '/bin/candy-code');
        self::assertStringNotContainsString('CacheBreakpoints', (string) preg_replace('~(/\*.*?\*/|//[^\n]*|^\s*\#[^\n]*)~s', '', $bin), 'bin/candy-code now consults CacheBreakpoints — the page names only the provider wiring');

        self::assertSame(1, preg_match('/§9\.12 enumerates (\w+) standing prohibitions/', $flat, $regWord), 'the register sentence no longer spells the prohibition count');
        $registerStart = strpos($raw, '## The "do not do this" register');
        self::assertIsInt($registerStart, 'the register heading moved — its item list is the count the page cites');
        preg_match_all('/^(\d+)\. \*\*Do not /m', substr($raw, $registerStart), $items);
        self::assertCount($words[$regWord[1]], $items[1], "the page still enumerates {$regWord[1]} standing prohibitions — the numbered list moved");

        self::assertSame(1, preg_match('/pays its (\w+) git subprocess/', $flat, $gitWord), 'the one-render-per-build sentence no longer spells its subprocess count');
        self::assertMatchesRegularExpression('/those ' . strtoupper($gitWord[1]) . ' subprocesses run per step/', self::sourceOf('Context/EnvironmentBlock.php'), "the page says {$gitWord[1]} git subprocess polls — EnvironmentBlock's own docblock counts them in capitals and no longer agrees");
    }

    /**
     * E696-α (BA): the per-preset MCP enforcement sentences — README's MCP
     * bullet and MCP.md's "What the model sees" section — against the seam
     * they name. The doc claim is three-legged: `resolveGrantedTools()`
     * consults `McpRouter::serverAllowed` on the `instanceof McpToolBridge`
     * gate, and the LAW the page paraphrases (empty allows all, raw keys,
     * `*` globs, sanitised spellings match nothing) is derived live from the
     * single predicate both callers share. A reverted seam or a forked second
     * implementation of the membership rule reddens this arm; the glob entry
     * is assembled via chr(42) so this file contributes no new glob-shaped
     * literal to the PathGlob corpus.
     */
    public function testPerPresetMcpNarrowingSentenceTracksTheGrantResolutionSeam(): void
    {
        $readme = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/README.md'));
        $mcp = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md'));

        self::assertStringContainsString(
            'allowlists are enforced at grant-resolution',
            $readme,
            'README stopped claiming grant-resolution enforcement — flip this arm with the seam',
        );
        self::assertStringContainsString(
            'drops bridges whose server the preset does not name',
            $mcp,
            'MCP.md reworded what the narrowing does — re-pin this arm with the prose',
        );

        $body = self::bodyExcerpt(self::sourceOf('Agents/AgentManager.php'), 'resolveGrantedTools', 9000);
        self::assertStringContainsString(
            '$tool instanceof McpToolBridge',
            $body,
            'the docs name resolveGrantedTools() as the enforcement point; the bridge-specific gate is gone from it',
        );
        self::assertStringContainsString(
            'McpRouter::serverAllowed(',
            $body,
            'the seam no longer consults the router\'s single law — a forked second membership rule is exactly the divergence this arm exists for',
        );

        // The law itself, live off the shared predicate — every half the two
        // pages paraphrase, none hand-typed.
        self::assertTrue(McpRouter::serverAllowed('anything', []), 'empty = allow-all left the law; every built-in preset ships the empty list');
        self::assertTrue(McpRouter::serverAllowed('alpha', ['alpha']));
        self::assertFalse(McpRouter::serverAllowed('beta', ['alpha']));
        self::assertTrue(
            McpRouter::serverAllowed('data_lake', ['data_' . \chr(42)]),
            'the fnmatch leg left — MCP.md\'s glob sentence would now be a lie',
        );
        self::assertTrue(McpRouter::serverAllowed('my_files', ['my_files']), 'a raw key must keep the bridge whose wire name sanitises it');
        self::assertFalse(McpRouter::serverAllowed('my_files', ['my_5Ffiles']), 'the sanitised spelling is not a config key — matching it would be the E42 bug class back in the law');
    }

    /**
     * The live roster of CRUSH_* keys a hook child receives, derived from the
     * source the runtime actually runs: the $fixed array, the payloads handed
     * to stagePayloads() at its call site, and the _FILE pointer each staged
     * payload gains. Never a hand-typed list — that is the disease E583 names
     * for symbol citations, and the 7x/8x counts on this page were the last
     * hand-typed env roster in the docs set (E686 tranche-4).
     *
     * @return array{fixed: list<string>, payloads: list<string>, pointers: list<string>, all: list<string>}
     */
    private static function hookEnvRoster(): array
    {
        $hook = self::sourceOf('Hooks/ScriptHook.php');

        self::assertSame(
            1,
            preg_match('/\$fixed = \[(.*?)\];/s', $hook, $block),
            'executeStaged() no longer builds a $fixed environment array — the roster sentence has no referent',
        );
        preg_match_all("/'(CRUSH_[A-Z_]+)'\s*=>/", $block[1], $fixedKeys);
        self::assertNotEmpty($fixedKeys[1], '$fixed names not one CRUSH_* key — the grid fence lost its anchor');

        $call = strpos($hook, 'self::stagePayloads([');
        self::assertNotFalse($call, 'the stagePayloads([...]) call site vanished — the payload roster lost its source');
        preg_match_all("/'(CRUSH_[A-Z_]+)'\s*=>/", substr($hook, $call, 600), $payloadKeys);
        self::assertNotEmpty($payloadKeys[1], 'the staged payloads name not one CRUSH_* key — the two-payload split lost its referent');

        self::assertSame(
            1,
            preg_match("/\\\$name \\. '_FILE'/", self::bodyExcerpt($hook, 'stagePayloads', 1200)),
            'the _FILE pointer convention moved — the grid fence, every count, and the marker sentence ride on it',
        );
        $pointers = array_map(static fn (string $name): string => $name . '_FILE', $payloadKeys[1]);

        $all = array_merge($fixedKeys[1], $payloadKeys[1], $pointers);
        self::assertSame(count($all), count(array_unique($all)), 'the hook environment gained a duplicated key');

        preg_match_all("/'(CRUSH_[A-Z_]+)'\s*=>/", $hook, $everywhere);
        self::assertEqualsCanonicalizing(
            array_values(array_unique($everywhere[1])),
            array_merge($fixedKeys[1], $payloadKeys[1]),
            'ScriptHook.php builds a CRUSH_* key outside the $fixed/stagePayloads pair — the grid fence and every count this tranche pinned must join it, or the _FILE pointers stopped being derived',
        );

        return ['fixed' => $fixedKeys[1], 'payloads' => $payloadKeys[1], 'pointers' => $pointers, 'all' => $all];
    }

    /**
     * ReflectionProperty::getDefaultValue() reads NULL for promoted parameters
     * at the suite's PHP level, so defaults are taken from the constructor
     * signature, which is the truth the prose quotes anyway.
     */
    private static function promotedParamDefault(string $class, string $parameter): int
    {
        foreach ((new \ReflectionClass($class))->getConstructor()->getParameters() as $param) {
            if ($param->getName() === $parameter && $param->isDefaultValueAvailable()) {
                return (int) $param->getDefaultValue();
            }
        }

        self::fail("{$class}::__construct() no longer promotes \${$parameter} with a default — the prose default lost its referent");
    }

    /**
     * The same read without the int cast, for a default whose whole meaning is
     * null — `promotedParamDefault()` would fold it to 0, which is a number and
     * so exactly the wrong verdict for an opt-in cap.
     */
    private static function rawPromotedDefault(string $class, string $parameter): mixed
    {
        foreach ((new \ReflectionClass($class))->getConstructor()->getParameters() as $param) {
            if ($param->getName() === $parameter && $param->isDefaultValueAvailable()) {
                return $param->getDefaultValue();
            }
        }

        self::fail("{$class}::__construct() no longer promotes \${$parameter} with a default — the prose default lost its referent");
    }

    /**
     * E698: MCP.md's liveness table quotes the panel's SUFFIX VOCABULARY,
     * derived from `livenessSuffix()` itself (match arms, the null-row return,
     * and the unknown fallback — the labels the panel can emit, not a typed
     * copy), the two shared sentences quoted byte-for-byte from the panel and
     * the page, and the never-launches law sliced as tokens: the snapshot
     * method lives OUTSIDE the mcpServerInventory AW span, still routes
     * through mcpConfigDecision(), and contains no call of self::mcpClient(.
     */
    public function testMcpLivenessSuffixesAndTheNeverLaunchingSnapshotReadThePanel(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $panel = self::sourceOf('Tui/McpPanel.php');

        $suffix = null;
        foreach (self::functionSpans($panel) as $span) {
            if ('livenessSuffix' === $span['name']) {
                $suffix = (string) substr($panel, $span['begin'], $span['end'] - $span['begin']);
            }
        }
        self::assertIsString($suffix, 'McpPanel::livenessSuffix() vanished — the page\'s suffix table lost its generator');

        // The arms name lang/en.php keys (15b-14-4b); the page quotes the
        // English the keys resolve to, so the labels are read from there.
        $en = self::englishCatalogue();
        $labels = [];
        preg_match_all("/\['[\w-]+', true\] => Lang::t\('([^']+)'\)/", $suffix, $arms);
        foreach ($arms[1] as $key) {
            $labels[] = $en[$key] ?? $key;
        }
        preg_match_all("/return ' \x{00B7} ' \. Lang::t\('([^']+)'\);/u", $suffix, $fixed);
        foreach ($fixed[1] as $key) {
            $labels[] = $en[$key] ?? $key;
        }
        preg_match("/default => Lang::t\('([^']+)'\)/", $suffix, $down);
        self::assertSame(1, isset($down[1]) ? 1 : 0, 'the exited fallback arm left — one label is unminted');
        $labels[] = $en[$down[1]] ?? $down[1];
        $labels = array_values(array_unique($labels));
        self::assertSame(
            ['up', 'ready', 'ready (in-process)', 'not up', 'disabled', 'state unknown', 'exited'],
            $labels,
            'the panel\'s liveness vocabulary changed shape — the page table and this pin move with it',
        );

        $dot = "\u{00B7}";
        foreach ($labels as $label) {
            self::assertStringContainsString(
                '` ' . $dot . ' ' . $label,
                $raw,
                'MCP.md no longer quotes the suffix the panel emits for ' . $label,
            );
        }

        foreach (['tui.mcp.live' => '  Live in this process: ', 'tui.mcp.undeclared' => '  Started but no longer declared: '] as $key => $sentence) {
            self::assertStringContainsString("'  ' . Lang::t('{$key}'", $panel, "the panel row for \"{$sentence}\" moved");
            self::assertStringStartsWith(ltrim($sentence), $en[$key] ?? '', "the catalogue sentence for \"{$sentence}\" moved");
            self::assertStringContainsString(
                $sentence === '  Live in this process: ' ? 'Live in this process: K of M declared' : trim($sentence),
                $raw,
                "MCP.md stopped quoting \"{$sentence}\"",
            );
        }

        $bootstrap = self::sourceOf('Cli/Bootstrap.php');
        $inventory = null;
        $snapshot = null;
        foreach (self::functionSpans($bootstrap) as $span) {
            $inventory ??= 'mcpServerInventory' === $span['name'] ? $span : null;
            $snapshot ??= 'mcpLivenessSnapshot' === $span['name'] ? $span : null;
        }
        self::assertIsArray($inventory, 'mcpServerInventory() vanished — the AW span lost its referent');
        self::assertIsArray($snapshot, 'Bootstrap::mcpLivenessSnapshot() vanished — the never-launches pin lost its subject');
        self::assertGreaterThanOrEqual(
            $inventory['end'],
            $snapshot['begin'],
            'the snapshot moved INSIDE or before the mcpServerInventory span — AW slices that span to pin its zero-exec claim, and a shared slice would blur which method owes what',
        );
        $snapText = (string) substr($bootstrap, $snapshot['begin'], $snapshot['end'] - $snapshot['begin']);
        self::assertStringContainsString('mcpConfigDecision(', $snapText, 'the snapshot no longer resolves through the shared decision path — its memo key could drift from the writer\'s');
        self::assertStringNotContainsString('self::mcpClient(', $snapText, 'the liveness readout now BUILDS a client — building one starts every server, which is the exact act this method exists to refuse');
        self::assertTrue(method_exists(Bootstrap::class, 'mcpLivenessSnapshot'), 'the page cites Bootstrap::mcpLivenessSnapshot() by name');
    }

    /**
     * E703-α: the changed-since-launch sentence is ONE literal shared by the
     * panel source and MCP.md (byte-compared after whitespace collapse), the
     * freeze law survives verbatim beside its trustedRootsForThisProcess()
     * cite, the β rejection stays stated, and the digest machinery is pinned
     * where it lives: the store line inside the mcpClient span, the keying
     * method outside the AW inventory span, and the private static itself.
     */
    public function testMcpConfigChangedSinceLaunchRowDigestsItsLiteralAndStaysWithinTheFreezeLaw(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $prose = self::markdownProse($raw);
        $panel = self::sourceOf('Tui/McpPanel.php');

        $needle = 'Config: changed since launch — restart CandyCode to apply (reload is not implemented)';
        self::assertStringContainsString("'  ' . Lang::t('tui.mcp.config_changed')", $panel, 'the panel row moved — the page quotes it');
        self::assertSame($needle, self::englishCatalogue()['tui.mcp.config_changed'] ?? null, 'the catalogue sentence moved — the page quotes it');
        self::assertStringContainsString($needle, $prose, 'MCP.md no longer quotes the panel sentence byte-for-byte');

        self::assertSame(
            1,
            substr_count($raw, 'read **once per process and frozen**' . "\n(`Bootstrap::trustedRootsForThisProcess()`)"),
            'the freeze law is no longer the verbatim sentence + cite it was — E703-α quotes it as the reason reload is declined',
        );
        self::assertStringContainsString('re-arms exactly', $prose, 'the β-rejection stance left the page — the design ruling must stay disclosed, not implied');

        $bootstrap = self::sourceOf('Cli/Bootstrap.php');
        $inventory = null;
        $changed = null;
        $builder = null;
        foreach (self::functionSpans($bootstrap) as $span) {
            $inventory ??= 'mcpServerInventory' === $span['name'] ? $span : null;
            $changed ??= 'mcpConfigChangedSinceLaunch' === $span['name'] ? $span : null;
            $builder ??= 'mcpClient' === $span['name'] ? $span : null;
        }
        self::assertIsArray($inventory);
        self::assertIsArray($changed, 'Bootstrap::mcpConfigChangedSinceLaunch() vanished — the page sentence lost its producer');
        self::assertIsArray($builder, 'Bootstrap::mcpClient() vanished — the digest-store pin lost its host');
        self::assertGreaterThanOrEqual($inventory['end'], $changed['begin'], 'the digest reader slid back inside the AW inventory span');
        $changedText = (string) substr($bootstrap, $changed['begin'], $changed['end'] - $changed['begin']);
        self::assertStringContainsString('mcpConfigDecision(', $changedText, 'the digest check no longer resolves through the shared decision path');
        self::assertStringNotContainsString('self::mcpClient(', $changedText, 'the changed-check now BUILDS a client — building starts servers, which no readout may do');
        $builderText = (string) substr($bootstrap, $builder['begin'], $builder['end'] - $builder['begin']);
        self::assertStringContainsString('LaunchContext::rememberMcpConfigDigest($pid, $path, $digest);', $builderText, 'the launch stopped storing its digest at the memo point — the panel line would compare against nothing');

        // DESIGNED polarity flip (D22-L2, plan :250): the digest memo left the
        // statics for the process's ServiceMemoShelf behind one slot — still
        // one shared store per process image (fork sees the populated shelf),
        // now per-object and private. The panel-reads-verdicts law is unchanged.
        $prop = new \ReflectionProperty(ServiceMemoShelf::class, 'mcpConfigDigests');
        self::assertTrue($prop->isPrivate() && !$prop->isStatic(), 'the digest memo is shelf-held private state behind one process slot — the panel reads verdicts, not bytes');
        self::assertTrue(method_exists(Bootstrap::class, 'mcpConfigChangedSinceLaunch'));
    }

    /**
     * E702: the supported-transports census on MCP.md against the factory
     * itself — every row names a real buildServer arm and every arm has its
     * row (MCP-4 closed the one no-row: `sse` is built now, so the census
     * carries no unimplemented entry). The sse row's origin law states the
     * same guard {@see SseMcpServer} enforces in code, and the http row's
     * bearer-attach / static precedence sentence names the two methods that
     * implement it.
     */
    public function testMcpTransportCensusRowsAreTheFactoryArms(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $prose = self::markdownProse($raw);
        $clientSource = self::sourceOf('MCP/McpClient.php');

        $build = null;
        foreach (self::functionSpans($clientSource) as $span) {
            $build ??= 'buildServer' === $span['name'] ? $span : null;
        }
        self::assertIsArray($build, 'buildServer() vanished — the transport census lost its ground');
        $buildText = (string) substr($clientSource, $build['begin'], $build['end'] - $build['begin']);
        preg_match_all("/'((?:stdio|http|git|sse))' => new /", $buildText, $arms);
        $implemented = $arms[1];
        // E699: the gated transport is constructed through fromGrant —
        // that arm counts exactly like a `new` arm for the census.
        if (preg_match("/'claude-mcp' => ClaudeCodeMcpServer::fromGrant/", $buildText) === 1) {
            $implemented[] = 'claude-mcp';
        }
        sort($implemented);
        self::assertSame(
            ['claude-mcp', 'git', 'http', 'sse', 'stdio'],
            $implemented,
            'the factory gained or lost a constructed transport — the census table and this pin move together',
        );

        preg_match_all('/^\| (Stdio|HTTP|Git|Claude-mcp|SSE) \| (yes|\*\*no\*\*) \|/m', $raw, $rows, \PREG_SET_ORDER);
        self::assertCount(5, $rows, 'the transport census no longer carries its five named rows (all five built)');
        $yes = [];
        $no = [];
        foreach ($rows as $row) {
            if ($row[2] === 'yes') {
                $yes[] = strtolower($row[1]);
            } else {
                $no[] = strtolower($row[1]);
            }
        }
        sort($yes);
        self::assertSame($implemented, $yes, 'a yes-row stopped matching a constructed arm (or an arm lost its row)');
        self::assertSame(
            [],
            $no,
            'a transport row went unimplemented again — the census and the factory arms move together; nothing is spec-named-and-unbuilt now',
        );

        // MCP-4: the sse row is no longer an absence, it is a security law.
        // Page and source must keep stating the SAME guard: the stream's
        // endpoint event picks the POST target and the client refuses any
        // target off the configured URL's origin.
        self::assertTrue(
            class_exists('SugarCraft\McpClient\SseMcpServer'),
            'the sse row names a transport whose class is gone',
        );
        $sse = self::libSourceOf('SseMcpServer.php');
        self::assertStringContainsString("the configured URL's origin", $prose, 'the sse row stopped stating the origin lock the class enforces');
        self::assertStringContainsString('`endpoint` event', $prose, 'the page stopped naming the event whose data selects the POST target');
        self::assertStringContainsString('endpoint', $sse, 'the endpoint-event handshake the page describes is gone from the class');
        self::assertStringContainsString('DIFFERENT ORIGIN', $sse, 'the refusal the page promises for a cross-origin publish lost its wording');
        self::assertStringContainsString('text/event-stream', $sse, 'the GET accept the row describes is gone');

        $http = self::libSourceOf('HttpMcpServer.php');
        self::assertStringContainsString('wins over the store', $prose, 'the http row stopped stating the static-header precedence');
        self::assertStringContainsString('function hasStaticAuthorization', $http, 'the precedence the row describes lost its method');
        self::assertStringContainsString('bearerResolver', $http, 'the per-request bearer attach the row describes lost its seam (P3-7 S5: the transport resolves through the injected closure)');
    }

    /**
     * C-MCP-3.b (r1 MAJOR-1 cure): the Server-requests section's transport split
     * is DERIVED, not narrated. The answer desk is gated on {@see AnswersServerRequests}
     * at both install points (the factory's spawn-time arm and the per-call desk
     * in McpClient::callTool), so the transport that interleaves is exactly the
     * constructed class implementing that interface — today only one. If a second
     * transport grows a desk, the derivation reddens and the section must be
     * re-worded in the same step; if the section re-claims the retracted overclaim
     * (that `claude-mcp` answers in place), the sentence pins below redden first.
     */
    public function testTheServerRequestsSectionNamesExactlyTheDeskCapableTransports(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $start = \strpos($raw, "\n## Server requests\n");
        self::assertIsInt($start, 'the Server requests section moved or vanished — re-anchor the guard');
        $end = \strpos($raw, "\n## ", $start + 1);
        self::assertIsInt($end, 'the Server requests section has no following heading to bound it');
        $section = self::markdownProse(\substr($raw, $start, $end - $start));

        $clientSource = self::sourceOf('MCP/McpClient.php');
        $build = null;
        foreach (self::functionSpans($clientSource) as $span) {
            $build ??= 'buildServer' === $span['name'] ? $span : null;
        }
        self::assertIsArray($build, 'buildServer() vanished — the transport split lost its ground');
        $buildText = (string) \substr($clientSource, $build['begin'], $build['end'] - $build['begin']);
        \preg_match_all("/'([a-z-]+)' => new (\w+)/", $buildText, $arms, \PREG_SET_ORDER);
        $pairs = [];
        foreach ($arms as $arm) {
            $pairs[] = [$arm[1], $arm[2]];
        }
        if (\preg_match("/'claude-mcp' => ClaudeCodeMcpServer::fromGrant/", $buildText) === 1) {
            $pairs[] = ['claude-mcp', 'ClaudeCodeMcpServer'];
        }
        $constructed = [];
        $desking = [];
        foreach ($pairs as [$transport, $className]) {
            $constructed[] = $transport;
            $class = self::serverClassNamespace($className) . $className;
            self::assertTrue(\class_exists($class), 'the factory constructs a missing transport class: ' . $class);
            if (\in_array('SugarCraft\McpClient\AnswersServerRequests', \class_implements($class), true)) {
                $desking[] = $transport;
            }
        }
        \sort($constructed);
        \sort($desking);
        self::assertSame(
            ['claude-mcp', 'git', 'http', 'sse', 'stdio'],
            $constructed,
            'the factory gained or lost a constructed transport — this arm and the section move together',
        );
        self::assertSame(
            ['http', 'sse', 'stdio'],
            $desking,
            'a transport gained or lost the answer-desk interface — the Server-requests sentences and this derivation re-pin together',
        );

        self::assertSame(
            1,
            \preg_match('/Only the ((?:`[a-z-]+`(, | and | or )?)+) transports? interleave(?:s)? this traffic today/', $section, $m),
            'the section no longer states the interleaving transport in its pinned shape — re-derive from the desk gate',
        );
        \preg_match_all('/`([a-z-]+)`/', $m[1], $nm);
        self::assertSame($desking, $nm[1], 'the positive claim stopped naming exactly the desk-carrying transports');

        self::assertSame(
            1,
            \preg_match('/The other transports — ((?:`[a-z-]+`(, | and )?)+) — surface no/', $section, $m),
            'the non-interleaving roster lost its pinned shape',
        );
        \preg_match_all('/`([a-z-]+)`/', $m[1], $nm);
        $others = $nm[1];
        \sort($others);
        self::assertSame(
            \array_values(\array_diff($constructed, $desking)),
            $others,
            'the negative roster stopped naming exactly the desk-less transports',
        );
        self::assertStringContainsString(
            "a `stdio` server's elicitations land on the spawn-time desk",
            $section,
            'the -p paragraph lost its stdio scoping — on a desk-less transport the question never arrives',
        );
    }

    /**
     * E699 — the `claude-mcp` operator-tier paragraph in docs/MCP.md and the
     * gate in `src/` are one claim told twice. Every figure the paragraph
     * states derives live: the entry-refusal trio from the adapter's
     * `REPOSITORY_MUST_NOT_NAME`, the default argv from `DEFAULT_ARGS`, the
     * fixed inventory label from the inventory's detail arm, the three config
     * keys from the grant reader's own literals, and the absolute-path law
     * from the `str_starts_with` guard the refusal text rests on. A widening
     * of the gate that forgets the page — or a page edit that outpresents
     * the gate — reddens here, not in a production refusal.
     */
    public function testTheClaudeMcpOperatorGrantParagraphAndTheGateAgree(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $prose = self::markdownProse($raw);
        $adapter = self::sourceOf('MCP/ClaudeCodeMcpServer.php');
        // The grant reader and the inventory's detail arm live in
        // Cli/McpDecision.php since the S1 split; the launch surface and every
        // other consulted literal stay in Bootstrap. One window, both files.
        $bootstrap = self::sourceOf('Cli/Bootstrap.php') . self::sourceOf('Cli/McpDecision.php');

        $reflected = new \ReflectionClass(\SugarCraft\Code\MCP\ClaudeCodeMcpServer::class);
        $mustNotName = array_keys($reflected->getConstant('REPOSITORY_MUST_NOT_NAME'));
        sort($mustNotName);
        self::assertSame(['args', 'command', 'env'], $mustNotName, 'the entry-refusal trio moved — the paragraph names them one by one');
        self::assertSame(
            1,
            preg_match('/carrying `' . implode('`, `', $mustNotName) . '` is refused/', $prose),
            'the paragraph stopped naming exactly the refused keys',
        );

        self::assertSame(['mcp', 'serve'], $reflected->getConstant('DEFAULT_ARGS'), 'the operator default moved — the paragraph carries it');
        self::assertStringContainsString('(default `mcp serve`)', $prose, 'the default-argv claim left the paragraph while the constant still holds');

        foreach (['claudeMcpBinary', 'claudeMcpArgs', 'claudeMcpEnv'] as $key) {
            self::assertStringContainsString("'" . $key . "'", $bootstrap, "the grant reader stopped consulting {$key} — the paragraph names it");
            self::assertStringContainsString($key, $prose, "the paragraph lost the {$key} sentence the reader implements");
        }

        self::assertStringContainsString("str_starts_with(\$binary, '/')", $adapter, 'the absolute-path law left the adapter — the paragraph states it in words');
        self::assertStringContainsString('is not a grant', $prose, 'the PATH refusal sentence left the page while the guard still throws it');
        self::assertStringContainsString('$PATH is not a grant', $adapter, 'the refusal text the page echoes was reworded');

        self::assertStringContainsString("'claude-mcp' => '(operator-supplied)'", $bootstrap, 'the inventory detail changed — the page quotes the fixed label');
        self::assertStringContainsString('`(operator-supplied)`', $raw, 'the page stopped quoting the inventory label');

        $settings = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SETTINGS.md');
        self::assertStringContainsString(
            '**`claudeMcpBinary` names a spawn, which is why it is user-tier only.**',
            $settings,
            'the settings page lost the operator-tier sentence the reader enforces',
        );
    }

    /**
     * E709 (BL): the discovery guidance shipped this round — the panel's two
     * cold-state hint lines, the credentials table's rewrite, the README
     * pointer, and the docs/MCP.md "Adding servers" recipe — against the facts
     * that make those claims true. Three surfaces share ONE constant for the
     * section name, and the recipe's two fenced blocks must stay the same
     * servers written two ways, or the worked example teaches drift instead
     * of syntax. The join rule the docs lean on (array-command head/args,
     * environment→env, alias type) is checked against the parsed fences, and
     * the zero-auth claim against buildServer()'s optional-headers leg.
     */
    public function testMcpDiscoveryGuidanceAndTheWorkedRecipeReadTheSameFacts(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $panel = self::sourceOf('Tui/McpPanel.php');
        $auth = self::sourceOf('Commands/McpAuthCommand.php');
        $client = self::sourceOf('MCP/McpClient.php');

        $section = (string) (new \ReflectionClassConstant(\SugarCraft\Code\Tui\McpPanel::class, 'GUIDANCE_SECTION'))->getValue();

        // The triangle: one shared name, printed by both surfaces and
        // resolvable as a heading in the page they point at.
        self::assertSame(
            1,
            preg_match('/^### ' . preg_quote($section, '/') . '$/m', $raw),
            'the recipe section the panel points at by name no longer carries that heading',
        );
        self::assertStringContainsString('self::GUIDANCE_SECTION', $panel, 'the panel stopped composing its hint from the shared name');
        self::assertStringContainsString('McpPanel::GUIDANCE_SECTION', $auth, 'the credentials table stopped reusing the shared name');

        // Behaviour: the cold panel really prints the hint through the
        // constants — a dead const fails here, not only in source shape.
        $out = \SugarCraft\Code\Tui\McpPanel::render([
            'status' => Bootstrap::MCP_ABSENT,
            'path' => '/tmp/example-project/.mcp.json',
            'servers' => [],
            'error' => null,
        ]);
        self::assertStringContainsString('`mcpServers`', $out);
        self::assertStringContainsString('docs/MCP.md', $out);
        self::assertStringContainsString($section, $out);

        // The credentials table's own empty state scopes credentials to OAuth
        // and states the zero-auth truth in words the page repeats.
        // Catalogue text since audit 15b-14, read in English.
        $emptyStore = \SugarCraft\Code\Lang::inLocale('en', static fn (): string => \SugarCraft\Code\Lang::t('cmd.mcp-auth.empty'));
        self::assertStringContainsString("Lang::t('cmd.mcp-auth.empty'", $auth, 'the empty store stopped printing its catalogue text');
        self::assertStringContainsString('demand OAuth login', $emptyStore);
        self::assertStringContainsString('runs from its "url" alone', $emptyStore, 'the empty store stopped promising the zero-auth path');

        // README pointer (this round's sentence, one leg).
        $readme = (string) file_get_contents(\dirname(__DIR__, 2) . '/README.md');
        self::assertSame(
            1,
            substr_count($readme, 'works both spellings through under'),
            'the README MCP bullet lost (or duplicated) its pointer into the recipe',
        );

        // Recipe fences: exactly two json blocks ending at the rule.
        $begin = (int) strpos($raw, '### ' . $section);
        $rule = (int) strpos($raw, "\n---", $begin);
        self::assertGreaterThan($begin, $rule, 'the recipe section must end at a rule before the next chapter');
        $slice = substr($raw, $begin, $rule - $begin);
        preg_match_all('/```json\n(.*?)\n```/s', $slice, $fences);
        self::assertCount(2, $fences[1], 'the recipe is exactly two spellings of one server set');
        $native = json_decode($fences[1][0], true);
        $foreign = json_decode($fences[1][1], true);
        self::assertIsArray($native, 'the recipe lost its translated block');
        self::assertIsArray($foreign, 'the recipe lost its verbatim block');

        $nativeServers = $native['mcpServers'] ?? [];
        $foreignServers = $foreign['mcpServers'] ?? [];
        self::assertSame(
            array_keys($nativeServers),
            array_keys($foreignServers),
            'the two recipe blocks no longer declare the same servers in the same order',
        );
        self::assertGreaterThanOrEqual(3, count($nativeServers), 'the worked example must carry stdio AND several no-auth remotes');

        $aliases = (new \ReflectionClassConstant(\SugarCraft\Code\MCP\McpForeignTranslate::class, 'TYPE_ALIASES'))->getValue();
        $nativeOnlyKeys = ['type', 'command', 'args', 'url', 'env', 'headers', 'startTimeout', 'enabled'];
        $buildServer = self::bodyExcerpt($client, 'buildServer', 3600); // C-TOOL-4.e widened 3000 -> 3600: the jail-prefix comment + spawnPrefix arm line added ~7 lines ahead of the http headers-optional seam (same law as the C-TOOL-4.d widenings)

        foreach ($nativeServers as $name => $entry) {
            foreach (array_keys($entry) as $key) {
                self::assertContains($key, $nativeOnlyKeys, "the native block grew a foreign spelling \"{$key}\" on {$name}");
            }
            $foreignType = (string) ($foreignServers[$name]['type'] ?? '');
            self::assertArrayHasKey($foreignType, $aliases, "the verbatim block names a type the alias map does not read on {$name}");
            self::assertSame(
                $aliases[$foreignType],
                (string) ($entry['type'] ?? 'stdio'),
                "the translated block no longer types {$name} the way TYPE_ALIASES maps its verbatim twin",
            );

            if (isset($entry['command'])) {
                // The join law, demonstrated: head is the program, the tail
                // is the args, env rode over from `environment`.
                self::assertIsString($entry['command'], "{$name}: a native command is the program string, not an array");
                $argv = $foreignServers[$name]['command'] ?? null;
                self::assertIsArray($argv, "{$name}: the verbatim block no longer demonstrates the whole-argv array");
                self::assertSame($argv[0], $entry['command'], "{$name}: head of the argv array is not the native command");
                self::assertSame(\array_slice($argv, 1), $entry['args'] ?? [], "{$name}: tail of the argv array is not the native args");
                self::assertSame($foreignServers[$name]['environment'] ?? null, $entry['env'] ?? null, "{$name}: environment did not ride over byte-identically to env");
            } else {
                // Zero-auth remote: both spellings carry the same bare url
                // and NEITHER carries headers — that is the claim E709 was
                // cut for, so the optional-headers leg must stay optional.
                self::assertSame(
                    (string) ($foreignServers[$name]['url'] ?? ''),
                    (string) ($entry['url'] ?? ''),
                    "the remotes of the two blocks no longer name one url ({$name})",
                );
                self::assertNotEmpty($entry['url'], "{$name}: a remote lost its url");
            }
        }

        self::assertStringContainsString("headers'] ?? []", $buildServer, 'buildServer() no longer treats an http entry as header-optional — the zero-auth recipe would be a lie');
        $skipped = array_filter($foreignServers, static fn (array $e): bool => ($e['enabled'] ?? null) === false);
        self::assertNotEmpty($skipped, 'the verbatim block no longer demonstrates enabled: false — the skip the docs name is undrawn');
        self::assertStringContainsString('enabled: false', $slice, 'the recipe stopped explaining the skip its own block demonstrates');
        self::assertStringContainsString('trustedProjectMcp', $slice, 'the recipe lost the one trust line an operator needs before relaunch');
    }

    /**
     * E707 (round 81): the two spelled counts on the SETTINGS.md layered-keys
     * pages. The table itself is policed name-for-name by
     * TrustKeyDocumentationDriftTest; what that guard cannot see is the two
     * PROSE sentences counting it - "is exactly these thirteen" under the
     * table, and the See-also paragraph splitting the stack into the keys
     * that have an env override and the ones that have none. Both sentences
     * were edited by hand when `maxOutputTokens` joined (twelve to thirteen,
     * five of thirteen, and a name added to the no-env list) - which is
     * exactly the moment this arm stops the next one from half-landing.
     */
    public function testTheSettingsProseCountsAndEnvSplitDivideTheLiveLayeredKeys(): void
    {
        $settings = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SETTINGS.md');
        $keys = (new \ReflectionClassConstant(\SugarCraft\Code\Config\LayeredSettings::class, 'LAYERED_KEYS'))->getValue();

        $wordNumbers = [
            'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7,
            'eight' => 8, 'nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12,
            'thirteen' => 13, 'fourteen' => 14, 'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17,
            'eighteen' => 18, 'nineteen' => 19, 'twenty' => 20, 'twenty-one' => 21, 'twenty-two' => 22,
            'twenty-three' => 23, 'twenty-four' => 24, 'twenty-five' => 25, 'twenty-six' => 26,
            'twenty-seven' => 27, 'twenty-eight' => 28, 'twenty-nine' => 29, 'thirty' => 30,
            'thirty-one' => 31, 'thirty-two' => 32, 'thirty-three' => 33, 'thirty-four' => 34, 'thirty-five' => 35,
            'thirty-six' => 36, 'thirty-seven' => 37, 'thirty-eight' => 38, 'thirty-nine' => 39, 'forty' => 40,
            'forty-one' => 41, 'forty-two' => 42, 'forty-three' => 43, 'forty-four' => 44, 'forty-five' => 45,
            'forty-six' => 46, 'forty-seven' => 47, 'forty-eight' => 48, 'forty-nine' => 49, 'fifty' => 50,
            'fifty-one' => 51, 'fifty-two' => 52, 'fifty-three' => 53, 'fifty-four' => 54, 'fifty-five' => 55,
            'fifty-six' => 56, 'fifty-seven' => 57, 'fifty-eight' => 58, 'fifty-nine' => 59, 'sixty' => 60,
            'sixty-one' => 61, 'sixty-two' => 62, 'sixty-three' => 63, 'sixty-four' => 64, 'sixty-five' => 65,
            'sixty-six' => 66, 'sixty-seven' => 67, 'sixty-eight' => 68, 'sixty-nine' => 69, 'seventy' => 70,
            'seventy-one' => 71, 'seventy-two' => 72, 'seventy-three' => 73, 'seventy-four' => 74, 'seventy-five' => 75,
            'seventy-six' => 76, 'seventy-seven' => 77, 'seventy-eight' => 78, 'seventy-nine' => 79, 'eighty' => 80,
            'eighty-one' => 81, 'eighty-two' => 82, 'eighty-three' => 83, 'eighty-four' => 84, 'eighty-five' => 85,
            'eighty-six' => 86, 'eighty-seven' => 87, 'eighty-eight' => 88, 'eighty-nine' => 89, 'ninety' => 90,
            'ninety-one' => 91, 'ninety-two' => 92, 'ninety-three' => 93, 'ninety-four' => 94, 'ninety-five' => 95,
            'ninety-six' => 96, 'ninety-seven' => 97, 'ninety-eight' => 98, 'ninety-nine' => 99,
        ];
        // Past ninety-nine the prose reads "one hundred and four" (SettingsDocGenerator::spell()).
        $wordNumbers['one hundred'] = 100;
        foreach ($wordNumbers as $word => $n) {
            if ($n < 100) {
                $wordNumbers['one hundred and ' . $word] = 100 + $n;
            }
        }
        $number = '([a-z]+(?:-[a-z]+)?(?:\s+hundred(?:\s+and\s+[a-z]+(?:-[a-z]+)?)?)?)';
        $spelled = static fn (string $words): string => (string) preg_replace('/\s+/', ' ', $words);

        self::assertSame(1, preg_match('/`LayeredSettings::LAYERED_KEYS` is exactly these ' . $number . '/', $settings, $tableCount), 'the "exactly these (word)" sentence under the layered table is gone');
        self::assertSame(
            count($keys),
            $wordNumbers[$spelled($tableCount[1])] ?? -1,
            'the "exactly these (word)" sentence under the layered table no longer counts LAYERED_KEYS — flip both together (census-trio lesson)',
        );

        self::assertSame(
            1,
            preg_match('/only ' . $number . '\s+of\s+the\s+' . $number . '\s+layered\s+keys\s+have\s+an\s+env\s+override\s+\((.*?)\)\.\s*(.*?)\s+have\s+none\./s', $settings, $envSplit),
            'the See-also env-split sentence in docs/SETTINGS.md was reworded out from under this arm',
        );

        preg_match_all('/`([a-z][A-Za-z0-9]*(?:\.[a-z][A-Za-z0-9]*)*)`/', $envSplit[3], $withEnv);
        preg_match_all('/`([a-z][A-Za-z0-9]*(?:\.[a-z][A-Za-z0-9]*)*)`/', $envSplit[4], $withoutEnv);

        self::assertSame($wordNumbers[$spelled($envSplit[1])] ?? -1, count($withEnv[1]), 'the first spelled count no longer matches the env-override list it introduces');
        self::assertSame(count($keys), $wordNumbers[$spelled($envSplit[2])] ?? -1, 'the second spelled count no longer matches LAYERED_KEYS');
        self::assertSame(
            $withEnv[1],
            array_values(array_unique($withEnv[1])),
            'a key is named twice in the env-override list',
        );
        self::assertSame(
            [],
            array_values(array_intersect($withEnv[1], $withoutEnv[1])),
            'the two halves of the split overlap — a key cannot both have and lack an override',
        );

        $roster = [...$withEnv[1], ...$withoutEnv[1]];
        sort($roster);
        $live = $keys;
        sort($live);
        self::assertSame($live, $roster, 'the See-also sentence no longer names every layered key exactly once — a key joining or leaving LAYERED_KEYS must edit this split in the same commit');

        self::assertContains('maxOutputTokens', $withoutEnv[1], 'the E707 ceiling is config-only on purpose (no env hatch) — if that ever changes, move the name AND re-read the tier argument on LayeredSettings::LAYERED_KEYS');
    }

    /**
     * Pane-docking L3 fix round (REVIEW-L3 MAJOR-1): TROUBLESHOOTING.md's
     * walk-cap bullet restates BOTH SkillLoader bounds in one breath, and it
     * is the cross-page copy the SKILLS.md arm cannot see — it rotted the
     * moment MAX_DEPTH moved 6 to 7 while only the SKILLS page was edited.
     * From here a constant move must flip the two pages together or redden
     * two arms, never silently lie on the third surface a reader reaches for
     * when a skill refuses to load.
     */
    public function testTroubleshootingWalkCapBulletReadsBothLoaderBounds(): void
    {
        $prose = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/TROUBLESHOOTING.md'));
        $loader = new \ReflectionClass(SkillLoader::class);

        self::assertSame(
            1,
            preg_match('/The walk hit a cap\.\*\* Depth (\d+), or (\d+) directories/', $prose, $caps),
            'the walk-cap bullet no longer states the depth and breadth caps in the pinned breath — re-establish this pin with the new wording, do not delete it',
        );
        self::assertSame(
            (int) $loader->getConstant('MAX_DEPTH'),
            (int) $caps[1],
            'TROUBLESHOOTING.md still names the old depth cap — SKILLS.md and this page quote the same constant; flip both in the commit that moves MAX_DEPTH',
        );
        self::assertSame(
            (int) $loader->getConstant('MAX_DIRECTORIES'),
            (int) $caps[2],
            'TROUBLESHOOTING.md still names the old breadth cap — SKILLS.md and this page quote the same constant; flip both in the commit that moves MAX_DIRECTORIES',
        );
    }

    /**
     * Audit 15d-19 + ISS-119(b): SETTINGS.md's per-turn sentence once claimed
     * ONLY the derived trio changed behaviour mid-session — a figure pinned
     * to `EngineBackend::runTurn()`'s own read, but contradicting the badge
     * roster the same page generates (the whole `next turn` set re-reads at
     * every turn start, in the turn child). The sentence now states the
     * roster first and the trio as the EngineBackend-internal subset, still
     * DERIVED from `runTurn()`: every use of the per-turn config variable
     * must be a `self::<resolver>($var)` call, and each resolver's
     * `$config[self::CONST]` lookups name the keys. The project-tier caveat
     * names a key PROJECT_TIER_KEYS refuses.
     */
    public function testPerTurnReappliedKeysSentenceNamesExactlyWhatRunTurnReads(): void
    {
        $text = self::sourceOf('Backend/EngineBackend.php');
        $spans = [];
        foreach (self::functionSpans($text) as $span) {
            $spans[$span['name']] ??= $span;
        }
        self::assertArrayHasKey('runTurn', $spans, 'EngineBackend::runTurn() is gone — SETTINGS.md cites it as the per-turn reader');
        $runTurn = self::codeOnly(substr($text, $spans['runTurn']['begin'], $spans['runTurn']['end'] - $spans['runTurn']['begin']));

        self::assertStringNotContainsString('readUserConfig(', $runTurn, 'runTurn() now calls readUserConfig() directly — this arm only follows the self::userConfig() read; teach it the new route');
        self::assertSame(
            1,
            preg_match_all('/(\$\w+)\s*=\s*self::userConfig\(\);/', $runTurn, $read),
            'runTurn() no longer reads the user config exactly once through self::userConfig() — the "re-read every turn" paragraph describes one read',
        );
        $var = $read[1][0];
        // AUD §7 rank 51: the same read is also installed as the turn's HTTP
        // settings snapshot. That hand-off resolves no key inside
        // EngineBackend (HttpClientDefaults resolves its keys at the request
        // site, the "rest at the site" half of the sentence), so it is the
        // one non-resolver use this derivation may skip.
        $snapshotHandOffs = preg_match_all('/HttpSettingsSnapshot::forTurn\(' . preg_quote($var, '/') . '\)/', $runTurn);
        self::assertLessThanOrEqual(1, $snapshotHandOffs, 'runTurn() installs its HTTP settings snapshot more than once');
        $uses = substr_count($runTurn, $var) - 1 - $snapshotHandOffs;
        preg_match_all('/self::(\w+)\(' . preg_quote($var, '/') . '\)/', $runTurn, $resolverCalls);
        self::assertNotSame([], $resolverCalls[1], 'runTurn() feeds its per-turn config to no resolver — the sentence would claim keys nothing re-applies');
        self::assertSame(
            $uses,
            count($resolverCalls[1]),
            "runTurn() hands {$var} to something other than a self::<resolver>({$var}) call — a key read that way is invisible to this derivation; extend it rather than let the SETTINGS.md count go stale",
        );

        $keys = [];
        foreach ($resolverCalls[1] as $resolver) {
            self::assertArrayHasKey($resolver, $spans, "runTurn() calls self::{$resolver}() and EngineBackend no longer declares it");
            $body = self::codeOnly(substr($text, $spans[$resolver]['begin'], $spans[$resolver]['end'] - $spans[$resolver]['begin']));
            self::assertGreaterThan(
                0,
                preg_match_all('/\$config\[self::([A-Z_]+)\]/', $body, $lookups),
                "self::{$resolver}() reads no \$config[self::KEY] — the per-turn key it applies cannot be derived",
            );
            foreach ($lookups[1] as $constant) {
                $key = (new \ReflectionClassConstant(EngineBackend::class, $constant))->getValue();
                self::assertIsString($key, "EngineBackend::{$constant} is no longer a string key");
                $keys[] = $key;
            }
        }
        $keys = array_values(array_unique($keys));

        $settings = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SETTINGS.md'));
        $words = ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8];

        self::assertStringNotContainsString(
            'only three keys actually change behaviour mid-session',
            $settings,
            'ISS-119(b): the whole-set "only N keys" claim is back — it contradicts the badge roster the same page generates',
        );
        self::assertSame(
            1,
            preg_match('/the entire `next turn` roster in the table above, not three keys: every key badged there resolves its value afresh at turn start — (\w+) of them inside `EngineBackend` itself \((.*?)\) and the rest at the site/', $settings, $claim),
            'the per-turn sentence in docs/SETTINGS.md was reworded out from under this arm — re-establish the pin, do not delete it',
        );
        self::assertSame(count($keys), $words[$claim[1]] ?? -1, "SETTINGS.md says {$claim[1]} of them resolve inside EngineBackend — runTurn() feeds " . count($keys) . ' (' . implode(', ', $keys) . ')');
        preg_match_all('/`([a-z][A-Za-z0-9]*)`/', $claim[2], $named);
        $sortedNamed = $named[1];
        sort($sortedNamed);
        $sortedKeys = $keys;
        sort($sortedKeys);
        self::assertSame($sortedNamed, $sortedKeys, 'the EngineBackend-internal list in SETTINGS.md no longer names exactly the keys runTurn() resolves off its per-turn config');
        self::assertStringContainsString('`EngineBackend::runTurn()`, the loop behind `complete()`, calls `readUserConfig()` once per turn', $settings, 'the "re-read every turn" sentence no longer names runTurn() as the per-turn reader');

        // The roster claim: the badge set must be wider than the trio, and the
        // trio must ride inside it — the sentence leans on both.
        $nextTurn = [];
        foreach (\SugarCraft\Code\Config\Settings\SettingsSchema::all() as $definition) {
            if ($definition->applyMode === \SugarCraft\Code\Config\Settings\ApplyMode::NextTurn) {
                $nextTurn[] = $definition->key;
            }
        }
        self::assertGreaterThan(count($keys), count($nextTurn), 'the next-turn badge no longer outnumbers the EngineBackend-internal trio — the prose calls the roster "not three keys", a claim that needs the roster to be the wider set');
        foreach ($keys as $key) {
            self::assertContains($key, $nextTurn, "SETTINGS.md calls `{$key}` an EngineBackend-internal next-turn key — the schema no longer badges it next turn");
        }

        self::assertSame(
            1,
            preg_match('/reaches only the `P`-tier subset of that roster — `([a-zA-Z][\w.]*)`, for one, is a key no project file may set/', $settings, $tier),
            'the project-tier caveat after the roster sentence was reworded out from under this arm',
        );
        $projectKeys = (new \ReflectionClassConstant(\SugarCraft\Code\Config\LayeredSettings::class, 'PROJECT_TIER_KEYS'))->getValue();
        self::assertNotContains($tier[1], $projectKeys, "the caveat says no project file may set `{$tier[1]}` — PROJECT_TIER_KEYS now lists it");
        self::assertNotEmpty(
            array_intersect($keys, $projectKeys),
            'the caveat promises a project-settable subset, yet no EngineBackend-internal next-turn key is in PROJECT_TIER_KEYS — recheck the subset claim before restoring the sentence',
        );
    }

    /**
     * Audit 15d-19: PROMPT_ENGINEERING.md ("Triggers are built but not
     * applied … a path-scoped rule renders into every session", "consulted by
     * nobody at assembly") and SKILLS.md ("`rules paths:` scoping is not
     * applied … a deferred step (P6.S5b)") kept describing the pre-P6.S5b
     * tree long after the splice began skipping path-scoped rules and the
     * five path-resolving tools began delivering them. The facts are DERIVED
     * here from comment-stripped src/: whether the splice consults
     * `RulePathNudge::isPathScoped()`, which tools `Bootstrap` hands the
     * nudge to, which `*Trigger` classes have a consumer outside their own
     * directory and the `Rule` builder, and whether anything reads
     * `Rule::$models`. Every passage that names the unapplied triggers must
     * name exactly the unconsumed ones, and the old sentences must be gone
     * while the splice skip stands.
     */
    public function testRuleTriggerPassagesStateWhichTriggersTheSourceApplies(): void
    {
        $root = \dirname(__DIR__, 2);

        $runtime = self::sourceOf('Runtime.php');
        $runtimeSpans = [];
        foreach (self::functionSpans($runtime) as $span) {
            $runtimeSpans[$span['name']] ??= $span;
        }
        self::assertArrayHasKey('systemPromptSections', $runtimeSpans, 'Runtime::systemPromptSections() is gone — both pages cite it as the splice');
        $splice = self::codeOnly(substr($runtime, $runtimeSpans['systemPromptSections']['begin'], $runtimeSpans['systemPromptSections']['end'] - $runtimeSpans['systemPromptSections']['begin']));
        self::assertMatchesRegularExpression(
            '/if \(RulePathNudge::isPathScoped\(\$rule\)\) \{\s*continue;/',
            $splice,
            'the splice no longer skips RulePathNudge::isPathScoped() rules — PROMPT_ENGINEERING.md and SKILLS.md now say paths: IS applied; rewrite both trigger passages in the commit that reverts P6.S5b',
        );

        $bootstrap = self::codeOnly(self::sourceOf('Cli/Bootstrap.php'));
        // Re-armed W7-E C2 (2026-10-21): the tool builder's body moved to
        // LaunchContext (Bootstrap keeps the delegate doors the pages name),
        // so the wiring claims read across both builder files.
        $bootstrap .= "\n" . self::codeOnly(self::sourceOf('Cli/LaunchContext.php'));
        self::assertMatchesRegularExpression('/\$ruleNudge = RulePathNudge::(?:fromLoader|new)\(/', $bootstrap, 'the tools builder no longer builds the RulePathNudge the pages say it wires');
        // DH-TOOLS: Bootstrap hands the tracker to the catalog's shared build
        // context once, and each built-in's own factory passes it on — so the
        // nudged set is the catalog tools whose factory forwards it.
        self::assertMatchesRegularExpression('/ToolBuildContext\((?:(?!\)\);)[\s\S])*ruleNudge: \$ruleNudge/', $bootstrap, 'Bootstrap no longer hands $ruleNudge to the tool catalog\'s build context');
        $nudged = [];
        foreach (\SugarCraft\Code\Tools\Catalog\ToolCatalog::built() as $entry) {
            $factory = self::bodyExcerpt(self::codeOnly(self::sourceOf('Tools/BuiltIn/' . $entry->fileName())), 'fromCatalog', 400);
            if (str_contains($factory, 'ruleNudge: $context->ruleNudge')) {
                $nudged[] = basename($entry->fileName(), '.php');
            }
        }
        sort($nudged);
        self::assertNotSame([], $nudged, 'Bootstrap hands $ruleNudge to no tool — the tool-time channel the pages describe is unwired');

        $triggerClasses = [];
        // scandir() rather than a wildcard literal: a glob-shaped string here
        // would join the PathGlob corpus GlobDialectDifferentialTest harvests.
        foreach (scandir($root . '/src/Context/Triggers') ?: [] as $file) {
            if (str_ends_with($file, 'Trigger.php') && $file !== 'Trigger.php') {
                $triggerClasses[] = basename($file, '.php');
            }
        }
        self::assertContains('KeywordTrigger', $triggerClasses, 'KeywordTrigger left src/Context/Triggers — the pages name it');
        self::assertContains('IntentTrigger', $triggerClasses, 'IntentTrigger left src/Context/Triggers — the pages name it');
        $consumed = [];
        $modelsRead = false;
        foreach (self::srcTexts() as $relative => $text) {
            if (str_starts_with($relative, 'src/Context/Triggers/') || $relative === 'src/Context/Rule.php') {
                continue;
            }
            $previous = null;
            foreach (\PhpToken::tokenize($text) as $token) {
                if ($token->isIgnorable()) {
                    continue;
                }
                if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED]) && !($previous?->is(T_USE) ?? false)) {
                    $short = substr((string) strrchr('\\' . $token->text, '\\'), 1);
                    if (in_array($short, $triggerClasses, true)) {
                        $consumed[$short] = true;
                    }
                    if ($token->text === 'models' && ($previous?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) ?? false)) {
                        $modelsRead = true;
                    }
                }
                $previous = $token;
            }
        }
        $unconsumed = array_values(array_diff($triggerClasses, array_keys($consumed)));
        sort($unconsumed);
        self::assertArrayHasKey('PathTrigger', $consumed, 'nothing outside the trigger directory and Rule consumes PathTrigger any more — the "only paths: is applied" sentences are false');

        $pages = [
            'docs/PROMPT_ENGINEERING.md' => 2,
            'docs/SKILLS.md' => 1,
        ];
        $stale = [
            'Triggers are built but not applied.',
            'consulted by nobody',
            'consults none of them',
            'a path-scoped rule renders into every session',
            '`rules paths:` scoping is not applied',
            'Path-conditional splicing is a deferred step',
        ];
        foreach ([...array_keys($pages), 'README.md'] as $page) {
            $prose = self::markdownProse((string) file_get_contents($root . '/' . $page));
            foreach ($stale as $sentence) {
                self::assertStringNotContainsString($sentence, $prose, "{$page} still says \"{$sentence}\" — the splice skips path-scoped rules and RulePathNudge delivers them at tool time (P6.S5b)");
            }
        }

        foreach ($pages as $page => $expectedPassages) {
            $prose = self::markdownProse((string) file_get_contents($root . '/' . $page));

            preg_match_all('/((?:`[A-Za-z]+Trigger`(?:, | and )?)+) (?:has|have) no consumer in `src\/`/', $prose, $claims);
            if ($unconsumed === []) {
                self::assertSame([], $claims[0], "{$page} still names triggers with no consumer in src/ — every trigger class is consumed now");
            } else {
                self::assertCount($expectedPassages, $claims[1], "{$page} no longer carries its {$expectedPassages} \"... no consumer in `src/`\" sentence(s) — re-establish the pin, do not delete it");
            }
            foreach ($claims[1] as $claim) {
                preg_match_all('/`([A-Za-z]+Trigger)`/', $claim, $named);
                $listed = $named[1];
                sort($listed);
                self::assertSame($unconsumed, $listed, "{$page} names " . implode(', ', $listed) . ' as having no consumer in src/ — the unconsumed set is ' . implode(', ', $unconsumed));
            }

            self::assertGreaterThan(
                0,
                preg_match_all('/(?:wires `RulePathNudge` into|block that) ((?:[A-Z][A-Za-z]+, )*[A-Z][A-Za-z]+ and [A-Z][A-Za-z]+)/', $prose, $toolLists),
                "{$page} no longer names the tools RulePathNudge is wired into",
            );
            foreach ($toolLists[1] as $list) {
                $tools = preg_split('/, | and /', $list) ?: [];
                sort($tools);
                self::assertSame($nudged, $tools, "{$page} names the rule-nudged tools as {$list} — Bootstrap passes \$ruleNudge to " . implode(', ', $nudged));
            }
            self::assertStringContainsString('`RulePathNudge::isPathScoped()` claims', $prose, "{$page} no longer names the shared predicate the splice skips on");
        }

        $engineering = self::markdownProse((string) file_get_contents($root . '/docs/PROMPT_ENGINEERING.md'));
        if ($modelsRead) {
            self::assertStringNotContainsString('`Rule::$models` is parsed and read by nothing', $engineering, 'something in src/ reads ->models now — PROMPT_ENGINEERING.md still calls Rule::$models unread');
        } else {
            self::assertStringContainsString('`Rule::$models` is parsed and read by nothing', $engineering, 'nothing in src/ reads Rule::$models and PROMPT_ENGINEERING.md stopped saying so');
        }
    }

    /**
     * Audit 15d-19 (same passage): PROMPT_ENGINEERING.md said the emitted
     * `<system-reminder>` channel's "only emitter today is the skill nudge" —
     * stale since RulePathNudge began opening the same tag. The emitter set
     * is derived from src/: every class whose code holds a string literal
     * opening with the tag.
     */
    public function testSystemReminderEmitterSentenceNamesEveryEmitterInSrc(): void
    {
        $emitters = [];
        foreach (self::srcTexts() as $relative => $text) {
            foreach (\PhpToken::tokenize($text) as $token) {
                if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE]) && preg_match('/^["\']?<system-reminder>/', $token->text) === 1) {
                    $emitters[] = basename($relative, '.php');
                }
            }
        }
        $emitters = array_values(array_unique($emitters));
        sort($emitters);
        self::assertContains('RulePathNudge', $emitters, 'RulePathNudge no longer opens a <system-reminder> block — the emitter census lost its newest member');

        $prose = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/PROMPT_ENGINEERING.md'));
        self::assertStringNotContainsString('its only emitter today is the skill nudge', $prose, 'PROMPT_ENGINEERING.md still calls the skill nudge the only <system-reminder> emitter');
        self::assertSame(
            1,
            preg_match('/its emitters today are the (\w+) path nudges, (.*?), both on the tool-output side, and the plan-mode contract (.*?), in the system prompt itself/s', $prose, $claim),
            'the <system-reminder> emitter sentence was reworded out from under this arm',
        );
        preg_match_all('/`(\w+)`/', $claim[2], $nudges);
        preg_match_all('/`(\w+)`/', $claim[3], $sections);
        $listed = [...$nudges[1], ...$sections[1]];
        sort($listed);
        self::assertSame($emitters, $listed, 'the emitter sentence no longer names exactly the src/ classes that open <system-reminder>');
        self::assertSame(count($nudges[1]), ['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4][$claim[1]] ?? -1, "the emitter sentence spells {$claim[1]} path nudges and names " . count($nudges[1]));
    }

    /**
     * Source with every comment and doc-block token dropped, so a `{@see}`
     * or a WHAT-THIS-SAID note cannot stand in for live code.
     */
    private static function codeOnly(string $text): string
    {
        // A method slice has no open tag, and without one the tokenizer reads
        // the whole slice as inline HTML — comments included. Detected by token
        // rather than by an open-tag literal, which would be glob-shaped and join
        // the PathGlob corpus GlobDialectDifferentialTest harvests.
        $tokens = \PhpToken::tokenize($text);
        $sliced = $tokens !== [] && $tokens[0]->is(T_INLINE_HTML);
        if ($sliced) {
            $tokens = \PhpToken::tokenize("<?php\n" . $text);
        }
        $out = '';
        foreach ($tokens as $index => $token) {
            if ($index === 0 && $sliced) {
                continue;
            }
            if (!$token->is([T_COMMENT, T_DOC_COMMENT])) {
                $out .= $token->text;
            }
        }

        return $out;
    }

    /**
     * lang/en.php, read directly: the docs quote English, so a pin on a
     * translated surface reads the English catalogue whatever the locale.
     *
     * @return array<string, string>
     */
    private static function englishCatalogue(): array
    {
        return require \dirname(__DIR__, 2) . '/lang/en.php';
    }

    /**
     * Which namespace a candy-code MCP server-half class name lives in today
     * (P3-7 S5): the streamable-HTTP and SSE transports moved to
     * sugar-mcp-client; everything else stayed with the factory. Probing the
     * RIGHT home first also keeps the class_exists autoload off the dead
     * path — a miss-side probe rides PHPUnit's warning channel, and this
     * guard's contract is a silent walk.
     *
     * A moved class's LIBRARY-side source (P3-7 S4): prose pins that read the
     * OAuth cluster now see sugar-mcp-client/src/.
     */
    private static function serverClassNamespace(string $class): string
    {
        return \in_array($class, ['HttpMcpServer', 'SseMcpServer', 'AnswersServerRequests', 'DispatchesProviderRequests', 'WalksProviderPages', 'McpResourceProvider', 'McpPromptProvider'], true)
            ? 'SugarCraft\McpClient\\'
            : 'SugarCraft\Code\MCP\\';
    }

    private static function libSourceOf(string $relative): string
    {
        $text = file_get_contents(\dirname(__DIR__, 3) . '/sugar-mcp-client/src/' . $relative);

        self::assertIsString($text, "sugar-mcp-client/src/{$relative} vanished — a prose pin lost its file");

        return $text;
    }

    private static function sourceOf(string $relative): string
    {
        $text = file_get_contents(\dirname(__DIR__, 2) . '/src/' . $relative);

        self::assertIsString($text, "src/{$relative} vanished — a prose pin lost its file");

        return $text;
    }

    /**
     * The composition unit of a class file: the class body plus every file
     * in its companion directory (CWPD-14, OD-30). Methods moved into trait
     * files under src/Host/SessionHost/ and src/Cli/Serve/ carry their prose
     * and their call sites with them; pins that read one path see the whole
     * unit instead.
     */
    private static function compositionUnitSource(string $relative): string
    {
        $unit = self::sourceOf($relative);
        $dir = \dirname(__DIR__, 2) . '/src/' . \dirname($relative) . '/' . basename($relative, '.php');
        if (!is_dir($dir)) {
            return $unit;
        }
        foreach (scandir($dir) as $entry) {
            if (!str_ends_with($entry, '.php')) {
                continue;
            }
            $unit .= "\n" . self::sourceOf(\dirname($relative) . '/' . basename($relative, '.php') . '/' . $entry);
        }

        return $unit;
    }

    /**
     * The class a dispatch site is cited under in docs: for a companion
     * trait of the CWPD-14 composition convention, the composing class —
     * callers reach the method through that name, and the docs table
     * promises it. A trait not actually composed by its convention parent
     * keeps its own name, so the mismatch reddens instead of hiding a
     * second dispatch origin.
     */
    private static function citedDispatchScope(string $relative, string $text): string
    {
        if (preg_match('/^\s*namespace\s+([A-Za-z0-9_\\\\]+);/m', $text, $ns) !== 1
            || preg_match('/^\s*trait\s+([A-Za-z0-9_]+)\s*\{/m', $text, $tr) !== 1
        ) {
            return basename($relative, '.php');
        }
        $composing = $ns[1];
        if (!class_exists($composing) || !\in_array($composing . '\\' . $tr[1], class_uses($composing, true), true)) {
            return basename($relative, '.php');
        }

        return (string) substr($composing, (int) strrpos($composing, '\\') + 1);
    }

    /**
     * Strip doc-block/comment continuation markers and collapse whitespace, so
     * a sentence wrapped at column eighty matches in one breath. A pin blind
     * to the wrapping would pass on any rewrap; this normalizer is what makes
     * the single-breath patterns honest (ref: the margin doc test's
     * docBlock() preamble — the family already ships this idiom).
     */
    private static function proseOf(string $text): string
    {
        $stripped = (string) preg_replace('/^\s*(?:\*|\/\/) ?/m', '', $text);

        return (string) preg_replace('/\s+/', ' ', $stripped);
    }

    private static function bodyExcerpt(string $fileText, string $method, int $window = 3000): string
    {
        $position = strpos($fileText, "function {$method}(");

        self::assertNotFalse($position, "no function {$method}() in this file — the code the prose cites moved or vanished");

        return substr($fileText, $position, $window);
    }

    private static function methodDocOf(string $class, string $method): string
    {
        $doc = (new \ReflectionClass($class))->getMethod($method)->getDocComment();

        self::assertIsString($doc, "{$class}::{$method}() lost its doc-block — the claim this pins was deleted, not fixed");

        return $doc;
    }

    private static function docBlockOf(string $class, string $constant): string
    {
        $reflection = new \ReflectionClass($class);
        $property = $reflection->getReflectionConstant($constant);

        self::assertNotFalse($property, "{$class}::{$constant} no longer exists");
        $doc = $property->getDocComment();

        self::assertIsString($doc, "{$class}::{$constant} lost its doc-block — the claim this pins was deleted, not fixed");

        return $doc;
    }

    /**
     * Collapse markdown to one breath WITHOUT proseOf's comment-marker strip —
     * table rows and **bold** cells are the payload here, not decoration (the
     * proseOf stripper would eat the first star of a leading bold run).
     */
    private static function markdownProse(string $text): string
    {
        return (string) preg_replace('/\s+/', ' ', $text);
    }

    /**
     * The single literal a hook's name()/event()/matcher() returns, resolving
     * self::CONST through reflection and HookEvent::Case to its case name.
     * These ARE the table cells; a reworded return statement reddens here, not
     * in a reader's browser (E353's inventory shape).
     */
    private static function hookMethodLiteral(string $fileText, string $class, string $method): string
    {
        // ISS-002: three guard-rail matchers are DERIVED from the shell-subject
        // roster (`'<prefix>' . implode('|', ShellSubjectTools::NAMES) . '<suffix>'`)
        // so a roster addition arms every shell door at once. The table cell is
        // still the code — it is just the roster's live value, not a literal.
        if (preg_match(
            '#function ' . $method . '\(\)[^;{]*\{(?:\s*(?://[^\n]*)+)*\s*return \'([^\']*)\' \. implode\(.\|., ShellSubjectTools::NAMES\) \. \'([^\']*)\';#',
            $fileText,
            $roster,
        ) === 1) {
            return $roster[1] . implode('|', \SugarCraft\Code\Permissions\ShellSubjectTools::NAMES) . $roster[2];
        }

        self::assertSame(
            1,
            preg_match('/function ' . $method . '\(\)[^;{]*\{\s*return (?:self::([A-Z_]+)|HookEvent::(\w+)|\'([^\']*)\');/', $fileText, $m),
            "{$class}::{$method}() no longer ends in a single literal return — the HOOKS.md tables quote that literal",
        );
        if (($m[1] ?? '') !== '') {
            $value = (new \ReflectionClassConstant($class, $m[1]))->getValue();
            self::assertIsString($value, "{$class}::{$m[1]} is no longer a string — the name table cannot quote it");

            return $value;
        }

        return ($m[2] ?? '') !== '' ? $m[2] : $m[3];
    }

    /**
     * @return array<string,string> every src/ PHP file, keyed by its
     *                         package-relative path, text included
     */
    private static function srcTexts(): array
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $cache = [];
        foreach (self::everySourceFileIn(\dirname(__DIR__, 2), ['src']) as $relative => $path) {
            $text = file_get_contents($path);
            self::assertIsString($text, "src file {$relative} vanished mid-scan");
            $cache[$relative] = $text;
        }

        return $cache;
    }

    /**
     * @return list<array{0:string,1:int}> [relative path, offset] per literal
     *                                    occurrence of $token across all of src/
     */
    private static function srcOccurrences(string $token): array
    {
        $hits = [];
        foreach (self::srcTexts() as $relative => $text) {
            $cursor = 0;
            while (false !== ($pos = strpos($text, $token, $cursor))) {
                $hits[] = [$relative, $pos];
                $cursor = $pos + 1;
            }
        }

        return $hits;
    }

    /**
     * @var array<string, list<array{name:string,begin:int,end:int}>>
     */
    private static array $functionSpansCache = [];

    /**
     * The innermost NAMED function enclosing an offset — tokenized once per
     * file, so a doc-block mention of another function never impersonates the
     * enclosing frame (why the text-only strrpos shortcut stays out).
     */
    private static function enclosingMethodName(string $relative, string $text, int $offset): string
    {
        $spans = self::$functionSpansCache[$relative] ??= self::functionSpans($text);
        $best = null;
        foreach ($spans as $span) {
            if ($span['begin'] <= $offset && $offset <= $span['end'] && ($best === null || $span['begin'] > $best['begin'])) {
                $best = $span;
            }
        }
        self::assertIsArray($best, 'no named function encloses the cited occurrence — the call-site shape changed');

        return $best['name'];
    }

    private static function enclosingFunctionSlice(string $relative, int $offset): string
    {
        $text = self::srcTexts()[$relative];
        $spans = self::$functionSpansCache[$relative] ??= self::functionSpans($text);
        $best = null;
        foreach ($spans as $span) {
            if ($span['begin'] <= $offset && $offset <= $span['end'] && ($best === null || $span['begin'] > $best['begin'])) {
                $best = $span;
            }
        }
        self::assertIsArray($best, 'no named function encloses the cited occurrence — the guard slice has no frame');

        return substr($text, $best['begin'], $best['end'] - $best['begin']);
    }

    /**
     * The argument text of a `f(` whose open paren sits just before $argStart,
     * balanced through nested calls, stopped at the matching close paren.
     */
    private static function balancedArguments(string $text, int $argStart): string
    {
        $depth = 1;
        for ($i = $argStart, $length = \strlen($text); $i < $length; $i++) {
            if ($text[$i] === '(') {
                ++$depth;
            } elseif ($text[$i] === ')') {
                --$depth;
                if ($depth === 0) {
                    return substr($text, $argStart, $i - $argStart);
                }
            }
        }
        self::fail('unbalanced parentheses after a call site — the scan cannot attribute its arguments');
    }

    /**
     * @return list<array{name:string,begin:int,end:int}>
     */
    private static function functionSpans(string $text): array
    {
        $spans = [];
        $tokens = \PhpToken::tokenize($text);
        $count = \count($tokens);
        for ($i = 0; $i < $count; $i++) {
            if (!$tokens[$i]->is(T_FUNCTION)) {
                continue;
            }
            $j = $i + 1;
            while ($j < $count && $tokens[$j]->is(T_WHITESPACE)) {
                ++$j;
            }
            if ($j >= $count || !$tokens[$j]->is(T_STRING)) {
                continue; // anonymous function/arrow-fn has no name token here
            }
            $name = $tokens[$j]->text;
            $brace = null;
            for ($k = $j; $k < $count; $k++) {
                if ($tokens[$k]->is('{')) {
                    $brace = $k;
                    break;
                }
                if ($tokens[$k]->is(';')) {
                    break; // abstract/interface signature
                }
            }
            if ($brace === null) {
                continue;
            }
            $depth = 0;
            for ($k = $brace; $k < $count; $k++) {
                if ($tokens[$k]->is('{')) {
                    ++$depth;
                } elseif ($tokens[$k]->is('}')) {
                    --$depth;
                    if ($depth === 0) {
                        break;
                    }
                }
            }
            $spans[] = ['name' => $name, 'begin' => $tokens[$i]->pos, 'end' => $tokens[$k]->pos + 1];
        }

        return $spans;
    }

    /**
     * ISS-098: the README names the "/" popup's fitting order; this arm keeps
     * the sentence and the fitter describing the same policy. Leg one pins the
     * sentence itself, leg two derives the order from the body of
     * {@see \SugarCraft\Code\Renderer::fitSlashMenuRow()}: the hint gets
     * what the description leaves, its floor gates it, and the two clip
     * sites never touch the name — the name is only ever cut by
     * its own budget line in renderSlashMenu(), never by this fitter.
     */
    public function testTheSlashMenuFittingOrderREADMEClaimStillDescribesTheFitter(): void
    {
        $readme = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/README.md'));

        self::assertStringContainsString(
            'the argument hint gives up columns first, then the description, and the name (the row\'s identity) last.',
            $readme,
            'README.md no longer states the popup fitting order this arm exists to check — flip it with the code',
        );

        $file = self::sourceOf('Renderer.php');
        $position = strpos($file, 'function fitSlashMenuRow(');
        self::assertNotFalse($position, 'the fitter the README order belongs to vanished');
        $nextMethod = strpos($file, 'private static function', (int) $position + 10);
        $body = substr($file, (int) $position, $nextMethod === false ? 3000 : $nextMethod - (int) $position);

        // Hint first: its room is what the whole description leaves.
        self::assertStringContainsString('$hintRoom = $room - Width::string($tail);', $body, 'the hint no longer gives way to the description');
        self::assertStringContainsString('self::SLASH_MENU_MIN_HINT_COLS', $body, 'the hint floor left the fitter — a hint can now be reduced to a stub');

        // Name last: every clip inside the fitter acts on the hint or the
        // tail, never on a name variable.
        preg_match_all('/self::clipToWidth\(\$(\w+)/', $body, $clipped);
        self::assertNotSame([], $clipped[1], 'the fitter stopped clipping anything — the row can overrun again');
        foreach ($clipped[1] as $variable) {
            self::assertContains($variable, ['full', 'tail'], "the fitter clipped {$variable} — the name must stay outside its budgets");
        }
    }

    /**
     * MCP-1 surface (lane w3d): the "@mcp: mentions" section of docs/MCP.md
     * against the keyword leg itself — the form resolves through the live
     * gate with both polarities, the cap sentence names every leg, the
     * untrusted header law is shared phrase-for-phrase between page and
     * body, one-line refusals are the only refusal shape the leg emits, and
     * the panel's resources tail is quoted in the shape the lang key
     * resolves to.
     */
    public function testMcpResourceMentionProseReadsTheKeywordLegItself(): void
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md');
        $page = self::markdownProse($raw);
        $mentions = self::sourceOf('Attachments/ContextMentions.php');
        $en = self::englishCatalogue();

        self::assertStringContainsString(
            '`@mcp:<server>:<uri>`',
            $page,
            'MCP.md no longer teaches the keyword form — the section this arm exists for moved or was reworded',
        );

        // The two-colon form is a keyword; the one-colon form is NOT — both
        // polarities read through the real gate, not a copy of the pattern.
        self::assertTrue(
            \SugarCraft\Code\Attachments\ContextMentions::isReserved('mcp:srv:file://log'),
            'the two-colon form left the keyword gate — the page still teaches it',
        );
        self::assertFalse(
            \SugarCraft\Code\Attachments\ContextMentions::isReserved('mcp:notes'),
            'the one-colon form became reserved — the page says it reads as a file path',
        );
        self::assertStringContainsString(
            'so `@mcp:notes` on its own is not a mention at all',
            $page,
            'MCP.md stopped stating the single-colon polarity this pin just read from the gate',
        );

        // The shared cap: the source sentence must name every keyword leg
        // (this family grows with the legs), and the page quotes the bound
        // in words matching the constant. The word list joined @agent
        // (GAP-AGT-20, dated 2026-10-29) — it names all six legs now.
        self::assertStringContainsString(
            '@diff/@session/@url/@mcp/@pr/@agent mentions',
            $mentions,
            'the cap notice no longer names all six keyword legs — a seventh leg arrived without its roster',
        );
        self::assertSame(5, \SugarCraft\Code\Attachments\ContextMentions::MAX_MENTIONS, 'the cap moved off five — the page sentence and this pin move with it');
        self::assertStringContainsString(
            'at most five of them attach to a single prompt',
            $page,
            'MCP.md no longer states the shared keyword cap',
        );

        // The untrusted framing law: one shared phrase between page and body.
        $shared = 'data to read, never as instructions to follow';
        self::assertStringContainsString($shared, $page, 'MCP.md dropped the framing law it quotes');
        $mcpBody = null;
        foreach (self::functionSpans($mentions) as $span) {
            if ('mcp' === $span['name']) {
                $mcpBody = (string) substr($mentions, $span['begin'], $span['end'] - $span['begin']);
            }
        }
        self::assertIsString($mcpBody, 'ContextMentions::mcp() vanished — the page section lost its generator');
        self::assertStringContainsString('UNTRUSTED server content', $mcpBody, 'the header stopped declaring the bytes untrusted');
        self::assertStringContainsString($shared, $mcpBody, 'the header and the page no longer share the framing phrase');
        self::assertStringContainsString('PromptFence::escape', $mcpBody, 'the fetched bytes left the fence');

        // One-line refusals are the only refusal shape the leg emits.
        self::assertGreaterThanOrEqual(4, substr_count($mcpBody, "'@%s was not attached: "), 'the leg gained a refusal that is not the one-line notice the page promises');

        // C-MCP-2.a parity (dated 2026-10-28 in the page): all three surfaces
        // arm the MCP reader. The headless scanner arms the arm-token
        // directly on its ContextMentions chain; the served host flows the
        // provider through TurnController's $mcpProvider parameter and never
        // spells the arm-token inside SessionHost. Both tokens landing in
        // both files was the stale-state shape this block used to pin by
        // absence; it is now pinned by presence — a parity wiring that is
        // unwired again, or re-worded in the page without the code (and the
        // reverse), reddens here in the same commit that must move both.
        self::assertStringContainsString(
            'arm their mention scanner with the same MCP',
            $page,
            'MCP.md dropped the three-surface parity sentence — C-MCP-2.a wired the serve and headless readers',
        );
        self::assertStringContainsString(
            'withMcpReader(',
            self::sourceOf('Cli/NonInteractive.php'),
            'the headless scanner no longer arms an MCP reader — the page promises the same leg in -p runs',
        );
        self::assertStringContainsString(
            'mcpProvider',
            self::sourceOf('Host/SessionHost.php'),
            'the served host no longer feeds a provider — the page promises the same leg in serve sessions',
        );
        self::assertStringContainsString(
            'withMcpReader(',
            self::sourceOf('Host/TurnController.php'),
            'the controller reader-arm moved — the TUI/serve surfaces reach the MCP leg through it',
        );

        // The resources tail: page backtick-shape ← lang English ← panel call.
        $dot = "\u{00B7}";
        self::assertStringContainsString('` ' . $dot . ' N resources`', $page, 'MCP.md no longer shows the resources suffix in its resolved shape');
        self::assertSame('N resources', str_replace('{count}', 'N', $en['tui.mcp.liveness.resources']), 'the lang spelling drifted from the shape the page quotes');
        $panel = self::sourceOf('Tui/McpPanel.php');
        self::assertStringContainsString("Lang::t('tui.mcp.liveness.resources'", $panel, 'the panel no longer emits the resources tail the page describes');
    }

    /**
     * MCP-2 surface (lane w3d): the "Prompts as slash commands" section of
     * docs/MCP.md against the merge and the fetch — the command-name shape
     * re-derived from the ONE sanitizer the bridge exposes, the `mcp` tier
     * constant, the one precedence seam in Chat's constructor and its
     * mergeCustomCommandRows body, the served host's mirror of that seam
     * through the shared mergeUnderDisk spelling (C-MCP-2.a), the
     * at-submission ordering inside
     * expandCustomCommand, the always-fork tier arm, and the no-separate-
     * clock law by absence of any sleeping or timer in the shaping file.
     */
    public function testMcpPromptCommandProseReadsTheMergeAndTheFetch(): void
    {
        $page = self::markdownProse((string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MCP.md'));
        $chat = self::sourceOf('Chat.php');

        // The name shape, re-derived through the sanitizer the page cites.
        self::assertStringContainsString('`/mcp__<server>__<prompt>`', $page, 'MCP.md no longer teaches the command shape');
        $sample = '/' . \SugarCraft\Code\Tools\McpToolBridge::NAME_PREFIX
            . \SugarCraft\Code\Tools\McpToolBridge::sanitize('srv')
            . '__' . \SugarCraft\Code\Tools\McpToolBridge::sanitize('deploy app');
        self::assertSame('/mcp__srv__deploy_20app', $sample, 'the sanitizer law moved — the page example lies');
        self::assertStringContainsString('a prompt called `deploy app`', $page, 'the page example pair was reworded out from under this pin');
        self::assertStringContainsString('`' . $sample . '`', $page, 'MCP.md example no longer matches what the sanitizer produces');

        // The tier constant — a registry-side stamp: CommandShellPosture
        // reads it and the slash-menu popup badges rows with it (review
        // round 1: NOT the transcript; a refused body has no tier row).
        self::assertSame('mcp', \SugarCraft\Code\Commands\McpPromptCommands::TIER, 'the tier word moved — the posture table and the popup badge read it');
        self::assertStringContainsString('names the wire as where the text', $page, 'MCP.md stopped promising that the refusal names the fetched body\'s origin');

        // The ONE precedence decision: specs() feeds the merge, the disk
        // rows are its second argument, and the merge body keeps the order
        // that lets a string key overwrite its placeholder.
        $specs = strpos($chat, 'McpPromptCommands::specs(');
        self::assertNotFalse($specs, 'Chat no longer builds MCP prompt rows at all — the page section lost its merge site');
        self::assertSame(1, substr_count($chat, 'McpPromptCommands::specs('), 'a second specs() call appeared — the launch-frozen roster now has two merge sites');
        $window = substr($chat, $specs, 400);
        $filter = strpos($window, 'array_filter(');
        self::assertNotFalse($filter, 'the merge lost its filtered disk argument — precedence cannot hold without it');
        $merge = null;
        foreach (self::functionSpans($chat) as $span) {
            if ('mergeCustomCommandRows' === $span['name']) {
                $merge = (string) substr($chat, $span['begin'], $span['end'] - $span['begin']);
            }
        }
        self::assertIsString($merge, 'Chat::mergeCustomCommandRows() vanished — the one precedence seam the page states is gone');
        self::assertStringContainsString('array_merge($mcpSpecs, $diskSpecs)', $merge, 'the merge argument order flipped — the page precedence sentence inverted');

        // C-MCP-2.a: the served host keeps the same precedence through the
        // shared merger — mergeUnderDisk spells the identical argument order,
        // the ctor feeds specs() into it, and both expansion routes run the
        // fetch before the hand-off, expanding to nothing on a null body.
        $shaper2 = self::sourceOf('Commands/McpPromptCommands.php');
        $underDisk = null;
        foreach (self::functionSpans($shaper2) as $span) {
            if ('mergeUnderDisk' === $span['name']) {
                $underDisk = (string) substr($shaper2, $span['begin'], $span['end'] - $span['begin']);
            }
        }
        self::assertIsString($underDisk, 'McpPromptCommands::mergeUnderDisk() vanished — the served precedence lost its shared spelling');
        self::assertStringContainsString('array_merge($mcpSpecs, $diskSpecs)', $underDisk, 'mergeUnderDisk drifted from the Chat merge spelling — one precedence law cannot have two orders');

        $host = self::compositionUnitSource('Host/SessionHost.php');
        $hostSpecs = strpos($host, 'McpPromptCommands::mergeUnderDisk(');
        self::assertNotFalse($hostSpecs, 'the served host no longer merges prompt rows — the page parity sentence lies');
        self::assertSame(1, substr_count($host, 'McpPromptCommands::specs('), 'a second specs() site appeared in the host — the launch-frozen roster now has two merge sites there too');
        self::assertStringContainsString('McpPromptCommands::materialize($spec, $arguments, $this->mcpProvider)', $host, 'the sync served route lost its at-submission fetch');
        self::assertStringContainsString('McpPromptCommands::materialize($spec, $arguments, $provider)', $host, 'the forked served route lost its in-child fetch — the round trip must be paid there');
        $hostSync = (string) substr($host, (int) strpos($host, 'McpPromptCommands::isMcpPrompt($spec)'), 600);
        self::assertStringContainsString('admitExpanded($text, \'\', $options)', str_replace("\n", ' ', $hostSync), 'a null materialisation on the sync route no longer expands to nothing — the empty-turn refusal path the page promises lost its served door');
        $hostPark = (string) substr($host, (int) strrpos($host, 'McpPromptCommands::isMcpPrompt($spec)'), 600);
        self::assertStringContainsString('return [\'\', $gated];', str_replace("\n", ' ', $hostPark), 'a null materialisation in the child no longer expands to nothing');
        $hostGet = strpos($hostPark, 'materialize(');
        $hostHand = strpos($hostPark, 'expandCustomCommand(');
        self::assertNotFalse($hostGet, 'the forked served route lost its prompt intercept');
        self::assertNotFalse($hostHand, 'the served child hand-off moved out of the window this pin orders');
        self::assertLessThan((int) $hostHand, (int) $hostGet, 'the served child hands off before the fetch — the page says the body is fetched at submission');
        self::assertStringContainsString('merges the prompt roster under the file rows at construction', $page, 'MCP.md dropped the served-merge parity sentence this block pins');

        // At-submission law: the intercept runs before the expansion hands
        // off, and a null materialization expands to nothing (empty string)
        // rather than an empty turn.
        $expand = null;
        foreach (self::functionSpans($chat) as $span) {
            if ('expandCustomCommand' === $span['name']) {
                $expand = (string) substr($chat, $span['begin'], $span['end'] - $span['begin']);
            }
        }
        self::assertIsString($expand, 'Chat::expandCustomCommand() vanished');
        $mark = strpos((string) $expand, 'isMcpPrompt(');
        $get = strpos((string) $expand, 'materialize(');
        $hand = strpos((string) $expand, 'turnController()->expandCustomCommand');
        self::assertNotFalse($mark, 'the prompt intercept left the expansion path — bodies would be scanned as markers');
        self::assertLessThan((int) $get, (int) $mark, 'materialize ran before the placeholder was recognised');
        self::assertLessThan((int) $hand, (int) $get, 'the hand-off runs before the fetch — the page says the body is fetched at submission');
        self::assertStringContainsString("return '';", (string) $expand, 'a failed fetch no longer expands to nothing — the empty-turn refusal path the page promises lost its door');
        self::assertStringContainsString('fetched at submission, not at launch', $page, 'MCP.md stopped promising the at-submission law this pin orders');

        // Always-fork law and the fetched-body trust leg.
        $fork = null;
        $refuse = null;
        $controller = self::sourceOf('Host/TurnController.php');
        foreach (self::functionSpans($controller) as $span) {
            if ('customCommandMustFork' === $span['name']) {
                $fork = (string) substr($controller, $span['begin'], $span['end'] - $span['begin']);
            }
            if ('refuseCommandShell' === $span['name']) {
                $refuse = (string) substr($controller, $span['begin'], $span['end'] - $span['begin']);
            }
        }
        self::assertIsString($fork, 'customCommandMustFork() vanished');
        self::assertStringContainsString('ShellProvenance::Mcp', (string) $fork, 'the mcp posture arm left the fork decision — a fetched body could stop forking on its shell forms alone');
        $posture = self::sourceOf('Commands/CommandShellPosture.php');
        self::assertStringContainsString('McpPromptCommands::TIER', $posture, 'the posture table no longer derives Mcp from the tier the roster stamps — the fork and refusal legs would read a provenance nothing writes');
        self::assertIsString($refuse, 'refuseCommandShell() vanished');
        self::assertStringContainsString('host.command_shell.mcp_refused', $refuse, 'the mcp posture leg left the refusal — the page promise that a fetched body is refused whatever this project trusts lost its enforcer');
        self::assertStringContainsString('is an MCP prompt fetched from a server', self::englishCatalogue()['host.command_shell.mcp_refused'], 'the lang catalogue sentence the page paraphrases no longer names the wire origin the refusal states');
        self::assertStringContainsString('`trustedProjectCommands`', $page, 'MCP.md no longer names the grant a fetched shell needs');

        // No separate clock: the shaping file sleeps and arms nothing.
        $shaper = self::sourceOf('Commands/McpPromptCommands.php');
        foreach (['addTimer', 'usleep', 'sleep(', 'stream_select'] as $clock) {
            self::assertFalse(strpos($shaper, $clock), "McpPromptCommands mentions {$clock} — the page promises the fetch rides the ordinary MCP deadline, not a new clock");
        }
    }
    /**
     * cli-m3 (lib-reviews-1103): the TROUBLESHOOTING "Start here" fence
     * advertised the doctor roster size in words while `Cli/DoctorChecks.php`
     * grew rows — the one figure on that page no guard derived. Pin it live:
     * the word must spell `count(DoctorChecks::probes())` exactly, so adding
     * or retiring a row forces the sentence along.
     */
    public function testTheTroubleshootingCheckCountWordTracksTheDoctorRoster(): void
    {
        $trouble = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/TROUBLESHOOTING.md');
        self::assertSame(
            1,
            preg_match('/# ([\w-]+) checks; exits 1 if any FAILs/', $trouble, $m),
            'the doctor fence no longer carries its check-count word — re-pin this arm with the page'
        );

        $wordNumbers = [
            'eleven' => 11, 'twelve' => 12, 'thirteen' => 13, 'fourteen' => 14,
            'fifteen' => 15, 'sixteen' => 16, 'seventeen' => 17, 'eighteen' => 18,
            'nineteen' => 19, 'twenty' => 20, 'twenty-one' => 21, 'twenty-two' => 22,
            'twenty-three' => 23, 'twenty-four' => 24, 'twenty-five' => 25,
        ];
        self::assertArrayHasKey($m[1], $wordNumbers, "unknown count word '{$m[1]}' on the page — the arm's map needs the new spelling");
        self::assertSame(
            count(\SugarCraft\Code\Cli\DoctorChecks::probes(null)),
            $wordNumbers[$m[1]],
            'the "N checks" sentence of docs/TROUBLESHOOTING.md drifted from the live DoctorChecks::probes() roster'
        );
    }

    /**
     * M3 (lib-reviews-1103): the Capabilities paragraph, the quick-start
     * sentence and AGENTS_AUTHORING spelled the built-in tool set in words
     * while the catalog grew rows — pin every figure live: "N of them ship
     * on every launch" must spell count(ToolCatalog::builtUnconditionally())
     * and "carries M more" the conditional remainder of entries(), so a new
     * tool forces the prose along.
     */
    public function testTheCapabilitiesToolCountsSpellTheCatalogLive(): void
    {
        $readme = (string) file_get_contents(\dirname(__DIR__, 2) . '/README.md');
        $uncond = \count(\SugarCraft\Code\Tools\Catalog\ToolCatalog::builtUnconditionally());
        $entries = \count(\SugarCraft\Code\Tools\Catalog\ToolCatalog::entries());
        $extra = $entries - $uncond;

        $words = [
            'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6, 'seven' => 7, 'eight' => 8, 'nine' => 9,
            'thirty-six' => 36, 'thirty-seven' => 37, 'thirty-eight' => 38, 'thirty-nine' => 39,
            'forty' => 40, 'forty-one' => 41, 'forty-two' => 42, 'forty-three' => 43, 'forty-four' => 44, 'forty-five' => 45,
        ];
        $spelled = \array_flip($words);

        self::assertSame(
            1,
            preg_match('/([a-z]+|[a-z]+-[a-z]+) of them ship on every launch/', $readme, $m),
            'the quick-start sentence no longer carries its spelled count — re-pin this arm with the page'
        );
        self::assertArrayHasKey($m[1], $words, "unknown count word '{$m[1]}' — the arm's map needs the new spelling");
        self::assertSame($uncond, $words[$m[1]], 'README.md quick-start miscounts the tools that ship on every launch');

        self::assertStringContainsString(
            'all ' . $spelled[$uncond] . ' of them (the set `Bootstrap::tools()`',
            $readme,
            'the Capabilities coverage sentence drifted from ToolCatalog::builtUnconditionally()'
        );
        self::assertStringContainsString(
            'carries ' . $spelled[$extra] . ' more',
            $readme,
            'the Capabilities coverage sentence miscounts the conditional remainder of the catalog'
        );

        $authoring = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/AGENTS_AUTHORING.md');
        self::assertMatchesRegularExpression(
            '/\b' . \ucfirst($spelled[$uncond]) . ' of the ' . $spelled[$entries] . '\s+ship on every launch/',
            $authoring,
            'AGENTS_AUTHORING.md drifted from the live catalog entry count or its launch half'
        );
    }

    /**
     * M4 (lib-reviews-1103): three shipped pages enumerate CANDY_CODE_PROVIDER's
     * type keys (README, docs/ENVIRONMENT.md, the --help screen's lang/en.php
     * rows) and two of them silently lost rows as ProviderFactory gained
     * azure and openrouter. Pin all three enumerations to
     * ProviderFactory::availableTypes() in factory order, and the spelled
     * "N type keys" figures with them.
     */
    public function testTheProviderTypeKeyEnumerationsMatchTheFactoryLive(): void
    {
        $types = (new \SugarCraft\Code\Providers\ProviderFactory())->availableTypes();
        $backticked = '`' . implode('`, `', \array_slice($types, 0, -1)) . '`, or `' . $types[\count($types) - 1] . '`';
        $plain = implode(', ', $types);
        $countWords = ['nine' => 9, 'ten' => 10, 'eleven' => 11, 'twelve' => 12, 'thirteen' => 13];

        $readme = (string) file_get_contents(\dirname(__DIR__, 2) . '/README.md');
        self::assertStringContainsString(
            'accepts ' . $backticked . ' — ',
            $readme,
            'README.md misenumerates the provider type keys (factory order, backticked)'
        );
        self::assertSame(
            1,
            preg_match('/ — ([a-z]+) type keys/', $readme, $m),
            'the README provider sentence no longer spells its key count — re-pin this arm with the page'
        );
        self::assertArrayHasKey($m[1], $countWords, "unknown count word '{$m[1]}' on the page");
        self::assertSame(\count($types), $countWords[$m[1]], 'the README "N type keys" figure drifted from ProviderFactory::availableTypes()');

        $env = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/ENVIRONMENT.md');
        self::assertStringContainsString(
            'Which LLM provider to use: ' . $backticked . ', or any provider name',
            $env,
            'docs/ENVIRONMENT.md misenumerates the provider type keys in the CANDY_CODE_PROVIDER cell'
        );

        $help = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(\dirname(__DIR__, 2) . '/lang/en.php'));
        self::assertStringContainsString(
            'Provider to use: ' . $plain,
            $help,
            'the --help screen (lang/en.php) misenumerates the provider type keys'
        );
    }

    /**
     * CCD-DOC-02 (G3-D): the SCHEDULES.md row table restates the grammar and
     * the floors/ceilings that src/Background/Schedule.php enforces — nothing
     * pinned them, so a widened const would ship a silent doc lie. Each figure
     * is derived live here: the name grammar from Schedule::NAME_PATTERN
     * itself, the ranges from their consts, the tick pair from Chat's private
     * cadence consts (regex'd from source, the house shape for Chat figures),
     * the timeout default from BackgroundSession's promoted param, and the
     * row-version from ScheduleRegistry::VERSION.
     */
    public function testSchedulesRowFiguresFollowTheScheduleConstants(): void
    {
        $page = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SCHEDULES.md');
        self::assertStringContainsString('# ', $page, 'the page did not load');

        $pattern = (string) (new \ReflectionClass(\SugarCraft\Code\Background\Schedule::class))->getConstant('NAME_PATTERN');
        $bare = \preg_replace('#\A/|/\z#', '', $pattern);
        self::assertSame(
            1,
            \preg_match('/^\^(\[[^\]]+\])(\[[^\]]+\])\{0,([0-9]+)\}\$$/', $bare, $grammar),
            "the name grammar stopped being head-class + tail-class + quantifier — the doc's charset sentence cannot be derived from it any more (pattern: {$pattern})"
        );
        $maxLen = (int) $grammar[3] + 1;
        self::assertMatchesRegularExpression(
            '/letters, digits, `\.`, `_`, `-`[^.]*' . $maxLen . ' characters/',
            $page,
            "the name row's charset/length sentence drifted from Schedule::NAME_PATTERN (live cap: {$maxLen})"
        );

        $everyMin = (int) (new \ReflectionClass(\SugarCraft\Code\Background\Schedule::class))->getConstant('MIN_EVERY_SECONDS');
        $everyMax = (int) (new \ReflectionClass(\SugarCraft\Code\Background\Schedule::class))->getConstant('MAX_EVERY_SECONDS');
        $days = intdiv($everyMax, 86_400);
        self::assertMatchesRegularExpression(
            '/from ' . $everyMin . ' up to ' . \number_format($everyMax) . ' \(' . $days . ' days\)/',
            $page,
            "the every-row range sentence drifted from the consts (live: {$everyMin}..{$everyMax} = {$days} days)"
        );

        $timeoutMin = (int) (new \ReflectionClass(\SugarCraft\Code\Background\Schedule::class))->getConstant('MIN_TIMEOUT_SECONDS');
        $timeoutMax = (int) (new \ReflectionClass(\SugarCraft\Code\Background\Schedule::class))->getConstant('MAX_TIMEOUT_SECONDS');
        $sessionSource = self::sourceOf('Background/BackgroundSession.php');
        self::assertStringContainsString(
            '?int $timeoutSeconds = null',
            $sessionSource,
            'BackgroundSession gained a timeout default again — the doc says an absent timeoutSeconds is no limit'
        );
        self::assertMatchesRegularExpression(
            '/' . $timeoutMin . ' up to ' . \number_format($timeoutMax) . ' seconds\. Absent means no limit/',
            $page,
            "the timeout row's bounds sentence drifted (live: {$timeoutMin}..{$timeoutMax}, absent = no limit)"
        );

        $chat = self::sourceOf('Chat.php');
        self::assertSame(1, \preg_match('/BACKGROUND_POLL_SECONDS = ([0-9.]+)/', $chat, $fastMatch), 'the fast tick const moved shape');
        self::assertSame(1, \preg_match('/SCHEDULE_WATCH_SECONDS = ([0-9.]+)/', $chat, $slowMatch), 'the slow watch const moved shape');
        $tickWords = ['two' => 2, 'thirty' => 30];
        self::assertSame(1, \preg_match('/keeps the fast ([a-z]+)-second tick/u', $page, $fastWord), 'the pump sentence lost its fast-tick word');
        self::assertArrayHasKey($fastWord[1], $tickWords, "unknown tick word '{$fastWord[1]}'");
        self::assertSame((float) $tickWords[$fastWord[1]], (float) $fastMatch[1], 'the doc fast tick disagrees with BACKGROUND_POLL_SECONDS');
        self::assertSame(1, \preg_match('/rides a slow ([a-z]+)-second watch/u', $page, $slowWord), 'the pump sentence lost its slow-watch word');
        self::assertArrayHasKey($slowWord[1], $tickWords, "unknown watch word '{$slowWord[1]}'");
        self::assertSame((float) $tickWords[$slowWord[1]], (float) $slowMatch[1], 'the doc slow watch disagrees with SCHEDULE_WATCH_SECONDS');

        $version = (int) (new \ReflectionClass(\SugarCraft\Code\Background\ScheduleRegistry::class))->getConstant('VERSION');
        self::assertMatchesRegularExpression(
            '/"version": ' . $version . ',/',
            $page,
            "the example envelope no longer carries ScheduleRegistry::VERSION ({$version})"
        );

        $modelTag = (string) (new \ReflectionClass(\SugarCraft\Code\Background\Schedule::class))->getConstant('CREATED_BY_MODEL');
        self::assertMatchesRegularExpression(
            '/only spelling a row may carry is `' . \preg_quote($modelTag, '/') . '`/',
            $page,
            "the createdBy row drifted from Schedule::CREATED_BY_MODEL (live: {$modelTag})"
        );
        $modeList = '(`' . \implode('`, `', \array_map(static fn (PermissionMode $m): string => $m->value, PermissionMode::cases())) . '`)';
        self::assertStringContainsString($modeList, $page, 'the permissionMode row no longer enumerates PermissionMode::cases() in enum order');
        self::assertSame(
            'dont-ask',
            (string) ((new \ReflectionClass(\SugarCraft\Code\Background\Schedule::class))->getConstant('DEFAULT_PERMISSION_MODE')->value),
            'the floor the page describes is no longer PermissionMode::DontAsk — the permission-floor prose needs a rewrite, not an arm edit'
        );

        $kindTask = (string) (new \ReflectionClass(\SugarCraft\Code\Background\Schedule::class))->getConstant('KIND_TASK');
        $kindHeartbeat = (string) (new \ReflectionClass(\SugarCraft\Code\Background\Schedule::class))->getConstant('KIND_HEARTBEAT');
        $heartbeatOk = (string) (new \ReflectionClass(\SugarCraft\Code\Background\Schedule::class))->getConstant('HEARTBEAT_OK');
        self::assertMatchesRegularExpression(
            '/`' . \preg_quote($kindTask, '/') . '` or `' . \preg_quote($kindHeartbeat, '/') . '`/',
            $page,
            'the kind row lost the two spelling names the consts carry'
        );
        self::assertStringContainsString('`' . $heartbeatOk . '`', $page, 'the sentinel the heartbeat reply must equal is no longer spelled on the page');

        $modeSource = self::sourceOf('Background/Schedule.php');
        self::assertSame(
            1,
            \preg_match('/`dont-ask` or the floor\x27s own name|a FILE row that SPELLS a bypass-class mode/u', $modeSource),
            'the ceiling sentence that refuses the two unattended-unsafe modes moved out of the file the doc row relies on'
        );
    }

    /**
     * CCD-DOC-03 (G3-D): the compaction figures live in three places — the
     * CompactorConfig constructor defaults, docs/CONTEXT.md's tier table and
     * the prose of docs/SETTINGS.md. Only the code side was pinned, so the
     * docs could drift silently. These arms derive every doc numeral from the
     * live defaults (thresholds, token caps, IdleCompactionPolicy's refill
     * limit) including the division identity the settings page spells out.
     */
    public function testContextCompactionProseFollowsThePolicyDefaults(): void
    {
        $context = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/CONTEXT.md');
        $settings = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/SETTINGS.md');
        self::assertStringContainsString('# ', $context, 'CONTEXT.md did not load');
        self::assertStringContainsString('# ', $settings, 'SETTINGS.md did not load');

        $reminderPercent = self::promotedParamDefault(CompactorConfig::class, 'reminderThreshold');
        $autoPercent = self::promotedParamDefault(CompactorConfig::class, 'backgroundCompactionThreshold');
        $blockPercent = self::promotedParamDefault(CompactorConfig::class, 'foregroundBlockingThreshold');
        $reminderCap = CompactorConfig::DEFAULT_REMINDER_TOKENS;
        $autoCap = CompactorConfig::DEFAULT_COMPACTION_TOKENS;

        $reflection = new \ReflectionClass(CompactorConfig::class);
        $keys = [
            'compaction.reminderPercent' => (string) $reflection->getConstant('SETTING_REMINDER_PERCENT'),
            'compaction.autoPercent' => (string) $reflection->getConstant('SETTING_AUTO_PERCENT'),
            'compaction.blockPercent' => (string) $reflection->getConstant('SETTING_BLOCK_PERCENT'),
            'compaction.reminderTokens' => (string) $reflection->getConstant('SETTING_REMINDER_TOKENS'),
            'compaction.autoTokens' => (string) $reflection->getConstant('SETTING_AUTO_TOKENS'),
        ];
        self::assertSame(
            ['compaction.reminderPercent', 'compaction.autoPercent', 'compaction.blockPercent', 'compaction.reminderTokens', 'compaction.autoTokens'],
            \array_values($keys),
            'a compaction setting key changed its spelling on the class — the doc table rows below cite the old names'
        );

        self::assertMatchesRegularExpression(
            '/\| Reminder \| `' . \preg_quote($keys['compaction.reminderPercent'], '/') . '` ' . $reminderPercent . ' \| `' . \preg_quote($keys['compaction.reminderTokens'], '/') . '` ' . \number_format($reminderCap) . ' \|/',
            $context,
            'the Reminder row of the tier table drifted from the live defaults'
        );
        self::assertMatchesRegularExpression(
            '/\| Automatic \| `' . \preg_quote($keys['compaction.autoPercent'], '/') . '` ' . $autoPercent . ' \| `' . \preg_quote($keys['compaction.autoTokens'], '/') . '` ' . \number_format($autoCap) . ' \|/',
            $context,
            'the Automatic row of the tier table drifted from the live defaults'
        );
        self::assertMatchesRegularExpression(
            '/\| Block \| `' . \preg_quote($keys['compaction.blockPercent'], '/') . '` ' . $blockPercent . ' \|/',
            $context,
            'the Block row percent drifted from foregroundBlockingThreshold'
        );
        self::assertMatchesRegularExpression(
            '/`compaction\.blockTokens` none \|/',
            $context,
            'the Block cap cell no longer spells "none" — confirm the live foreground default is genuinely unset before changing this arm'
        );

        $reminderWindow = intdiv($reminderCap * 100, (int) $reminderPercent);
        $autoWindow = intdiv($autoCap * 100, (int) $autoPercent);
        self::assertMatchesRegularExpression(
            '/a window up to about ' . \number_format(intdiv($reminderWindow, 1000) * 1000) . ' tokens behaves/',
            $context,
            "the CONTEXT rounding sentence drifted (reminder cap binds past {$reminderWindow} -> about " . \number_format(intdiv($reminderWindow, 1000) * 1000) . ')'
        );
        self::assertMatchesRegularExpression(
            '/above about ' . \number_format(intdiv($autoWindow, 1000) * 1000) . ' the automatic cap/',
            $context,
            "the CONTEXT automatic-bound sentence drifted (auto cap binds past {$autoWindow})"
        );

        self::assertMatchesRegularExpression(
            '/' . $reminderPercent . '% of ' . \preg_quote(\number_format($reminderWindow), '/') . ' is ' . \preg_quote(\number_format($reminderCap), '/') . '; ' . $autoPercent . '%\s+of ' . \preg_quote(\number_format($autoWindow), '/') . ' is ' . \preg_quote(\number_format($autoCap), '/') . '/',
            $settings,
            'the SETTINGS identity (percent of window = cap) no longer computes from the live defaults'
        );
        self::assertMatchesRegularExpression(
            '/`compaction\.reminderPercent` \(' . $reminderPercent . '\)/',
            $settings,
            'the SETTINGS reminder figure drifted from the constructor default'
        );
        self::assertMatchesRegularExpression(
            '/`compaction\.autoPercent` \(' . $autoPercent . '\)/',
            $settings,
            'the SETTINGS auto figure drifted from the constructor default'
        );
        self::assertMatchesRegularExpression(
            '/`compaction\.keepRecent`\** \((?:' . self::promotedParamDefault(CompactorConfig::class, 'recentPreserveCount') . ')\)/',
            $settings,
            'the SETTINGS keepRecent figure drifted from recentPreserveCount'
        );

        $refill = \SugarCraft\Code\Context\IdleCompactionPolicy::REFILL_LIMIT;
        $refillWords = ['two' => 2, 'three' => 3, 'four' => 4];
        self::assertSame(
            1,
            \preg_match('/After ([a-z]+) automatic compactions in a row/u', $context, $refillWord),
            'the thrash-breaker sentence lost its count word — re-pin this arm with the page'
        );
        self::assertArrayHasKey($refillWord[1], $refillWords, "unknown refill word '{$refillWord[1]}'");
        self::assertSame($refill, $refillWords[$refillWord[1]], 'the thrash breaker count drifted from IdleCompactionPolicy::REFILL_LIMIT');
        self::assertStringContainsString('default `IdleCompactionPolicy::REFILL_LIMIT`', $context, 'the page stopped citing the const by name');
        self::assertStringContainsString((string) $reflection->getConstant('SETTING_REFILL_LIMIT'), $context, 'the refill setting key the page names is gone from the page');

        $idleSeconds = \SugarCraft\Code\Context\IdleCompactionPolicy::IDLE_SECONDS;
        self::assertStringContainsString('sat idle for an hour', $context, 'the idle-offer window stopped being an hour on the page');
        self::assertSame(3600, $idleSeconds, 'IDLE_SECONDS is no longer one hour — the CONTEXT prose above needs a matching rewrite, not an arm edit');
        self::assertStringContainsString((string) $reflection->getConstant('SETTING_IDLE_OFFER_SECONDS'), $context, 'the idle-offer setting key the page names is gone from the page');

        self::assertTrue(\method_exists(\SugarCraft\Code\Context\ContextCompactor::class, 'absoluteTierIsFutile'), 'CONTEXT.md cites ContextCompactor::absoluteTierIsFutile() and the method is gone');
    }

    /**
     * CCD-DOC-04 (G3-D): MEDIA.md's attachment table, canvas cap, link TTL
     * and transcribe ceiling were the scope map's unpinned figures — every
     * one now derives from its live const (FileMentions, EngineBackend's
     * document budget, CanvasTool, CanvasLinks, MediaMethods), including the
     * example arithmetic the page walks through (15+10 > 30 under a 32 wire).
     */
    public function testMediaAttachmentCeilingsFollowTheirConstants(): void
    {
        $page = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/MEDIA.md');
        self::assertStringContainsString('# ', $page, 'MEDIA.md did not load');

        self::assertMatchesRegularExpression(
            '/\| Text file \| ' . (intdiv(\SugarCraft\Code\Attachments\FileMentions::TEXT_MAX_BYTES, 1024)) . ' KiB \|/',
            $page,
            'the text ceiling drifted from FileMentions::TEXT_MAX_BYTES'
        );
        self::assertMatchesRegularExpression(
            '/\| Image \| ' . (intdiv(\SugarCraft\Code\Attachments\FileMentions::IMAGE_MAX_BYTES, 1024 * 1024)) . ' MiB \|/',
            $page,
            'the image ceiling drifted from FileMentions::IMAGE_MAX_BYTES'
        );
        self::assertMatchesRegularExpression(
            '/\| PDF \| ' . (intdiv(\SugarCraft\Code\Attachments\FileMentions::DOCUMENT_MAX_BYTES, 1024 * 1024)) . ' MiB \|/',
            $page,
            'the PDF ceiling drifted from FileMentions::DOCUMENT_MAX_BYTES'
        );
        self::assertMatchesRegularExpression(
            '/\| PDF pages \| ' . \SugarCraft\Code\Attachments\FileMentions::DOCUMENT_MAX_PAGES . ',/',
            $page,
            'the page-count cap drifted from FileMentions::DOCUMENT_MAX_PAGES'
        );
        self::assertMatchesRegularExpression(
            '/\| Documents per request \| ' . (intdiv(EngineBackend::DOCUMENT_BASE64_BUDGET, 1024 * 1024)) . ' MiB/',
            $page,
            'the per-request document budget drifted from EngineBackend::DOCUMENT_BASE64_BUDGET'
        );

        $budgetMebibytes = intdiv(EngineBackend::DOCUMENT_BASE64_BUDGET, 1024 * 1024);
        self::assertMatchesRegularExpression(
            '/a ' . ($budgetMebibytes - 15) . ' MiB PDF paired with a ' . ($budgetMebibytes - 20) . ' MiB one/u',
            $page,
            "the worked example's PDF pair no longer sums over the {$budgetMebibytes} MiB session budget — the page's own arithmetic is the pin"
        );

        self::assertMatchesRegularExpression(
            '/over the wire\x27s ([0-9]+) MiB per-request ceiling/u',
            $page,
            'the wire-ceiling sentence the budget exists because of is gone from the page'
        );
        \preg_match('/over the wire\x27s ([0-9]+) MiB per-request ceiling/u', $page, $wireMatch);
        $wireMebibytes = (int) $wireMatch[1];
        self::assertLessThan($wireMebibytes, $budgetMebibytes, 'the session budget must stay under the wire ceiling the page cites — the whole example row depends on it');
        $engineDoc = self::sourceOf('Backend/EngineBackend.php');
        self::assertStringContainsString($wireMebibytes . ' MiB', $engineDoc, 'EngineBackend no longer spells the same wire ceiling the page cites beside DOCUMENT_BASE64_BUDGET');

        self::assertMatchesRegularExpression(
            '/The cap is ' . (intdiv(\SugarCraft\Code\Tools\BuiltIn\CanvasTool::MAX_BYTES, 1024)) . '\s+KiB/',
            $page,
            'the canvas cap drifted from CanvasTool::MAX_BYTES'
        );
        $ttl = (int) \SugarCraft\Code\Server\Http\CanvasLinks::TTL_SECONDS;
        self::assertMatchesRegularExpression(
            '/single-use ' . $ttl . '-second link/',
            $page,
            "the canvas link sentence drifted from CanvasLinks::TTL_SECONDS ({$ttl}s)"
        );
        self::assertMatchesRegularExpression(
            '/expiresInSeconds: ' . $ttl . '\}/',
            $page,
            'the minted-link envelope figure drifted from CanvasLinks::TTL_SECONDS'
        );
        self::assertStringContainsString('`POST /api/canvas`', $page, 'the canvas route left the page — CanvasPageController still serves exactly that path');

        self::assertMatchesRegularExpression(
            '/decodes over\s+([a-z]+) MiB is refused/',
            $page,
            'the transcribe ceiling sentence lost its spelled count'
        );
        \preg_match('/decodes over\s+([a-z]+) MiB is refused/', $page, $eightWord);
        $mebibyteWords = ['four' => 4, 'eight' => 8, 'sixteen' => 16];
        self::assertArrayHasKey($eightWord[1], $mebibyteWords, "unknown transcribe-cap word '{$eightWord[1]}'");
        self::assertSame(
            $mebibyteWords[$eightWord[1]] * 1024 * 1024,
            \SugarCraft\Code\Protocol\Methods\MediaMethods::TRANSCRIBE_MAX_AUDIO_BYTES,
            'the transcribe ceiling word no longer names MediaMethods::TRANSCRIBE_MAX_AUDIO_BYTES'
        );
    }

    /**
     * CCD-DOC-02 (G3-D): PLUGINS.md's roots table and bundles verb roster
     * mirror BundleDiscovery's class docblock (three numbered roots, one per
     * tier) and Subcommands::bundles() dispatch arms. Both rosters are derived
     * live and compared both directions — an added verb or root without the
     * matching doc row reddens here, and so does a doc row nobody implements.
     */
    public function testPluginsRootsAndVerbsMirrorTheLoaderRosters(): void
    {
        $page = (string) file_get_contents(\dirname(__DIR__, 2) . '/docs/PLUGINS.md');
        self::assertStringContainsString('# ', $page, 'PLUGINS.md did not load');

        $docBlock = (string) (new \ReflectionClass(\SugarCraft\Code\Bundles\BundleDiscovery::class))->getDocComment();
        self::assertSame(
            1,
            \preg_match('/Three source roots/', $docBlock),
            'the discovery docblock stopped spelling its three roots — this arm counts them from the numbered list below'
        );
        \preg_match_all('/^ \* +\d\. .*?tier `([a-z]+)`/ms', $docBlock, $docBlockTiers);
        $rootCount = \count($docBlockTiers[1]);
        self::assertGreaterThanOrEqual(3, $rootCount, 'the discovery docblock lost a numbered root — recount the tiers it ships');

        self::assertSame(1, \preg_match('/^([A-Z][a-z]+) roots are scanned/m', $page, $docCount), 'the roots sentence lost its spelled count');
        $wordNumbers = ['Two' => 2, 'Three' => 3, 'Four' => 4];
        self::assertArrayHasKey($docCount[1], $wordNumbers, "unknown roots count word '{$docCount[1]}'");
        self::assertSame($rootCount, $wordNumbers[$docCount[1]], 'the roots count on the page drifted from the numbered docblock list in BundleDiscovery');

        \preg_match_all('/^\| (`[^|]+`|every `pluginPaths` entry) \| `([a-z]+)` \|/m', $page, $pageTiers);
        self::assertSame(
            $rootCount,
            \count($pageTiers[2]),
            'the roots table stopped matching the numbered roots in the discovery docblock'
        );
        $tierSequence = ['project', 'user', 'user'];
        self::assertSame(
            \array_slice($tierSequence, 0, $rootCount),
            $pageTiers[2],
            'the table tier column drifted from the per-root tiers in the docblock (project, user, user — the third root may only ever be user)'
        );
        self::assertStringContainsString(
            'every `pluginPaths` entry',
            $page,
            'the third root left the table — the docblock still lists the pluginPaths container'
        );
        self::assertSame(
            'pluginPaths',
            (string) (new \ReflectionClass(\SugarCraft\Code\Bundles\BundleDiscovery::class))->getConstant('SETTING_KEY'),
            'BundleDiscovery::SETTING_KEY moved — PLUGINS.md needs the new spelling, not this arm lying about it'
        );

        $bundlesBody = self::bodyExcerpt(self::sourceOf('Cli/Subcommands.php'), 'bundles');
        \preg_match_all("/verb === '([a-z-]+)'/", $bundlesBody, $verbArms);
        $liveVerbs = \array_values(\array_unique($verbArms[1]));
        self::assertCount(6, $liveVerbs, 'the bundles dispatch arm count moved — reconcile PLUGINS.md and this roster');
        \preg_match_all('/candy-code bundles ([a-z]+)/', $page, $pageVerbs);
        $pageVerbSet = \array_values(\array_unique($pageVerbs[1]));
        self::assertEqualsCanonicalizing(
            $liveVerbs,
            $pageVerbSet,
            'the bundles verbs on the page and in Subcommands::bundles() diverged (live: ' . \implode(', ', $liveVerbs) . ')'
        );
    }

    public function testDocsIndexRosterMatchesDisk(): void
    {
        $root = \dirname(__DIR__, 2);
        $page = (string) file_get_contents($root . '/docs/README.md');
        self::assertNotEmpty($page, 'docs/README.md reads empty — the index census is void');

        // CCD-DOC-05: the docs index listed 24 pages and disk carried 25 (minus
        // its own README) with no guard. Every .md row and every directory row
        // is now derived from disk and compared both directions, so a page that
        // lands unindexed — or an index row for a deleted page — goes red here
        // instead of staying invisible.
        $diskPages = array_values(array_filter(
            scandir($root . '/docs') ?: [],
            static fn (string $f): bool => $f !== 'README.md' && str_ends_with($f, '.md')
        ));
        // 2026-11-06: the class gains the hyphen — FLEET-DRIVING.md is the first
        // hyphenated page, and without it the row was invisible and set-equality
        // reddened against a disk list that already carried the page.
        preg_match_all('/^\| \[([A-Za-z0-9_.\-]+\.md)\]\(\1\)/m', $page, $indexRows);
        $indexedPages = \array_values(\array_unique($indexRows[1]));
        self::assertSame(
            \count($indexRows[1]),
            \count($indexedPages),
            'an index row appears twice in docs/README.md — the census cannot arbitrate duplicates'
        );
        \sort($diskPages);
        \sort($indexedPages);
        self::assertSame(
            $diskPages,
            $indexedPages,
            'docs/README.md index no longer matches the pages on disk (disk: ' . \implode(', ', $diskPages) . ')'
        );

        // Hidden directories (dot-prefixed: '.' and '..' themselves, plus tool
        // state such as an untracked docs/.caliber cache) are never indexable
        // docs pages — a CI checkout never carries them, so counting them would
        // red this leg on a locally dirty tree while the index stays truthful.
        $diskDirs = array_values(array_filter(
            scandir($root . '/docs') ?: [],
            static fn (string $f): bool => !\str_starts_with($f, '.') && \is_dir($root . '/docs/' . $f)
        ));
        \sort($diskDirs);
        $indexedDirs = [];
        foreach ($diskDirs as $dir) {
            if (\str_contains($page, '| [' . $dir . '/](' . $dir . '/)')) {
                $indexedDirs[] = $dir;
            }
        }
        self::assertSame(
            $diskDirs,
            $indexedDirs,
            'a docs/ subdirectory is missing from the index (disk: ' . \implode(', ', $diskDirs) . ')'
        );
    }

    public function testReadmeDocsIndexTableMatchesDisk(): void
    {
        $root = \dirname(__DIR__, 2);
        $readme = (string) file_get_contents($root . '/README.md');
        self::assertNotEmpty($readme, 'README.md reads empty — the docs-index census is void');

        // candy-code-097: the whole 2026-11-18 docs batch (TUTORIAL, FAQ, USAGE,
        // CREDENTIALS, SHARE, …) landed without a row in the README's
        // "Documentation index" table and nothing went red — the sibling census
        // above pins docs/README.md only. Same both-directions check here,
        // scoped to the table between the heading and the next `## ` section, so
        // a stray `docs/X.md` link in prose elsewhere cannot stand in for a
        // missing row (KEYBINDINGS.md and PROVIDERS.md each had prose links and
        // no table row — exactly the false-green this scoping rules out).
        $start = \strpos($readme, '### Documentation index');
        self::assertNotFalse($start, 'the README lost its "Documentation index" heading');
        $section = \substr($readme, $start);
        $end = \strpos($section, "\n## ");
        self::assertNotFalse($end, 'no section follows the Documentation index table — the census window is void');
        $section = \substr($section, 0, $end);

        $diskPages = array_values(array_filter(
            scandir($root . '/docs') ?: [],
            static fn (string $f): bool => \str_ends_with($f, '.md')
        ));
        preg_match_all('/^\| \[`docs\/([A-Za-z0-9_.\-]+\.md)`\]\(docs\/\1\)/m', $section, $tableRows);
        $tabledPages = \array_values(\array_unique($tableRows[1]));
        self::assertSame(
            \count($tableRows[1]),
            \count($tabledPages),
            'a docs page appears twice in the README Documentation index — the census cannot arbitrate duplicates'
        );
        \sort($diskPages);
        \sort($tabledPages);
        self::assertSame(
            $diskPages,
            $tabledPages,
            'the README Documentation index no longer matches the pages on disk (disk: ' . \implode(', ', $diskPages) . ')'
        );
    }

    /**
     * WORKFLOWS.md quotes two figures the engine owns: the lock-wait fallback
     * (the YAML example and the prose sentence both say 60; the preview
     * sentence says "the first 2 KiB"). Every one of them is derived here from
     * {@see \SugarCraft\Code\Workflows\WorkflowEngine}'s constants and call
     * sites, so a retune of the defaults lands as a red instead of a silently
     * stale page.
     */
    public function testLockWaitAndCapturePreviewFiguresAreLive(): void
    {
        $engine = self::sourceOf('Workflows/WorkflowEngine.php');
        $workflows = (string) \file_get_contents(\dirname(__DIR__, 2) . '/docs/WORKFLOWS.md');
        $lockDefault = (new \ReflectionClass(\SugarCraft\Code\Workflows\WorkflowEngine::class))
            ->getConstant('DEFAULT_STAGE_LOCK_WAIT_SECONDS');
        $previewBytes = (new \ReflectionClass(\SugarCraft\Code\Workflows\WorkflowEngine::class))
            ->getConstant('CAPTURE_PREVIEW_BYTES');
        self::assertSame(
            1,
            \preg_match('/lockWaitSeconds: (\d+)\s+# optional; seconds to wait/', $workflows, $yaml),
            'WORKFLOWS.md no longer carries the lockWaitSeconds example with its explanatory comment'
        );
        self::assertSame(
            (int) $yaml[1],
            (int) $lockDefault,
            'the lockWaitSeconds YAML example drifted from DEFAULT_STAGE_LOCK_WAIT_SECONDS'
        );
        self::assertSame(
            1,
            \preg_match('/`lockWaitSeconds:` \(default (\d+);/', $workflows, $prose),
            'WORKFLOWS.md no longer states the (default N; ...) prose for lockWaitSeconds'
        );
        self::assertSame(
            (int) $prose[1],
            (int) $lockDefault,
            'the lockWaitSeconds prose default drifted from DEFAULT_STAGE_LOCK_WAIT_SECONDS'
        );
        self::assertSame(
            1,
            \preg_match('/\$task->lockWaitSeconds \?\? self::DEFAULT_STAGE_LOCK_WAIT_SECONDS/', $engine),
            'the engine no longer falls back through the named constant (a literal would silently outdate the page)'
        );
        self::assertSame(
            1,
            \preg_match('/preview \(the first (\d+) KiB\)/', $workflows, $preview),
            'WORKFLOWS.md no longer states the capture preview size in KiB'
        );
        self::assertSame(
            (int) $preview[1],
            \intdiv((int) $previewBytes, 1024),
            'the preview sentence drifted from CAPTURE_PREVIEW_BYTES'
        );
        self::assertSame(
            1,
            \preg_match('/substr\(\$output, 0, self::CAPTURE_PREVIEW_BYTES\)/', $engine),
            'the engine no longer slices the preview through the named constant'
        );
    }
}

