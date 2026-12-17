<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * A HELPER COPIED FROM ONE TEST CLASS INTO ANOTHER AND THEN FIXED IN ONLY ONE
 * OF THEM IS INVISIBLE TO EVERY OTHER GUARD IN THIS SUITE.
 *
 * WHY THIS FILE EXISTS. `Support/ForkedChildTest::isRaw()` and
 * `Backend/EngineBackendTest::isRaw()` are the same helper: run `stty -a`
 * against a pty and substring-match `-icanon`/`-echo`. The device flag is `-F`
 * on GNU coreutils and `-f` on BSD, and the wrong one fails with an EMPTY
 * stdout - indistinguishable from "the terminal is cooked" - so the message on
 * fd 2 is the only thing telling those two apart, and it was going to
 * `/dev/null`. One copy was fixed. The other was in no lane's file list and
 * kept the bug for a full round, one directory away from its fixed twin.
 * Nothing in the tree could have said so: both suites were green, both helpers
 * were private, and no census looks at two files at once.
 *
 * THE LANE SPLIT MAKES THIS LIKELIER, NOT LESS LIKELY. Ownership is by
 * directory; a copied helper is not. A fix lands in whichever copy the round
 * happened to own, and the other copy's divergence is then indistinguishable
 * from a deliberate local difference - which is exactly what most of
 * {@see ACCEPTED_DIVERGENCE} really is.
 *
 * WHAT COUNTS AS DRIFT HERE, stated as a measurement and not as a feeling. Two
 * declarations of the same private method name, in DIFFERENT FILES, whose
 * normalised token bodies are not identical, and whose bodies agree except for
 * at most ONE token on each side after the common prefix and the common suffix
 * are trimmed. One token apart is the shape of the defect above: the whole
 * helper agrees and a single flag, literal or name does not.
 *
 * WHAT IT DELIBERATELY CANNOT SEE, because an alphabet is coverage and this
 * one was chosen rather than found:
 *
 *   * TWO TOKENS APART OR MORE. Every name inside the bound is a row of
 *     {@see ACCEPTED_DIVERGENCE} below, so that population is countable from
 *     this file and is not written into prose a merge invalidates. WHAT THIS
 *     SAID about the next token out: "sampled on PHP 8.3.6 those are mostly
 *     `self::` against `$this->`, which is noise, but nothing here proves they
 *     all are". WHAT IS TRUE NOW: it is no longer a sample and no longer a
 *     mostly. {@see DRIFT_BOUND} is a parameter of {@see driftReport()}, and
 *     {@see testRelaxingTheBoundToTwoTokensBringsInOnlyAReceiverSpelling()}
 *     runs the wider bound over the whole suite every time and checks each
 *     newcomer against a PREDICATE — is this core nothing but how the two files
 *     spell their receiver — rather than against a list of names a merge would
 *     invalidate. The first run of that measurement found one newcomer that was
 *     not: two copies of `significantTokens()`, one dropping `T_WHITESPACE` and
 *     one not, feeding a walk that reads token neighbours by index. WHY THE
 *     BOUND STILL EARNS ITS PLACE AT ONE: everything two brings in today is a
 *     receiver spelling, and the day it is not, that test names the pair and
 *     says to widen the bound rather than to exempt the name.
 *   * SAME NAME, TWO CLASSES, ONE FILE. Comparison is cross-FILE, so two
 *     classes in one file are never compared with each other. Measured on PHP
 *     8.3.6 at the commit that added this file, no file in `tests/` declared
 *     one private name twice; the generator is the same
 *     {@see declarationsIn()} this guard runs, so a reader re-derives
 *     it rather than trusting the sentence.
 *   * PROTECTED HELPERS. WHAT THIS SAID: "a protected helper is usually
 *     inherited rather than copied, which is a different failure; public ones
 *     are the subject of tests rather than their machinery". WHAT IS TRUE NOW:
 *     the protected half holds and was measured rather than felt, through the
 *     same {@see driftReport()} with the alphabet widened - `protected` adds NO
 *     helper name at all, every pair it brings in belonging to a PHPUnit
 *     lifecycle hook, which the framework declares protected and which no two
 *     classes come to share by copying. THE PUBLIC HALF OF THAT SENTENCE WAS
 *     WRONG, and E481 is what it cost: "the subject of tests rather than their
 *     machinery" describes a test METHOD exactly, and a test method copied
 *     between two suites and fixed in only one of them is this file's own
 *     subject with no reader at all to notice. It is now scanned, by
 *     {@see testNoCopiedTestMethodHasDriftedUnrecorded()}. WHY THE RESTRICTION
 *     ON `protected` STILL EARNS ITS PLACE: it is defended not by prose but by
 *     {@see testWideningTheVisibilityAlphabetToProtectedAddsNoHelperAtAll()},
 *     which reds on the day a protected helper really does drift and says so -
 *     the restriction deletes itself rather than being argued again.
 *   * PUBLIC METHODS THAT ARE NOT TESTS. Still out of reach, and this one is a
 *     limit of the SCANNER rather than a judgement about the population: the
 *     report keeps one body per file per name, and two anonymous test doubles
 *     in one file routinely declare the same interface method. Measured on PHP
 *     8.3.6 over `tests/`, the unrestricted `public` alphabet reports 520
 *     declarations it cannot place for that reason alone. The generator is
 *     {@see testNoCopiedTestMethodHasDriftedUnrecorded()}'s own doc-block,
 *     which states what the scanner would have to grow first.
 *   * A COPY THAT WAS RENAMED. Nothing here matches bodies across different
 *     names, so a helper copied and renamed is out of reach by construction.
 *   * THE SIGNATURE, IN THE BODY REPORT. WHAT THIS SAID: "{@see bodyOf()}
 *     starts at the body's opening brace, so a divergence in the PARAMETER LIST
 *     is invisible... including the signature would fold every promoted-property
 *     and named-argument spelling difference into the core and push most real
 *     pairs past {@see DRIFT_BOUND}, which is a different guard, not a wider
 *     one". WHAT IS TRUE NOW: the objection was right and the conclusion was
 *     too broad. Folding the signature into the CORE really is the wrong
 *     widening — it costs the body report pairs it catches today — but there
 *     was a third option nobody had measured: gate on body IDENTITY and compare
 *     the signatures then. Two byte-identical bodies are the same helper by
 *     this file's own definition, so no bound is needed and no spelling
 *     difference can crowd anything out.
 *     {@see testNoCopiedHelperHasDriftedInItsSignatureAlone()} does that, with
 *     {@see ACCEPTED_SIGNATURE_DIVERGENCE} carrying the rows. WHY THE
 *     RESTRICTION ON THE CORE STILL EARNS ITS PLACE: it is unchanged, for the
 *     reason it always gave; what has gone is the assumption that the core was
 *     the only place the signature could be looked at. The RETURN TYPE is still
 *     out of both — see {@see signatureOf()} for why.
 *   * CLASS CONSTANTS WERE THE LAST UNPOLICED VALUE (E481). What the method
 *     walk reads is `T_FUNCTION`, so a fixture const shared by two suites and
 *     re-valued in one of them stayed invisible even after the `test*` arm
 *     landed — E481 named exactly such a pair. {@see constReport()} now walks
 *     every class constant in two polities: files sharing a BYTE-IDENTICAL
 *     value (the copy that has not drifted yet) and files whose values sit
 *     within {@see DRIFT_BOUND} token of each other (the half-fixed copy).
 *     A short const value makes the second polity unable to tell a drift from
 *     two unrelated consts that merely share a word, so the current pairs are
 *     rostered per polity and per name — {@see ACCEPTED_CONST_DUPLICATION} and
 *     {@see ACCEPTED_CONST_DRIFT} — and, as with every map here, both
 *     directions are checked: a new name arrives as a red, and a row whose
 *     pair stopped existing is deleted rather than kept as history.
 */
final class DuplicatedTestHelperDriftTest extends TestCase
{
    use TestFileWalkTrait;

    /**
     * The largest per-side divergence, in tokens, that still reads as "the
     * same helper, one edit apart" rather than as two unrelated helpers that
     * happen to share a name.
     */
    private const DRIFT_BOUND = 1;

    /**
     * {@see declarationsIn()}'s answers, keyed by visibility alphabet and
     * source hash.
     *
     * Bodies and signatures are held PACKED ({@see pack()}): one string per
     * declaration instead of one array slot and one string per token. A
     * token list costs about five times its text, and across every test file
     * and visibility alphabet the unpacked memo plus the report built from it
     * peaked near 360 MB for this class alone — enough, on top of a serial
     * run's earlier classes, to exhaust a 1 GiB memory limit here.
     *
     * @var array<string, list<array{name:string, body:string|null, signature:string|null, problem:string}>>
     */
    private static array $declarationsMemo = [];

    public static function tearDownAfterClass(): void
    {
        // Hundreds of MB once the whole tree is scanned: not carried into
        // whatever test class a paratest worker runs next.
        self::$declarationsMemo = [];
        parent::tearDownAfterClass();
    }

    /**
     * Same-named private helpers that ARE one token apart and are meant to be,
     * each with the reason.
     *
     * NOT AN EXEMPTION LIST AND NOT A COMMENT, for the same reason as
     * {@see ChildStderrCaptureTest::OUT_OF_SCOPE}: every row is checked against
     * the tree in both directions by the two tests below. A row whose pair has
     * been consolidated fails and must be deleted; a drifted pair with no row
     * fails and must be argued or fixed. A deferral is a claim about the tree,
     * so the tree is asked.
     *
     * THE ROWS ARE KEYED BY HELPER NAME AND NOT BY FILE PAIR. A name with three
     * copies has three pairs, and keying by pair would make a row go stale the
     * moment one of the three moved directory - which is a rename, not a drift.
     *
     * MOST OF THESE ARE NOT BUGS, AND THAT IS THE POINT. The value of the map
     * is not its current contents; it is that the NEXT name - the next helper
     * somebody fixes in one copy and not the other - arrives as a red test
     * naming both files, instead of as a green suite. (An ordinal stood here
     * and was retired: it counted the rows below, so every row a later round
     * argues would have made the sentence wrong, and the count was never the
     * claim.)
     *
     * @var array<string,string>
     */
    private const ACCEPTED_DIVERGENCE = [
        'askAboutHook' =>
            'A leading `\\` on a call to a global function against no leading `\\`. Purely how '
            . 'each file spells the same call; nothing about behaviour differs.',
        'awaitPromise' =>
            'THE ONE ROW HERE THAT IS A REAL SEMANTIC DIFFERENCE: the bound the helper waits '
            . 'to, 10.0 seconds against 15.0. Both are deliberate - a streaming wiring test '
            . 'legitimately needs longer than an engine unit test - but they are also exactly '
            . 'the shape a drifted copy takes, which is why the row says so rather than '
            . 'calling it style. If a third copy appears, give it the bound its own suite '
            . 'needs and say why here.',
        'body' =>
            'The parameter is named `$app` in one copy and `$chat` in the other, matching the '
            . 'model each file drives. A local name, not behaviour.',
        'createAskHook' =>
            'A fully-qualified interface name against the imported short name. Same class, two '
            . 'spellings, decided by whether the file already imports it.',
        'engine' =>
            'The in-turn pruning and step-summary suites (2.2-1, 2.4-1) each root their engine in '
            . 'a temp directory of their own; the prefix is the one token that differs, and like '
            . '`isRaw` it must not be shared, or two suites running at once would share a root.',
        'entry' =>
            'The ledger suite varies an entry\'s token count (a parameter defaulting to 500) and '
            . 'the projector suite never does (a literal 100). A narrower copy, as with '
            . '`reviewerAgent` below, not a drifted one.',
        'executor' =>
            'The fake executor hands each dispatch back to its own test class, so the '
            . 'constructor\'s parameter type names that class - MultiTaskStageTest in one '
            . 'copy, WorkflowAgentResultsTest in the other. The body is otherwise one helper.',
        'isRaw' =>
            'THE HELPER THIS WHOLE FILE EXISTS BECAUSE OF, and what is left of the divergence '
            . 'is now deliberate: the two copies differ only in the PREFIX of the temp file '
            . 'each uses for the stderr it captures. Those prefixes must NOT be shared - a '
            . 'process-unique temp name per call site is what keeps two suites running at once '
            . 'from reading each other\'s file. The `-F`/`-f` defect that made the copies '
            . 'differ in BEHAVIOUR was fixed in both, one round apart, which is the event this '
            . 'guard exists to make visible next time.',
        'minimalEnv' =>
            'Per-suite sandbox tag inside the temp HOME path: `bin_tty_guard_home_` in one copy,'
            . ' `bin_dispatch_home_` in the other. Each suite mints its own sentinel directory so leaked '
            . 'residue names its owner; the helper bodies are otherwise one statement about '
            . 'the minimal child env, and a fix there must land in both copies together.',
        'package' =>
            'The generated-doc drift suites each locate the package root from their own '
            . 'directory: `tests/Commands/` is two levels down, `tests/Config/Settings/` and '
            . '`tests/Tools/Catalog/` are three. The depth is where the file lives, not drift.',
        'pages' =>
            'The generated-doc drift suites (commands, settings, tools) each read the pages '
            . 'their OWN generator targets; the generator class is the one token that differs, '
            . 'and it is the point of each copy.',
        'readme' =>
            'One copy calls a helper named `document()`, the other one named `repoFile()`. Two '
            . 'different accessors in two different classes, reached by helpers that happen to '
            . 'share a name.',
        'requireFork' =>
            'Each fork-driving suite says in its own skip message WHICH crossing of '
            . '`completeAsync()`\'s fork it needs (an engine ask, a cancel_soft frame); the '
            . 'message is the only token that differs.',
        'resetTaskListConnectionCache' =>
            'A fully-qualified class name against the imported short name, as with '
            . '`createAskHook` above.',
        'reviewerAgent' =>
            'One copy takes the active flag as a parameter and the other hard-codes `true`, '
            . 'because only one of the two files needs both states. A narrower copy, not a '
            . 'drifted one.',
        'rewriteHook' =>
            'A leading `\\` on a call to a global function, as with `askAboutHook` above.',
        'runBounded' =>
            'The timeout message names what each caller was waiting for - a worker stop in one '
            . 'file, a child reap in the other. The bound and the wait are identical.',
        'testItIsRefusedMidTurn' =>
            'The /handoff and /newrule suites (5.14c, 5.14d) each pin that their own slash '
            . 'command is refused while a turn runs; the typed command is the one token that '
            . 'differs, and it is each file\'s subject, not a drifted copy.',
        'writeScript' =>
            'Different temp-name prefixes, and they must stay different for the same reason as '
            . '`isRaw` above.',
        'plain' =>
            'The permission-modal suite strips every CSI sequence (private `?` parameters and '
            . 'intermediates included) because its frames carry cursor-mode toggles; the other '
            . 'copies strip only the SGR/cursor shapes their frames hold. A wider pattern, not a '
            . 'drifted one.',
        'tempDir' =>
            'Different temp-name prefixes (`crush-memo-`, `crush-tcrow-`, `crush-prefix-`), kept '
            . 'apart so concurrent suites never share a directory — the `isRaw` reason.',
    ];

    /**
     * Same-named private helpers whose copies differ in a way that only the
     * bound-two report sees and that is not a receiver spelling, each with the
     * reason. The rows are the argued answer that
     * {@see testRelaxingTheBoundToTwoTokensBringsInOnlyAReceiverSpelling()}
     * asks for when it reds.
     *
     * A SEPARATE MAP FROM {@see ACCEPTED_DIVERGENCE} BECAUSE THE TWO ARE CHECKED
     * AGAINST DIFFERENT REPORTS. That map is checked against the narrow report,
     * and a wide-only pair is not in it, so a row there would be stale on
     * arrival. This map is checked against the wide report and the narrow one
     * is never consulted for its rows. Keyed by helper name, then by the relative
     * path of the ONE COPY the reason is about. A row argues that copy's
     * divergence, so a wide-only, non-receiver pair is accepted only when one of
     * its two files is that copy; a divergence between two other copies of the
     * same name is never silenced by a row that argues a different copy.
     *
     * The reverse check in that test fails a row whose copy no longer appears in
     * a wide-only, non-receiver pair.
     *
     * @var array<string,array<string,string>>
     */
    private const ACCEPTED_WIDE_DIVERGENCE = [
        'remove' => [
            'Host/SessionHostCommandsTest.php' =>
                'THE ONE COPY WHOSE TREE CAN HOLD A NAMED PIPE. SessionHostCommandsTest::remove() '
                . 'unlinks anything that is not a directory, because the shell\'s `.in` input is a '
                . 'FIFO, which is_file() does not match: the earlier `is_link() || is_file()` leaf '
                . 'test fell through to scandir() on a non-directory and PHPUnit reported a warning '
                . 'per test (shard 16, under failOnWarning). The other copies of remove() only ever '
                . 'see regular files and symlinks, so their `is_file()` leaf test is correct for them '
                . 'and they are deliberately unchanged. A FIFO appearing in one of their trees would '
                . 'be a new fact about that copy, to be argued here again.',
        ],
    ];

    /**
     * Same-named private helpers whose BODIES are byte-identical and whose
     * PARAMETER LISTS are not, each with the reason.
     *
     * A SEPARATE MAP FROM {@see ACCEPTED_DIVERGENCE} BECAUSE IT ANSWERS A
     * DIFFERENT QUESTION, and merging them would make both rows lie. That map
     * says "these two bodies differ by one token and that is deliberate"; this
     * one says "these two bodies do not differ at all and their signatures do".
     * A name can legitimately be in both — with three copies, one pair can
     * disagree on a body and another on a signature.
     *
     * @var array<string,string>
     */
    private const ACCEPTED_SIGNATURE_DIVERGENCE = [
        'awaitPromise' =>
            'A fully-qualified parameter type against the imported short name. Same interface, '
            . 'two spellings, decided by whether the file already imports it — the signature '
            . 'twin of the `createAskHook` row above.',
        'block' =>
            'THE ROW THAT IS A REAL SEMANTIC DIFFERENCE AND THE REASON THIS MAP EXISTS: one '
            . 'copy gives the second parameter a default and the other requires it. The bodies '
            . 'are byte-identical, so every body-based check in this file compares them as one '
            . 'helper and reports nothing — which is exactly the hole E285 described. It is '
            .             'deliberate, and checked rather than assumed: PermissionsCommandTest passes no '
            . 'second argument at ANY of its call sites, so the default is the only value that '
            . 'copy ever uses, while PermissionGateReadOnlyInspectionTest passes one at every '
            . 'call site and at two of them passes a value that varies per iteration — a '
            . 'default there would be dead. If a third copy appears, give it the parameter its '
            . 'own suite needs and say so here.',
        'tool' =>
            'The GenerateImage suites for the two API dialects (the sdapi port and the '
            . 'crush-media W7 sglang port) build the tool with the identical fake-dial body '
            . 'and diverge in the signature on purpose, in both places at once. The transport '
            . 'parameter is a union in the sglang copy because its `server()` fixture returns '
            . 'the multipart transport that dialect speaks — a scalar `CallableSdTransport` '
            . 'there would not typecheck. The two trailing defaults steer each suite at its '
            . 'own dialect (sglang-diffusion family on :30001, the empty-settings sdapi family '
            . 'on :7860), and both are live: the sglang call sites omit the settings argument '
            . 'everywhere except the one door pin that overrides it to ComfyUi, while the '
            . 'sdapi call sites pass settings only when the case under test changes them.',
    ];

