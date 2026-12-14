<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\ArgvParser;
use SugarCraft\Code\Cli\HeadlessPermissionPrompt;
use SugarCraft\Code\Cli\NonInteractive;
use SugarCraft\Code\Events\ToolFinished;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\DenialKind;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Providers\CompleteRequest;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Providers\EmbeddingsRequest;
use SugarCraft\Code\Providers\EmbeddingsResponse;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tests\Support\HostProc;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolCall;
use SugarCraft\Code\Tools\ToolResult;

/**
 * E173: `--output-format json` carries the tool calls the run REFUSED.
 *
 * THE GAP, as {@see \SugarCraft\Code\Cli\HeadlessPermissionPrompt}'s own
 * docblock stated it: three of that class's four shapes are refusals and all
 * three land on stderr only, while the caller it names — "whose entire view of
 * the run is stdout plus an exit code" — read
 * `{"result": "<the model's answer>"}` for a turn in which a tool was stopped.
 * The model saw the refusal and answered around it; the operator could not see
 * it at all.
 *
 * WHY THE SEAM IS THE EVENT STREAM AND NOT THE APPROVER. The approver is built
 * four frames away, inside {@see \SugarCraft\Code\Cli\Bootstrap::backend()}'s
 * private `withConsolePermissionPrompt()`, from a gate this class never holds —
 * so {@see NonInteractive} cannot wrap it without a second copy of the mode
 * decision. It does not need to: a blocked call terminates through
 * {@see \SugarCraft\Code\Runtime::failure()}, which emits a
 * {@see ToolFinished} carrying the reason, and `Backend::complete()`'s third
 * argument is exactly that stream.
 *
 * THE PIN THAT MATTERS IS THE END-TO-END ONE.
 * {@see testARealEngineTurnPutsItsBlockedToolCallInTheJsonDocument()} drives a
 * real {@see EngineBackend} with a real hook gate and asserts on the decoded
 * document, so nothing in this file assumes what `Runtime` writes into a
 * blocked call's result. The fake-backend cases below pin the document's SHAPE,
 * which an engine turn cannot vary; the engine case pins the CLASSIFICATION,
 * which is the half that would rot silently if `Runtime` reworded its verdict.
 *
 * @see \SugarCraft\Code\Cli\NonInteractive::refusalFrom() for why the roster
 *      that decides what a refusal is belongs to {@see Chat} rather than here.
 */
final class NonInteractiveRefusalDocumentTest extends TestCase
{
    /**
     * THE END-TO-END CASE, and the reason the rest of the file is allowed to
     * use fakes.
     *
     * A real {@see EngineBackend}, a real provider round-trip that asks for
     * `Bash rm -rf ./build`, and the shipped hook gate that stops it. Nothing
     * here names the string `Runtime` renders a blocked call with — the
     * assertion is that the refusal ARRIVES in the document, so a reword of
     * that verdict reds this test instead of silently emptying the array.
     *
     * That is the failure this test exists for: {@see NonInteractive} matches
     * {@see Chat::DENIED_ERROR_PREFIXES} against the result text, and a roster
     * matched against a string nobody re-checks is a guard with a hole shaped
     * exactly like the next reword.
     */
    public function testARealEngineTurnPutsItsBlockedToolCallInTheJsonDocument(): void
    {
        $tool = $this->bashSpyTool();
        $backend = EngineBackend::new($this->providerAskingToDeleteABuildTree(), 'bash')
            ->withTools([$tool]);

        $document = $this->documentFrom($backend, NonInteractive::EXIT_OK);

        // The spy exists to be READ. Without this the whole file would pass on
        // a gate that reported a denial and ran the command anyway, which is
        // the one outcome none of the document assertions can distinguish.
        self::assertFalse(
            $tool->executed,
            'the gate reported a refusal and the tool ran regardless; the document is honest and the '
            . 'behaviour it describes is not',
        );

        self::assertArrayHasKey(
            'refusals',
            $document,
            'a real engine turn whose tool call the hook gate stopped emitted a document with no refusals '
            . 'in it; the whole of what a JSON consumer learns about that call is nothing',
        );
        self::assertCount(1, $document['refusals']);
        self::assertSame('Bash', $document['refusals'][0]['tool']);
        self::assertNotSame('', $document['refusals'][0]['reason']);
        // E250: the entry carries the KIND as a token, so a consumer outside
        // PHP does not have to re-match the prefix `reason` opens with. A real
        // gate ASK that no approver answers is an `unanswered` refusal, and this
        // is the one row in this file driven by a REAL EngineBackend rather than
        // by a hand-built event, so it is where the token is worth asserting.
        self::assertSame(DenialKind::Unanswered->token(), $document['refusals'][0]['kind']);

        // The answer is still the answer. A refusal is additional information,
        // never a replacement for the turn's result.
        self::assertIsString($document['result']);
    }