    /**
     * NO COPIED HELPER HAS DRIFTED IN ITS SIGNATURE ALONE without a row saying
     * so.
     *
     * WHY THIS IS NOT A WIDER {@see DRIFT_BOUND}, and the prescription it was
     * measured against said it should be. Folding the parameter list into the
     * divergence core was the obvious widening and it is the wrong one: every
     * promoted-property, default-value and type-spelling difference joins the
     * core, most real pairs go past the bound, and the body report LOSES pairs
     * it reports today. Measured on PHP 8.3.6 before writing this: gating on
     * body IDENTITY instead needs no bound at all, because two byte-identical
     * bodies are the same helper by this file's own definition, and it reports
     * two pairs — one a type spelling, one a defaulted parameter that no
     * body-based check in this file could ever see.
     */
    public function testNoCopiedHelperHasDriftedInItsSignatureAlone(): void
    {
        $this->assertTheSignatureReportIsAlive();

        $sources = [];
        foreach (self::everyTestFile() as $relative => $path) {
            $sources[$relative] = (string) file_get_contents($path);
        }

        [, , , , $signatureDrift] = self::driftReport($sources);

        $unrecorded = [];
        foreach ($signatureDrift as $name => $pairs) {
            if (isset(self::ACCEPTED_SIGNATURE_DIVERGENCE[$name])) {
                continue;
            }
            $unrecorded[] = $name . ': ' . implode('; ', $pairs);
        }

        self::assertSame(
            [],
            $unrecorded,
            'two files declare a private helper of the same name, their bodies are byte-'
                . 'identical, and their PARAMETER LISTS are not. Every other check in this file '
                . 'starts at the body\'s opening brace, so it compares these two as one helper '
                . 'and says nothing: an added parameter, a changed default or a widened type is '
                . 'invisible to all of them. Make the two copies agree — or extract the helper — '
                . 'or add the name to ACCEPTED_SIGNATURE_DIVERGENCE with the reason the '
                . 'difference is deliberate. The row is checked back against the tree, so it '
                . 'cannot become a rubber stamp.',
        );

        $overtaken = [];
        foreach (self::ACCEPTED_SIGNATURE_DIVERGENCE as $name => $reason) {
            self::assertNotSame('', trim($reason), $name . ' is accepted without a reason');

            if (!isset($signatureDrift[$name])) {
                $overtaken[] = $name;
            }
        }

        self::assertSame(
            [],
            $overtaken,
            'this name is recorded as a helper whose copies have identical bodies and different '
                . 'signatures, and they no longer do. Delete the row. AND IF YOU DID NOT TOUCH '
                . 'EITHER FILE THIS IS STILL NOT A BUG, for the reason the body map\'s own '
                . 'staleness check gives at length: the two files a row names routinely sit in '
                . 'two different lanes, and the fix here is a DATA edit rather than a change to '
                . 'either helper.',
        );
    }

    /**
     * KNOWN-ANSWER CONTROL FOR THE SIGNATURE REPORT, in the same test that uses
     * it to assert an absence.
     *
     * The positive is load-bearing (rule 15): a signature walk that returned
     * nothing, or one that never compared, satisfies "nothing drifted"
     * perfectly. The two negatives stop the predicate being stuck at yes — the
     * second especially, because a report that fired on every shared name would
     * be answered with exemptions.
     */
    private function assertTheSignatureReportIsAlive(): void
    {
        $original = <<<'PHP'
            <?php
            final class A
            {
                private function probe(string $device): bool
                {
                    return $device !== '';
                }
            }
            PHP;

        $defaulted = str_replace('string $device)', "string \$device = 'x')", $original);
        [, , , , $report] = self::driftReport(['a/A.php' => $original, 'b/B.php' => $defaulted]);
        self::assertArrayHasKey(
            'probe',
            $report,
            'two copies of one helper with identical bodies and a parameter default on only one '
                . 'were not reported. Until this passes, the absence asserted above is a '
                . 'statement about a walk that is not running.',
        );

        [, , , , $report] = self::driftReport(['a/A.php' => $original, 'b/B.php' => $original]);
        self::assertSame([], $report, 'two byte-identical copies were reported as signature drift');

        // RULE 14 FOR THE SIGNATURE HALF, and it needs its own input: the
        // truncated-body fixture in assertTheScannerIsAlive() trips the BODY
        // arm before the signature arm is ever reached, so dropping the
        // signature arm survives it. A declaration with no parameter list at
        // all is the shape that separates them — bodyOf() finds the brace and
        // returns a body, signatureOf() meets that same brace before any `(`
        // and cannot answer. Without this, a helper whose signature this walk
        // cannot read would be compared as though its parameter list were
        // empty, which is a hole shaped exactly like the next signature drift.
        $noParameterList = <<<'PHP'
            <?php
            final class G
            {
                private function probe { return 1; }
            }
            PHP;
        [, $unparseable] = self::driftReport(['g/G.php' => $noParameterList]);
        self::assertNotSame(
            [],
            $unparseable,
            'a declaration whose parameter list this scanner cannot find was accepted rather '
                . 'than reported, so its signature reaches the comparison as the empty list and '
                . 'any real divergence against it is silently cleared',
        );

        // A pair whose BODIES already differ belongs to the body report, not
        // this one, and reporting it in both would double every real drift.
        $bodyDrift = str_replace("!== ''", "=== ''", $original);
        [, , , , $report] = self::driftReport(['a/A.php' => $original, 'b/B.php' => $bodyDrift]);
        self::assertSame(
            [],
            $report,
            'a pair whose bodies differ was reported as signature drift, so every body drift '
                . 'will now be reported twice and the two maps will each be asked to carry it',
        );
    }

    /**
     * No same-named private helper has drifted without a row saying so.
     *
     * @return void
     */
    public function testNoCopiedTestHelperHasDriftedUnrecorded(): void
    {
        $this->assertTheScannerIsAlive();

        $sources = [];
        foreach (self::everyTestFile() as $relative => $path) {
            $sources[$relative] = (string) file_get_contents($path);
        }

        $this->assertNotSame([], $sources, 'no test file was read at all, so nothing was compared');

        [$drifted, $unparseable, $declarations, $cores] = self::driftReport($sources);
        [$drifted, , $unreadable] = self::partitionBySubject($drifted, $cores);

        $this->assertSame(
            [],
            $unreadable,
            'a reported pair could not be classified at all - its description could not be '
                . 'split back into two files, or it arrived without a divergence core. Such a '
                . 'pair is neither cleared nor reported, which is the one outcome this guard '
                . 'must never produce.',
        );

        // Rule 15: an assertion of `[]` below is worth nothing unless something
        // in the same test fails when the instrument stops producing. The
        // classifier is the newest moving part here and it SUBTRACTS, so a
        // classifier stuck at "everything is a subject spelling" would empty
        // the report and pass. This is the count that notices.
        $this->assertGreaterThan(
            0,
            \array_sum(\array_map('count', $drifted)),
            'not one private helper pair survived the subject-spelling classifier. Either every '
                . 'copied helper in the tree was consolidated at once, or the classifier is '
                . 'answering yes to everything - and an emptied report satisfies the '
                . '"nothing is unrecorded" assertion below perfectly.',
        );

        // RULE: A GUARD MUST GO RED ON WHAT IT CANNOT PARSE. A private
        // declaration whose name or whose closing brace this scanner cannot
        // find is not "clean" - it is a hole shaped exactly like the next
        // copied helper.
        $this->assertSame(
            [],
            $unparseable,
            'this scanner could not read a private method declaration, or could not place it - '
                . 'a body whose closing brace it cannot find, a declaration whose name it '
                . 'cannot read, or a second declaration of one name in one file, which the '
                . 'name => file => body report has nowhere to put. Either way it cannot say '
                . 'whether that helper has a twin anywhere. It is reported rather than skipped: '
                . 'a declaration silently dropped is a helper this guard has stopped covering, '
                . 'which is indistinguishable from one it has cleared.',
        );

        // The scan has to have found helpers at all, or "nothing drifted" is a
        // statement about a dead walk rather than about the tree.
        $this->assertGreaterThan(
            0,
            $declarations,
            'no private test helper was found anywhere under tests/ - the walk is dead',
        );

        $unrecorded = [];
        foreach ($drifted as $name => $pairs) {
            if (isset(self::ACCEPTED_DIVERGENCE[$name])) {
                continue;
            }
            $unrecorded[] = $name . ': ' . implode('; ', $pairs);
        }

        $this->assertSame(
            [],
            $unrecorded,
            'two files declare a private helper of the same name whose bodies agree except for '
                . 'one token. That is what a copied helper fixed in only one place looks like: '
                . 'the whole method matches and a single flag, literal or name does not, and '
                . 'both suites stay green because a private helper has no other reader. Either '
                . 'make the two copies agree - or extract the helper - or add the name to '
                . 'ACCEPTED_DIVERGENCE with the reason the difference is deliberate. The row '
                . 'is checked back against the tree, so it cannot become a rubber stamp.',
        );
    }

    /**
     * A row cannot outlive the divergence it was written for.
     *
     * Without this, {@see ACCEPTED_DIVERGENCE} decays into a list of helpers
     * somebody once looked at, and the check above keeps passing because a
     * stale row still matches the name. A row whose pair has been consolidated
     * means the copies are one helper now, and this is the one moment anybody
     * is likely to notice.
     */
    public function testEveryAcceptedDivergenceStillDescribesADriftedPair(): void
    {
        $this->assertTheScannerIsAlive();

        $sources = [];
        foreach (self::everyTestFile() as $relative => $path) {
            $sources[$relative] = (string) file_get_contents($path);
        }

        // BOTH WALKS, because a row may be written for either population.
        // WHAT THIS DID BEFORE: it read the `private` walk alone. WHAT IS TRUE
        // NOW: the public `test*` guard's own failure text offers a row in
        // ACCEPTED_DIVERGENCE as one of its two remedies, and with only the
        // private walk read here that advice could not be followed -- a row for
        // a public test method matched nothing, landed in $overtaken, and this
        // test then demanded its deletion. Two guards prescribing opposite
        // actions for one edit is worse than either rule on its own. WHY THIS
        // STILL EARNS ITS PLACE: a row must still die when its divergence does;
        // widening the population it is checked against is what makes that
        // true for every row rather than for the private ones only.
        [$drifted, , , $cores] = self::driftReport($sources);
        [$drifted, $subjectSpellings] = self::partitionBySubject($drifted, $cores);

        [$publicDrifted, , , $publicCores] = self::driftReport(
            $sources,
            [\T_PUBLIC],
            null,
            static fn (string $name): bool => \str_starts_with($name, 'test'),
        );
        [$publicDrifted, $publicSubjects] = self::partitionBySubject($publicDrifted, $publicCores);

        // Union. `+` keeps the left-hand entry on a name present in both, which
        // is all this needs: each map is only ever asked whether a name is IN
        // it.
        $drifted += $publicDrifted;
        $subjectSpellings += $publicSubjects;

        $overtaken = [];
        $classified = [];
        foreach (self::ACCEPTED_DIVERGENCE as $name => $reason) {
            $this->assertNotSame('', trim($reason), $name . ' is accepted without a reason');

            if (isset($drifted[$name])) {
                continue;
            }
            // A row whose every pair {@see isSubjectSpelling()} now explains is
            // not overtaken by a consolidation - it is overtaken by the
            // classifier, and it must go for a different reason and with
            // different advice. Kept apart so the message can say which.
            if (isset($subjectSpellings[$name])) {
                $classified[] = $name;

                continue;
            }
            $overtaken[] = $name;
        }

        $this->assertSame(
            [],
            $classified,
            'this name is recorded in ACCEPTED_DIVERGENCE, and every pair it names is now '
                . 'explained by isSubjectSpelling() instead - each copy differs only in naming '
                . 'the class its own file is about. The row is a licence keyed by name and the '
                . 'classifier is a property keyed by shape, so keeping both means the next '
                . 'helper of this shape still needs a row argued for it. DELETE THE ROW, and '
                . 'move anything its reason says that the classifier does not into the '
                . 'classifier\'s doc-block rather than dropping it.',
        );

        $this->assertSame(
            [],
            $overtaken,
            'this name is recorded in ACCEPTED_DIVERGENCE as a helper whose copies differ by '
                . 'one token, and they no longer do - the copies were consolidated, one was '
                . 'deleted, or the divergence grew past the bound. Delete the row. An accepted '
                . 'divergence that has been overtaken is how a helper silently stops being '
                . 'compared. '
                . 'AND IF YOU DID NOT TOUCH EITHER FILE, THIS IS STILL NOT A BUG. Ownership in '
                . 'this repo is by directory and a copied helper is not, so the two files a row '
                . 'names routinely sit in two different lanes: whichever lane edits one of them '
                . 'lands the change, and the row reds for whoever merges. Check `git log -p` for '
                . 'the helper in both files before assuming a defect - the fix is a DATA edit '
                . 'here (delete the row, or rewrite its reason for the divergence that is left), '
                . 'not a change to either helper. That the red arrives at all is the whole point '
                . 'of the map.',
        );
    }

    /**
     * NO COPIED TEST METHOD HAS DRIFTED UNRECORDED — the `public` half of this
     * file's subject, which until now it could not see at all.
     *
     * E481: THE ALPHABET WAS THE COVERAGE. Every check above runs the
     * `private` alphabet, and a test METHOD is public. A `testTryFromInvalid-
     * ReturnsNull()` copied from one enum's suite into another's and then
     * fixed in only one of them is the same defect as a copied private helper
     * and was invisible to every guard in this tree — more invisible, in fact,
     * because a private helper at least has one reader and a duplicated test
     * method has none.
     *
     * WHY `test*` AND NOT THE WHOLE `public` ALPHABET, measured rather than
     * argued — and measured by a TEST rather than by this sentence, in
     * {@see testTheWidePublicAlphabetIsUnreadableAndTheTestStarOneIsNot()}. The
     * whole alphabet cannot place a large number of the declarations it reads,
     * every one of them a name declared twice in one file by two anonymous test
     * doubles — so the wide run is a pile of reds about this scanner's
     * bookkeeping and nothing about drift, while the `test*` restriction places
     * everything it reads. Both halves of that are asserted there, and no count
     * is repeated here: the declaration total moves with every public method
     * added anywhere under `tests/`. It also brings in names that are not
     * helpers at all
     * ({@see complete}, {@see execute}, `name`, `description` and their
     * neighbours): interface methods that two test doubles both implement,
     * which is the same thing `setUp()` is in
     * {@see testWideningTheVisibilityAlphabetToProtectedAddsNoHelperAtAll()}
     * — a contract obligation, not a copy. Restricted to `test*` the scanner
     * reports ZERO unplaceable declarations, which is why that is the
     * population this guard runs and the wider one is recorded as a finding
     * rather than shipped.
     *
     * THE DAY THIS FILE SHOULD WIDEN FURTHER is the day the report keeps one
     * body per file per name AND anonymous-class declarations are attributed
     * to their enclosing anon class. Until then the wide alphabet cannot be
     * asked, and this test says so by measuring it rather than by asserting
     * it.
     */
    public function testNoCopiedTestMethodHasDriftedUnrecorded(): void
    {
        $this->assertTheScannerIsAlive();
        $this->assertTheSubjectClassifierIsAlive();

        $sources = [];
        foreach (self::everyTestFile() as $relative => $path) {
            $sources[$relative] = (string) file_get_contents($path);
        }

        $isTestMethod = static fn (string $name): bool => \str_starts_with($name, 'test');

        [$drifted, $unparseable, $declarations, $cores] = self::driftReport(
            $sources,
            [\T_PUBLIC],
            null,
            $isTestMethod,
        );

        $this->assertSame(
            [],
            $unparseable,
            'this scanner could not read or place a public method declaration. NOTE THE '
                . 'POPULATION: the name filter is applied AFTER readability, deliberately - a '
                . 'declaration this scanner could not read has no name to filter ON, and '
                . 'dropping it because it MIGHT have been out of scope is how a real hole gets '
                . 'called out of scope. So a public method that is NOT a test can be reported '
                . 'here, and the offender named below may well not begin with "test". It is '
                . 'reported rather than skipped for the same reason as in the private walk: a '
                . 'declaration silently dropped is a method this guard has stopped comparing, '
                . 'which is indistinguishable from one it has cleared.',
        );

        $this->assertGreaterThan(
            0,
            $declarations,
            'no public test method was found anywhere under tests/ - the walk is dead, and '
                . '"nothing drifted" is then a statement about the walk and not about the tree',
        );

        [$real, $subject, $unreadable] = self::partitionBySubject($drifted, $cores);

        $this->assertSame(
            [],
            $unreadable,
            'a reported pair could not be classified at all - neither cleared nor reported',
        );

        // RULE 15, AND THE REASON THIS ARM IS NOT DECORATION. The assertion
        // below is an absence, and the classifier SUBTRACTS from what it is an
        // absence over: a classifier stuck at yes empties the report and the
        // absence passes. Measured at the commit that added this test, the
        // tree carries pairs of exactly the shape the classifier exists for,
        // so if it stops finding any of them something has broken.
        $this->assertGreaterThan(
            0,
            \array_sum(\array_map('count', $subject)),
            'not one copied test method differing only in the class its own file tests was '
                . 'found. Those pairs are what this walk is mostly made of, so an empty '
                . 'classification means the walk or the classifier has stopped working - and '
                . 'either way the assertion below is measuring nothing.',
        );

        $unrecorded = [];
        foreach ($real as $name => $pairs) {
            if (isset(self::ACCEPTED_DIVERGENCE[$name])) {
                continue;
            }
            $unrecorded[] = $name . ': ' . implode('; ', $pairs);
        }

        $this->assertSame(
            [],
            $unrecorded,
            'two files declare a public test method of the same name whose bodies agree except '
                . 'for one token, and that token is NOT each file\'s own subject. That is a '
                . 'test copied from one suite into another and then fixed in only one of them: '
                . 'both files stay green, because a test method has no reader at all to notice '
                . 'the two have diverged. Either make the copies agree - or extract the shared '
                . 'assertion - or add the name to ACCEPTED_DIVERGENCE with the reason. Do not '
                . 'reach for a row before checking whether the differing token names the class '
                . 'under test; if it does, isSubjectSpelling() should already have cleared it '
                . 'and the classifier is what needs the fix.',
        );
    }