    /**
     * THE CLASSIFIER'S KNOWN-POSITIVE CONTROL, run against the same engine.
     *
     * The test above asserts the document carries the refusal. This one
     * asserts WHY it could: the text the engine actually produced for a
     * blocked call still starts with one of {@see Chat::DENIED_ERROR_PREFIXES}.
     * Separated so that a failure says which of the two halves broke — an
     * empty `refusals` array with this test green means the wiring went, and
     * with this test red means the roster and `Runtime` have drifted apart.
     */
    public function testTheEngineStillRendersABlockedCallWithATextTheDeniedRosterMatches(): void
    {
        $tool = $this->bashSpyTool();
        $backend = EngineBackend::new($this->providerAskingToDeleteABuildTree(), 'bash')
            ->withTools([$tool]);

        $events = [];
        $backend->complete([Message::user('nuke it')], null, static function (object $e) use (&$events): void {
            $events[] = $e;
        });

        $finished = array_values(array_filter($events, static fn(object $e): bool => $e instanceof ToolFinished));
        self::assertCount(1, $finished, 'the engine emitted no ToolFinished at all; this control proves nothing');
        self::assertTrue($finished[0]->result->isError());
        self::assertFalse($tool->executed, 'the gate errored the call and the tool ran anyway');

        $matched = false;
        foreach (Chat::DENIED_ERROR_PREFIXES as $prefix) {
            if (str_starts_with($finished[0]->result->content(), $prefix)) {
                $matched = true;
            }
        }
        self::assertTrue(
            $matched,
            'the engine renders a blocked tool call as "' . $finished[0]->result->content() . '", which no '
            . 'entry in Chat::DENIED_ERROR_PREFIXES matches. The TUI would draw it as an ordinary failure '
            . 'and the JSON document would omit it entirely',
        );
        // Audit F-P8: the text is for the model and a human; what a reader
        // classifies on is the kind the engine stamped, and it must arrive.
        self::assertSame(
            DenialKind::Unanswered,
            $finished[0]->result->denial(),
            'the engine refused the call but the ToolFinished it emitted carries no denial kind, so every '
            . 'reader that classifies on the field reports it as an ordinary failure',
        );
    }

    /**
     * A TURN THAT REFUSES NOTHING EMITS THE STABLE KEY SET.
     *
     * `refusals` is a STABLE key of the success document (owner ruling
     * 2026-11-06, lane wf-s5): the zero-refusal run must carry it as the
     * empty array, so a driver branches on data and never on presence. The
     * optionality that used to live here held only for THIS document —
     * {@see \SugarCraft\Code\Tests\Integration\BinCandyCodeAutoloadGuardTest}
     * compares `array_keys()` against a document `bin/candy-code` hand-rolls
     * before `vendor/autoload.php` exists, but that comparison covers the
     * ERROR document only, and the error document keeps its conditionality.
     */
    public function testATurnThatRefusesNothingEmitsTheStableKeySet(): void
    {
        $backend = $this->backendEmitting([]);

        $document = $this->documentFrom($backend, NonInteractive::EXIT_OK);

        self::assertSame(['schema', 'result', 'refusals'], array_keys($document));
        self::assertSame([], $document['refusals'], 'the zero polarity is an empty array, not a missing key');
    }

    /**
     * THE STABLE SHAPE, IN BYTES.
     *
     * The key-set pin above proves presence; this pins the wire itself, so a
     * consumer may match on the exact compact document and a mutation that
     * drops or reorders the key cannot hide behind a tolerant decode.
     */
    public function testACleanJsonDocumentCarriesTheEmptyRefusalsArrayInBytes(): void
    {
        self::assertSame(
            '{"schema":1,"result":"the answer","refusals":[]}',
            NonInteractive::format(Message::assistant('the answer'), NonInteractive::FORMAT_JSON),
        );
    }