    /**
     * THE `test*` RESTRICTION IS A MEASUREMENT, NOT A SENTENCE.
     *
     * WHAT THIS SAID BEFORE, and it said it in prose only: that the
     * unrestricted `public` alphabet "reads 8,556 declarations and reports 520
     * it cannot place". WHAT IS TRUE NOW: nothing re-derived either number, and
     * the declaration count is a moving target — every commit adding a public
     * method anywhere under `tests/` changes it, and it had already moved twice
     * within the round that wrote it down. A justification nobody can check is
     * a justification nobody will check. WHY THIS STILL EARNS ITS PLACE: the
     * claim is load-bearing, since it is the entire reason this guard runs
     * `test*` instead of `public`, so it is asserted against the tree here and
     * the counts appear only in failure text, where they are generated at the
     * moment they are read.
     *
     * The SHAPE of the unplaceable declarations is asserted too, not merely
     * their number. "The wide run is noisy" would be satisfied by noise of any
     * kind; the specific claim is that every one of them is a name declared
     * twice in one file by two anonymous test doubles, which is a statement
     * about this scanner's bookkeeping rather than about drift — and that is
     * what makes widening a task for the scanner rather than a judgement call.
     */
    public function testTheWidePublicAlphabetIsUnreadableAndTheTestStarOneIsNot(): void
    {
        $sources = [];
        foreach (self::everyTestFile() as $relative => $path) {
            $sources[$relative] = (string) file_get_contents($path);
        }

        [, $wideUnparseable, $wideDeclarations] = self::driftReport($sources, [\T_PUBLIC]);
        [, $narrowUnparseable, $narrowDeclarations] = self::driftReport(
            $sources,
            [\T_PUBLIC],
            null,
            static fn (string $name): bool => \str_starts_with($name, 'test'),
        );

        // Liveness first: every assertion below is about counts, and a walk
        // that read nothing produces the most reassuring counts of all.
        $this->assertGreaterThan(
            0,
            $narrowDeclarations,
            'the test* walk read no declarations at all, so nothing below is a statement '
                . 'about this tree',
        );
        $this->assertGreaterThan(
            $narrowDeclarations,
            $wideDeclarations,
            'the unrestricted public alphabet read no more declarations than the test*-only '
                . 'one, which cannot be true while any test file has a public non-test method - '
                . 'the visibility argument is not reaching the scan',
        );

        $this->assertNotSame(
            [],
            $wideUnparseable,
            'the unrestricted public alphabet now places every declaration it reads. That is '
                . 'the day this guard should widen to it - see the doc-block on '
                . 'testNoCopiedTestMethodHasDriftedUnrecorded() - but confirm the scanner is '
                . 'still reporting before believing it, because a dead one reports exactly this',
        );

        $notDuplicates = [];
        foreach ($wideUnparseable as $problem) {
            if (!str_contains($problem, 'is declared twice in this file')) {
                $notDuplicates[] = $problem;
            }
        }
        $this->assertSame(
            [],
            $notDuplicates,
            'the wide public alphabet is unplaceable for a reason OTHER than a name declared '
                . 'twice in one file. The restriction to test* is justified by the unplaceable '
                . 'declarations all being this scanner\'s own bookkeeping; a different cause is '
                . 'a different argument and may well be a real defect. The wide run read '
                . $wideDeclarations . ' declarations and could not place '
                . \count($wideUnparseable) . '.',
        );

        $this->assertSame(
            [],
            $narrowUnparseable,
            'restricting the public alphabet to test* no longer produces a clean report - it '
                . 'read ' . $narrowDeclarations . ' declarations and could not place '
                . \count($narrowUnparseable) . '. That restriction is the only reason this '
                . 'guard can run the public half at all, so this is a change to what the guard '
                . 'covers and not a cosmetic failure.',
        );
    }

    /**
     * THE SUBJECT CLASSIFIER, PINNED IN BOTH POLARITIES.
     *
     * {@see isSubjectSpelling()} SUBTRACTS from every report it touches, and a
     * subtractor is the one kind of instrument a green suite cannot vouch for:
     * stuck at yes it empties three assertions of `[]` and they all pass. So it
     * is exercised here on cases whose answers are known before it is trusted
     * on the tree — a positive it must clear, and three negatives it must not,
     * each a different way the predicate could rot.
     */
    private function assertTheSubjectClassifierIsAlive(): void
    {
        $token = static fn (string $text): array => [\T_STRING . ':' . $text];

        // POSITIVE: each side names its own file's subject.
        $this->assertTrue(
            self::isSubjectSpelling(
                $token('Effort'),
                $token('TaskStatus'),
                'Agents/EffortTest.php',
                'Agents/TaskStatusTest.php',
            ),
            'the shape the classifier exists for was not recognised, so it is subtracting '
                . 'nothing and every report it filters is unfiltered',
        );

        // NEGATIVE, AND THE ONE THAT MATTERS: a helper naming the OTHER file's
        // subject is the copied-and-not-updated defect itself.
        $this->assertFalse(
            self::isSubjectSpelling(
                $token('TaskStatus'),
                $token('TaskStatus'),
                'Agents/EffortTest.php',
                'Agents/TaskStatusTest.php',
            ),
            'a copy that reflects the class the OTHER file is about was classified as naming '
                . 'its own subject. That is precisely a test copied and not updated, and the '
                . 'classifier would be hiding it',
        );

        // NEGATIVE: a differing token that is not a T_STRING at all.
        $this->assertFalse(
            self::isSubjectSpelling(
                [\T_LNUMBER . ':10'],
                [\T_LNUMBER . ':15'],
                'Agents/EffortTest.php',
                'Agents/TaskStatusTest.php',
            ),
            'a differing NUMBER was classified as a subject spelling - a changed bound, cap or '
                . 'timeout is a behaviour difference and must never be subtracted',
        );

        // NEGATIVE: more than one token on a side is not "the same helper
        // pointed elsewhere", whatever those tokens say.
        $this->assertFalse(
            self::isSubjectSpelling(
                [\T_STRING . ':Effort', \T_STRING . ':Effort'],
                $token('TaskStatus'),
                'Agents/EffortTest.php',
                'Agents/TaskStatusTest.php',
            ),
            'a two-token divergence was classified as a subject spelling',
        );

        // NEGATIVE, and the reason the predicate is not a substring test: a
        // single letter appears in almost every filename.
        $this->assertFalse(
            self::isSubjectSpelling(
                $token('t'),
                $token('t'),
                'Agents/EffortTest.php',
                'Agents/TaskStatusTest.php',
            ),
            'a one-letter token that merely occurs somewhere inside both filenames was '
                . 'classified as naming their subjects',
        );

        // NEGATIVE, AND THE ONE A PREFIX TEST GOT WRONG. `Task` is a real class
        // AND a prefix of `TaskStatus`, so a copy in TaskStatusTest reflecting
        // Task reads as "names its own subject" under any prefix rule -- while
        // being exactly the copied-and-not-updated defect. The families where
        // this bites are the specialised variants a test is copied FROM:
        // Agent/AgentManager, Team/TeamConfig, Task/TaskStatus.
        $this->assertFalse(
            self::isSubjectSpelling(
                $token('Effort'),
                $token('Task'),
                'Agents/EffortTest.php',
                'Agents/TaskStatusTest.php',
            ),
            'a copy in TaskStatusTest reflecting Task - the WRONG class, whose name merely '
                . 'begins the right one - was classified as naming its own subject. That is '
                . 'the defect this whole file exists to catch, cleared by its own classifier',
        );

        // POSITIVE, and the reason the rule is not simply `===`: a scenario-
        // suffixed file name has no type of its own, and the class it is about
        // is a proper prefix of it. This is the `maxStderrBytes` pair, which
        // used to need a prose row in ACCEPTED_DIVERGENCE.
        $this->assertTrue(
            self::isSubjectSpelling(
                $token('LspConnection'),
                $token('StdioMcpServer'),
                'LSP/LspConnectionStdinWedgeTest.php',
                'MCP/StdioMcpServerStderrDrainTest.php',
            ),
            'a scenario-suffixed test file naming the class it is actually about was NOT '
                . 'cleared, so retiring the maxStderrBytes row left a real pair reported as '
                . 'drift',
        );

        // THE TYPE SCAN IS ALIVE. Everything above rests on knowing which
        // subjects are declared types; a scan returning nothing would silently
        // relax the rule back to the prefix form that the negative above
        // exists to reject, and every assertion here would still pass except
        // that one. No count is asserted - a cardinality over src/ is wrong in
        // the next lane - only that it found something and can answer both ways.
        $types = self::declaredTypeNames();
        $this->assertNotSame([], $types, 'the src/ type scan found nothing, so every subject '
            . 'looks like a scenario description and the classifier has quietly relaxed to a '
            . 'prefix test');
        $this->assertArrayHasKey('TaskStatus', $types, 'the src/ type scan cannot see a class '
            . 'it must see for the negative above to mean anything');
        $this->assertArrayNotHasKey('LspConnectionStdinWedge', $types, 'a scenario description '
            . 'is being reported as a declared type, which would refuse the positive above');
    }

    /**
     * A HELPER WITH NO MODIFIER AT ALL IS PUBLIC, AND A THREE-KEYWORD ALPHABET
     * CANNOT SAY SO (E565).
     *
     * `carriesVisibility()` asks whether one of a list of keyword tokens sits
     * before the declaration. The one spelling it structurally cannot express
     * is the ABSENCE of a keyword — `function testFoo()`, which PHP means as
     * `public function testFoo()` — so a test method copied between two suites
     * and fixed in only one of them was invisible to T_PRIVATE, T_PROTECTED and
     * T_PUBLIC alike. That copied-and-half-fixed test method is this class's
     * own subject (E481), so the hole was in the arm added to close E481.
     *
     * IT IS UNTRIGGERED RATHER THAN LIVE, AND THAT IS WHY THIS TEST IS
     * SYNTHETIC. MEASURED on PHP 8.3.6 at the commit that added the arm: ZERO
     * named declarations anywhere under `tests/` carry no modifier. E363's
     * distinction applies exactly — a false-negative an empty population cannot
     * trigger is untriggered, not dead, and the honest answer to an unpinnable
     * clause is to make it pinnable rather than to write a paragraph excusing
     * it. The number is not asserted anywhere; it moves the day someone writes
     * one, and this test keeps answering.
     *
     * BOTH POLARITIES, because an arm that answers PUBLIC to everything is a
     * different defect from one that answers PUBLIC to nothing: the same pair
     * must be FOUND under a public alphabet and ABSENT under a private one.
     *
     * AND THE CLOSURE CONTROL, which is the mistake this fix made on its first
     * attempt and is worth a permanent reader. An anonymous function carries no
     * modifier either. With the visibility question asked before the name is
     * read, "absence means public" files every ANONYMOUS `function` in the
     * suite as a declaration whose name cannot be read — hundreds of rows, all
     * of them noise. The name is read first now, and the anonymous-function
     * discriminator asks `carriesVisibility()` about EXPLICIT keywords only.
     *
     * TWO CORRECTIONS TO HOW THAT USED TO BE WRITTEN, both measured. It said
     * "every closure", and an ARROW function is not in this population at all:
     * `fn` lexes as `T_FN`, and the walk below selects `T_FUNCTION`, so an
     * arrow never reaches it in either token order. And it carried the count as
     * a digit, which is a cardinality over `tests/` in prose and moves the day
     * any lane adds a closure (rule 18). Derive it instead: swap the two blocks
     * in {@see declarationsIn()} and read the `unparseable` list the public
     * alphabet returns.
     */
    public function testAnImplicitlyPublicHelperIsScannedAsPublic(): void
    {
        $bodyA = "{ \$x = 1; return \$x; }";
        $bodyB = "{ \$x = 2; return \$x; }";

        $sources = [
            'a/A.php' => "<?php\nclass A { public function testCopied() " . $bodyA . " }\n",
            'b/B.php' => "<?php\nclass B { function testCopied() " . $bodyB . " }\n",
        ];

        [$drifted, $unparseable] = self::driftReport($sources, [\T_PUBLIC]);
        $this->assertSame(
            [],
            $unparseable,
            'the implicitly-public declaration was reported as unreadable rather than scanned',
        );
        $this->assertArrayHasKey(
            'testCopied',
            $drifted,
            'a test method written WITHOUT a visibility modifier - which PHP means as public - '
                . 'was invisible to a public alphabet. The spelling of this one is the ABSENCE '
                . 'of a keyword, so no list of keywords can express it (E565)',
        );

        // THE OTHER POLARITY, AND BOTH SIDES OF THE PAIR MUST BE IMPLICIT FOR
        // IT TO SEE ANYTHING. The first version of this row reused $sources
        // above, whose A.php is EXPLICITLY public — so an arm answering yes to
        // every alphabet still matched only B.php, one declaration is not a
        // pair, and the report came back empty for the wrong reason. Measured:
        // the mutation making absence answer every alphabet SURVIVED that row
        // and is KILLED by this one (rule 2 — the window, not the mutation).
        $bothImplicit = [
            'a/A.php' => "<?php\nclass A { function testCopied() " . $bodyA . " }\n",
            'b/B.php' => "<?php\nclass B { function testCopied() " . $bodyB . " }\n",
        ];
        [$publicPair] = self::driftReport($bothImplicit, [\T_PUBLIC]);
        $this->assertArrayHasKey(
            'testCopied',
            $publicPair,
            'two implicitly-public copies of one test method are not a pair, so the row below '
                . 'asserts an emptiness that has nothing to do with the alphabet',
        );

        [$privateDrifted] = self::driftReport($bothImplicit, [\T_PRIVATE]);
        $this->assertSame(
            [],
            array_keys($privateDrifted),
            'an implicitly-public declaration answered a PRIVATE alphabet, so the arm is '
                . 'answering yes to every question rather than naming one visibility',
        );

        // AND ONE MORE: an EXPLICIT modifier still decides. A private helper is
        // not dragged in by the public alphabet.
        [$explicit] = self::driftReport(
            [
                'a/A.php' => "<?php\nclass A { private function copied() " . $bodyA . " }\n",
                'b/B.php' => "<?php\nclass B { private function copied() " . $bodyB . " }\n",
            ],
            [\T_PUBLIC],
        );
        $this->assertSame([], array_keys($explicit), 'an explicitly private helper answered the public alphabet');

        // THE CLOSURE CONTROL. Anonymous functions carry no modifier and are
        // not declarations; asking about visibility before reading the name
        // files all of them as unreadable.
        $closures = "<?php\nclass C { public function testA() { \$f = function () { return 1; }; \$g = fn () => 2; return [\$f, \$g]; } }\n";
        [, $closureUnparseable] = self::driftReport(['c/C.php' => $closures], [\T_PUBLIC]);
        $this->assertSame(
            [],
            $closureUnparseable,
            'a closure was filed as a declaration whose name could not be read. An anonymous '
                . 'function has no modifier for the same reason a bare `function foo()` has '
                . 'none, and the two are told apart by reading the NAME first',
        );
    }

    /**
     * EVERY SPELLING OF A DECLARATION NAME, AND THE ONE SHAPE THAT MUST STILL
     * BE REFUSED.
     *
     * The name walk in {@see declarationsIn()} used to accept exactly one
     * spelling — a `T_STRING` immediately after `function` — and two real
     * spellings fell outside it, in opposite and both bad ways:
     *
     *   * A BY-REFERENCE declaration. Measured through that method on PHP
     *     8.3.6 before the fix: `public function &byRef()` was filed as a
     *     declaration whose name could not be read, and the implicitly-public
     *     `function &byRef()` produced NO ROW AT ALL. The second is E565's own
     *     defect surviving inside E565's own fix — an absent modifier, made
     *     invisible again by an ampersand.
     *   * A RESERVED WORD used as a method name, legal since PHP 7.0 and
     *     lexed as the keyword rather than as `T_STRING`. THIRTY in this
     *     package, twenty-two of them `::new()`, which this repo's conventions
     *     mandate as the default root factory for every class — so the
     *     population is not an accident and is not going to shrink.
     *
     * RULE 15 / RULE 25: EVERY ROW BELOW THAT EXPECTS AN EMPTY `unparseable`
     * HAS A POSITIVE HALF IN THE SAME TEST. The truncated source at the end
     * must still be REPORTED, so "nothing was unreadable" is a statement about
     * the sources rather than about a branch that has stopped reporting. That
     * row is also the only pin on the unreadable-name branch itself: with it
     * absent, collapsing the anonymous-function discriminator to a bare
     * `if ($name === null) { continue; }` — which silently drops every
     * declaration this scanner cannot name — left the whole class green.
     */
    public function testTheNameWalkReadsEverySpellingOfADeclarationName(): void
    {
        $bodyA = '{ $x = 1; return $x; }';
        $bodyB = '{ $x = 2; return $x; }';

        // (1) BY REFERENCE, EXPLICITLY PUBLIC.
        [$byRef, $byRefUnparseable] = self::driftReport(
            [
                'a/A.php' => "<?php\nclass A { public function &copied(): array " . $bodyA . " }\n",
                'b/B.php' => "<?php\nclass B { public function &copied(): array " . $bodyB . " }\n",
            ],
            [\T_PUBLIC],
        );
        $this->assertSame(
            [],
            $byRefUnparseable,
            'a by-reference declaration was filed as one whose name cannot be read. The `&` sits '
                . 'between `function` and the name and is not the end of it',
        );
        $this->assertArrayHasKey(
            'copied',
            $byRef,
            'a by-reference helper copied into two files and drifted was not compared at all',
        );

        // (2) BY REFERENCE AND IMPLICITLY PUBLIC — E565's spelling wearing an
        // ampersand, which is the combination that was silently dropped.
        [$bare, $bareUnparseable] = self::driftReport(
            [
                'a/A.php' => "<?php\nclass A { function &copied(): array " . $bodyA . " }\n",
                'b/B.php' => "<?php\nclass B { function &copied(): array " . $bodyB . " }\n",
            ],
            [\T_PUBLIC],
        );
        $this->assertSame([], $bareUnparseable, 'an implicitly-public by-reference declaration was unreadable');
        $this->assertArrayHasKey(
            'copied',
            $bare,
            'a helper written with NEITHER a visibility keyword NOR a `T_STRING` name was '
                . 'invisible to this scanner. Both halves of that spelling are absences, and an '
                . 'alphabet made of keywords and token ids cannot express either',
        );

        // (3) A RESERVED WORD AS THE NAME, in the private alphabet this
        // guard's main census runs. `match` lexes as `T_MATCH`.
        [$reserved, $reservedUnparseable] = self::driftReport([
            'a/A.php' => "<?php\nclass A { private function match(): int " . $bodyA . " }\n",
            'b/B.php' => "<?php\nclass B { private function match(): int " . $bodyB . " }\n",
        ]);
        $this->assertSame(
            [],
            $reservedUnparseable,
            'a method named with a reserved word was filed as unreadable. PHP has allowed that '
                . 'since 7.0 and hands the name back as the KEYWORD token, so a check on '
                . '`T_STRING` selects only the names that happen not to collide with one',
        );
        $this->assertArrayHasKey('match', $reserved, 'a drifted helper named `match` was not compared');

        // (4) AND THE CLOSURES ARE STILL CLOSURES. Stepping over `&` must not
        // turn an anonymous by-reference function into a declaration.
        [, $closureUnparseable] = self::driftReport(
            ['c/C.php' => "<?php\nclass C { public function testA() { \$f = function &() { \$x = 1; return \$x; }; return \$f; } }\n"],
            [\T_PUBLIC],
        );
        $this->assertSame(
            [],
            $closureUnparseable,
            'an anonymous BY-REFERENCE function was filed as a declaration whose name cannot be '
                . 'read. `function &()` is a closure exactly as `function ()` is',
        );

        // (5) RULE 14, AND THE POSITIVE HALF OF ALL FOUR ROWS ABOVE. A source
        // this scanner genuinely cannot name must be REPORTED. Post-fix the
        // only shape that reaches it is a truncated declaration, which is a
        // real thing a file on disk can be.
        [, $truncatedUnparseable] = self::driftReport(['d/D.php' => "<?php\nclass D {\n    private function "]);
        $this->assertNotSame(
            [],
            $truncatedUnparseable,
            'a declaration carrying an explicit visibility keyword whose name this scanner '
                . 'cannot read was silently skipped instead of reported. That is the branch the '
                . 'anonymous-function discriminator exists to protect: without it every '
                . 'unnameable declaration is dropped, and a helper dropped is indistinguishable '
                . 'from a helper cleared',
        );

        // (6) WHICH OF THE TWO AMPERSAND SPELLINGS IS DOING THE WORK, DERIVED
        // FROM THE RUNNING INTERPRETER RATHER THAN ASSERTED IN PROSE. On this
        // PHP the `&` after `function` is an ARRAY token, so the text arm is
        // the live one and the bare-string disjunct beside it is dormant —
        // mutation-checked, removing the string spelling alone leaves this
        // class green and removing the array spelling alone reds it. The
        // dormant half stays for the reason the same shape stays in
        // {@see bodyOf()}: it costs one comparison and it is what makes this
        // walk correct on the PHP versions where the lexer answered the other
        // way. This row is what stops that being a belief — the day the
        // interpreter changes its mind, it reds and names the disjunct to
        // swap.
        $ampersand = null;
        $probe = \token_get_all('<?php class A { public function &b() {} }');
        foreach ($probe as $index => $token) {
            if (\is_array($token) && $token[0] === \T_FUNCTION) {
                $ampersand = $probe[$index + 2];

                break;
            }
        }
        $this->assertIsArray(
            $ampersand,
            'the `&` between `function` and a by-reference name is no longer an array token on '
                . 'this PHP, so the LIVE disjunct in the name walk is now the bare-string one '
                . 'and the array-token comparison beside it has become the dormant half. Swap '
                . 'which of the two this test calls dormant; do not delete either',
        );
        $this->assertSame('&', $ampersand[1], 'the token after `function` in a by-reference declaration is not the ampersand at all');
    }

    /**
     * WIDENING THE VISIBILITY ALPHABET TO `protected` ADDS NO HELPER AT ALL,
     * ONLY PHPUnit'S OWN LIFECYCLE HOOKS - and that is the argument for the
     * restriction, standing where a sentence asserting it used to.
     *
     * RULE: AN ALPHABET IS COVERAGE, and one chosen to match the cases already
     * known reports zero for everything it cannot express. The only honest way
     * to defend a narrow one is to run the WIDE one through the same report and
     * show what it brings in - so the defence moves when the tree does, instead
     * of being re-read as still true.
     *
     * WHAT THE WIDE ALPHABET BRINGS IN, derived rather than written down: pairs
     * whose name is a protected method PHPUnit declares on
     * {@see \PHPUnit\Framework\TestCase} itself. Two classes that both
     * override `setUp()` have not copied a helper, they have implemented the
     * same framework hook, and their bodies differing by one temp-name literal
     * is the framework working as designed. The hook roster is read off the
     * framework rather than listed here, so a PHPUnit upgrade that adds a hook
     * cannot turn this red for the wrong reason.
     *
     * THE DAY THIS REDS IS THE DAY THE RESTRICTION SHOULD GO. A protected name
     * that is NOT a framework hook, one token apart across two files, is this
     * file's own subject wearing a different modifier - so the message says to
     * widen the alphabet, not to exempt the name.
     *
     * THE PAIR COUNT BELOW IS NOT DECORATION, AND THE REASON IS NOT THE ONE
     * THIS PARAGRAPH FIRST GAVE. It claimed to be the assertion a dead report
     * cannot satisfy; measured, a {@see driftReport()} stubbed to return no
     * drift is caught by {@see assertTheScannerIsAlive()} three assertions
     * earlier, so that was a claim about the wrong failure. What the count
     * really covers is the hole in the assertion above it: an EMPTY wide report
     * satisfies "no name here is a non-hook" perfectly. Measured both ways -
     * with the alphabet parameter neutralised so the wide run yields nothing,
     * the diff assertion passes and only the count reds; with the count deleted,
     * the whole file stays green on that mutation. Rule 15, one level down: an
     * assertion of `[]` needs something in the same test that fails when the
     * instrument stops producing.
     */
    public function testWideningTheVisibilityAlphabetToProtectedAddsNoHelperAtAll(): void
    {
        $this->assertTheScannerIsAlive();

        $sources = [];
        foreach (self::everyTestFile() as $relative => $path) {
            $sources[$relative] = (string) file_get_contents($path);
        }

        [$narrow] = self::driftReport($sources);
        [$wide] = self::driftReport($sources, [\T_PROTECTED]);

        $hooks = [];
        foreach ((new \ReflectionClass(TestCase::class))->getMethods(\ReflectionMethod::IS_PROTECTED) as $method) {
            $hooks[] = $method->getName();
        }
        sort($hooks);

        $this->assertNotSame(
            [],
            $hooks,
            'PHPUnit\'s TestCase declares no protected method any more, so there is no roster '
                . 'to tell a framework hook from a copied helper and this comparison has lost '
                . 'its meaning. Re-derive the roster before trusting the assertion below',
        );

        $this->assertSame(
            [],
            array_values(array_diff(array_keys($wide), $hooks)),
            'a PROTECTED helper that is not a PHPUnit lifecycle hook is one token apart across '
                . 'two files. That is exactly what this file exists to catch, wearing a '
                . 'different modifier, and the guard is not looking at it: the real checks run '
                . 'the private alphabet only. THE FIX IS TO WIDEN THE ALPHABET - add T_PROTECTED '
                . 'to driftReport()\'s default and argue the rows the wide run brings with it - '
                . 'and to rewrite the PROTECTED AND PUBLIC HELPERS bullet on this class, whose '
                . 'whole argument is that this list stays empty. Do NOT exempt the name here; '
                . 'this test is the measurement the restriction rests on, not a roster of '
                . 'allowed protected helpers.',
        );

        $count = static fn (array $report): int => array_sum(array_map('count', $report));

        $this->assertGreaterThan(
            $count($narrow),
            $count($wide),
            'the wide alphabet no longer brings in more pairs than the narrow one. Either the '
                . 'framework hooks stopped diverging across the suite - in which case the '
                . '"widening would be answered with exemptions" half of the argument is gone '
                . 'and the bullet needs rewriting - or the report is returning nothing at all, '
                . 'which empties both sides and is the failure this comparison is shaped to '
                . 'catch',
        );
    }

    /**
     * WHAT A SECOND TOKEN OF SLACK BRINGS IN IS A RECEIVER SPELLING AND
     * NOTHING ELSE — derived from the tree, in the shape E287 established for
     * the visibility alphabet.
     *
     * WHAT THE CLASS DOC-BLOCK SAID: "sampled on PHP 8.3.6 those are mostly
     * `self::` against `$this->`, which is noise, but nothing here proves they
     * all are". WHAT IS TRUE NOW: the sample is gone and the whole population
     * is checked, every run, by a PREDICATE rather than a roster of names — a
     * roster would have to be re-argued at every merge, and a count taken in a
     * lane worktree is void at the next one. WHY THE RESTRICTION STILL EARNS
     * ITS PLACE: {@see DRIFT_BOUND} stays at one because everything two brings
     * in is how a file spells its own receiver, and the day that stops being
     * true this test names the pair and says to widen the bound.
     *
     * IT ALREADY PAID FOR ITSELF ONCE. The first run of this measurement
     * reported a fourth name that was NOT a receiver spelling:
     * `significantTokens()`, where one copy dropped `T_WHITESPACE` and the
     * copy it came from did not — and the copy that did not fed a walk that
     * reads the neighbours of a `::` BY INDEX, so a spaced call was skipped
     * before it was examined and an "there is no indirect call" assertion was
     * an assertion about the unspaced spelling alone. Bound one could not see
     * it. That is the whole argument for measuring rather than sampling.
     */
    public function testRelaxingTheBoundToTwoTokensBringsInOnlyAReceiverSpelling(): void
    {
        $this->assertTheScannerIsAlive();

        $sources = [];
        foreach (self::everyTestFile() as $relative => $path) {
            $sources[$relative] = (string) file_get_contents($path);
        }

        [$narrow] = self::driftReport($sources);
        [$wide, , , $wideCores] = self::driftReport($sources, [\T_PRIVATE], self::DRIFT_BOUND + 1);

        [$unargued, $wideOnly] = self::unarguedWideDivergences(
            $narrow,
            $wide,
            $wideCores,
            self::ACCEPTED_WIDE_DIVERGENCE,
        );

        self::assertSame(
            [],
            $unargued,
            'relaxing the bound by one token brings in a pair whose divergence is NOT how the '
                . 'two files spell their receiver. That is a copied helper two edits apart, '
                . 'which is this file\'s own subject sitting just outside its bound and '
                . 'invisible to every check above. Read the pair: if it is a real drift, fix it '
                . 'or record it in ACCEPTED_WIDE_DIVERGENCE with the reason, and if the shape '
                . 'recurs, raise DRIFT_BOUND and argue the rows the wide run brings with it. Do '
                . 'NOT add the name to ACCEPTED_DIVERGENCE — that map is checked against the '
                . 'NARROW report and a bound-two pair is not in it, so the row would be stale on '
                . 'arrival.',
        );

        // The reverse direction, as with every map in this file: a row whose
        // pair has been fixed or consolidated describes nothing and must go.
        self::assertSame(
            [],
            self::staleWideDivergenceRows(self::ACCEPTED_WIDE_DIVERGENCE, $wideOnly),
            'an ACCEPTED_WIDE_DIVERGENCE row whose copy no longer has a wide-only, non-receiver '
                . 'pair in the tree. The copies have been consolidated or brought back into '
                . 'line, so the row is history and must be deleted rather than kept.',
        );

        // RULE 15, ONE LEVEL DOWN (E228): the assertion above is an absence, and
        // an EMPTY wide report satisfies it perfectly. This is the component
        // that fails when the bound parameter stops doing anything.
        $count = static fn (array $report): int => array_sum(array_map('count', $report));

        self::assertGreaterThan(
            $count($narrow),
            $count($wide),
            'the wider bound no longer brings in more pairs than the narrow one, so either the '
                . 'bound parameter has stopped being honoured — in which case the assertion '
                . 'above is measuring nothing — or every pair in this suite is now exactly one '
                . 'token apart, which would be a fact worth writing down rather than a green',
        );
    }

    /**
     * The wide-only, non-receiver pairs that no ACCEPTED_WIDE_DIVERGENCE row
     * argues, and every copy that appears in a wide-only pair.
     *
     * A pair is argued only by a row for its own helper name that names one of
     * the pair's two files. Matching on the name alone is what this used to do,
     * and it let one row silence every copy of `remove()`: a divergence in
     * ApplyPatchTest::remove() would be filed under SessionHostCommandsTest's
     * reason without anybody having argued it.
     *
     * @param array<string,mixed>                                       $narrow
     * @param array<string,list<string>>                                $wide       name => pair descriptions, parallel to $wideCores
     * @param array<string,list<array{list<string>,list<string>}>>      $wideCores
     * @param array<string,array<string,string>>                        $accepted
     *
     * @return array{list<string>,array<string,array<string,true>>}
     *         unargued pair descriptions, and name => file => true for every
     *         file that sits in a wide-only, non-receiver pair
     */
    private static function unarguedWideDivergences(array $narrow, array $wide, array $wideCores, array $accepted): array
    {
        $unargued = [];
        $wideOnly = [];

        foreach ($wideCores as $name => $pairs) {
            if (isset($narrow[$name])) {
                continue;
            }
            foreach ($pairs as $index => [$left, $right]) {
                if (self::isReceiverSpelling($left) && self::isReceiverSpelling($right)) {
                    continue;
                }

                // The description names both files, which is what a reader of a
                // red needs to find the copy that has drifted.
                $description = $name . ': ' . ($wide[$name][$index] ?? 'no description');
                $files = self::filesOf($wide[$name][$index] ?? '');
                if ($files === null) {
                    // Fail closed: a pair whose files cannot be read cannot be argued.
                    $unargued[] = $description;

                    continue;
                }
                foreach ($files as $file) {
                    $wideOnly[$name][$file] = true;
                }

                if (isset($accepted[$name][$files[0]]) || isset($accepted[$name][$files[1]])) {
                    continue;
                }
                $unargued[] = $description;
            }
        }

        return [$unargued, $wideOnly];
    }

    /**
     * Rows of ACCEPTED_WIDE_DIVERGENCE whose copy is in no wide-only pair.
     *
     * @param array<string,array<string,string>> $accepted
     * @param array<string,array<string,true>>   $wideOnly
     *
     * @return list<string>
     */
    private static function staleWideDivergenceRows(array $accepted, array $wideOnly): array
    {
        $stale = [];
        foreach ($accepted as $name => $rows) {
            foreach (array_keys($rows) as $file) {
                if (!isset($wideOnly[$name][$file])) {
                    $stale[] = $name . ' @ ' . $file;
                }
            }
        }

        return $stale;
    }

    /**
     * A ROW ARGUES ONE COPY, NOT A WHOLE HELPER NAME. Two copies of `remove()`
     * here diverge from the third by the same two non-receiver tokens. Only the
     * copy that the row names may be silenced; the other pair must come back
     * unargued, because a row keyed by name alone would have accepted it.
     */
    public function testAWideRowArguesOnlyTheCopyItNames(): void
    {
        $base = <<<'PHP'
            <?php
            final class A
            {
                private function remove(string $path): void
                {
                    $slack = -1;
                    unlink($path);
                }
            }
            PHP;
        $drifted = str_replace('= -1;', '= +2;', $base);

        $sources = [
            'Host/SessionHostCommandsTest.php' => $drifted,
            'Tools/ApplyPatchTest.php' => $base,
            'Chat/OtherTest.php' => $drifted,
        ];

        [$narrow] = self::driftReport($sources);
        [$wide, , , $wideCores] = self::driftReport($sources, [\T_PRIVATE], self::DRIFT_BOUND + 1);

        $accepted = ['remove' => ['Host/SessionHostCommandsTest.php' => 'the argued copy']];
        [$unargued, $wideOnly] = self::unarguedWideDivergences($narrow, $wide, $wideCores, $accepted);

        self::assertCount(
            1,
            $unargued,
            'the pair that names the argued copy was not accepted, or the pair that names neither '
                . 'file was silenced by a row for the same helper name',
        );
        self::assertStringContainsString('Tools/ApplyPatchTest.php', $unargued[0]);
        self::assertStringContainsString('Chat/OtherTest.php', $unargued[0]);
        self::assertSame([], self::staleWideDivergenceRows($accepted, $wideOnly));

        // The reverse check names a row whose copy sits in no wide-only pair.
        self::assertSame(
            ['remove @ Chat/GoneTest.php'],
            self::staleWideDivergenceRows(['remove' => ['Chat/GoneTest.php' => 'gone']], $wideOnly),
        );
    }

    /**
     * KNOWN-ANSWER CONTROL FOR THE BOUND PARAMETER, because the measurement
     * above is a negative and a bound that silently ignored its argument would
     * satisfy it.
     *
     * The fixture is a two-token divergence that is NOT a receiver spelling, so
     * it must be absent at bound one and present at bound two. Both directions
     * matter: absent at both means the parameter is dead, present at both means
     * the narrow report is not narrow.
     */
    public function testTheBoundParameterReallyChangesWhatIsReported(): void
    {
        $original = <<<'PHP'
            <?php
            final class A
            {
                private function probe(string $device): bool
                {
                    $slack = -1;

                    return str_contains((string) shell_exec('stty -F ' . $device), '-icanon')
                        && $slack < 0;
                }
            }
            PHP;

        // TWO CONTIGUOUS tokens per side, and neither is a receiver: the sign
        // and the magnitude of one literal. Contiguity matters — divergenceCore
        // trims the common prefix and suffix, so two edits in DIFFERENT places
        // give a core spanning everything between them, which is a far wider
        // divergence than the bound this fixture is built to probe.
        $drifted = str_replace('= -1;', '= +2;', $original);

        $sources = ['a/A.php' => $original, 'b/B.php' => $drifted];

        [$atOne] = self::driftReport($sources, [\T_PRIVATE], 1);
        self::assertArrayNotHasKey('probe', $atOne, 'a two-token divergence was reported at a bound of one');

        [$atTwo, , , $cores] = self::driftReport($sources, [\T_PRIVATE], 2);
        self::assertArrayHasKey('probe', $atTwo, 'a two-token divergence was not reported at a bound of two, '
            . 'so the bound argument is not reaching the comparison and the measurement beside '
            . 'this fixture is a statement about a constant');

        self::assertFalse(
            self::isReceiverSpelling($cores['probe'][0][0]),
            'the fixture meant to be a NON-receiver divergence is classified as a receiver one, '
                . 'so the predicate the measurement rests on would pass it either way',
        );
    }

    /**
     * Whether a divergence core is nothing but how one file spells the receiver
     * of a call.
     *
     * THE FOUR SPELLINGS ARE THE LANGUAGE'S, not a list of what the tree
     * happens to contain: an instance receiver is `$this` with `->`, and a
     * scoped one is `self`, `static` or `parent` with `::`. A core that is one
     * of those, opposite a core that is another, is the same call written two
     * ways. Anything else is a difference in what the code DOES.
     *
     * An EMPTY core is a receiver spelling too, and deliberately: it is the
     * side of a pair where the receiver is simply absent — `foo()` against
     * `self::foo()` — which is the third way the same call gets written.
     *
     * @param list<string> $core normalised `id:text` tokens
     */
    private static function isReceiverSpelling(array $core): bool
    {
        $text = [];
        foreach ($core as $token) {
            $at = strpos($token, ':');
            $text[] = $at === false ? $token : substr($token, $at + 1);
        }

        return \in_array($text, [
            [],
            ['$this', '->'],
            ['self', '::'],
            ['static', '::'],
            ['parent', '::'],
        ], true);
    }

    /**
     * THE SUBJECT OF A TEST FILE: its basename with a trailing `Test` removed.
     *
     * Derived from the path rather than from a roster, so it moves when a file
     * is renamed and cannot go stale in the way a written-down list of pairs
     * would.
     */
    private static function subjectOf(string $relative): string
    {
        return (string) \preg_replace('/Test$/', '', \basename($relative, '.php'));
    }