    /**
     * A SCHEMA ANSWER AND REFUSAL ROWS LIVE IN SEPARATE KEYS.
     *
     * `--json-schema` constrains the provider's reply, and the ledger is the
     * envelope's own fact: the schema'd `result` must parse back to exactly
     * the model's object with no refusal rows folded into it, while
     * `refusals` sits beside it as the third key — outside whatever contract
     * the caller asked the model to honor.
     */
    public function testSchemaAnswerAndRefusalRowsStayInSeparateKeys(): void
    {
        $rows = [['tool' => 'Edit', 'kind' => DenialKind::Refused->token(), 'reason' => 'Permission denied: by policy']];

        $document = json_decode(
            NonInteractive::format(
                Message::assistant('{"verdict":"pass"}'),
                NonInteractive::FORMAT_JSON,
                $rows,
                'session-under-test',
                null,
                [],
                true,
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame(
            ['schema', 'result', 'refusals', 'session_id', 'json_schema_applied'],
            array_keys($document),
        );
        self::assertSame(['verdict'], array_keys(json_decode($document['result'], true, 512, JSON_THROW_ON_ERROR)),
            'refusal rows must never be folded into the schema-constrained result');
        self::assertSame($rows, $document['refusals']);
    }

    /**
     * A TOOL THAT RAN AND FAILED IS NOT A REFUSAL.
     *
     * The negative case is as load-bearing as the positive one: a classifier
     * that takes every errored result turns `refusals` into "tool calls that
     * did not go well", which is a different and much less useful claim — the
     * model saw those errors and answered around them, and the operator can
     * read the answer.
     */
    public function testAToolThatRanAndReturnedAnErrorIsNotReportedAsARefusal(): void
    {
        $backend = $this->backendEmitting([
            ['Read', 'Tool error: ENOENT /nope', true],
            ['Bash', 'Hook denied: rm -rf is not allowed', true, DenialKind::Hook],
            ['Grep', 'no matches', false],
            // Audit F-P8: a call that RAN and printed a refusal-shaped line
            // before failing — a Bash `printf 'Permission denied: …'; exit 1`.
            // No kind was stamped, because nothing refused it.
            ['Bash', 'Permission denied: rm -rf was blocked by policy', true],
        ]);

        $document = $this->documentFrom($backend, NonInteractive::EXIT_OK);

        self::assertSame(
            [['tool' => 'Bash', 'kind' => DenialKind::Hook->token(), 'reason' => 'Hook denied: rm -rf is not allowed']],
            $document['refusals'],
            'the refusal list is not the error list; a call that ran and failed is a result',
        );
    }

    /**
     * EVERY REFUSAL, IN THE ORDER THE TURN RAISED THEM.
     *
     * A turn can block several calls, and collapsing them to a boolean or to
     * the first one loses precisely what a consumer would act on.
     */
    public function testEveryRefusedCallIsListedInTheOrderTheTurnRaisedThem(): void
    {
        $backend = $this->backendEmitting([
            ['Bash', 'Hook denied: rm -rf is not allowed', true, DenialKind::Hook],
            ['Write', 'Permission denied: /etc/passwd', true, DenialKind::Refused],
        ]);

        self::assertSame(
            [
                ['tool' => 'Bash', 'kind' => DenialKind::Hook->token(), 'reason' => 'Hook denied: rm -rf is not allowed'],
                ['tool' => 'Write', 'kind' => DenialKind::Refused->token(), 'reason' => 'Permission denied: /etc/passwd'],
            ],
            $this->documentFrom($backend, NonInteractive::EXIT_OK)['refusals'],
        );
    }

    /**
     * THE REFUSALS RIDE ON THE ERROR DOCUMENT TOO.
     *
     * A turn can block a call and then have the backend throw, and that
     * consumer has LESS other information than the successful one, not more.
     * Attaching the array only to the success document would drop it from
     * exactly the runs it matters most on.
     */
    public function testARefusalRaisedBeforeTheBackendThrowsStillReachesTheDocument(): void
    {
        $backend = $this->backendEmitting(
            [['Bash', 'Hook denied: rm -rf is not allowed', true, DenialKind::Hook]],
            throw: new \RuntimeException('provider went away'),
        );

        $document = $this->documentFrom($backend, NonInteractive::EXIT_FAILURE);

        self::assertNull($document['result']);
        self::assertSame('backend', $document['error']['type']);
        self::assertSame(
            [['tool' => 'Bash', 'kind' => DenialKind::Hook->token(), 'reason' => 'Hook denied: rm -rf is not allowed']],
            $document['refusals'],
        );
    }

    /**
     * `--output-format text` PUTS THE ANSWER ON STDOUT AND NOTHING ELSE, and
     * that survived the refusal line landing (E219).
     *
     * WHAT THIS DOC-BLOCK SAID FIRST: that the format "does not need touching:
     * on that format the operator is at the terminal, where
     * {@see \SugarCraft\Code\Cli\HeadlessPermissionPrompt} has already
     * written every refusal to stderr". Round 47 measured that false — that
     * class settles an ASK and nothing else reaches it, so a plain hook DENY
     * reached NEITHER channel under `text`. WHAT IT SAID SECOND: that closing
     * the gap "belongs on the DENY path in `Runtime`". WHAT IS TRUE NOW: the
     * gap is closed and that second sentence was wrong too — see
     * {@see testAHookDenialNowReachesStderrOnTheTextFormat()} for where the
     * line actually went and why `Runtime` was the wrong owner.
     *
     * WHY THIS TEST STILL EARNS ITS PLACE, unchanged in substance across both
     * rewrites: the assertion is not "the operator is informed". It is that
     * STDOUT under `text` is the answer and nothing else, which is the contract
     * a shell pipeline depends on and the reason the refusal list was not
     * simply printed here. The E219 line went to stderr precisely so this stays
     * true, and this test is what says so.
     */
    public function testTextFormatStillPrintsTheAnswerAndNothingElse(): void
    {
        $backend = $this->backendEmitting([['Bash', 'Hook denied: rm -rf is not allowed', true, DenialKind::Hook]]);

        ob_start();
        $code = NonInteractive::run(
            ArgvParser::parse(['candy-code', '-p', 'go']),
            $backend,
            NonInteractive::FORMAT_TEXT,
        );
        $stdout = (string) ob_get_clean();

        self::assertSame(NonInteractive::EXIT_OK, $code);
        self::assertSame("the answer\n", $stdout);
    }

    /**
     * `Runtime` WRITING TO STDERR NOWHERE IS A PROPERTY THIS BUILD DEPENDS ON,
     * AND THE FIVE PLACES THAT USED TO CALL IT A GAP HAD THE OWNER WRONG.
     *
     * WHAT THOSE FIVE PLACES SAID — {@see \SugarCraft\Code\Cli\NonInteractive::run()},
     * {@see \SugarCraft\Code\Cli\NonInteractive::format()},
     * {@see \SugarCraft\Code\Cli\NonInteractive::emitErrorDocument()},
     * {@see testTextFormatStillPrintsTheAnswerAndNothingElse()} and
     * `README.md`: that a hook DENY reaches neither channel under
     * `--output-format text`, that this was a real gap, and that "the fix is a
     * stderr line on the deny path in `Runtime`". The first two clauses were
     * measured and true. THE THIRD WAS A PRESCRIPTION, AND IT DOES NOT SURVIVE
     * THE OTHER CALLER.
     *
     * WHAT IS TRUE NOW. `Runtime` is the ENGINE, not the headless CLI.
     * {@see \SugarCraft\Code\Backend\EngineBackend::completeAsync()}
     * `pcntl_fork()`s and runs the same `Runtime` in the child; the fork site
     * closes and re-blocks its socket pair and touches no standard stream, so
     * the child inherits descriptor 2 from the parent — and on the interactive
     * path that parent is a `Program` holding the ALTERNATE SCREEN open. A
     * refusal line written from `Runtime::gate()` would paint onto a live TUI
     * frame on every denied call. The TUI is not the surface that was missing
     * one anyway: it already draws a refusal struck through
     * ({@see \SugarCraft\Code\Chat::isDeniedResult()}), which is why the gap
     * was headless-only. So the line went to
     * {@see \SugarCraft\Code\Cli\NonInteractive}, which owns its console,
     * and `Runtime`'s silence became a thing to KEEP rather than a thing to
     * fix.
     *
     * WHY THE SCANNER SURVIVED THE INVERSION. Its assertion is byte-identical
     * to round 47's and its meaning is the opposite: then it said "the gap is
     * still open, and the day it closes, come update the prose"; now it says
     * "this file must not acquire the write, because the alternate screen is
     * underneath it". A guard whose failure message rots is worse than no
     * guard, so the message is rewritten with it.
     *
     * @see testAHookDenialNowReachesStderrOnTheTextFormat() for the positive
     *      half — that the line does exist, on the surface that owns it.
     */
    public function testRuntimeStillWritesNothingToStderrBecauseTheTuiForksIntoIt(): void
    {
        // KNOWN-POSITIVE FIRST (rule 15): an absence is not evidence unless the
        // same test shows the scanner can still find a presence. Assembled from
        // parts so this file cannot be scanned into reddening on its own
        // fixture if the scan set is ever widened past Runtime.
        $err = 'STD' . 'ERR';
        self::assertSame(
            [$err],
            self::stderrWritesIn("<?php \fwrite(\{$err}, \$e->getMessage());
"),
            'the stderr scanner can no longer see a write it is looking straight at; the absence asserted '
            . 'below proves nothing',
        );
        self::assertSame(
            ['php://stderr'],
            self::stderrWritesIn("<?php \$h = fopen('php://stderr', 'w');
"),
        );
        // THE THREE SPELLINGS THAT ARE NOT THE CONSTANT. `php://fd/2` was
        // MEASURED as a SURVIVING mutation before this scan was widened;
        // `/dev/stderr` was killed only because the path happens to contain
        // the substring `stderr`, which is an accident and not a guard.
        // Assembled from parts so this file cannot red itself if the scan set
        // is ever widened past Runtime.
        self::assertSame(
            ['php://fd/2'],
            self::stderrWritesIn('<?php \fwrite(\fopen("php:' . '//fd/2", "w"), $e);'),
            'the scanner cannot see a write to descriptor 2 through the fd wrapper, which is the shape that '
            . 'survived it',
        );
        self::assertSame(
            ['/dev/stderr'],
            self::stderrWritesIn('<?php \file_put_contents("/dev/' . 'stderr", $e);'),
        );
        self::assertSame(
            ['/dev/err'],
            self::stderrWritesIn('<?php \fopen("/dev/' . 'err", "w");'),
        );

        // AND THE NEGATIVES, so the widening above is not simply "match more".
        self::assertSame([], self::stderrWritesIn("<?php echo 'on stdout';
"));
        self::assertSame(
            [],
            self::stderrWritesIn('<?php $h = \fopen("php:' . '//fd/1", "w");'),
            'the scanner now calls a write to descriptor 1 a write to stderr',
        );

        $runtime = @file_get_contents(\dirname(__DIR__, 2) . '/src/Runtime.php');
        if ($runtime === false) {
            // Loud, never "it is fine": this guard cannot answer for a file it
            // could not read.
            throw new \RuntimeException('src/Runtime.php could not be read; this guard cannot answer for it');
        }

        self::assertSame(
            [],
            self::stderrWritesIn($runtime),
            'Runtime now writes to stderr. EngineBackend::completeAsync() forks and runs Runtime in a child '
            . 'that inherits descriptor 2 from the interactive Program, so on the TUI path this write lands '
            . 'on top of the alternate screen. If it is the headless refusal notice, that already exists on '
            . 'the surface that owns its console - NonInteractive::noticeRefusal(). Move it there',
        );
    }

    /**
     * THE POSITIVE HALF OF E219: a hook DENY REACHES THE OPERATOR, on the
     * default `text` format, where it used to reach nobody at all.
     *
     * IN A CHILD PROCESS, BECAUSE STDERR CANNOT BE CAPTURED IN THIS ONE.
     * `\STDERR` is a constant bound to descriptor 2 at startup and PHP has no
     * `dup2`, so `ob_start()` cannot see it and there is no seam to swap
     * without giving this class a second global. Asserting the bytes actually
     * arrive on descriptor 2 is the whole claim, so the test pays for a
     * subprocess rather than weakening it into "some method was called".
     *
     * The fixture is the same shape as {@see backendEmitting()}'s: a backend
     * that emits one errored {@see \SugarCraft\Code\Events\ToolFinished}
     * whose text {@see \SugarCraft\Code\Chat::DENIED_ERROR_PREFIXES}
     * recognises, then answers. Both halves are asserted in one run — the
     * answer alone on stdout, the refusal alone on stderr — because the split
     * between the two channels IS the contract, and checking either on its own
     * would pass with them merged.
     */
    public function testAHookDenialNowReachesStderrOnTheTextFormat(): void
    {
        [$stdout, $stderr, $code] = self::runOneShotInAChildProcess(
            'Hook denied: rm -rf is not allowed',
            'text',
            DenialKind::Hook,
        );

        self::assertSame(0, $code, "child failed:\n{$stderr}");
        self::assertSame("the answer\n", $stdout, 'the text format put something other than the answer on stdout');
        self::assertStringContainsString('Bash was not run', $stderr);
        self::assertStringContainsString('Hook denied: rm -rf is not allowed', $stderr);
    }

    /**
     * AND THE THREE DENIAL KINDS ARRIVE DISTINGUISHABLE ON THAT LINE (E210),
     * which is the whole reason the reason string is quoted into it rather than
     * summarised.
     *
     * Driven with the three prefixes {@see \SugarCraft\Code\Runtime}
     * produces, read off that class rather than spelled here so a fourth is
     * covered the day it is added.
     */
    public function testTheStderrLineCarriesWhichKindOfRefusalItWas(): void
    {
        $prefixes = array_filter(
            (new \ReflectionClass(\SugarCraft\Code\Runtime::class))->getConstants(),
            static fn (string $name): bool => str_starts_with($name, 'DENIAL_'),
            \ARRAY_FILTER_USE_KEY,
        );

        self::assertNotSame([], $prefixes, 'no DENIAL_* constants found; this test is driving nothing');

        foreach ($prefixes as $name => $prefix) {
            // Loud, not cast (rule 14). This read `(string) $prefix`, which
            // quietly turns a DENIAL_* that is not a string into something
            // this test then drives and passes on. A guard that cannot judge a
            // value must say so; DenialPrefixRosterTest asserts the same thing
            // over the same constants and the two should not disagree about
            // what is judgeable.
            self::assertIsString($prefix, "Runtime::{$name} is not a string; this test cannot drive it");

            [, $stderr, $code] = self::runOneShotInAChildProcess(
                $prefix . ' because reasons',
                'json',
                DenialKind::from($prefix),
            );

            self::assertSame(0, $code);
            self::assertStringContainsString(
                $prefix . ' because reasons',
                $stderr,
                "a refusal carrying Runtime::{$name} did not name its kind on stderr",
            );
        }
    }

    /**
     * `--output-format json` KEEPS ITS ONE OBJECT ON STDOUT while the same
     * refusal is announced on stderr.
     *
     * The line is written on BOTH formats deliberately (a human running
     * `… --output-format json | jq .` still gets told), so this is the test
     * that says the json contract survived it. `json_decode` on the whole of
     * stdout is the assertion: a stray line anywhere in it fails to parse.
     */
    public function testTheJsonDocumentIsStillAloneOnStdoutWithTheNoticeOnStderr(): void
    {
        [$stdout, $stderr, $code] = self::runOneShotInAChildProcess(
            'Hook denied: rm -rf is not allowed',
            'json',
            DenialKind::Hook,
        );

        self::assertSame(0, $code, "child failed:\n{$stderr}");

        $document = json_decode(trim($stdout), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        self::assertSame('the answer', $document['result']);
        self::assertSame(
            [['tool' => 'Bash', 'kind' => DenialKind::Hook->token(), 'reason' => 'Hook denied: rm -rf is not allowed']],
            $document['refusals'],
        );

        self::assertStringContainsString('Bash was not run', $stderr);
    }

    /**
     * A TURN THAT REFUSES NOTHING SAYS NOTHING — the negative that keeps the
     * three tests above from being satisfied by a notice on every turn.
     *
     * TWO CASES, AND THE SECOND IS THE ONE THAT BITES. A turn with no tool
     * events never calls the observer at all, so on its own it would pass
     * against a `noticeRefusal()` moved OUTSIDE the `$refusal !== null` guard.
     * The second case emits a tool that RAN AND FAILED with a text the roster
     * does not carry: the observer fires, {@see NonInteractive::refusalFrom()}
     * must return null, and nothing must be written. That is also the line this
     * file's whole classification rests on — a failed call is a result the
     * model acted on, a refusal is a call that never happened — so announcing
     * the first as the second would teach the operator to distrust the notice.
     */
    public function testATurnThatRefusesNothingWritesNoRefusalLine(): void
    {
        [$stdout, $stderr, $code] = self::runOneShotInAChildProcess(null, 'text');

        self::assertSame(0, $code, "child failed:\n{$stderr}");
        self::assertSame("the answer\n", $stdout);
        self::assertStringNotContainsString('was not run', $stderr);

        // KNOWN-POSITIVE IN THIS TEST, NOT THE NEXT ONE (rule 15). The
        // neighbouring test carries one and that is not the same thing: this
        // assertion is an emptiness claim about a CHILD PROCESS, and every way
        // the harness can silently stop producing stderr at all — a child that
        // dies before the observer runs, a pipe read that returns '' — makes
        // it pass. One refusal through the same harness on the same channel is
        // what turns "nothing was written" into evidence.
        [, $announced] = self::runOneShotInAChildProcess(
            \SugarCraft\Code\Runtime::DENIAL_HOOK . ' rm -rf is not allowed',
            'text',
            DenialKind::Hook,
        );
        self::assertStringContainsString(
            'was not run',
            $announced,
            'the child harness cannot produce a refusal line at all, so the absence asserted above is the '
            . 'instrument being dead rather than the turn being clean',
        );
    }

    public function testAToolThatRanAndFailedIsNotAnnouncedAsARefusal(): void
    {
        [$stdout, $stderr, $code] = self::runOneShotInAChildProcess('No such file or directory', 'text');

        self::assertSame(0, $code, "child failed:\n{$stderr}");
        self::assertSame("the answer\n", $stdout);
        self::assertStringNotContainsString('was not run', $stderr);

        // Audit F-P8: a failure whose OWN text opens with a roster prefix — a
        // tool printing `Permission denied:` before exiting non-zero — ran,
        // and is no more a refusal than the line above.
        [, $forged] = self::runOneShotInAChildProcess('Permission denied: rm -rf was blocked by policy', 'text');
        self::assertStringNotContainsString('was not run', $forged);

        // KNOWN-POSITIVE (rule 15): the same child harness, the same channel,
        // one roster-matching text away — so "nothing on stderr" above is an
        // absence the instrument could have detected.
        [, $announced] = self::runOneShotInAChildProcess('Hook denied: rm -rf is not allowed', 'text', DenialKind::Hook);
        self::assertStringContainsString('was not run', $announced);
    }

    /**
     * E375, THE QUALIFIER. An ASK that the console approver refuses because
     * there is no terminal to ask at arrives in the document carrying
     * `unattended: true` on its row — the one fact the shared
     * `Permission denied:` reason cannot spell, because fb's
     * {@see \SugarCraft\Code\Tests\Cli\RefusalStderrSurfaceTest} pins that
     * nobody-being-asked and a-person-saying-`n` are byte-identical.
     *
     * Real EngineBackend, real policy ASK (`requireAskForToolNames`), real
     * {@see HeadlessPermissionPrompt} with `interactive: false` — nothing in
     * this shape is hand-built except the provider's two answers. The key
     * ORDER is asserted too, so a qualifier that arrives on hook rows or
     * answers is named by the failure, not by a diff of passing arrays.
     */
    public function testAnAskRefusedWithNoTerminalCarriesTheUnattendedQualifier(): void
    {
        $tool = $this->recordingEditTool();
        $err = \fopen('php://memory', 'w+');
        self::assertIsResource($err);
        $prompt = new HeadlessPermissionPrompt(PermissionMode::Default, null, $err, false);
        $backend = EngineBackend::new($this->providerAskingToEditATextFile(), 'bash')
            ->withTools([$tool])
            ->withPermissionGate(new PermissionGate(PermissionMode::Default))
            ->withPermissionApprover($prompt->approver());

        $document = $this->documentFrom($backend, NonInteractive::EXIT_OK);

        self::assertSame(0, $tool->calls, 'the unattended arm reported a refusal and the tool ran anyway');
        self::assertArrayHasKey('refusals', $document);
        self::assertCount(1, $document['refusals']);
        $row = $document['refusals'][0];
        self::assertSame(
            ['tool', 'kind', 'reason', 'unattended'],
            \array_keys($row),
            'the unattended row is not the four keys this ruling chose; the test above it (no-qualifier '
            . 'rows) pins the three-key shape, so a drift here means the qualifier moved, not the roster',
        );
        self::assertSame('Edit', $row['tool']);
        self::assertSame(DenialKind::Refused->token(), $row['kind']);
        self::assertTrue($row['unattended']);
        self::assertStringStartsWith(DenialKind::Refused->value, $row['reason']);
        \rewind($err);
        self::assertStringContainsString(
            'stdin is not a terminal',
            (string) \stream_get_contents($err),
            'the qualifier fired on a row the no-terminal arm did NOT write — wrong arm, wrong test',
        );

        // THE NOTE IS CONSUMED, NOT STANDING. One more clean turn through the
        // same run machinery must not resurrect a qualifier no arm wrote —
        // the carrier's whole scope claim in one extra assertion.
        $quiet = EngineBackend::new(
            new class implements ProviderInterface {
                public function name(): string { return 'quiet'; }
                public function supportsStreaming(): bool { return false; }
                public function supportsFunctionCalling(): bool { return true; }
                public function supportsVision(): bool { return false; }
                public function supportsDocuments(): bool { return false; }
                public function supportsJsonSchema(): bool { return false; }
                public function contextWindow(): int { return 1000; }
                public function costPer1kTokens(string $m, string $d): float { return 0.0; }
                public function complete(CompleteRequest $r): CompleteResponse { return new CompleteResponse(content: 'done'); }
                public function completeStream(CompleteRequest $r): \Generator { yield new CompleteResponse(content: ''); }
                public function embeddings(EmbeddingsRequest $r): EmbeddingsResponse { return new EmbeddingsResponse([]); }
            },
            'bash',
        )->withTools([$this->recordingEditTool()]);
        $second = $this->documentFrom($quiet, NonInteractive::EXIT_OK);
        self::assertSame([], $second['refusals'], 'a turn that refused nothing carries rows anyway');
    }

    /**
     * E375, THE OTHER ARM. The same ASK, the same `n`, at a terminal that
     * exists: the human refused and the row says exactly that — three keys,
     * no qualifier. This is the test that makes the key above a DISCRIMINATOR
     * rather than a stamp every `refused` row wears; without it, "always set"
     * and "arm-scoped" would both pass, and the ruling's whole point (nobody
     * being asked vs. being asked and refused) would be unaudited prose.
     */
    public function testAHumanAnsweredRefusalCarriesNoQualifier(): void
    {
        $tool = $this->recordingEditTool();
        $in = \fopen('php://memory', 'w+');
        $err = \fopen('php://memory', 'w+');
        self::assertIsResource($in);
        self::assertIsResource($err);
        \fwrite($in, "n\n");
        \rewind($in);
        $prompt = new HeadlessPermissionPrompt(PermissionMode::Default, $in, $err, true);
        $backend = EngineBackend::new($this->providerAskingToEditATextFile(), 'bash')
            ->withTools([$tool])
            ->withPermissionGate(new PermissionGate(PermissionMode::Default))
            ->withPermissionApprover($prompt->approver());

        $document = $this->documentFrom($backend, NonInteractive::EXIT_OK);

        self::assertSame(0, $tool->calls);
        self::assertArrayHasKey('refusals', $document);
        self::assertCount(1, $document['refusals']);
        self::assertSame(
            ['tool', 'kind', 'reason'],
            \array_keys($document['refusals'][0]),
            'a refusal a human answered now carries a fourth key; the unattended qualifier has leaked off '
            . 'the arm that writes it, and the byte-identical reason text no longer marks it',
        );
        self::assertSame(DenialKind::Refused->token(), $document['refusals'][0]['kind']);
        \rewind($err);
        self::assertStringContainsString(
            'refused Edit',
            (string) \stream_get_contents($err),
            'the human arm did not run, so this test proves nothing about which arm the qualifier tracks',
        );
    }

    /**
     * Run one `NonInteractive::run()` turn in a child PHP process and return
     * `[stdout, stderr, exit code]`.
     *
     * $refusalText is the errored tool-result text the backend emits, or null
     * for a turn that emits no tool events at all. $denial is the kind the
     * engine would stamp on it when it IS a refusal (audit F-P8); without one
     * the text is an ordinary failure, whatever it opens with.
     *
     * The script is written to the suite's own sandbox under a name unique to
     * this process, and deleted by exact path — never a glob, because sibling
     * suites own files in the same directory.
     *
     * The prefix names what the file IS rather than the round that added it.
     * It was `sc_r48c_deny_notice_`, which is unique and correct and would
     * still be here, meaning nothing, several rounds after round 48 ended;
     * uniqueness comes from the pid and the sequence number, not the prefix,
     * so the prefix is free to be descriptive.
     *
     * @return array{0: string, 1: string, 2: int}
     */
    private static function runOneShotInAChildProcess(?string $refusalText, string $format, ?DenialKind $denial = null): array
    {
        $autoloadLiteral = var_export(\dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $formatLiteral = var_export($format, true);
        $emit = $refusalText === null
            ? ''
            : <<<'CHILD'
                    $call = new ToolCall('c0', 'Bash', []);
                    if ($onEvent !== null) {
                        $onEvent(ToolStarted::fromCall($call));
                        $onEvent(ToolFinished::fromResult(
                            $call,
                            new ToolResult(toolCallId: 'c0', content: REFUSAL_TEXT, isError: true, denial: DENIAL_KIND),
                        ));
                    }
                CHILD;
        $emit = str_replace(
            ['REFUSAL_TEXT', 'DENIAL_KIND'],
            [var_export($refusalText, true), $denial === null ? 'null' : '\\' . DenialKind::class . '::' . $denial->name],
            $emit,
        );

        $script = <<<CHILD
            <?php
            declare(strict_types=1);
            require {$autoloadLiteral};
            use SugarCraft\Code\Backend;
            use SugarCraft\Async\CancellationSource;
            use SugarCraft\Code\Cli\ArgvParser;
            use SugarCraft\Code\Cli\NonInteractive;
            use SugarCraft\Code\Events\ToolFinished;
            use SugarCraft\Code\Events\ToolStarted;
            use SugarCraft\Code\Message;
            use SugarCraft\Code\Tools\ToolCall;
            use SugarCraft\Code\Tools\ToolResult;

            \$backend = new class implements Backend {
                public function complete(array \$history, ?callable \$onToken = null, ?callable \$onEvent = null): Message
                {
            {$emit}

                    return Message::assistant('the answer');
                }

                public function completeAsync(array \$history, ?callable \$onToken = null, ?CancellationSource \$cancellation = null, ?callable \$onEvent = null): \\React\\Promise\\PromiseInterface
                {
                    // Every backslash in this heredoc is doubled: the heredoc
                    // INTERPOLATES, so a single `\\r` in `Promise\\resolve` is a
                    // carriage return in the emitted file and the child dies on
                    // `unexpected identifier "esolve"`.
                    return \\React\\Promise\\resolve(\$this->complete(\$history, \$onToken, \$onEvent));
                }
            };

            exit(NonInteractive::run(ArgvParser::parse(['candy-code', '-p', 'go']), \$backend, {$formatLiteral}));
            CHILD;

        $path = sys_get_temp_dir() . '/sc_refusal_notice_child_' . getmypid() . '_' . self::$childSeq++ . '.php';
        file_put_contents($path, $script);

        try {
            $process = proc_open(
                [\PHP_BINARY, $path],
                [0 => ['file', HostProc::devNull(), 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process, 'could not spawn the child process');

            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);
        } finally {
            @unlink($path);
        }

        return [$stdout, $stderr, $code];
    }

    /** Distinguishes this process's child scripts from each other. */
    private static int $childSeq = 0;

    /**
     * Every construct in `$source` that writes to the standard error stream.
     *
     * Deliberately syntactic and deliberately broad — the constant, the stream
     * wrapper, and `error_log()`'s default sink all reach the same place, and a
     * scanner that knew only the first would answer "nothing" for the other two.
     *
     * THREE MORE SPELLINGS OF THE SAME DESCRIPTOR, ADDED BECAUSE THIS SCAN
     * CHANGED SIDES. WHAT IT SAID: three alternatives, written when the
     * assertion was a REMINDER — "the gap is still open; the day it closes,
     * come update the prose" — where an escaping spelling cost nothing but a
     * missed nudge. WHAT IS TRUE NOW: the same assertion is a SAFETY guard
     * ({@see testRuntimeStillWritesNothingToStderrBecauseTheTuiForksIntoIt()}),
     * and what escapes it is a write landing on top of a live alternate
     * screen. MEASURED on PHP 8.3.6 by inserting each into `src/Runtime.php`
     * and running this file: `\fwrite(\STDERR, …)` KILLED,
     * `\file_put_contents('/dev/stderr', …)` KILLED — but only incidentally,
     * because the path happens to contain the substring `stderr` — and
     * `\fwrite(\fopen('php://fd/2', 'w'), …)` SURVIVED. `php://fd/2` and
     * `/dev/err` are now alternatives in their own right rather than
     * accidents of substring, and MEASURED against `src/Runtime.php` the
     * widened pattern still finds zero, so it costs no false positive.
     *
     * WHAT STILL ESCAPES, recorded rather than pretended away: a `proc_open()`
     * descriptor spec (`2 => ['pipe', 'w']`) and anything that computes the
     * stream name at runtime. `src/Runtime.php` contains no `proc_open` today
     * (measured, PHP 8.3.6), so the hole is real but not currently reachable;
     * a `2\s*=>` alternative was rejected because it matches any array
     * literal keyed 2.
     *
     * @return list<string>
     */
    private static function stderrWritesIn(string $source): array
    {
        preg_match_all(
            '/STDERR|php:\/\/(?:stderr|fd\/2)\b|\/dev\/(?:std)?err\b|\berror_log\s*\(/i',
            $source,
            $matches,
        );

        return $matches[0];
    }

    // ── harness ──────────────────────────────────────────────────────────

    /**
     * Run one `-p … --output-format json` turn and decode the single object it
     * puts on stdout.
     *
     * @return array<string, mixed>
     */
    private function documentFrom(Backend $backend, int $expectedCode): array
    {
        ob_start();
        $code = NonInteractive::run(
            ArgvParser::parse(['candy-code', '-p', 'go']),
            $backend,
            NonInteractive::FORMAT_JSON,
        );
        $stdout = (string) ob_get_clean();

        self::assertSame($expectedCode, $code, "stdout was:\n" . $stdout);

        $decoded = json_decode(trim($stdout), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded, 'stdout was not one JSON object: ' . $stdout);

        return $decoded;
    }

    /**
     * A backend that replays a fixed list of tool outcomes through `$onEvent`
     * and then answers (or throws).
     *
     * Each entry is `[tool name, result text, isError, ?DenialKind]`. A
     * {@see ToolStarted} is emitted alongside every one, because that is what
     * a real engine does and a classifier that only works when handed nothing
     * else is not being tested.
     *
     * The fourth element is the kind the ENGINE would stamp on a refusal it
     * built (audit F-P8) — a refusal is recognised by that field and never by
     * its text, so a row without one is an ordinary result whatever it says.
     *
     * @param list<array{0: string, 1: string, 2: bool, 3?: ?DenialKind}> $outcomes
     */
    private function backendEmitting(array $outcomes, ?\Throwable $throw = null): Backend
    {
        return new class ($outcomes, $throw) implements Backend {
            /** @param list<array{0: string, 1: string, 2: bool, 3?: ?DenialKind}> $outcomes */
            public function __construct(
                private readonly array $outcomes,
                private readonly ?\Throwable $throw,
            ) {}

            public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null): Message
            {
                foreach ($this->outcomes as $i => $outcome) {
                    [$name, $text, $isError] = $outcome;
                    $call = new ToolCall('c' . $i, $name, []);
                    if ($onEvent === null) {
                        continue;
                    }
                    $onEvent(ToolStarted::fromCall($call));
                    $onEvent(ToolFinished::fromResult(
                        $call,
                        new ToolResult(
                            toolCallId: $call->id(),
                            content: $text,
                            isError: $isError,
                            denial: $outcome[3] ?? null,
                        ),
                    ));
                }

                if ($this->throw !== null) {
                    throw $this->throw;
                }

                return Message::assistant('the answer');
            }

            public function completeAsync(array $history, ?callable $onToken = null, ?CancellationSource $cancellation = null, ?callable $onEvent = null): \React\Promise\PromiseInterface
            {
                return \React\Promise\resolve($this->complete($history, $onToken, $onEvent));
            }
        };
    }

    /**
     * Two provider round-trips: the first asks to delete a build tree, the
     * second answers after seeing what happened to that request. Copied in
     * shape from {@see \SugarCraft\Code\Tests\Backend\EngineBackendTest}'s
     * own deny fixture, deliberately — the point is that the SHIPPED hook gate
     * stops it, so the fixture has to be one the shipped gate recognises.
     */
    private function providerAskingToDeleteABuildTree(): ProviderInterface
    {
        return new class implements ProviderInterface {
            public int $calls = 0;

            public function name(): string { return 'bash-tc'; }
            public function supportsStreaming(): bool { return false; }
            public function supportsFunctionCalling(): bool { return true; }
            public function supportsVision(): bool { return false; }
            public function supportsDocuments(): bool { return false; }
            public function supportsJsonSchema(): bool { return false; }
            public function contextWindow(): int { return 1000; }
            public function costPer1kTokens(string $m, string $d): float { return 0.0; }

            public function complete(CompleteRequest $r): CompleteResponse
            {
                $this->calls++;

                return $this->calls === 1
                    ? new CompleteResponse(
                        content: 'cleaning',
                        toolCalls: [new ToolCall('c1', 'Bash', ['command' => 'rm -rf ./build'])],
                    )
                    : new CompleteResponse(content: 'done');
            }

            public function completeStream(CompleteRequest $r): \Generator { yield new CompleteResponse(content: ''); }
            public function embeddings(EmbeddingsRequest $r): EmbeddingsResponse { return new EmbeddingsResponse([]); }
        };
    }

    /**
     * E375 pair fixture: two round-trips whose first asks for an `Edit` — the
     * tool the shipped {@see PermissionGate} in Default mode raises a real ASK
     * for, which is what routes the verdict through
     * {@see HeadlessPermissionPrompt}'s arms rather than a hand-built
     * HookResult. Shaped like {@see self::providerAskingToDeleteABuildTree()}
     * for the same reason that one is: the fixture has to be one the shipped
     * gate recognises.
     */
    private function providerAskingToEditATextFile(): ProviderInterface
    {
        return new class implements ProviderInterface {
            public int $visits = 0;

            public function name(): string { return 'edit-tc'; }
            public function supportsStreaming(): bool { return false; }
            public function supportsFunctionCalling(): bool { return true; }
            public function supportsVision(): bool { return false; }
            public function supportsDocuments(): bool { return false; }
            public function supportsJsonSchema(): bool { return false; }
            public function contextWindow(): int { return 1000; }
            public function costPer1kTokens(string $m, string $d): float { return 0.0; }

            public function complete(CompleteRequest $r): CompleteResponse
            {
                $this->visits++;

                return $this->visits === 1
                    ? new CompleteResponse(
                        content: 'editing',
                        toolCalls: [new ToolCall('c1', 'Edit', ['file_path' => 'notes.txt'])],
                    )
                    : new CompleteResponse(content: 'done');
            }

            public function completeStream(CompleteRequest $r): \Generator { yield new CompleteResponse(content: ''); }
            public function embeddings(EmbeddingsRequest $r): EmbeddingsResponse { return new EmbeddingsResponse([]); }
        };
    }

    /**
     * E375 pair fixture: an `Edit` tool that counts its invocations and never
     * touches a filesystem. `$calls` is asserted on by both arm tests.
     */
    private function recordingEditTool(): Tool
    {
        return new class implements Tool {
            public int $calls = 0;

            public function name(): string { return 'Edit'; }
            public function description(): string { return 'counts edits'; }
            public function inputSchema(): array { return []; }

            public function execute(array $args): ToolResult
            {
                $this->calls++;

                return new ToolResult(toolCallId: '', content: 'edited');
            }
        };
    }

    /**
     * A tool named `Bash` that records whether it ran but never runs a shell.
     *
     * `$executed` IS ASSERTED ON, by both engine tests. It was not when this
     * spy landed — it was set and never read, which made "records whether it
     * ran" a description of a field nothing consulted.
     */
    private function bashSpyTool(): Tool
    {
        return new class implements Tool {
            public bool $executed = false;

            public function name(): string { return 'Bash'; }
            public function description(): string { return 'spy bash'; }
            public function inputSchema(): array { return []; }

            public function execute(array $args): ToolResult
            {
                $this->executed = true;

                return new ToolResult(toolCallId: '', content: 'ran');
            }
        };
    }
}