    /**
     * TWO COPIES OF ONE HELPER THAT DIFFER ONLY IN NAMING THEIR OWN FILE'S
     * SUBJECT ARE NOT DRIFT — they are the same helper pointed at the class
     * each file is about.
     *
     * WHAT THE TREE SAID BEFORE THIS PREDICATE EXISTED, kept because deleting
     * the reasoning is how the next reader deletes the guard. An
     * `ACCEPTED_DIVERGENCE` row for `maxStderrBytes` stood here and read, in
     * part: *"the differing token is the CLASS the constant is read off: one
     * copy reflects on `LspConnection::MAX_STDERR_BYTES`, the other on
     * `\SugarCraft\McpClient\StdioMcpServer::MAX_STDERR_BYTES`, and each is the class its own file is
     * about. Making the two agree would be the bug."* WHAT IS TRUE NOW: that
     * sentence was correct about the code and wrong about where the fix
     * belonged. A row is a licence keyed by NAME, so it excuses that helper
     * for ever and excuses nothing else; the property it was really describing
     * — *each copy names its own subject* — is checkable, and once checked it
     * covers every helper of that shape without anybody arguing a row. WHY
     * THIS STILL EARNS ITS PLACE: the row's closing advice ("if a third stdio
     * class grows one, give it the same helper against its own constant")
     * needed a human to follow it. This predicate simply answers yes for the
     * third one.
     *
     * AND IT IS WHAT MAKES THE `public` ALPHABET AFFORDABLE, which is the
     * second half of the argument. Measured on PHP 8.3.6 over `tests/` at the
     * commit that added this: with the `test*` population scanned and this
     * predicate NOT applied, 12 names and 54 pairs are reported, each differing
     * in a single token naming the class its own file tests. MOST are
     * `tryFrom`/`from` enum tests — but NOT all of them, and the sentence here
     * used to say otherwise. Seven of the 54 are ordinary behavioural tests
     * duplicated across two suites ({@see testEvent} across two hook suites,
     * two `completeAsync` tests across two backend suites, two timeout-bound
     * tests across two config suites, and a constructor test across two parser
     * suites), which strengthens the case for the predicate rather than
     * weakening it: the shape is not peculiar to enums. Answering these with 12
     * prose rows would have been 12 licences bought to close one hole — and the
     * next test copied into the tree would have needed a thirteenth.
     *
     * EACH SIDE'S TOKEN MUST NAME ITS OWN FILE'S SUBJECT, and how strictly that
     * is enforced is {@see namesItsOwnSubject()}'s problem rather than this
     * one's -- see there for why an exact match is required of a subject that
     * is itself a declared type and a prefix is allowed of one that is not.
     * Reflecting the WRONG class is precisely the copied-and-not-updated defect
     * this file exists for, so the asymmetry is the point; an earlier prefix-
     * only form claimed that asymmetry and did not deliver it.
     *
     * @param list<string> $leftCore  normalised `id:text` tokens
     * @param list<string> $rightCore normalised `id:text` tokens
     */
    private static function isSubjectSpelling(
        array $leftCore,
        array $rightCore,
        string $leftFile,
        string $rightFile,
    ): bool {
        $names = static function (array $core): ?string {
            if (\count($core) !== 1) {
                return null;
            }
            $at = \strpos($core[0], ':');
            if ($at === false || (int) \substr($core[0], 0, $at) !== \T_STRING) {
                return null;
            }
            $text = \substr($core[0], $at + 1);

            return $text === '' ? null : $text;
        };

        $left = $names($leftCore);
        $right = $names($rightCore);
        if ($left === null || $right === null) {
            return false;
        }

        return self::namesItsOwnSubject(self::subjectOf($leftFile), $left)
            && self::namesItsOwnSubject(self::subjectOf($rightFile), $right);
    }

    /**
     * Does $token name the class $subject's file is ABOUT?
     *
     * EXACT, EXCEPT FOR SCENARIO-SUFFIXED FILE NAMES, and the exception is the
     * whole difficulty. `TaskStatusTest` is about `TaskStatus`, so its token
     * must be `TaskStatus`. But `LspConnectionStdinWedgeTest` is about
     * `LspConnection` -- the rest of the name says which scenario, not which
     * class -- so demanding an exact match there would report a pair that is
     * not drift.
     *
     * WHAT THIS SAID BEFORE, kept because deleting the reasoning is how the
     * next reader deletes the guard: a plain `str_starts_with`, defended as
     * "deliberately narrow in one direction -- a helper in `FooTest` that
     * reflects `Bar` is not excused, and that asymmetry is the point". WHAT IS
     * TRUE NOW: it was not narrow in that direction at all. A prefix test
     * excuses a copy that names the WRONG class whenever the wrong class's
     * name is a prefix of the right one's, and those are exactly the
     * specialised-variant families a test gets copied FROM -- `Task` against
     * `TaskStatus`, `Agent` against `AgentManager`, `Team` against
     * `TeamConfig`. Measured: a `test*` method in `Agents/TaskStatusTest`
     * changed to reflect `Task` -- the canonical copied-and-not-updated defect,
     * and the one this file exists for -- was cleared by the predicate and the
     * guard stayed green.
     *
     * WHY THIS STILL EARNS ITS PLACE, and why the answer is not simply `===`:
     * the latitude is only ever needed where the subject is NOT itself a type.
     * So it is granted only there. Measured on PHP 8.3.6 over `tests/`, this
     * rule clears every pair the prefix form cleared -- all 54 in the `test*`
     * population and the one `maxStderrBytes` pair in the `private` one -- while
     * rejecting the `Task`/`TaskStatus` shape that the prefix form let through.
     * Tightening to `===` would also have closed the hole, but at the price of
     * putting `maxStderrBytes` back into {@see ACCEPTED_DIVERGENCE} as a prose
     * row; this keeps the row retired.
     *
     * A DEAD TYPE SCAN FAILS SAFE. If {@see declaredTypeNames()} returned
     * nothing, every subject would look like a non-type and the rule would
     * relax to the prefix form -- so the scan being alive is asserted in
     * {@see assertTheSubjectClassifierIsAlive()} rather than assumed.
     */
    private static function namesItsOwnSubject(string $subject, string $token): bool
    {
        if ($subject === $token) {
            return true;
        }

        if (isset(self::declaredTypeNames()[$subject])) {
            return false;
        }

        return \str_starts_with($subject, $token);
    }

    /**
     * The short names of every type declared under `src/`, as a set.
     *
     * Read from FILE NAMES rather than by parsing or autoloading: this package
     * is PSR-4, so a type's short name is its file's basename, and the question
     * being asked -- "is `LspConnectionStdinWedge` a class in this package, or
     * a scenario description?" -- does not need the class to be loadable. No
     * count is written down anywhere; a cardinality over `src/` taken in one
     * lane is wrong in another.
     *
     * @return array<string,true>
     */
    private static function declaredTypeNames(): array
    {
        static $names = null;

        if ($names !== null) {
            return $names;
        }

        $names = [];
        $root = \dirname(__DIR__, 2) . '/src';

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::KEY_AS_PATHNAME | \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::UNIX_PATHS)) as $file) {
            /** @var \SplFileInfo $file */
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.php')) {
                continue;
            }
            $names[\basename($file->getFilename(), '.php')] = true;
        }

        return $names;
    }

    /**
     * Split a {@see driftReport()} report into the pairs that still count as
     * drift and the pairs {@see isSubjectSpelling()} explains.
     *
     * A description this cannot split goes to `unreadable` rather than to
     * either bucket. Rule: a guard must go red on what it cannot parse — a
     * pair quietly filed as "explained" because the classifier could not see
     * its files is a hole shaped exactly like the next copied helper.
     *
     * @param array<string,list<string>>                              $drifted
     * @param array<string,list<array{list<string>,list<string>}>>    $cores
     *
     * @return array{array<string,list<string>>, array<string,list<string>>, list<string>}
     *         name => still-drifted pairs, name => subject-spelling pairs,
     *         descriptions that could not be split
     */
    private static function partitionBySubject(array $drifted, array $cores): array
    {
        $real = [];
        $subject = [];
        $unreadable = [];

        foreach ($drifted as $name => $pairs) {
            foreach ($pairs as $index => $description) {
                $files = self::filesOf($description);
                if ($files === null) {
                    $unreadable[] = $name . ': ' . $description;

                    continue;
                }
                [$leftCore, $rightCore] = $cores[$name][$index] ?? [null, null];
                if (!\is_array($leftCore) || !\is_array($rightCore)) {
                    $unreadable[] = $name . ': no divergence core for ' . $description;

                    continue;
                }
                if (self::isSubjectSpelling($leftCore, $rightCore, $files[0], $files[1])) {
                    $subject[$name][] = $description;

                    continue;
                }
                $real[$name][] = $description;
            }
        }

        return [$real, $subject, $unreadable];
    }

    /**
     * The two files a {@see driftReport()} pair description names.
     *
     * Reading them back out of the description is a second reading of the
     * walk's answer, which this file argues against everywhere else — so the
     * pairing is asserted rather than assumed by every caller, and a
     * description this cannot split reaches the caller as `null` instead of as
     * a silently unclassified pair.
     *
     * @return array{string,string}|null
     */
    private static function filesOf(string $description): ?array
    {
        if (\preg_match('/^(\S+) \[.*\] vs (\S+) \[/', $description, $matched) !== 1) {
            return null;
        }

        return [$matched[1], $matched[2]];
    }

    /**
     * ONLY ONE OF {@see bodyOf()}'s TWO OPENER DISJUNCTS DOES ANY WORK, and
     * which one is a fact about the LEXER rather than about this file.
     *
     * WHY THIS IS A TEST AND NOT A COMMENT. Rule: never remove dormant code -
     * wire it, or document it as an intentional seam with a measured reason
     * and PIN THE DORMANCY. The `T_CURLY_OPEN` disjunct in that walk is
     * unreachable, because the arm beside it matches on the token's TEXT and
     * that token's text is the same one byte; measured, dropping it changes no
     * body and survives both real-tree tests in this file. A dormancy nobody
     * pinned is a line the next reader deletes as dead - and it is dead only
     * for as long as the text holds.
     *
     * BOTH DIRECTIONS, derived from the running interpreter rather than
     * written down, because the two disjuncts are dormant and live for
     * opposite reasons and either can flip on a language change alone.
     */
    public function testTheBodyWalkKeysOnTokenTextSoOnlyOneOpenerDisjunctDoesWork(): void
    {
        $textOf = static function (string $source): array {
            $found = [];
            foreach (\token_get_all($source) as $token) {
                if (\is_array($token) && str_ends_with($token[1], '{')) {
                    $found[\token_name($token[0])] = $token[1];
                }
            }

            return $found;
        };

        // The everyday spelling, written as code because it is not deprecated.
        $this->assertSame(
            ['T_CURLY_OPEN' => '{'],
            $textOf('<?php $b = 1; $s = "a{$b}c";'),
            'the `{` that opens an interpolation no longer reports its text as that one byte. '
                . 'bodyOf() increments on `$text === \'{\'`, so until now its T_CURLY_OPEN '
                . 'disjunct was dormant - this is the change that makes it load-bearing, and '
                . 'any walker that dropped it as dead code is now losing a level.',
        );

        // ...and the deprecated one, supplied as a nowdoc so this file never
        // compiles it and carries no occurrence of the syntax.
        $deprecated = <<<'PHP'
            <?php $b = 1; $s = "a${b}c";
            PHP;
        $openers = $textOf($deprecated);

        if (!\defined('T_DOLLAR_OPEN_CURLY_BRACES')) {
            // On the PHP that removed the syntax there is no second disjunct to
            // reason about, and the walk is correct with the text arm alone.
            $this->assertSame(['T_CURLY_OPEN' => '{'], $openers);

            return;
        }

        $this->assertArrayHasKey(
            'T_DOLLAR_OPEN_CURLY_BRACES',
            $openers,
            'this PHP still defines the deprecated opener but no longer lexes the spelling into '
                . 'one, so the fixture that pins the LIVE disjunct has stopped exercising it',
        );
        $this->assertNotSame(
            '{',
            $openers['T_DOLLAR_OPEN_CURLY_BRACES'],
            'the deprecated opener now reports its text as the same one byte T_CURLY_OPEN does, '
                . 'which would make bodyOf()\'s text arm cover it and its disjunct dormant too. '
                . 'The behavioural fixture in assertTheScannerIsAlive() would then be pinning '
                . 'nothing, and this file would have no live opener disjunct at all.',
        );
    }

    /**
     * THE SCANNER IS PUSHED THROUGH INPUTS WHOSE ANSWER IS KNOWN, in the same
     * test that uses it to assert an absence.
     *
     * WHY. Both real-tree assertions above are absences - "nothing drifted that
     * is not recorded", "no row is stale" - and an absence is satisfied
     * perfectly by an instrument that has been deleted. It is satisfied just as
     * perfectly by a fixture whose expected value is what a DEAD instrument
     * returns, which is why the load-bearing fixture here is the POSITIVE one:
     * with {@see driftReport()} stubbed to return nothing, the first fixture
     * below fails and the two negatives do not.
     *
     * THE FIXTURES ARE NOWDOCS, so their `private function` declarations are a
     * single `T_ENCAPSED_AND_WHITESPACE` token in THIS file and contribute
     * nothing to the real scan. That is the same discipline the file argues
     * for: a fixture that spelled its offender as real code would put this
     * guard's own test doubles into the population it measures.
     */
    private function assertTheScannerIsAlive(): void
    {
        $original = <<<'PHP'
            <?php
            final class A
            {
                private function probe(string $device): bool
                {
                    return str_contains((string) shell_exec('stty -F ' . $device), '-icanon');
                }
            }
            PHP;

        // ONE TOKEN APART, inside a string literal: the exact shape of the
        // defect this file exists for, and the fixture that fails if the
        // scanner is dead.
        $drifted = str_replace("'stty -F '", "'stty -f '", $original);
        [$report] = self::driftReport(['a/A.php' => $original, 'b/B.php' => $drifted]);
        $this->assertArrayHasKey(
            'probe',
            $report,
            'two copies of one helper differing by a single string literal were not reported. '
                . 'Until this passes, every "nothing drifted" answer above is a statement about '
                . 'a dead instrument.',
        );

        // IDENTICAL COPIES ARE NOT DRIFT. Without this the predicate could be
        // stuck at "every shared name is drift", which would put every
        // legitimately duplicated helper on the hook and be answered with an
        // exemption - which is where the next real drift would hide.
        [$report] = self::driftReport(['a/A.php' => $original, 'b/B.php' => $original]);
        $this->assertSame(
            [],
            $report,
            'two byte-identical copies of a helper were reported as drifted',
        );

        // A SHARED NAME OVER TWO UNRELATED BODIES IS NOT DRIFT EITHER. This is
        // the other way the predicate rots, and it is the common case rather
        // than the exotic one: most private names declared in more than one
        // file under `tests/` belong to unrelated helpers that merely agree on
        // a word - chat(), app(), context() - and a predicate stuck at "a
        // shared name means drift" would put every one of them on the hook.
        $unrelated = <<<'PHP'
            <?php
            final class B
            {
                private function probe(string $device): bool
                {
                    $rows = [];
                    foreach (explode("\n", $device) as $line) {
                        $rows[] = trim($line);
                    }

                    return $rows !== [];
                }
            }
            PHP;
        [$report] = self::driftReport(['a/A.php' => $original, 'b/B.php' => $unrelated]);
        $this->assertSame(
            [],
            $report,
            'two unrelated helpers that happen to share a name were reported as drifted copies',
        );

        // THE BODY WALK'S ONE LOAD-BEARING OPENER DISJUNCT, pinned by what it
        // does rather than by what it names. The helper interpolates in the
        // 8.2-deprecated spelling and the one-token divergence sits AFTER it,
        // so dropping `T_DOLLAR_OPEN_CURLY_BRACES` from {@see bodyOf()} ends
        // both bodies at that interpolation's bare `}` - and the two truncated
        // bodies are then IDENTICAL, which this report treats as "no drift".
        // Measured: without this fixture that mutation SURVIVED both tests in
        // this file, caught only by the spelling roster in another one.
        //
        // The source is a NOWDOC, so the deprecated spelling is a single
        // T_ENCAPSED_AND_WHITESPACE token in THIS file and costs the tree no
        // occurrence - which is what
        // {@see InterpolationOpenerTokenTest::testNoFileUsesTheDeprecatedInterpolationSyntax()}
        // checks, over this file too.
        $deprecatedLeft = <<<'PHP'
            <?php
            final class D
            {
                private function probe(string $device): string
                {
                    $label = "dev${device}end";

                    return $label . 'left';
                }
            }
            PHP;
        $deprecatedRight = str_replace("'left'", "'right'", $deprecatedLeft);
        [$report] = self::driftReport([
            'a/D.php' => $deprecatedLeft,
            'b/D.php' => $deprecatedRight,
        ]);
        $this->assertArrayHasKey(
            'probe',
            $report,
            'two copies of a helper that interpolates in the 8.2-deprecated spelling, one token '
                . 'apart AFTER the interpolation, were not reported as drifted. The body walk '
                . 'lost a level at that interpolation\'s bare closer, truncated both bodies to '
                . 'the same prefix, and a pair that agrees is not drift - so this guard goes '
                . 'quiet on every helper that interpolates, which is the failure it exists to '
                . 'catch in other scanners.',
        );

        // AND A SAME-NAMED PRIVATE HELPER DECLARED TWICE IN ONE FILE IS
        // REPORTED, not silently deduplicated. Comparison is by file, so the
        // report keeps one body per file per name: a second declaration would
        // overwrite the first and the guard would quietly compare the wrong
        // one. No file in `tests/` does this today, which is exactly why the
        // fixture is synthetic.
        $twice = <<<'PHP'
            <?php
            final class E
            {
                private function probe(): string { return 'a'; }
            }
            final class F
            {
                private function probe(): string { return 'b'; }
            }
            PHP;
        [, $collision] = self::driftReport(['e/E.php' => $twice]);
        $this->assertNotSame(
            [],
            $collision,
            'one file declared the same private helper name twice and the scanner kept only one '
                . 'of the two bodies without saying so. A declaration silently dropped is a '
                . 'helper this guard has stopped covering, which is indistinguishable from one '
                . 'it has cleared.',
        );

        // AND THE SCANNER SAYS SO WHEN IT CANNOT PARSE. A declaration whose
        // body never closes must reach the caller as a problem, not be dropped.
        $truncated = <<<'PHP'
            <?php
            final class C
            {
                private function probe(): bool
                {
                    return true;
            PHP;
        [, $unparseable] = self::driftReport(['c/C.php' => $truncated]);
        $this->assertNotSame(
            [],
            $unparseable,
            'a private declaration whose body never closes was silently dropped instead of '
                . 'being reported - a guard that quietly ignores the unparseable has a hole '
                . 'shaped exactly like the next defect',
        );
    }

    /**
     * The drift report over a map of path => source.
     *
     * Takes SOURCES rather than reading the tree itself, so the fixtures above
     * and the two real-tree tests go through exactly this code. A second
     * definition of "drifted" is the seam a copied helper would slip through.
     *
     * THE VISIBILITY ALPHABET IS A PARAMETER rather than a constant inside the
     * walk, so the restriction on it can be MEASURED by
     * {@see testWideningTheVisibilityAlphabetToProtectedAddsNoHelperAtAll()}
     * through this same report instead of argued in prose. A second walk with a
     * different alphabet would be a second definition of "drifted", which is
     * the seam this whole file is about.
     *
     * THE BOUND IS A PARAMETER FOR THE SAME REASON THE ALPHABET IS. E279 asked
     * what two tokens brings in and the honest answer was that nobody had run
     * it; a constant buried in the comparison cannot be asked. It is measured
     * through this same report by
     * {@see testRelaxingTheBoundToTwoTokensBringsInOnlyAReceiverSpelling()}.
     *
     * THE NAME FILTER IS A PARAMETER FOR THE THIRD TIME THE SAME REASON. The
     * `public` alphabet cannot be run whole -- measured on PHP 8.3.6 over
     * `tests/`, it reports 520 declarations it cannot place, every one of them
     * a method name declared twice in one file by two anonymous test doubles,
     * which this name => file => body report has nowhere to put. Restricting
     * the population is therefore part of asking the question, not a way of
     * dodging it, and it belongs where the alphabet and the bound already are:
     * in the parameter list, where a test can vary it and show what it costs.
     *
     * @param array<string,string> $sources
     * @param list<int>            $visibility token ids one of which must carry the declaration
     * @param int|null             $bound      per-side divergence bound; null means {@see DRIFT_BOUND}
     * @param \Closure|null         $accepts    name => bool; null accepts every readable declaration
     *
     * @return array{array<string,list<string>>, list<string>, int, array<string,list<array{list<string>,list<string>}>>, array<string,list<string>>}
     *         name => pair descriptions, unparseable declarations, declarations
     *         read, name => the raw divergence cores of each reported pair, and
     *         name => pairs whose BODIES are identical and whose SIGNATURES are
     *         not.
     *         The cores are returned rather than re-derived because
     *         {@see testRelaxingTheBoundToTwoTokensBringsInOnlyAReceiverSpelling()}
     *         has to ask WHAT a pair diverges on, and parsing that back out of
     *         the description string would be a second reading of this walk's
     *         answer — the seam this whole file exists to close.
     */
    private static function driftReport(
        array $sources,
        array $visibility = [\T_PRIVATE],
        ?int $bound = null,
        ?\Closure $accepts = null,
    ): array {
        $bound ??= self::DRIFT_BOUND;

        $declarations = [];
        $unparseable = [];
        $read = 0;

        $signatures = [];

        foreach ($sources as $relative => $source) {
            foreach (self::declarationsIn($source, $visibility) as $declaration) {
                if ($declaration['body'] === null || $declaration['signature'] === null) {
                    // The name filter is deliberately NOT consulted here. A
                    // declaration this scanner could not read has no name to
                    // filter ON, and dropping it because it MIGHT have been out
                    // of scope is exactly the silent narrowing rule 14 is
                    // about: it would be indistinguishable from a clean read.
                    $unparseable[] = $relative . ': ' . $declaration['problem'];

                    continue;
                }
                if ($accepts !== null && !$accepts($declaration['name'])) {
                    continue;
                }
                if (isset($declarations[$declaration['name']][$relative])) {
                    // RULE: GO RED ON WHAT YOU CANNOT EXPRESS. The report is
                    // keyed name => file => body, so a second declaration of
                    // one name in one file has nowhere to go: it would
                    // overwrite the first and every later comparison would be
                    // against whichever body happened to be last.
                    $unparseable[] = $relative . ': ' . $declaration['name']
                        . '() is declared twice in this file, and this report keeps one body '
                        . 'per file per name - so one of the two would be compared and the '
                        . 'other silently dropped';

                    continue;
                }

                $read++;
                $declarations[$declaration['name']][$relative] = $declaration['body'];
                $signatures[$declaration['name']][$relative] = $declaration['signature'];
            }
        }

        ksort($declarations);
        $drifted = [];
        $cores = [];
        $signatureDrift = [];

        foreach ($declarations as $name => $byFile) {
            $files = array_keys($byFile);
            $count = \count($files);
            // Unpacked once per copy, not once per pair: a common name pairs
            // every copy with every other, and only for this one name at a time.
            $tokens = [];

            for ($a = 0; $a < $count; $a++) {
                for ($b = $a + 1; $b < $count; $b++) {
                    $left = $byFile[$files[$a]];
                    $right = $byFile[$files[$b]];
                    if ($left === $right) {
                        // E285: THE BODIES AGREE EXACTLY, SO THE TWO ARE THE
                        // SAME HELPER BY THIS FILE'S OWN DEFINITION — and any
                        // divergence in the PARAMETER LIST is then invisible to
                        // every check above, because bodyOf() starts at the
                        // opening brace. Reported HERE rather than folded into
                        // the divergence core, which is what makes it a wider
                        // guard instead of a different one: folding the
                        // signature in would push every promoted-property and
                        // named-argument spelling past DRIFT_BOUND and take
                        // real pairs out of the body report with it. Gating on
                        // body IDENTITY needs no bound at all.
                        $leftSignature = $signatures[$name][$files[$a]] ?? '';
                        $rightSignature = $signatures[$name][$files[$b]] ?? '';
                        if ($leftSignature !== $rightSignature) {
                            $signatureDrift[$name][] = $files[$a] . ' ' . implode(' ', self::unpack($leftSignature))
                                . ' vs ' . $files[$b] . ' ' . implode(' ', self::unpack($rightSignature));
                        }

                        continue;
                    }

                    [$leftCore, $rightCore] = self::divergenceCore(
                        $tokens[$a] ??= self::unpack($left),
                        $tokens[$b] ??= self::unpack($right),
                    );
                    if (\count($leftCore) > $bound || \count($rightCore) > $bound) {
                        continue;
                    }

                    $drifted[$name][] = $files[$a] . ' [' . implode(' ', $leftCore) . '] vs '
                        . $files[$b] . ' [' . implode(' ', $rightCore) . ']';
                    $cores[$name][] = [$leftCore, $rightCore];
                }
            }
        }

        return [$drifted, $unparseable, $read, $cores, $signatureDrift];
    }

    /**
     * What is left of two token bodies once the common prefix and the common
     * suffix are trimmed.
     *
     * WHY NOT `similar_text()` OR A PERCENTAGE. A percentage answers "how
     * alike are these" and the question here is "how many edits apart are
     * they" - and the two ORDER DIFFERENTLY, which is the part that matters.
     * Measured on PHP 8.3.6 over `tests/` at the commit that added this file:
     * the `isRaw()` pair, ONE token apart out of a hundred, scores 98.90%. A
     * `removeDirectory()` pair whose bodies share only their opening and
     * closing - 66 of 74 tokens in the divergence core, two different helpers
     * by any reading - scores 98.80%, one tenth of a point below it. And an
     * `unshrinkablePairs()` pair 22 tokens apart scores 99.42%, HIGHER than
     * the one-token pair. A threshold on the percentage would admit both and
     * a stricter one would exclude `isRaw()` itself. Trimming both ends
     * answers in tokens, is O(n), and is exactly the quantity
     * {@see DRIFT_BOUND} is stated in. Generator: the same
     * {@see divergenceCore()} this guard calls.
     *
     * @param list<string> $left
     * @param list<string> $right
     *
     * @return array{list<string>,list<string>}
     */
    private static function divergenceCore(array $left, array $right): array
    {
        $leftCount = \count($left);
        $rightCount = \count($right);
        $shortest = min($leftCount, $rightCount);

        $prefix = 0;
        while ($prefix < $shortest && $left[$prefix] === $right[$prefix]) {
            $prefix++;
        }

        $suffix = 0;
        while ($suffix < $shortest - $prefix
            && $left[$leftCount - 1 - $suffix] === $right[$rightCount - 1 - $suffix]) {
            $suffix++;
        }

        return [
            array_values(\array_slice($left, $prefix, $leftCount - $prefix - $suffix)),
            array_values(\array_slice($right, $prefix, $rightCount - $prefix - $suffix)),
        ];
    }

    /**
     * Every method a source declares that carries one of $visibility (a
     * `static` one included).
     *
     * The body is normalised to `id:text` per significant token - whitespace
     * and every kind of comment dropped - so that reindenting a helper, or
     * documenting one copy and not the other, is not drift. The token ID is
     * kept alongside the text because `'{'` the string and `{` the
     * interpolation opener are different tokens with the same text, and a
     * comparison on text alone would call them equal.
     *
     * @param list<int> $visibility token ids one of which must carry the declaration
     *
     * @return list<array{name:string, body:string|null, signature:string|null, problem:string}>
     *         body and signature {@see pack()}ed
     */
    private static function declarationsIn(string $source, array $visibility): array
    {
        // Most tests here run driftReport() over the whole tree, each with
        // one of a few visibility alphabets, so the same (source, alphabet)
        // pair was tokenized and scanned about ten times per run. The scan
        // reads nothing but its two arguments, so the answer is kept for the
        // class's lifetime ({@see tearDownAfterClass()} drops it).
        $key = \implode(',', $visibility) . ':' . \md5($source);
        if (isset(self::$declarationsMemo[$key])) {
            return self::$declarationsMemo[$key];
        }

        $tokens = \token_get_all($source);
        $count = \count($tokens);
        $found = [];

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!\is_array($token) || $token[0] !== \T_FUNCTION) {
                continue;
            }

            // THE NAME IS READ BEFORE THE VISIBILITY, AND THE ORDER IS
            // LOAD-BEARING (E565). `carriesVisibility()` answers PUBLIC for a
            // declaration carrying no modifier at all, which is what PHP means
            // by one — but an anonymous `function () {}` and an arrow function
            // also carry no modifier, and asking about visibility first files
            // every ANONYMOUS `function` in the suite as an unreadable public
            // declaration — hundreds of rows. An ARROW function is not among
            // them: `fn` is `T_FN` and this walk selects `T_FUNCTION`, so it
            // never reaches here in either order. The count is deliberately not
            // written down (rule 18); swap these two blocks and read the
            // `unparseable` list under a `[\T_PUBLIC]` alphabet.
            $name = null;
            for ($j = $i + 1; $j < $count; $j++) {
                $candidate = $tokens[$j];
                // A COMMENT BETWEEN `function` AND THE NAME IS STEPPED OVER, NOT READ
                // AS THE END OF THE SEARCH (E610). `function` then a block comment
                // then a name is legal PHP; before this arm the walk broke on the
                // comment, named nothing, and the no-modifier spelling fell to the
                // closure exclusion below and was DROPPED IN SILENCE — the same
                // unsafe half E605 recorded for the `&`, wearing a comment instead.
                // With an explicit keyword the same shape at least reddened as
                // unreadable (rule 14); written implicitly-public it was invisible
                // to every alphabet. Measured on this base: zero live sites in
                // `tests/`, so the hole was untriggered rather than live (E363's
                // shape), and {@see testACommentBetweenFunctionAndItsNameIsSteppedOver()}
                // is what keeps the arm from rotting.
                if (\is_array($candidate)
                    && \in_array($candidate[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)
                ) {
                    continue;
                }
                // A BY-REFERENCE `&` SITS BETWEEN `function` AND THE NAME and
                // is stepped over, not read as the end of the search. It is
                // matched on the token's TEXT because its ID is not stable
                // across the versions this package supports: on PHP 8.1+ (this
                // host is 8.3.6) it is an ARRAY token,
                // `T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG`, and before that
                // it was the bare one-byte string. Rule 49's trap — an array
                // token whose text is one punctuation byte — does not reach
                // here: this walk is positioned immediately after a
                // `T_FUNCTION`, where no interpolated string can begin.
                if ($candidate === '&' || (\is_array($candidate) && $candidate[1] === '&')) {
                    continue;
                }
                // THE NAME IS AN IDENTIFIER, NOT NECESSARILY A `T_STRING`.
                // PHP has allowed a reserved word as a METHOD name since 7.0,
                // and the lexer hands that name back as the KEYWORD token:
                // `function new()` yields `T_NEW`, `function match()` yields
                // `T_MATCH`, `function default()` yields `T_DEFAULT`. Asking
                // the token ID therefore answers "anonymous" for a declaration
                // that is plainly named. Measured on PHP 8.3.6 over `tests/`,
                // `src/` and `bin/candy-code`: THIRTY declarations are of this
                // shape, twenty-two of them the `::new()` root factory this
                // repo's own conventions mandate for every class, and two of
                // them PRIVATE — which is this guard's own population. All
                // thirty are in `src/`, so like the absent-modifier arm below
                // this is an untriggered hole rather than a live miss (E363's
                // shape), and the convention pushing on it is the repo's.
                if (\is_array($candidate) && self::isIdentifier($candidate[1])) {
                    $name = $candidate[1];
                }

                break;
            }

            // A `function` with no name is a closure, not a declaration this
            // guard has any business comparing — and it is excluded here
            // rather than reported.
            //
            // WHAT THIS SAID: "`&` after `function` is a by-reference NAMED
            // declaration and reaches the arm below with its name read".
            // WHAT IS TRUE NOW: it did not, and the mechanism offered for it
            // was wrong as well. Measured through this very method on PHP
            // 8.3.6 before the name loop learned to step over `&`:
            // `public function &byRef()` came back with an EMPTY name and was
            // filed as a declaration whose name cannot be read, and the
            // implicitly-public `function &byRef()` produced no row at all —
            // silently dropped, which is exactly the spelling E565 exists to
            // catch, still open in the by-reference form. WHY THIS EXCLUSION
            // STILL EARNS ITS PLACE: the loop above now steps over `&`, so a
            // by-reference declaration really does arrive here with its name
            // read and this arm sees only genuine closures. The sentence
            // describes the code for the first time rather than the other way
            // round, and
            // {@see testTheNameWalkReadsEverySpellingOfADeclarationName()}
            // is what keeps it that way.
            if ($name === null && !self::carriesVisibility($tokens, $i, [\T_PRIVATE, \T_PROTECTED, \T_PUBLIC], false)) {
                continue;
            }

            if (!self::carriesVisibility($tokens, $i, $visibility)) {
                continue;
            }

            if ($name === null) {
                $found[] = [
                    'name' => '',
                    'body' => null,
                    'signature' => null,
                    'problem' => 'a private function declaration whose name this scanner cannot read',
                ];

                continue;
            }

            $body = self::bodyOf($tokens, $i);
            $signature = self::signatureOf($tokens, $i);
            $found[] = [
                'name' => $name,
                'body' => $body === null ? null : self::pack($body),
                'signature' => $signature === null ? null : self::pack($signature),
                'problem' => match (true) {
                    $body === null => $name . '(): the scanner found no closing brace for this body',
                    $signature === null => $name . '(): the scanner found no closing parenthesis '
                        . 'for this parameter list',
                    default => '',
                },
            ];
        }

        return self::$declarationsMemo[$key] = $found;
    }

    /**
     * A token list as one string, so the memo holds text rather than an array
     * slot per token. The separator is a NUL byte; a list holding one (a
     * string literal carrying a raw NUL) is serialized instead, under a prefix
     * the joined form cannot start with, so two packs are equal exactly when
     * their lists are.
     *
     * @param list<string> $tokens
     */
    private static function pack(array $tokens): string
    {
        foreach ($tokens as $token) {
            if (\str_contains($token, "\0")) {
                return 's' . \serialize($tokens);
            }
        }

        return 'j' . \implode("\0", $tokens);
    }

    /**
     * {@see pack()} undone.
     *
     * @return list<string>
     */
    private static function unpack(string $packed): array
    {
        if ($packed === '' || $packed === 'j') {
            return [];
        }
        if ($packed[0] === 's') {
            /** @var list<string> */
            return \unserialize(\substr($packed, 1), ['allowed_classes' => false]);
        }

        return \explode("\0", \substr($packed, 1));
    }

    /**
     * Whether $text has the shape of a PHP label — what a method NAME looks
     * like, asked of the text rather than of the token ID.
     *
     * The token ID cannot answer it. A method named with a reserved word
     * lexes as that keyword, so `T_STRING` selects only the names that
     * happen not to collide with one — see the census in
     * {@see declarationsIn()}. The label grammar is the real question, and
     * it is the same one PHP itself applies.
     */
    private static function isIdentifier(string $text): bool
    {
        return \preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $text) === 1;
    }

    /**
     * Whether the `function` token at $at carries one of $visibility.
     *
     * @param list<array{int,string,int}|string> $tokens
     * @param list<int>                          $visibility
     * @param bool                               $anAbsentModifierIsPublic pass
     *        `false` to ask only about an EXPLICIT keyword. The one caller that
     *        does is the anonymous-function discriminator in
     *        {@see declarationsIn()}: an anonymous `function` carries no
     *        modifier either, so a question that treats absence as `public`
     *        cannot tell it from a bare `function foo()` and files every one of
     *        them as an unreadable declaration.
     */
    private static function carriesVisibility(
        array $tokens,
        int $at,
        array $visibility,
        bool $anAbsentModifierIsPublic = true,
    ): bool {
        $skippable = [
            \T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT,
            \T_STATIC, \T_FINAL, \T_ABSTRACT, \T_READONLY,
        ];

        for ($j = $at - 1; $j >= 0; $j--) {
            $token = $tokens[$j];
            if (!\is_array($token)) {
                // NO MODIFIER AT ALL, AND IN PHP THAT MEANS PUBLIC (E565).
                // The backwards walk has reached `{`, `}` or `;` — the end of
                // whatever came before the declaration — without meeting a
                // keyword, so this is `function foo()` written bare. It is
                // PUBLIC, and a three-keyword alphabet cannot express it,
                // because the spelling of this one is the ABSENCE of a keyword
                // (rule 11: an alphabet is coverage, and this one is made of
                // keywords).
                //
                // WHY IT MATTERS HERE RATHER THAN AS A CURIOSITY. This class's
                // public arm scans `test`-prefixed methods across the suite,
                // and a test method copied between two suites and fixed in only
                // one of them is precisely its subject (E481). Written
                // `function testFoo()` instead of `public function testFoo()`,
                // that copy was invisible to every alphabet the class passes —
                // T_PRIVATE, T_PROTECTED and T_PUBLIC alike — and nothing
                // reddened the day one arrived.
                //
                // MEASURED on PHP 8.3.6 at the commit that added this arm:
                // ZERO named declarations in `tests/` carry no modifier, so
                // this is an untriggered hole and not a live miss (E363's
                // shape — untriggered is not dead). The fixtures in
                // {@see testAnImplicitlyPublicHelperIsScannedAsPublic()} are
                // synthetic for exactly that reason, and they are what makes
                // the arm pinnable rather than argued.
                return $anAbsentModifierIsPublic && \in_array(\T_PUBLIC, $visibility, true);
            }
            if (\in_array($token[0], $skippable, true)) {
                continue;
            }

            return \in_array($token[0], $visibility, true);
        }

        return false;
    }

    /**
     * The normalised body of the method whose `function` token is at $at, or
     * null when this scanner cannot find where the body ends.
     *
     * WHAT THIS SAID: "the brace walk names every opener the running PHP
     * produces, not just `{`: an interpolation opens with an ARRAY token and
     * closes with a bare `}`, so a depth count matching only the bare string
     * goes one closer over". WHAT IS TRUE NOW, and it is why the paragraph was
     * rewritten rather than kept: that mechanism is real, but it is NOT the
     * mechanism at THIS site. This walk keys on the token's TEXT, not on the
     * bare one-byte string, and `T_CURLY_OPEN`'s text IS `{` - so the
     * `$text === '{'` arm already increments on it and the `T_CURLY_OPEN`
     * disjunct beside it does nothing at all. Measured, both ways: dropping
     * that disjunct leaves the body byte-identical on a modern-interpolation
     * helper, and the mutation SURVIVES this file's own two tests (it is
     * caught only by the SPELLING roster in
     * {@see InterpolationOpenerTokenTest::testEveryBraceWalkingScannerNamesEveryOpener()},
     * which reads what a walker NAMES and cannot tell whether the walk works).
     * `T_DOLLAR_OPEN_CURLY_BRACES` is the opposite: its text is `${`, the text
     * arm cannot see it, and dropping it truncates a body at the wrong brace.
     *
     * WHY THE DORMANT DISJUNCT STAYS. It is one token, it makes this walker's
     * roster identical to every other walker's, and it stops being dormant the
     * moment `T_CURLY_OPEN`'s text stops being that one byte - which is
     * precisely the kind of change a future PHP makes without telling anyone.
     * The dormancy is not left to a reader to rediscover: it is derived from
     * the running interpreter and pinned by
     * {@see testTheBodyWalkKeysOnTokenTextSoOnlyOneOpenerDisjunctDoesWork()},
     * which reds if the text ever changes. The LIVE disjunct is pinned
     * behaviourally instead, by the deprecated-spelling fixture in
     * {@see assertTheScannerIsAlive()}.
     *
     * A `;` at parameter-list depth zero before any `{` means the declaration
     * has no body. PHP does not allow a private abstract method, so in this
     * tree that is a shape the scanner does not understand rather than a real
     * answer, and it is reported as such.
     *
     * @param list<array{int,string,int}|string> $tokens
     *
     * @return list<string>|null
     */
    private static function bodyOf(array $tokens, int $at): ?array
    {
        $count = \count($tokens);
        $parentheses = 0;
        $i = $at;

        for (; $i < $count; $i++) {
            $text = \is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if ($text === '(') {
                $parentheses++;
            } elseif ($text === ')') {
                $parentheses--;
            } elseif ($parentheses === 0 && $text === '{') {
                break;
            } elseif ($parentheses === 0 && $text === ';') {
                return null;
            }
        }

        if ($i >= $count) {
            return null;
        }

        $depth = 0;
        $body = [];

        for (; $i < $count; $i++) {
            $token = $tokens[$i];
            $id = \is_array($token) ? $token[0] : null;
            $text = \is_array($token) ? $token[1] : $token;

            if ($text === '{'
                || $id === \T_CURLY_OPEN
                || $id === \T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($text === '}') {
                $depth--;
                if ($depth === 0) {
                    return $body;
                }
            }

            if ($id !== null && \in_array($id, [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }

            $body[] = $id === null ? $text : $id . ':' . $text;
        }

        return null;
    }

    /**
     * The normalised parameter list of the method whose `function` token is at
     * $at, from its `(` to the matching `)` inclusive, or null when this
     * scanner cannot find where it ends.
     *
     * THE RETURN TYPE IS DELIBERATELY OUT. A widened `?string` against `string`
     * is a real divergence and a `: static` against `: self` is not, and this
     * guard has no way to tell them apart; including it would put every
     * spelling difference on the hook and be answered with exemptions, which is
     * where the next real one hides. Say so rather than let a reader assume the
     * signature means the whole declaration.
     *
     * @param list<array{int,string,int}|string> $tokens
     *
     * @return list<string>|null
     */
    private static function signatureOf(array $tokens, int $at): ?array
    {
        $count = \count($tokens);
        $open = null;

        for ($i = $at; $i < $count; $i++) {
            $text = \is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            if ($text === '(') {
                $open = $i;

                break;
            }
            if ($text === '{' || $text === ';') {
                return null;
            }
        }

        if ($open === null) {
            return null;
        }

        $depth = 0;
        $out = [];

        for ($i = $open; $i < $count; $i++) {
            $token = $tokens[$i];
            $id = \is_array($token) ? $token[0] : null;
            $text = \is_array($token) ? $token[1] : $token;

            if ($text === '(') {
                $depth++;
            } elseif ($text === ')') {
                $depth--;
                if ($depth === 0) {
                    $out[] = $text;

                    return $out;
                }
            }

            if ($id !== null && \in_array($id, [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }

            $out[] = $id === null ? $text : $id . ':' . $text;
        }

        return null;
    }

    /**
     * A COMMENT BETWEEN `function` AND ITS NAME IS STEPPED OVER, NOT READ AS THE
     * END OF THE SEARCH (E610).
     *
 * MEASURED BEFORE THE FIX, at the base of this lane and with an in-tree temp
     * pair that this nowdoc replaces permanently: `function` then a block
     * comment then a name is legal PHP, and the name walk broke on the comment.
     * The half that mattered is the no-modifier one — the walk named nothing, the
     * closure exclusion saw no explicit keyword, and the declaration was DROPPED
     * IN SILENCE, invisible to every alphabet this class passes. Written with an
     * explicit keyword the same shape at least reddened as unreadable (rule 14,
     * the safe half). The census of `tests/` on this base found zero live sites,
     * so this is E363's untriggered shape — and it is why the fixtures are
     * synthetic: there is no drifted pair in the tree to point at yet.
     */
    public function testACommentBetweenFunctionAndItsNameIsSteppedOver(): void
    {
        $bodyA = '{ $x = 1; return $x; }';
        $bodyB = '{ $x = 2; return $x; }';

        // THE UNSAFE HALF, PINNED FOUND: implicitly public, comment-named, one
        // token apart. Before the fix this fixture is the hole — the guard
        // reports nothing about it at all, green suite intact.
        [$drifted, $unparseable] = self::driftReport(
            [
                'a/A.php' => "<?php\nclass A { function /* gap */ testCopied() " . $bodyA . " }\n",
                'b/B.php' => "<?php\nclass B { function /* gap */ testCopied() " . $bodyB . " }\n",
            ],
            [\T_PUBLIC],
        );
        $this->assertSame(
            [],
            $unparseable,
            'a comment between `function` and the name was filed as a declaration this scanner '
                . 'cannot read, instead of being stepped over as the whitespace-shaped token it is',
        );
        $this->assertArrayHasKey(
            'testCopied',
            $drifted,
            'the E610 miss: two copies of one implicitly-public test method, separated from '
                . 'their names by a comment and from each other by one token, were dropped '
                . 'silently — the closure exclusion cannot tell an unnamed declaration from an '
                . 'anonymous function, and a declaration dropped is a method this guard has '
                . 'stopped comparing',
        );

        // THE SAFE HALF, PINNED READABLE: with an explicit keyword the same shape
        // used to RED as unreadable. Post-fix it reads, so the unparseable list
        // must now be empty for it — this is the arm that distinguishes the fix
        // from merely widening the closure exclusion until it swallows this too.
        [$private, $privateUnparseable] = self::driftReport([
            'a/A.php' => "<?php\nclass A { private function /** gap */ copied() " . $bodyA . " }\n",
            'b/B.php' => "<?php\nclass B { private function /** gap */ copied() " . $bodyB . " }\n",
        ]);
        $this->assertSame(
            [],
            $privateUnparseable,
            'a privately-declared, comment-separated name still reaches the unparseable report '
                . '— the explicit half of E610 is fixed only when both spellings read',
        );
        $this->assertArrayHasKey('copied', $private, 'a comment-separated private pair was not compared');

        // THE POLARITY THE FIX MUST NOT BREAK: an anonymous function whose `(` is
        // what the name walk reaches after stepping over whitespace AND a comment
        // is still not a declaration. Reading comments is not the same as reading
        // any token; the walk still breaks on `(` and the closure exclusion still
        // gets its answer from the explicit-keyword question.
        [, $closureUnparseable] = self::driftReport(
            ['c/C.php' => "<?php\nclass C { public function testA() { \$f = function /* anon */ () { return 1; }; return \$f; } }\n"],
            [\T_PUBLIC],
        );
        $this->assertSame(
            [],
            $closureUnparseable,
            'a closure carrying a comment after `function` was filed as a declaration whose '
                . 'name cannot be read — the comment skip widened the search, it did not '
                . 'retire the closure exclusion',
        );
    }

    /**
     * ROSTER (duplication polity): class constants whose value at least two test
     * files declare BYTE-IDENTICALLY.
     *
     * WHY IDENTICAL COPIES ARE POLICED AT ALL, when identical method bodies are
     * not. A copied method with an identical body is two helpers a bound-zero
     * comparison calls clean, and the drift report catches the day one is fixed
     * and the other is not; the same holds here. What E481 measured was that
     * even that day came and went unseen, because a const was not in the
     * alphabet at all. A row here licenses the duplicate, not the drift: the
     * moment one copy is re-valued, the pair leaves this polity — and if the
     * name carries no row on {@see ACCEPTED_CONST_DRIFT} too, it arrives as a
     * red naming both files. Rows are keyed by name and checked in both
     * directions by {@see testNoDuplicatedConstIsUnrecordedInEitherPolity()}.
     *
     * @var array<string,string>
     */
    private const ACCEPTED_CONST_DUPLICATION = [
        'ATTACH_TOKEN' => 'The attach family — the backend snapshot suite (predating C-SES-7.f) and its two attached-window siblings, the command-roster suite and the foreign-turn suite — drive three suites against one local fake server that expects one bearer override; the 64-hex value is a server fixture, not a per-suite identity, so a re-roll moves the trio together (adjudicated 2026-10-29, batch-15 weld-cure after the merged-tree battery caught the pair the lane and its review never censused).',
        'BOUND_SECONDS' => 'The shutdown family pins one bound value across several suites; the single-copy bounds other suites wait are the drift polity.',
        'CHUNKED' => 'The crush-media W4.4 pair (the /sendto host command and the PNG-info importer) point at the one chunked-payload fixture; both files sit two levels under the package, so the identical relative path is a single statement about the fixture tree, not a value to diverge.',
        'CORRUPT' => 'The crush-media W5.6 pair (the image-ingress suite and the video-tab suite) point at the one corrupt-PNG fixture under fixtures/img; identical by the same depth argument as CHUNKED, and a re-roll of the fixture moves the pair together.',
        'GIF' => 'The crush-media W5.6 pair share the one tiny-GIF fixture pointer (the wrong-format polarity of the ingress door); identical by the same depth argument as CHUNKED.',
        'UPGRADE' => 'The srvsec server-auth suites (the middleware census and the lockout-ordering suite) state the same stock RFC 6455 upgrade-header handshake fixture; the identical array is one statement about the protocol shape, and a re-roll of the sample nonce moves the pair together.',
        'TINY' => 'The crush-media W5.6 pair share the one tiny-PNG fixture pointer (the accepted-bytes polarity of the ingress door); identical by the same depth argument as CHUNKED.',
        'DEEPSEEK_V4' => 'The SGLang suites that pin DeepSeek-V4 behaviour (DSML hold-back, server limits, the truncation guard and its warning rate limit) name the same deployment id, spelled out since audit A26 moved SglangProvider::DEFAULT_MODEL to Qwen3.8; it is a request label those suites send, and the served-model suite names its own V4.5 id under a different constant.',
        'DSML' => 'The suites that parse the DSML delimiter feed the same string to their fixtures.',
        'FIXTURE_LIFETIME_SECONDS' => 'The frame-cap pair and the shutdown pair each pin one lifetime; the odd values are the drift polity.',
        'FLOODING_STDERR_BYTES' => 'The two shutdown suites flood the same byte count.',
        'GENERATION' => 'The two live-inbox suites (engine asks, live step frames) stamp their fixture events with the same turn generation; any value works, and the shared one keeps the fixtures reading alike.',
        'HANDSHAKE_BOUND_SECONDS' => 'The two LSP handshake-waiting suites pin the same bound.',
        'LIB_SCOPE' => 'The census suites scope their walks to the same vendor path.',
        'MARKER' => 'The two image suites use the same private-use-area sentinel; the unrelated MARKER strings are the drift polity.',
        'MAX_COLS' => 'The two status-bar suites (spend segment, and the served-model segment with the read-only marker) sweep the same bar over the same 1..200 widths; the widest width is one statement about the bar, so the copies must move together.',
        'LANG_DIR' => 'The registry and TUI catalogue suites (audit 15b-14) both live two levels under the package and point at the one `lang/` directory; LangParityTest, one level up, is the drift polity.',
        'MODEL' => 'The SGLang suites exercising MiniMax behaviour (Q5 system-row merge, A9 schema-aware XML recovery) send the same deployed model id; it is a request label the provider forwards, not a fixture either suite asserts on. The DeepSeek id is the drift polity.',
        'ONE_M_WINDOW' => 'The absolute-cap breaker suite and the live compaction-settings suite both size the 1M-token context window roadmap 2.9 is about; the figure is the model class under test, so the copies must move together.',
        'OK_BODY' => 'The SGLang request-shape suites (Q5 system-row merge, 0.1 reasoning replay) answer every request with the same minimal completion body; neither asserts on it, it only lets the request be captured.',
        'NOW' => 'Fixed synthetic clock instants in two unrelated suites — the idle-fold TTL table (C-CTX-5.c) and the model-metadata cache-age pins — that independently chose the same round epoch. Neither reads the other and the value is a per-suite fixture choice, so consolidating would couple two clocks that re-roll independently; when either moves, the pair re-enters the drift map by design (adjudicated 2026-10-29, batch-1 weld-cure).',
        'OVERSIZED_BYTES' => 'The oversized-write bound several stdio families test is shared verbatim.',
        'PLAIN' => 'The crush-media W4.4 pair share the one plain-PNG fixture pointer for the negative polarity (no parameters chunk to fold); identical by the same depth argument as CHUNKED, and a re-roll of the fixture moves the pair together.',
        'PDF' => 'The document-wire pair — the all-wires attachment census (audit 15b-15, AttachmentWireTest) and the native-document legs suite (C-TOOL-2.e, DocumentAttachmentWireTest) — feed the same minimal well-formed PDF through their capture fakes, and both assert that its base64 rides the wire; one synthetic document is the fixture the two censuses describe, so a re-roll moves the pair together (the media pair PNG_B64/TINY_PNG_B64 row shape, at a different payload).',
        'PNG_B64' => 'The sdapi media suites - the W1 response reader, the W2.1 GenerateImage tool, the W2.3 /generate command - each wrap the same 1x1 PNG in their transport fake; no suite asserts on the bytes, they only let the pipeline decode an image. A re-roll to a different PNG flips the pair to the drift polity, which is the human decision this row defers.',
        'QUIET_STDERR_BYTES' => 'The quiet-side byte count the two shutdown suites assert.',
        'README' => 'The documentation-census suites point at the same repository file path.',
        'ROWS' => 'The child-ask view suite and the thinking-frame border suite each build a 60-row terminal frame; the value is one viewport-height fixture choice per suite, unrelated classes, and neither reads the other — consolidating would couple two render censuses that move independently.',
        'SAFE_BYTES' => 'The under-capacity byte count the drain and wedge families share.',
        'SELECTION_ENV_KEYS' => 'The C-SES-1.a pair (the AUT-2 persistence suite and the headless-usage-ledger suite) clear the same backend-selection environment before the offline echo answer; the list is one statement about which variables pick a backend, and a new selection variable moves the pair together.',
        'SETTINGS_DOC' => 'The suites point at the same settings documentation path.',
        'SHAPE_UNCLASSIFIED' => 'The two child-lifetime scanners emit the same token for an unclassified shape; it is a wire string, so the copies must move together.',
        'SMALL_BYTES' => 'The small-write byte count the stdin-wedge pair shares.',
        'TINY_PNG_B64' => 'The crush-media W7 pair - the perf-budget suite timing the preview paint and the preview suite asserting its pixels - embed the same 1x1 PNG so both measure the one synthetic image; neither derives it, and a re-roll of the fixture moves the pair together, the CHUNKED shape at a different path depth.',
        'TIMEOUT_SECONDS' => 'The two bin-spawning suites (the no-tty guard, and the dispatch battery) hold '.
            'the same wall-clock leash on a `bin/candy-code` child: 20 seconds is one statement about that '.
            'child, so the copies must move together.',
        'TRUNCATED' => 'The two A11 suites - provider-side argumentsError() stamping and Runtime-side refusal - feed the audit\'s one cut-off JSON payload, so both ends of the seam assert on the same malformed input.',
        'UNAUTHORIZED_BODY' => 'The provider-error surfacing suites (engine road and sub-agent road, audit AG-4) feed the same 401 body so both assert the same provider text reaches the user.',
        'VARS' => 'The environment roster the wiring suites pin is one list duplicated per suite; it belongs in a provider, and until it moves this row says so out loud.',
        'WEDGE_BYTES' => 'The stdin-wedge pair wedges the same volume; the drain suite wedges less.',
        'WINDOW' => 'The parked-compaction and rewind suites drive Chat through the same context-window size so both reach the same compaction threshold.',
        'STUBBORN_SERVER' =>
            'The two shutdown suites drive the same stubborn child stub verbatim; the fixture belongs behind a provider, and the row says so until it moves.',
        'VERTEX_MODEL' =>
            'The tool-result wire siblings (the image-leg suite and the C-TOOL-2 document-leg suite) send the same Vertex Anthropic model id; it is the request label the rawPredict arm forwards, not a fixture either suite asserts on — the MODEL shape at a different dialect. The differing CAPTION pair lives on the drift map.',
        'OPEN' => 'The /copy pair (C-TUI-3.a: the slash-command suite and the command suite) fence their captured-region fixtures with the same markdown opener; the token is one statement about how /copy wraps a block, so a re-roll of the fence moves the pair together (adjudicated 2026-10-30, batch-16 weld-cure after the merged-tree guard censused the pair the two lanes each shipped as their own copy).',
        'CLOSE' => 'The closing fence of the same /copy pair as OPEN; the command suite also pins a fence line riding INSIDE a selection, so the closer is asserted as a shape, not just a terminator — one statement, two entry points, moves together (adjudicated 2026-10-30, batch-16 weld-cure, OPEN family).',
        'STUB_CANDIDATE' => 'The copy-flow pair (C-TUI-3.a: the slash-command suite and the mouse-selection suite) feed the same stubbed tmux argv through SystemClipboard::useCandidatesForTesting; the argv is pinned as-passed, never executed, so it is one statement about the discovery-to-spawn transport both suites exercise — a different stub shape moves the pair together (adjudicated 2026-10-30, batch-16 weld-cure, OPEN family).',
        'HEAVY_CHARS' => 'The resume-cost family pins one heavy-transcript size (the design example 336_000 chars ~ 84k tokens) across the Chat guard suite and the Host estimate suite; the figure is the class of history both doors judge, so a re-roll of the design example moves the pair together (adjudicated 2026-10-30, batch-16 weld-cure, foreign pick f4e747cf0 half).',
        'RFC_POINT' => 'The three Web Push suites (subscription store, revoke rotation, credential prune) all use the one public P-256 point from the RFC 8291 sample: a published protocol test vector, not a per-suite identity, so a re-roll would move the trio together.',
        'RFC_AUTH' => 'The auth secret paired with RFC_POINT in the same RFC 8291 sample, shared by the same three Web Push suites for the same reason.',
        'REQUEST_TIMEOUT_SECONDS' => 'The two LSP stderr-drain suites (the idle-drain suite and the dispatch-pump suite) connect fixtures that never speak LSP, so the timeout bounds only disconnect()\'s unanswered shutdown request; one value keeps both rows short, and a change moves the pair together. The stdin-wedge suite\'s 10 s exchange budget is the drift polity.',
        'PROMPTS' => 'The message-picker pair (the mouse-selection suite and the rows-answer-click suite) drive the same authored prompt corpus through two ingress shapes; the list is one statement about the fixture transcript both suites build, so a re-roll of the corpus moves the pair together (adjudicated 2026-12-11, chain-67 drift cure).',
        'SCRUB_CLIP' => 'The video-player family (the scrub-mouse suite, the scripted-pty screen suite, the scrub-zones suite) points every driver at the one /media/sess/clip.mp4 fixture; the divergent CLIP spelling was renamed to agree per the first remedy the guard itself offers, so three identical pointers remain one statement about the fixture tree (adjudicated 2026-12-11, chain-67 drift cure).',
    ];

    /**
     * ROSTER (drift polity): same-named class constants whose values sit within
     * {@see DRIFT_BOUND} token of each other across two files WITHOUT being
     * identical.
     *
     * THIS POLITY IS THE ONE E481 COULD NOT FULLY POLICE, and the honest
     * sentence is why: for a one-token value there is no structural difference
     * between "a copy fixed in only one file" and "two unrelated consts that
     * share a word" — `MARKER = 'a'` against `MARKER = 'b'` is both readings at
     * once. The method walk escapes this because bodies are long; consts are
     * short. So the population is answered name by name, and every row below
     * is a claim that the difference is deliberate — re-checked against the
     * tree so a stale claim dies.
     *
     * @var array<string,string>
     */
    private const ACCEPTED_CONST_DRIFT = [
        'BASE' => 'Each suite names its own fixture origin URL; the SD studio port and the provider host are unrelated constants sharing the generic word.',
        'BODY_SENTINEL' => 'Each containment suite plants its own payload under the same word; the names collide, the fixtures do not.',
        'TOKEN' => 'Each srvsec suite mints its own visually distinctive 64-hex bearer sentinel (0123-abcdef / 9c9c / 5e5e) — the per-file value is the point: a failing line names which fixture forged the token, which one shared constant would erase.',
        'BOUND_SECONDS' => 'Per-suite waits: a reap test and a shutdown test legitimately bound differently. THE SEMANTIC DIFFERENCES LIVE HERE, which is why this map is per-polity and not a widening of the other.',
        'CHILD_WALL_CLOCK_BUDGET_SECONDS' => 'The census documents a different budget than the suites enforce; that difference is the claim being tested.',
        'COLS' => 'Per-fixture terminal geometry from unrelated suites that named one constant the same.',
        'CORRUPT' => 'The crush-media MaskIngestTest and the TUI ImageSectionIngressTest both point at the one corrupt-PNG fixture; the single-token difference is each file\'s directory depth under tests/ — the LANG_DIR shape, not drift.',
        'DESCRIPTION_SENTINEL' => 'Each containment suite plants its own description sentinel; same word, different payloads.',
        'FIXTURE_LIFETIME_SECONDS' => 'Per-suite lifetimes against each other; the identical pairs live on the duplication map.',
        'FLAG' => 'A file-mode literal against a flag emoji — pure name collision.',
        'HELPER' => 'Each seam test names the helper it inspects inside its own string.',
        'LANG_DIR' => 'Each catalogue suite locates `lang/` from its own directory: LangParityTest sits one level under the package, the registry and TUI suites two. The depth is where the file lives, not drift; the identical pair lives on the duplication map.',
        'MARKER' => 'Unrelated sentinels sharing a word; the one identical pair lives on the duplication map.',
        'MODEL' => 'Each SGLang suite names the deployment whose tool-call markup it feeds: DeepSeek-V4 for the A8 DSML hold-back, MiniMax-M2.7 for the XML suites; the ids differ because the dialects under test do. The identical MiniMax pair lives on the duplication map.',
        'RUN_ID' => 'Two unrelated sub-agent run ids: the inbox-drain suite and the main-mailbox wake suite each name their own fixture run; any id works as long as each suite is self-consistent.',
        'ROWS' => 'Per-fixture terminal geometry from unrelated suites that named one constant the same.',
        'SSE_BODY' => 'Each provider suite feeds its own SSE payload under a shared name.',
        'SENTINEL' => 'Unrelated suites plant their own sentinel payload under one word; the values differ because the claims under test do.',
        'SECRET' =>
            'Two containment suites plant their own smuggled-secret sentinel under one word; the payloads differ because the suites test different imports.',
        'GENERATION' => 'The live agent-lines suite stamps its own turn generation; any value works as long as each suite is self-consistent. The identical pair lives on the duplication map.',
        'WINDOW' => 'The absolute-threshold suite sizes a 1M-token window, the case roadmap 2.9 exists for; the compaction suites drive a small one. The identical trio lives on the duplication map.',
        'NOW' => 'Two unrelated fixed clocks: a Unix timestamp for the model-metadata cache age, a small float for the agent line\'s elapsed time.',
        'CAPTION' => 'The tool-result wire siblings each feed their own leg\'s caption text (an image caption against a PDF caption) as the tool_result payload; the values differ because the leg under test does, and the shared VERTEX_MODEL pair lives on the duplication map.',
        'T0' => 'Two unrelated nominal clocks that share an abbreviation: the resume-cost suite pins 1_700_000_000 as an int because its value is fed to DateTimeImmutable("…") for transcript-age arithmetic, while the away-tracker suite pins 1_800_000_000.0 as a float because AwayTracker::focusLost()/focusGained() take float instants and its pins ride sub-second offsets. Neither file reads the other, and the int/float spelling is each suite\'s own time type rather than one copy fixed in one place, so consolidating would couple two clocks that re-roll independently (adjudicated 2026-10-31, master guard-cure t677, after the C-TUI-3.g weld landed the away-tracker file beside the older estimate suite).',
        'REQUEST_TIMEOUT_SECONDS' => 'The stdin-wedge suite gives fixtures that do answer a generous 10 s exchange budget, so a red row is failing on the drain; the stderr-drain pair\'s 1 s bounds only an unanswered shutdown request. Different clocks for different jobs; the identical pair lives on the duplication map.',
    ];

    /**
     * NO CLASS CONSTANT IS DUPLICATED OR DRIFTED WITHOUT A ROW SAYING SO, in
     * either polity, and no row outlives the pair it was written for.
     *
     * THE E481 HALF THAT WAS LEFT OPEN when its `test*` arm landed: the alphabet
     * was widened to public test methods and a constant was still not one of
     * those. E481's preferred remedy was to widen the walk; this is that
     * widening, with the split E481 did not foresee — a const has no body to
     * anchor on, so its report is its value, and for a short value "identical"
     * and "one edit away" are different questions with different honest answers
     * (the census of the shared fixture versus the per-polity roster above).
     *
     * THE LIVENESS FIXTURES COME FIRST because every tree assertion below is an
     * absence over a report that SUBTRACTS nothing — a const walk returning two
     * empty arrays would otherwise pass it with no comparison ever made.
     */
    public function testNoDuplicatedConstIsUnrecordedInEitherPolity(): void
    {
        $twin = [
            'a/A.php' => "<?php\nclass A { private const PROBE_BOUND = 0.5; }\n",
            'b/B.php' => "<?php\nclass B { private const PROBE_BOUND = 0.5; }\n",
        ];
        [$duplication, $drift, $unreadable] = self::constReport($twin);
        $this->assertSame([], $unreadable, 'two well-formed const declarations were filed as unparseable');
        $this->assertArrayHasKey(
            'PROBE_BOUND',
            $duplication,
            'two byte-identical copies of one constant were not counted as duplicated. Until '
                . 'this passes, every absence below is a statement about a walk that is not '
                . 'running, and the pair E481 named by name is still unpoliced',
        );
        $this->assertSame([], $drift, 'an identical pair landed in the drift polity');

        $reValued = ['b/B.php' => \str_replace('0.5', '0.6', $twin['b/B.php'])];
        [$duplication, $drift] = self::constReport(['a/A.php' => $twin['a/A.php']] + $reValued);
        $this->assertSame([], $duplication, 'a re-valued copy was still called identical');
        $this->assertArrayHasKey(
            'PROBE_BOUND',
            $drift,
            'the half-fixed copy — the shape E481 exists for — was not reported at bound one',
        );

        // THE POLITY BOUND: values more than one token apart are two different
        // constants that share a word, and this file has always declined to
        // compare those. The control is two multi-token values.
        [$duplication, $drift] = self::constReport([
            'a/A.php' => "<?php\nclass A { private const PROBE = ['x', 'y']; }\n",
            'b/B.php' => "<?php\nclass B { private const PROBE = ['p', 'q']; }\n",
        ]);
        $this->assertSame(
            [],
            $duplication + $drift,
            'two consts whose values differ by MORE than the bound were reported; the bound is '
                . 'what separates a copy from a namesake and the rosters argue only the shape '
                . 'inside it',
        );

        // RULE 14, CONST EDITION: a value the walk cannot close, and a name
        // declared twice in one file, are REPORTED rather than dropped — the
        // first is an unreadable declaration, the second has nowhere to go in a
        // name => file => value report.
        [, , $truncated] = self::constReport(['c/C.php' => "<?php\nclass C { private const PROBE =\n"]);
        $this->assertNotSame([], $truncated, 'a const whose value never terminates was silently dropped');
        [, , $twice] = self::constReport(['d/D.php' => "<?php\nclass D { private const PROBE = 1; private const PROBE = 2; }\n"]);
        $this->assertNotSame([], $twice, 'one file declared the same constant name twice and the report kept one without saying so');

        $sources = [];
        foreach (self::everyTestFile() as $relative => $path) {
            $sources[$relative] = (string) \file_get_contents($path);
        }

        [$duplication, $drift, $unreadable] = self::constReport($sources);

        $this->assertSame(
            [],
            $unreadable,
            'this walk could not read a class constant in the tree. A declaration silently '
                . 'dropped is a constant this guard has stopped comparing, which is '
                . 'indistinguishable from one it has cleared.',
        );

        $pairCount = static fn (array $report): int => \array_sum(\array_map('count', $report));
        $this->assertGreaterThan(
            0,
            $pairCount($duplication) + $pairCount($drift),
            'the const walk found no cross-file pair of either polity anywhere under tests/. '
                . 'That is either a consolidation nobody ran or a dead walk — and a dead one '
                . 'satisfies the two absences below perfectly',
        );

        $polities = [
            'duplication' => [$duplication, self::ACCEPTED_CONST_DUPLICATION],
            'drift' => [$drift, self::ACCEPTED_CONST_DRIFT],
        ];

        $unrecorded = [];
        $stale = [];
        foreach ($polities as $polity => [$report, $roster]) {
            foreach ($report as $name => $pairs) {
                if (isset($roster[$name])) {
                    continue;
                }
                $unrecorded[] = $polity . ' ' . $name . ': ' . \implode('; ', $pairs);
            }
            foreach ($roster as $name => $reason) {
                $this->assertNotSame('', \trim($reason), $name . ' is rostered without a reason');
                if (!isset($report[$name])) {
                    $stale[] = $polity . ' ' . $name;
                }
            }
        }

        $this->assertSame(
            [],
            $unrecorded,
            'two files declare a class constant of the same name, either byte-identically (the '
                . 'copy that has not drifted yet) or within ' . self::DRIFT_BOUND . ' token of '
                . 'each other (the copy fixed in only one place). A short value cannot tell '
                . 'those apart from two unrelated consts that share a word, so the difference '
                . 'is decided by a human once, per polity: consolidate the copies behind one '
                . 'provider, or add the name to ACCEPTED_CONST_DUPLICATION or '
                . 'ACCEPTED_CONST_DRIFT with the reason — the wrong map reds, because the row '
                . 'claims which shape the pair has.',
        );

        $this->assertSame(
            [],
            $stale,
            'a const roster row whose pair no longer exists in its polity. The rows are '
                . 'per-polity on purpose: an identical pair that was re-valued in one file '
                . 'belongs to the drift map now, a drifted pair someone equalised belongs to '
                . 'the duplication map, and a consolidated pair belongs to neither. MOVE OR '
                . 'DELETE the row — a licence nobody needs is a hole with paperwork.',
        );
    }

    /**
     * THE `significantTokens()` FAMILY STAYS ONE CANONICAL TRAIT PLUS THE ONE
     * RECORDED OUTLIER (E331, E356).
     *
     * E331 counted five copies; E356 folded them into
     * {@see \SugarCraft\Code\Tests\Support\DropsInsignificantTokensTrait} and
     * measured that the Config census file's copy is not the same helper wearing
     * a different spelling but a different contract — it returns `list<PhpToken>`
     * from `PhpToken::tokenize()` and its every walk reads `$t->text` and
     * `$t->is([...])`, so folding it in would be a rewrite of that file, not a
     * consolidation. E356 left the choice on the table: port it, or pin the
     * divergence. THIS IS THE PIN. A third copy arrives as a red naming the
     * file: use the trait —PhpToken shape included, no new spelling of
     * significantTokens() may enter `tests/` without editing this list and the
     * reason it is allowed to exist.
     */
    public function testTheSignificantTokensFamilyStaysCanonicalPlusTheRecordedOutlier(): void
    {
        $declared = [];
        $phpTokenShaped = [];
        foreach (self::everyTestFile() as $relative => $path) {
            $source = (string) \file_get_contents($path);
            if (\preg_match('/function\s+significantTokens\s*\(/', $source) !== 1) {
                continue;
            }
            $declared[] = $relative;
            // THE SHAPE IS READ FROM THE DECLARATION DOWN, not from the whole
            // file: the trait's doc-block NAMES the outlier's `PhpToken::tokenize()`
            // — it is explaining exactly which copy it is not — so a file-wide
            // substring test calls both files PhpToken-shaped. What the pin asks
            // is which helper each file DECLARES, and that lives after the name.
            $declaration = \substr($source, (int) \strpos($source, 'function significantTokens'));
            if (\str_contains($declaration, 'PhpToken::tokenize')) {
                $phpTokenShaped[] = $relative;
            }
        }
        \sort($declared);

        $this->assertSame(
            ['Config/ReadmeJsonErrorContractDriftTest.php', 'Support/DropsInsignificantTokensTrait.php'],
            $declared,
            'the significantTokens() family is a canonical trait plus exactly one recorded '
                . 'PhpToken-shaped outlier. This assertion is also the pin that keeps the '
                . 'search honest: a roster that matches nothing (a rename, a deleted outlier) '
                . 'reddens here rather than quietly shrinking the population it guards. A new '
                . 'copy must consume DropsInsignificantTokensTrait — five copies and one '
                . 'inline spelling is what E331/E356 measured before the extraction, and the '
                . 'mutation afterwards proved three of five consumers were not testing the '
                . 'comment half of their own helper. If the outlier is being ported, delete '
                . 'the pin and the divergence together.',
        );

        $this->assertSame(
            ['Config/ReadmeJsonErrorContractDriftTest.php'],
            $phpTokenShaped,
            'the file the divergence was recorded FOR is no longer the PhpToken-shaped copy, '
                . 'which means either the port happened (retire this whole test — the trait is '
                . 'the family now) or the pin is describing a pair of files that have since '
                . 'swapped shapes for no argued reason',
        );
    }

    /**
     * The two const polities over a map of path => source.
     *
     * Same shape as {@see driftReport()} on purpose: sources in, reports out,
     * so the synthetic fixtures and the tree run go through exactly this walk
     * and there is no second definition of "duplicated const" to slip between.
     * Every class constant is read regardless of modifier — a constant is a
     * VALUE, and the visibility keyword changes who may read it, not whether a
     * second file carries a copy of it.
     *
     * @param array<string,string> $sources
     *
     * @return array{array<string,list<string>>, array<string,list<string>>, list<string>}
     *         name => identical-value pair descriptions, name => within-bound
     *         pair descriptions, unparseable declarations.
     */
    private static function constReport(array $sources): array
    {
        $byName = [];
        $unreadable = [];

        foreach ($sources as $relative => $source) {
            $tokens = \token_get_all($source);
            $count = \count($tokens);

            for ($i = 0; $i < $count; $i++) {
                if (!\is_array($tokens[$i]) || $tokens[$i][0] !== \T_CONST) {
                    continue;
                }

                // ONE STATEMENT CAN DECLARE SEVERAL CONSTANTS
                // (`const A = 1, B = 2;`), and a walk that read only the first
                // name after T_CONST would drop the rest in silence — the exact
                // unsafe half E610 and E565 each recorded for the method walk.
                // The inner loop consumes names until the statement's `;`.
                for ($j = $i + 1; ; $j++) {
                    $name = null;
                    for (; $j < $count; $j++) {
                        $candidate = $tokens[$j];
                        if (\is_array($candidate)
                            && \in_array($candidate[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)
                        ) {
                            continue;
                        }
                        if (\is_array($candidate) && self::isIdentifier($candidate[1])) {
                            $name = $candidate[1];
                        }
                        $j++;

                        break;
                    }
                    if ($name === null) {
                        $unreadable[] = $relative
                            . ': a const declaration whose name this walk cannot read';

                        break;
                    }

                    $value = [];
                    $depth = 0;
                    $closed = false;
                    $statementEnds = false;
                    for (; $j < $count; $j++) {
                        $token = $tokens[$j];
                        $id = \is_array($token) ? $token[0] : null;
                        $text = \is_array($token) ? $token[1] : $token;
                        if ($id === \T_END_HEREDOC) {
                            // THE `;` THAT ENDS A HEREDOC VALUED CONST RIDES INSIDE THE
                            // CLOSING LABEL TOKEN, so no later token can ever equal the
                            // bare `;` this walk watches for. Without this arm every
                            // heredoc const in the tree arrives as truncated — the shape
                            // a wrong instrument makes green look like red, and the
                            // reason this arm has a known-answers control in the test
                            // above rather than only in the tree run.
                            $value[] = $id . ':' . $text;
                            $closed = true;
                            $statementEnds = true;

                            break;
                        }
                        if ($text === '(' || $text === '['
                            || $text === '{' || $id === \T_CURLY_OPEN
                            || $id === \T_DOLLAR_OPEN_CURLY_BRACES) {
                            $depth++;
                        } elseif ($text === ')' || $text === ']' || $text === '}') {
                            $depth--;
                        } elseif ($depth === 0 && $text === ';') {
                            $closed = true;
                            $statementEnds = true;

                            break;
                        } elseif ($depth === 0 && $text === ',') {
                            $closed = true;

                            break;
                        }
                        if ($id !== null
                            && \in_array($id, [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)
                        ) {
                            continue;
                        }
                        // A HEREDOC CHUNK IS ONE TOKEN THE LEXER HANDS BACK FOR A
                        // WHOLE SCRIPT, and a divergence measured in tokens would
                        // then read two entirely different fixtures — a rewrite of
                        // every line — as ONE edit apart, inside the bound, next to
                        // the literal that really moved. The method walk cannot hit
                        // this because bodies walk token by token; the value walk
                        // has to say so. Split on newlines and the unit of
                        // comparison is the line the author edited, which is what
                        // the bound has always counted.
                        if ($id === \T_ENCAPSED_AND_WHITESPACE) {
                            foreach (\explode("\n", $text) as $line) {
                                if ($line !== '') {
                                    $value[] = $id . ':' . $line;
                                }
                            }

                            continue;
                        }
                        $value[] = $id === null ? $text : $id . ':' . $text;
                    }

                    if (!$closed) {
                        $unreadable[] = $relative . ': ' . $name
                            . ': the const value walk met no top-level `;` — the declaration '
                            . 'is truncated and its value reaches no comparison';

                        break;
                    }

                    if (isset($byName[$name][$relative])) {
                        $unreadable[] = $relative . ': ' . $name
                            . ' is declared twice in this file, and this report keeps one value '
                            . 'per file per name - so one of the two would be compared and the '
                            . 'other silently dropped';
                    }
                    $byName[$name][$relative] = $value;

                    if ($statementEnds) {
                        break;
                    }
                }
            }
        }

        $duplication = [];
        $drift = [];

        foreach ($byName as $name => $byFile) {
            $files = \array_keys($byFile);
            $count = \count($files);
            for ($a = 0; $a < $count; $a++) {
                for ($b = $a + 1; $b < $count; $b++) {
                    $left = $byFile[$files[$a]];
                    $right = $byFile[$files[$b]];
                    if ($left === $right) {
                        // The pair description carries the fact, not the whole value:
                        // the roster row beside it already says what the shared
                        // literal is, and an 11-element array in failure text helps
                        // nobody read the red.
                        $duplication[$name][] = $files[$a] . ' [identical] vs '
                            . $files[$b] . ' [identical]';

                        continue;
                    }
                    [$leftCore, $rightCore] = self::divergenceCore($left, $right);
                    if (\count($leftCore) > self::DRIFT_BOUND || \count($rightCore) > self::DRIFT_BOUND) {
                        continue;
                    }
                    $drift[$name][] = $files[$a] . ' [' . \implode(' ', $leftCore) . '] vs '
                        . $files[$b] . ' [' . \implode(' ', $rightCore) . ']';
                }
            }
        }

        return [$duplication, $drift, $unreadable];
    }
}
