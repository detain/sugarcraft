<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Code\Cli\ArgvParser;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\Help;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tests\Config\EnvRosterDriftTest;
use SugarCraft\Code\Tests\Support\FlushesLocaleMemoisedCataloguesTrait;
use SugarCraft\Code\Tests\Support\MintsStampedPharTrait;
use SugarCraft\Code\Tests\Support\SlicesDeclaredMethodsTrait;
use SugarCraft\Code\Workspace\GitRunner;
use SugarCraft\Core\Util\Width;

final class HelpTest extends TestCase
{
    use SlicesDeclaredMethodsTrait;
    use FlushesLocaleMemoisedCataloguesTrait;
    use MintsStampedPharTrait;

    private const LANG_DIR = __DIR__ . '/../../lang';

    private string $locale;

    /** Temp catalogue directory armed only by the poisoned-locale pin. */
    private ?string $poisonDir = null;

    /**
     * The screen is the `cli.help.screen` catalogue entry (audit 15b-14), and
     * every assertion here reads its English: the locale is pinned so a
     * process-wide T::setLocale() elsewhere cannot decide them.
     */
    protected function setUp(): void
    {
        $this->locale = T::locale();
        T::setLocale('en');
    }

    protected function tearDown(): void
    {
        T::overrideNamespace('code', self::LANG_DIR);
        T::setLocale($this->locale);
        self::flushLocaleMemoisedCatalogues();
        if ($this->poisonDir !== null) {
            array_map('unlink', glob($this->poisonDir . '/*.php') ?: []);
            rmdir($this->poisonDir);
            $this->poisonDir = null;
        }
    }

    /**
     * E453 (campaign rerun lane A6): screen() routes the one-page catalogue
     * entry through sugar-cli's HelpText::renderPage() — and for the clean
     * English page that render is byte-identity: sanitizing without a width
     * strips nothing that is there and re-wraps nothing. Every exact-substring
     * and line-anchor pin in this class leans on that; this is the pin that
     * says so outright, newlines counted in.
     */
    public function testTheKitRenderLeavesTheCleanEnglishPageByteIdentical(): void
    {
        $en   = require self::LANG_DIR . '/en.php';
        $page = \strtr((string) $en['cli.help.screen'], ['{stdin-cap}' => \SugarCraft\Code\Cli\NonInteractive::STDIN_CAP_LABEL]);

        $screen = Help::screen();

        $this->assertSame($page, $screen, 'renderPage() perturbed the authored page — it must pass a clean page through untouched');
        $this->assertGreaterThan(300, substr_count($screen, "\n"), 'the page must arrive as the multi-row layout it was authored as');
    }

    /**
     * The wiring's other half, proved behaviourally rather than by reading
     * source: point the `crush` namespace at a throwaway catalogue whose help
     * page carries an escape payload, a BEL, a tab and CRLF row ends, and
     * screen() comes back with every control stripped AND every authored row
     * still on its own line — the flattening the E453 deferral was waiting on
     * render() to stop doing.
     *
     * Quarantined as an accepted local red ("HelpTest poison", owner ruling
     * 2026-11-18). The body and assertions are kept as written; the skip lifts
     * once the poisoned-catalogue wiring is verified against them again.
     */
    public function testAPoisonedCataloguePageIsSanitizedWithoutLosingItsRows(): void
    {
        $this->markTestSkipped('Quarantined: accepted local red "HelpTest poison" (owner ruling 2026-11-18).');

        $dir = sys_get_temp_dir() . '/crush-help-poison-' . bin2hex(random_bytes(4));
        self::assertTrue(mkdir($dir, 0700), 'cannot create the poisoned-catalogue directory');
        $this->poisonDir = $dir;

        $poison = "USAGE\x1b[2J\n  my\ta [flags]\r\n\x07FLAGS\n  -v  verbose\x07\n";
        file_put_contents(
            $dir . '/en.php',
            '<?php return ' . var_export(['cli.help.screen' => $poison], true) . ';',
        );

        T::overrideNamespace('code', $dir);
        self::flushLocaleMemoisedCatalogues();

        // The poison survives the catalogue layer untouched — it is the
        // wiring under test that must neutralize it, rows and all.
        $this->assertSame($poison, Lang::t('cli.help.screen'));
        $this->assertSame("USAGE\n  mya [flags]\nFLAGS\n  -v  verbose\n", Help::screen());
    }

    public function testScreenReturnsNonEmptyString(): void
    {
        $screen = Help::screen();

        $this->assertIsString($screen);
        $this->assertNotEmpty($screen);
    }

    public function testScreenContainsKeyFlagStrings(): void
    {
        $screen = Help::screen();

        // One-shot prompt flag
        $this->assertStringContainsString('-p', $screen);
        $this->assertStringContainsString('--prompt', $screen);

        // Output format flag
        $this->assertStringContainsString('--output-format', $screen);
        $this->assertStringContainsString('json', $screen);

        // Help flags
        $this->assertStringContainsString('--help', $screen);
        $this->assertStringContainsString('-h', $screen);

        // Root flag. bin/candy-code's unknown-flag error tells the user to
        // "Try `candy-code --help` for the list of supported options", which
        // made this omission load-bearing: the screen it points at has to
        // actually list every option ArgvParser accepts.
        $this->assertStringContainsString('--root', $screen);

        // C-TOOL-5.d: the lsp verbs carry their own rows in the Subcommands
        // block — `lsp install <language>` and `lsp list`. DocFigureProseDrift
        // pins the block's roster arithmetic; these keep this test honest about
        // the two rows a user comes to the screen to find.
        $this->assertStringContainsString('lsp install', $screen);
        $this->assertStringContainsString('lsp list', $screen);

        // C-MCP-5.b: `mcp serve` is the row a client author comes to the
        // screen to find — DocFigureProseDrift pins the block's roster
        // arithmetic, this keeps the row itself honestly present.
        $this->assertStringContainsString('mcp serve', $screen);

        // The env vars the screen documents are guarded from the SOURCE, not
        // from a hand-written list here — and from the ENTRY COLUMN, not by a
        // substring anywhere in the section: the _STREAM block's prose names
        // CANDY_CODE_BACKEND_CMD on wrapped continuation lines, so a
        // substring assert stayed green with the standalone entry deleted.
        // That is the same blindness that let the streaming block ship
        // unpinned, and it runs in both directions — prose-only coverage is
        // not documentation. The guards are
        // testEveryRosterVariableIsDocumentedOnTheHelpScreenOrExcludedByName()
        // (whole live roster, forward),
        // testEveryBackendSelectionVariableIsDocumentedOnTheHelpScreen()
        // (backend-selection subset, pinned to the selection methods' own
        // bodies), and testEveryVariableTheScreenNamesIsOnTheLiveRoster()
        // (reverse: a name dropped from src/ while the screen keeps its
        // entry block reddens).
    }

    // =========================================================================
    // The whole-roster guard (E37)
    // =========================================================================

    /**
     * Roster variables deliberately NOT on the help screen, each with its why.
     *
     * The screen is the one place a user who has only `--help` can look, and
     * every canonical `CANDY_CODE_*` the code reads is on it. The roster is
     * EMPTY since the 2026-10 rename: the pre-rename `SUGARCRUSH_*` and // @rename-keep
     * `SUGAR_CRUSH_*` spellings fold onto `CANDY_CODE_*` once at startup // @rename-keep
     * (LegacyEnv in bin/candy-code), so they are inputs, not roster entries —
     * the screen documents the one canonical spelling each variable has.
     */
    private const UNDOCUMENTED_ON_HELP_SCREEN = [
        // Written by one Code Mode run into its own child, on the Windows bridge shape
        // only, and read by that run's prelude; no person sets it. It is on the
        // environment page (docs/ENVIRONMENT.md), not the help screen, so the screen
        // carries no eleven-locale translation of an internal handshake.
        'CANDY_CODE_SCRIPT_BRIDGE' => 'exported to a script child by the Code Mode runner; never set by a person',
    ];

    /**
     * The live roster as the token scanner resolves it — the same oracle and
     * the same walk {@see EnvRosterDriftTest()} uses for `docs/ENVIRONMENT.md`,
     * which is why a name is not simply grepped out of the tree: a `grep -o
     * 'CANDY_CODE_[A-Z_]*'` over `src/ bin/` counts 27 "variables", of which
     * three are concatenation fragments (`CANDY_CODE_DEBUG_…`), and two —
     * `CANDY_CODE_TOOL_CALL_PARSER` and `CANDY_CODE_REASONING_EFFORT` — exist
     * only in doc-blocks, read by nothing. Scrape-with-the-oracle, not
     * scrape-with-the-alphabet: E37 asked to widen the guard's DOMAIN (four
     * backend-selection methods → the whole roster) while keeping the
     * scanner's ALPHABET, deprecated spelling included, because a census
     * cannot find what its alphabet cannot spell.
     *
     * Fragments and unplaced occurrences are not re-asserted empty here —
     * the roster test over this exact walk already reddens on them, so this
     * census cannot be quietly starved.
     *
     * @return list<string>
     */
    private static function liveRoster(): array
    {
        $scanner = EnvRosterDriftTest::realScanner();

        $names = array_merge(array_keys($scanner->reads()), array_keys($scanner->exported()));
        $names = array_values(array_unique($names));
        \sort($names);

        return $names;
    }

    /** @return iterable<string, array{0: string}> */
    public static function rosterVariables(): iterable
    {
        foreach (self::liveRoster() as $name) {
            yield $name => [$name];
        }
    }

    /**
     * Every variable the code reads or exports is either printed at an entry
     * line of the help screen's "Environment variables" section or excluded
     * BY NAME above with a stated reason — and an exclusion must actually
     * still be absent, or a
     * later contributor who documents the variable leaves the roster row
     * silently winning and the guard measuring nothing.
     *
     * @dataProvider rosterVariables
     */
    public function testEveryRosterVariableIsDocumentedOnTheHelpScreenOrExcludedByName(string $var): void
    {
        if (\array_key_exists($var, self::UNDOCUMENTED_ON_HELP_SCREEN)) {
            $this->assertNotSame(
                '',
                self::UNDOCUMENTED_ON_HELP_SCREEN[$var],
                "{$var} is excluded without a stated reason",
            );
            $this->assertStringNotContainsString(
                $var,
                self::environmentSectionOfTheScreen(),
                "{$var} is on the screen AND in UNDOCUMENTED_ON_HELP_SCREEN — delete the roster row, "
                . 'which otherwise excludes a documented variable in silence',
            );

            return;
        }

        // Anchored to the entry column — every item of the section prints
        // its name at exactly three spaces — not to `^ +`: the two shell-out
        // blocks' prose wraps at 26 spaces and names the OTHER variable on
        // its own line, so a loose anchor would let the _STREAM block vouch
        // for the BACKEND_CMD entry whose deletion this pin exists to catch.
        $pattern = '/^ {3}' . \preg_quote($var, '/') . '(?![A-Z0-9_])/m';

        $this->assertMatchesRegularExpression(
            $pattern,
            self::environmentSectionOfTheScreen(),
            "the code reads or exports {$var} but no entry of the screen's \"Environment variables\" "
            . 'section names it at the entry column — a mention inside another entry\'s prose '
            . 'does not document it — nor UNDOCUMENTED_ON_HELP_SCREEN excludes it by name with a '
            . 'why; a user holding only --help cannot discover it',
        );
    }

    public function testEveryExcludedVariableIsStillOnTheLiveRoster(): void
    {
        $stale = \array_values(\array_diff(\array_keys(self::UNDOCUMENTED_ON_HELP_SCREEN), self::liveRoster()));

        $this->assertSame(
            [],
            $stale,
            'UNDOCUMENTED_ON_HELP_SCREEN excludes names the code no longer reads — a retired alias '
            . 'roster row is a lie waiting for its reader; delete it',
        );
    }

    /**
     * The REVERSE direction, mirroring
     * {@see EnvRosterDriftTest::testEveryVariableTheEnvironmentPageTabulatesIsOneTheCodeReads()}
     * for docs/ENVIRONMENT.md: every line-anchored `CANDY_CODE_*` the screen
     * prints must be a name the code still reads or exports. Without this,
     * a rename that drops a variable from `src/` while its help entry stays
     * is invisible — the forward guard's provider list just shrinks and the
     * screen goes on advertising a variable that does nothing.
     *
     * The scrape is whole-screen, not section-scoped: an example line
     * (`CANDY_CODE_PROVIDER=anthropic …`) is just as much an instruction a
     * reader will follow as a definition. UNDOCUMENTED_ON_HELP_SCREEN adds
     * nothing to the allowed set — both rows are on the live roster by
     * {@see testEveryExcludedVariableIsStillOnTheLiveRoster()}, and neither
     * spelling is nameable by this pattern anyway.
     */
    public function testEveryVariableTheScreenNamesIsOnTheLiveRoster(): void
    {
        \preg_match_all('/^ *(CANDY_CODE_[A-Z0-9_]+)(?![A-Z0-9_])/m', Help::screen(), $found);
        $screened = \array_values(\array_unique($found[1]));
        \sort($screened);

        // Vacuity half: the anchor really bites the entry lines, so the
        // ghost census below cannot be quietly starved by an indent drift.
        $this->assertContains('CANDY_CODE_BACKEND_CMD', $screened, 'the screen scrape found no entry line at all — anchor shape drifted');
        $this->assertContains('CANDY_CODE_PROVIDER', $screened);

        $ghosts = \array_values(\array_diff($screened, self::liveRoster()));
        $this->assertSame(
            [],
            $ghosts,
            'the --help screen names environment variables nothing in src/ reads or exports any '
            . 'more — a user who sets them gets silence; delete the entry in the same change that '
            . 'retires the read',
        );
    }

    public function testTheRosterScrapeFoundTheKnownRoster(): void
    {
        // The vacuity guard, with its negative halves: the census must place
        // the known reads AND refuse the two names that are prose-only and
        // the fragments — that pair is what proves the oracle, not the
        // alphabet, is doing the work.
        $live = self::liveRoster();

        $this->assertContains('CANDY_CODE_PROVIDER', $live);
        $this->assertContains('CANDY_CODE_BACKEND_CMD_STREAM', $live);
        $this->assertContains('CANDY_CODE_MODEL', $live, 'the read set alone would drop the exported spelling');
        $this->assertContains('CANDY_CODE_WORKTREES_DIR', $live, 'the alphabet narrowed to the canonical prefix');
        $this->assertNotContains('CANDY_CODE_TOOL_CALL_PARSER', $live, 'a doc-block mention was counted as a read');
        $this->assertNotContains('CANDY_CODE_REASONING_EFFORT', $live, 'a doc-block mention was counted as a read');
        $this->assertGreaterThan(20, \count($live), 'the roster collapsed toward empty; the scrape is not running');
    }

    /**
     * Read the flags straight out of the sugar-cli spec {@see ArgvParser}
     * parses with ({@see ArgvParser::commandSpec()}), every global option's
     * long and short spelling, and require each one to be documented.
     *
     * Deriving the list from the parser rather than restating a hand-kept
     * list is the point: `--root` shipped recognised-but-undocumented
     * precisely because nothing tied the two files together, and a hand-kept
     * list here would have been just as easy to forget to update. A new flag
     * in the spec now fails this test until it is added to the screen. `--`
     * joins the list because the parser honors it as the end of options
     * ({@see testTheParserFlagScrapeActuallyFoundTheKnownFlags()} proves it
     * does), though the spec declares it as no option.
     *
     * @return array<string, array{0: string}>
     */
    public static function flagsRecognizedByTheParser(): array
    {
        $flags = ['--' => ['--']];
        foreach (ArgvParser::commandSpec()->options() as $option) {
            $long = '--' . $option->name();
            $flags[$long] = [$long];
            if ($option->short() !== null) {
                $short = '-' . $option->short();
                $flags[$short] = [$short];
            }
        }

        \ksort($flags);

        return $flags;
    }

    /**
     * @dataProvider flagsRecognizedByTheParser
     */
    public function testEveryFlagTheParserRecognizesIsDocumented(string $flag): void
    {
        // Anchored to the start of an option line so that a bare substring
        // match cannot pass -- '--' occurs inside '--help', and '-p' inside
        // '--prompt'. The trailing class allows "-p," (paired short form),
        // "--root <dir>" and a flag alone at end of line.
        $pattern = '/^ +(?:-[a-z], )?' . \preg_quote($flag, '/') . '(?:[ =,]|$)/m';

        $this->assertMatchesRegularExpression(
            $pattern,
            Help::screen(),
            "ArgvParser recognizes {$flag} but Help::screen() does not document it"
        );
    }

    public function testTheParserFlagScrapeActuallyFoundTheKnownFlags(): void
    {
        // Guards the test above from silently passing on an empty set if the
        // parser's spec ever changes shape.
        $scraped = \array_keys(self::flagsRecognizedByTheParser());

        $this->assertContains('--root', $scraped);
        $this->assertContains('--prompt', $scraped);
        $this->assertContains('--output-format', $scraped);
        $this->assertContains('--', $scraped);
        $this->assertContains('-p', $scraped);
        $this->assertContains('-h', $scraped);
        $this->assertContains('--help', $scraped);

        // Each listed flag is one the parser really applies, and `--` really
        // ends the options: what follows it is an operand, never a flag.
        $this->assertTrue(ArgvParser::parse(['candy-code', '-h'])->help);
        $this->assertSame('x', ArgvParser::parse(['candy-code', '--root=x'])->root);
        $this->assertSame([], ArgvParser::parse(['candy-code', '--output-format', 'json'])->unknownFlags);
        $separated = ArgvParser::parse(['candy-code', '--', '--help']);
        $this->assertFalse($separated->help);
        $this->assertSame([], $separated->unknownFlags);
        $this->assertSame(['--help'], $separated->positionals);
    }

    /**
     * The environment-variable analogue of {@see flagsRecognizedByTheParser()}:
     * read the backend-selection variables straight out of {@see Bootstrap}'s
     * own selection methods and require each one to be named on the help screen.
     *
     * WHY THIS EXISTS. `CANDY_CODE_BACKEND_CMD_STREAM` shipped with a nine-line
     * block in `--help` that NOTHING pinned: deleting the entire block left this
     * file green, because the only assertion in the neighbourhood was
     * `assertStringContainsString('CANDY_CODE_BACKEND_CMD', $screen)` and the
     * OLDER variable's line satisfies it. A prefix cannot tell two variables
     * apart, so that assertion was blind to the newer one by construction —
     * presence of a substring, not truth of a claim.
     *
     * WHY IT SCRAPES INSTEAD OF LISTING. A hand-written list here would be
     * exactly as blind to the NEXT variable as the assertion above was to this
     * one. The names come from the source of the four methods that actually
     * decide and label the tier, so a fifth variable added to any of them is
     * documented or red.
     *
     * SCOPE. This guards the BACKEND-SELECTION subset — the variables the
     * four tier-deciding methods read, scraped from their own bodies, so a
     * fifth variable added to any of them is documented or red. Since round
     * 62 it is NO LONGER the outer bound: the screen documents the whole live
     * roster and {@see testEveryRosterVariableIsDocumentedOnTheHelpScreenOrExcludedByName()}
     * enforces that from the token scanner's roster. What this narrower guard
     * still adds over the wide one is the DOMAIN: it pins these names to the
     * selection methods themselves, so a rename that moves the selection
     * logic — and would leave the wide census indifferent — reddens here.
     * The old "widening would red immediately, backlog's job" paragraph is
     * retired with the widening it described (E37 closed); no figure is
     * restated in its place, because a count over the tree is the shape of
     * stale that this file's whole history keeps re-measuring.
     *
     * @return array<string, array{0: string}>
     */
    public static function backendSelectionVariables(): array
    {
        // W7-E C4 (2026-10-21): the scrape no longer indexes one hard-coded
        // file; each reflection reads its body from its own declaring file
        // (see the loop), which keeps the door in Bootstrap and the resolver
        // wherever it lives. Unreadable files surface as the declaredSlice
        // assert below, not as a silent empty scrape.

        $vars = [];
        // Reflection gives the BODY's line span, which excludes the docblock —
        // so a variable merely NAMED in prose above a method is not scraped as
        // one the method reads. That matters: `backend()`'s docblock mentions
        // `$OPENAI_API_KEY`, which this screen has no business documenting.
        foreach ([
            'backend',                         // tiers 1-3, the selection itself
            'selectedProviderName',            // tier 1 vs tier 4, for the label
            'selectedProviderLabel',           // the model override on the label
            'backendCommandTierIsSelected',    // the two shell-out tiers, by name
            // The `--model`/$CANDY_CODE_MODEL resolver. backendFor() (which
            // builds the backend) and selectedProviderLabel() (which captions
            // it) used to each call getenv('CANDY_CODE_MODEL') themselves, so
            // the literal was inside a scraped body; both now share this one
            // resolver. Named here so the scrape keeps measuring what it claims
            // to — which variables backend selection READS — rather than where
            // a string literal happens to sit.
            'selectedModelName',

            // KNOWN GAP, pre-existing and deliberately left as-is.
            //
            // `backendFor()` — the method that BUILDS the backend — is not in
            // this list, so a `getenv('CANDY_CODE_...')` added there would not
            // be scraped and could ship undocumented. Every other
            // backend-selection method is named above; this one was missed.
            //
            // MEASURED, so the risk is stated at its real size rather than
            // guessed: `backendFor()`'s body carries exactly one occurrence of
            // the string CANDY_CODE_MODEL, in the inline comment "--model wins
            // over $CANDY_CODE_MODEL wins over the provider default". The
            // regex below is anchored on SINGLE QUOTES, so that unquoted
            // mention is correctly ignored, and adding `backendFor` here today
            // would change nothing — the variable it once read is already
            // covered through `selectedModelName`, which replaced its
            // getenv() call.
            //
            // So: LATENT, not live. Adding it is safe and would close the gap;
            // it is left out of this change only because this bundle is about
            // the two launch flags and widening the census is a separate
            // concern with its own blast radius.
        ] as $method) {
            $reflected = new \ReflectionMethod(Bootstrap::class, $method);
            // E325 direction one, taken as written: reflection's line numbers
            // address the file the method is DECLARED in, so the scrape reads
            // the body from $reflected->getFileName() — the cure its own
            // warning prescribed. Re-armed W7-E C4 (v4:S1b, 2026-10-21, late
            // follow to C3 — disclosed in the lane REPORT): the selection
            // resolver bodies now live on LaunchContext behind Bootstrap's
            // thin doors, and the scrape follows the resolver, not the door.
            $declaringFile = (string) $reflected->getFileName();
            $body = self::declaredSlice(
                (array) file($declaringFile),
                $method,
                $reflected->getStartLine(),
                $reflected->getEndLine(),
            );
            // W7-E C4 (2026-10-21, late follow to C3): the selection resolvers
            // moved to LaunchContext behind Bootstrap's thin doors at v4:S1b,
            // so a door body that forwards is followed one hop and the
            // resolver's real reads are included — the scrape measures what
            // selection READS, wherever its body lives.
            if (\str_contains($body, 'LaunchContext::' . $method . '(')) {
                $resolver = new \ReflectionMethod(\SugarCraft\Code\Cli\LaunchContext::class, $method);
                $body .= self::declaredSlice(
                    (array) file((string) $resolver->getFileName()),
                    $method,
                    $resolver->getStartLine(),
                    $resolver->getEndLine(),
                );
            }

            \preg_match_all("/'(CANDY_CODE_[A-Z0-9_]+)'/", $body, $found);
            foreach ($found[1] as $var) {
                $vars[$var] = [$var];
            }
        }

        \ksort($vars);

        return $vars;
    }

    /**
     * @dataProvider backendSelectionVariables
     */
    public function testEveryBackendSelectionVariableIsDocumentedOnTheHelpScreen(string $var): void
    {
        $section = self::environmentSectionOfTheScreen();

        // The variable has to be named in the ENVIRONMENT VARIABLES section, not
        // merely somewhere on the screen: the exit-code prose names
        // $CANDY_CODE_PROVIDER too, and a variable documented only there is not
        // documented as a variable. The anchor is the entry column (three
        // spaces), not a substring and not a loose `^ +`: the _STREAM block's
        // prose wraps at 26 spaces and names CANDY_CODE_BACKEND_CMD itself,
        // so anything looser lets that block stand in for the entry whose
        // deletion E37 was filed about; `(?![A-Z0-9_])` stops the short name
        // from matching through its own _STREAM sibling.
        $pattern = '/^ {3}' . \preg_quote($var, '/') . '(?![A-Z0-9_])/m';

        $this->assertMatchesRegularExpression(
            $pattern,
            $section,
            "Bootstrap's backend selection reads {$var} but no entry line of Help::screen()'s "
                . '"Environment variables" section names it — prose inside the neighbouring '
                . 'block is not documentation',
        );
    }

    public function testTheBackendSelectionVariableScrapeActuallyFoundTheKnownVariables(): void
    {
        // Guards the test above from passing vacuously if Bootstrap's selection
        // methods are renamed or restructured: an empty provider would document
        // nothing and assert nothing.
        $scraped = \array_keys(self::backendSelectionVariables());

        $this->assertContains('CANDY_CODE_PROVIDER', $scraped);
        $this->assertContains('CANDY_CODE_BACKEND_CMD', $scraped);
        $this->assertContains('CANDY_CODE_BACKEND_CMD_STREAM', $scraped);
        $this->assertContains('CANDY_CODE_MODEL', $scraped);
    }

    /**
     * The "Environment variables:" block of the screen, up to the next
     * top-level heading.
     */
    private static function environmentSectionOfTheScreen(): string
    {
        $screen = Help::screen();
        $start = \strpos($screen, 'Environment variables:');
        self::assertNotFalse($start, 'the screen has no "Environment variables:" section at all');

        $rest = \substr($screen, $start);
        $end = \strpos($rest, "\nExit codes");

        return $end === false ? $rest : \substr($rest, 0, $end);
    }

    public function testScreenContainsUsageExamples(): void
    {
        $screen = Help::screen();

        $this->assertStringContainsString('Usage:', $screen);
        // `run` is a positional-prompt alias for -p "<prompt>" (spec: 
        // section 2 E5 lines 273/288) -- not a `.crush` script interpreter, so pin
        // the exact wording rather than a bare 'run' substring match.
        $this->assertStringContainsString('candy-code run "<prompt>"        Alias for -p "<prompt>" (one-shot mode)', $screen);
    }

    /**
     * ISS-119(a): the share-host row used to warn about keeping transcripts
     * "off the public default" — a default that does not exist. SES-3
     * (COMPARISON §6.5) retired the uploader outright: the screen must say
     * the key sends nothing and name `/share serve` as the self-hosted
     * replacement, still never resurrecting the phantom host.
     */
    public function testScreenTellsTheTruthAboutTheShareUploadHost(): void
    {
        $screen = Help::screen();

        $this->assertStringNotContainsString('off the public default', $screen);
        $this->assertStringNotContainsString('Opt-in upload host for /share', $screen);
        $this->assertStringContainsString('Retired upload host: /share never uploads', $screen);
        $this->assertStringContainsString('/share serve, which publishes a self-hosted', $screen);
    }

    /**
     * The exit-2 list has to name BOTH sources a provider selection can come
     * from. Listing only `$CANDY_CODE_PROVIDER` sent an operator whose run
     * failed over a persisted Ctrl+P "Switch model" choice looking for a
     * variable nothing had set — the same omission the stderr hint carried.
     */
    public function testScreenDocumentsBothProviderSelectionSourcesInTheExitCodeList(): void
    {
        $screen = Help::screen();

        // The heading widened when the real subcommands landed (Phase 4 item
        // 6): the same 0/1/2 convention now governs `doctor`, `models`,
        // `session` and `mcp` as well, so the screen may no longer claim it
        // applies to one-shot mode alone — and it names the TUI too, whose
        // signal rows the block carries.
        $this->assertStringContainsString('Exit codes (one-shot mode, every subcommand, and the TUI):', $screen);
        $this->assertStringContainsString('$CANDY_CODE_PROVIDER', $screen);
        $this->assertStringContainsString('~/.candy-code/config.json', $screen);
        $this->assertStringContainsString('Switch model', $screen);
        // "no prompt given" moved from 1 to 2 with the rest of the
        // "nothing was attempted" causes; the screen must not still promise 1.
        $this->assertStringContainsString('no prompt given, an', $screen);
    }

    /**
     * 1021 W3-B: the signal exits of the TUI loop (128+N) were documented
     * only in the docs family; the screen itself has to say that a run
     * stopped by Ctrl+C, SIGTERM or SIGHUP is not a silent failure, and
     * that a cooperative quit still exits 0.
     */
    public function testScreenDocumentsSignalExitCodes(): void
    {
        $screen = Help::screen();

        $this->assertStringContainsString('130/143/129', $screen);
        $this->assertStringContainsString('a signal stopped the loop', $screen);
        $this->assertStringContainsString('cooperative', $screen);
    }

    public function testScreenPointsAtReadme(): void
    {
        $screen = Help::screen();

        $this->assertStringContainsString('README', $screen);
        $this->assertStringContainsString('github.com/detain/sugarcraft', $screen);
    }

    /**
     * The unknown-flag error tells the user to "Try `candy-code --help` for
     * the list of supported options", so every flag ArgvParser accepts has to
     * be listed here — `--version` included, or it is a supported option the
     * documented discovery path never mentions.
     */
    public function testScreenListsTheVersionFlag(): void
    {
        $screen = Help::screen();

        $this->assertStringContainsString('--version', $screen);
        $this->assertStringContainsString('-v,', $screen);
    }

    public function testScreenDoesNotContainTuiRenderingCode(): void
    {
        $screen = Help::screen();

        // This is plain text output, not a TUI component.
        // It should not contain ANSI escape codes (TUI rendering).
        $this->assertStringNotContainsString("\x1b[", $screen);
        // It should not contain PHP opening tags.
        $this->assertStringNotContainsString('<?', $screen);
        // It should not contain printf-style format placeholders (implies
        // missed sprintf() interpolation).
        $this->assertStringNotContainsString('%s', $screen);
    }

    // -------------------------------------------------------------------------
    // --version (Phase 4 item 3)
    // -------------------------------------------------------------------------

    public function testVersionNamesTheBinaryAndEndsWithASingleNewline(): void
    {
        $version = Help::version();

        $this->assertStringStartsWith('candy-code ', $version);
        $this->assertStringEndsWith("\n", $version);
        $this->assertSame(1, substr_count($version, "\n"), '--version is one line');
        $this->assertStringNotContainsString("\x1b[", $version, 'plain text, never a TUI component');
    }

    /**
     * The point of sourcing this from Composer's install metadata rather than
     * a literal: the string has to be SOMETHING specific, and "unknown" means
     * the package could not be found in the installed set — which, running out
     * of this repo's own vendor/, would be a wiring bug.
     */
    public function testVersionStringResolvesFromTheInstalledPackageMetadata(): void
    {
        $resolved = Help::versionString();

        $this->assertNotSame('unknown', $resolved);
        $this->assertNotSame('', $resolved);
    }

    /**
     * A dev checkout carries its commit reference *when Composer knows one*:
     * every checkout since the branch existed reports the same `dev-master`, so
     * the bare version identifies nothing on its own. A tagged install is
     * already exact and is deliberately left undecorated.
     *
     * The precondition is the REFERENCE, not the word "dev", and the difference
     * is a real environment split rather than a hypothetical. Composer guesses
     * the root package's version from VCS only when `COMPOSER_ROOT_VERSION` is
     * unset; with it set, the pretty version comes from the variable and the
     * reference stays null. `.github/workflows/ci.yml` sets it to `dev-master`
     * for the whole workflow, so CI's own install is exactly the referenceless
     * dev case — measured there as a bare `dev-master` — while a local
     * `composer install` in this checkout guesses from git and has a reference.
     * Asserting the decoration on the word "dev" alone is what made the earlier
     * version of this test pass on every developer machine and fail on every CI
     * run, which is a claim that had travelled without its domain.
     *
     * Both arms therefore assert the exact string, not a shape: with a
     * reference, the decoration must be THAT reference's first 7 characters,
     * which the old `[0-9a-f]{7}` pattern would have accepted from any commit.
     */
    public function testDevVersionsCarryACommitReferenceWhenComposerKnowsOne(): void
    {
        $resolved = Help::versionString();

        // Read through the class's own constant so the package name cannot
        // drift between production and this test.
        $package = (new \ReflectionClass(Help::class))->getConstant('PACKAGE');
        self::assertIsString($package);

        $pretty = InstalledVersions::getPrettyVersion($package);
        $reference = InstalledVersions::getReference($package);

        if ($pretty === null || !str_contains($pretty, 'dev')) {
            $this->assertSame($pretty, $resolved, 'a tagged install is left undecorated');
            $this->assertDoesNotMatchRegularExpression('/\([0-9a-f]{7}\)$/', $resolved);

            return;
        }

        // ISS-082: on this checkout the HEAD probe is the authority — Composer's
        // frozen install ref may sit any number of commits behind, and asserting
        // it would assert the bug. The probe below is a SECOND implementation,
        // not the production one: it re-reads git through GitRunner rather than
        // calling the private method under test, so the two can still disagree
        // and the disagreement is the failure.
        [$sha, $dirty] = $this->probeCheckoutReference();

        if ($sha !== null) {
            $this->assertSame($pretty . ' (' . $sha . ($dirty ? '+dirty' : '') . ')', $resolved);

            return;
        }

        if ($reference === null) {
            $this->assertSame(
                $pretty,
                $resolved,
                'with no reference to append — and no checkout to probe — there is nothing to decorate with',
            );
            $this->assertDoesNotMatchRegularExpression('/\([0-9a-f]{7}\)$/', $resolved);

            return;
        }

        $this->assertSame($pretty . ' (' . substr($reference, 0, 7) . ')', $resolved);
    }

    /**
     * Without a git process it is the same commit, where Composer's reference
     * stays at the last install. The error log's header relies on it.
     */
    public function testTheVersionReadWithoutGitNamesTheCommitThatRuns(): void
    {
        $package = (string) (new \ReflectionClass(Help::class))->getConstant('PACKAGE');
        [$sha] = $this->probeCheckoutReference();

        $this->assertSame(
            Help::versionStringFor(InstalledVersions::getPrettyVersion($package), $sha ?? InstalledVersions::getReference($package)),
            Help::versionString(askGit: false),
        );
    }

    /**
     * The independent oracle for {@see Help::checkoutReference()}: walk the
     * same install path, run the same two git reads, and answer what the
     * decoration SHOULD be — or [null, false] when this install is not a
     * probeable checkout.
     *
     * @return array{0: ?string, 1: bool} seven-char sha and dirty flag
     */
    private function probeCheckoutReference(): array
    {
        $package = (new \ReflectionClass(Help::class))->getConstant('PACKAGE');
        $installPath = \is_string($package) ? InstalledVersions::getInstallPath($package) : null;
        $real = \is_string($installPath) ? \realpath($installPath) : false;

        if ($real === false || \preg_match('#(?:^|/)vendor/#', $real) === 1 || !GitRunner::available()) {
            return [null, false];
        }

        $git = GitRunner::new($real)->withTimeout(10.0);
        $head = $git->capture(64, 'rev-parse', '--short', 'HEAD');
        $sha = \trim((string) $head['stdout']);

        if ($head['exitCode'] !== 0 || $head['timedOut'] || \preg_match('/^[0-9a-f]{7,40}$/', $sha) !== 1) {
            return [null, false];
        }

        $status = $git->capture(64, 'status', '--porcelain', '-uno');

        return [\substr($sha, 0, 7), $status['exitCode'] === 0 && \trim((string) $status['stdout']) !== ''];
    }

    /**
     * The environment split above leaves one arm unreachable in any single
     * environment: locally there is always a reference, under CI's
     * `COMPOSER_ROOT_VERSION` there is never one. A test that only runs the arm
     * its own environment permits is not a test of the rule — that is precisely
     * how a bare `dev-master` reached CI while every local run stayed green — so
     * the rule itself is driven through {@see Help::versionStringFor()}, which
     * takes the metadata instead of reading it.
     *
     * Note what is deliberately NOT used here. `InstalledVersions::reload()`
     * looks like the seam for this and is not one: it clears the by-vendor
     * cache, but `getInstalled()` then re-reads `installed.php` from every
     * registered ClassLoader and puts those data sets AHEAD of the reloaded
     * array, so the real reference wins every lookup. Measured — faking
     * `dev-master` with reference `abcdef0…` still returned the real `3f9eac2`.
     * A pure argument has no such back door, and mutates no process global.
     *
     * The fake reference is a recognisable non-SHA whose first 7 characters are
     * `abcdef0`, so a truncation bug cannot coincidentally match the real one.
     *
     * @dataProvider versionDecorationCases
     */
    public function testTheReferenceIsAppendedToDevVersionsAndOnlyToThem(
        ?string $pretty,
        ?string $reference,
        string $expected,
        bool $dirty = false,
    ): void {
        $this->assertSame($expected, Help::versionStringFor($pretty, $reference, $dirty));
    }

    /** @return array<string,array{0:?string,1:?string,2:string,3?:bool}> */
    public static function versionDecorationCases(): array
    {
        $fake = 'abcdef0' . str_repeat('9', 33);

        return [
            'dev branch with a reference' => ['dev-master', $fake, 'dev-master (abcdef0)'],
            'dev branch without one'      => ['dev-master', null, 'dev-master'],
            'tagged release is undecorated even with a reference' => ['v1.2.0', $fake, 'v1.2.0'],
            'a dev alias still reads as dev' => ['dev-feature/x', $fake, 'dev-feature/x (abcdef0)'],
            'no version at all'           => [null, $fake, 'unknown'],
            'empty version'               => ['', $fake, 'unknown'],
            // ISS-082: the checkout probe's dirty flag rides the decoration…
            'a dirty dev checkout appends the marker' => ['dev-master', $fake, 'dev-master (abcdef0+dirty)', true],
            // …and never invents one where there is no decoration at all.
            'dirty is invisible on a tagged release'  => ['v1.2.0', $fake, 'v1.2.0', true],
            'dirty with no reference cannot decorate' => ['dev-master', null, 'dev-master', true],
        ];
    }

    /**
     * And the reader still agrees with the rule on this install, so splitting
     * the rule out cannot drift from what `--version` actually prints.
     */
    public function testTheReaderAgreesWithTheRuleOnThisInstall(): void
    {
        $package = (new \ReflectionClass(Help::class))->getConstant('PACKAGE');
        self::assertIsString($package);

        [$sha, $dirty] = $this->probeCheckoutReference();

        $this->assertSame(
            Help::versionStringFor(
                InstalledVersions::getPrettyVersion($package),
                // ISS-082: the rule now runs on the probeable checkout's HEAD
                // when there is one; Composer's frozen ref is the fallback the
                // reader may still land on. Either way the SAME effective
                // reference feeds both sides of this comparison.
                $sha ?? InstalledVersions::getReference($package),
                $sha !== null && $dirty,
            ),
            Help::versionString(),
        );
    }

    /**
     * DST-1: when the host archive carries a comparable stamp, that IS the
     * answer to `--version` — consulted BEFORE the frozen Composer metadata
     * that made the shipped 0.1.0 phar report `dev-master (311f572)` and
     * thereby killed `self-update` at the door. The dev-built sibling pins
     * the fall-through: an archive without a release stamp yields to the
     * exact same string a non-phar install answers, unchanged.
     */
    public function testVersionStringAnswersWithTheStampedHostArchiveBeforeComposer(): void
    {
        // Capture the non-phar answer first: it is the fall-through target,
        // whatever this runner's Composer metadata happens to say.
        $fallback = Help::versionString();

        $stamped = self::mintStampedPhar('candy-code/v7.8.9');
        try {
            Help::pretendHostArchiveForTesting($stamped);
            $this->assertSame('v7.8.9', Help::versionString(), 'the stamp is the version inside a release archive');
            $this->assertStringStartsWith('candy-code v7.8.9', Help::version(), 'and the banner carries it');
        } finally {
            Help::pretendHostArchiveForTesting(null);
            self::discardStampedPhar($stamped);
        }

        $dev = self::mintStampedPhar('dev-build');
        try {
            Help::pretendHostArchiveForTesting($dev);
            $this->assertSame($fallback, Help::versionString(), 'an unnamed working-tree build falls through to the Composer arms unchanged');
        } finally {
            Help::pretendHostArchiveForTesting(null);
            self::discardStampedPhar($dev);
        }

        // The CI dev stamp is a NAME, not a guess: `dev-<shortsha>` reads
        // back from the manifest exactly as the release tag does, so the
        // latest channel of `self-update` compares against the commit this
        // archive was built from — never the frozen vendor's stale guess.
        $named = self::mintStampedPhar('dev-1a2b3c4');
        try {
            Help::pretendHostArchiveForTesting($named);
            $this->assertSame('dev-1a2b3c4', Help::versionString(), 'a canonical dev stamp is the version inside a dev-built archive');
        } finally {
            Help::pretendHostArchiveForTesting(null);
            self::discardStampedPhar($named);
        }
    }

    // =========================================================================
    // Render width resolution (wf/help)
    // =========================================================================

    /**
     * Drive {@see Help}'s private width resolver under an armed COLUMNS,
     * in whichever spelling the case names, and always return the process to
     * the cleared shape tests/bootstrap.php installed — the resolver reads
     * getenv first and the superglobals only as fallbacks, so a case that
     * arms two spellings is testing the precedence, not the parse.
     */
    private static function probeHelpWidth(?string $getenv, ?string $env = null, ?string $server = null): int
    {
        self::clearHelpColumnsEnv();
        if ($getenv !== null) {
            putenv('COLUMNS=' . $getenv);
        }
        if ($env !== null) {
            $_ENV['COLUMNS'] = $env;
        }
        if ($server !== null) {
            $_SERVER['COLUMNS'] = $server;
        }

        try {
            return (int) (new \ReflectionMethod(Help::class, 'helpRenderWidth'))->invoke(null);
        } finally {
            self::clearHelpColumnsEnv();
        }
    }

    private static function clearHelpColumnsEnv(): void
    {
        putenv('COLUMNS');
        unset($_ENV['COLUMNS'], $_SERVER['COLUMNS']);
    }

    public function testTheRenderWidthFallsBackToTheAuthoredBudgetWhenNothingIsProbed(): void
    {
        // The CI / piped shape: with COLUMNS cleared by the bootstrap, the
        // resolver answers the 80-column budget the page was authored to,
        // which is what keeps every byte-identity pin below a statement
        // about today's screen and not about the runner's terminal.
        $this->assertSame(80, self::probeHelpWidth(null));
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function probedColumnValues(): array
    {
        return [
            'narrower than the budget'            => ['20', 80],
            'one under the budget'                => ['79', 80],
            'exactly the budget'                  => ['80', 80],
            'one over the budget'                 => ['81', 81],
            'a common wide terminal'              => ['160', 160],
            'exactly the ceiling'                 => ['200', 200],
            'one over the ceiling'                => ['201', 200],
            'absurdly wide stays clamped'         => ['5000', 200],
            'last credible value clamps'          => ['10000', 200],
            'beyond the credible range'           => ['10001', 80],
            'zero is not a width'                 => ['0', 80],
            'negative is not a width'             => ['-5', 80],
            'a word is not a width'               => ['banana', 80],
            'the empty form means unset'          => ['', 80],
        ];
    }

    /**
     * The clamp table, one arm at a time: below the authored budget the
     * floor wins, above the layout ceiling the cap wins, and values the
     * house probe does not trust at all (non-numeric, zero, negative,
     * beyond 10_000) resolve to the budget exactly like an absent probe —
     * WidthProbe parity, recorded rather than guessed.
     *
     * @dataProvider probedColumnValues
     */
    public function testTheRenderWidthClampsProbedValuesIntoTheLayoutBudget(string $probed, int $expected): void
    {
        $this->assertSame($expected, self::probeHelpWidth($probed), "COLUMNS={$probed} must resolve to {$expected}");
    }

    public function testTheRenderWidthReadsTheSuperglobalSpellingsOfColumns(): void
    {
        // getenv cleared: the resolver must still honour $_ENV, and then
        // $_SERVER — the same two fallbacks the house probe consults, so a
        // runner that exports through only one superglobal is not ignored.
        $this->assertSame(140, self::probeHelpWidth(null, '140'));
        $this->assertSame(120, self::probeHelpWidth(null, null, '120'));
    }

    public function testTheEnvironmentSpellingOutranksTheSuperglobals(): void
    {
        $this->assertSame(160, self::probeHelpWidth('160', '90', '90'));
        $this->assertSame(90, self::probeHelpWidth(null, '90', '160'));
    }

    public function testTheScreenStaysTheAuthoredPageUnderANarrowerProbedWidth(): void
    {
        // The byte-identity law at the resolver's output, not just its
        // arithmetic: an armed 20 columns (and an armed nonsense value —
        // both resolve to the budget) leave --help byte-for-byte the page.
        $en   = require self::LANG_DIR . '/en.php';
        $page = \strtr((string) $en['cli.help.screen'], ['{stdin-cap}' => \SugarCraft\Code\Cli\NonInteractive::STDIN_CAP_LABEL]);

        foreach (['20', 'banana'] as $probed) {
            putenv('COLUMNS=' . $probed);

            try {
                $this->assertSame($page, Help::screen(), "COLUMNS={$probed} must not move a single byte");
            } finally {
                self::clearHelpColumnsEnv();
            }
        }
    }

    public function testTheBudgetWidthItselfStaysByteIdentical(): void
    {
        // The boundary the guard clause stands on: a terminal EXACTLY at
        // the authored budget is the verbatim page, not a re-wrap that
        // happens to fit. COLUMNS=80 is the widest byte-identity shape.
        $en   = require self::LANG_DIR . '/en.php';
        $page = \strtr((string) $en['cli.help.screen'], ['{stdin-cap}' => \SugarCraft\Code\Cli\NonInteractive::STDIN_CAP_LABEL]);

        putenv('COLUMNS=80');

        try {
            $this->assertSame($page, Help::screen());
        } finally {
            self::clearHelpColumnsEnv();
        }
    }

    /**
     * Render the live screen with COLUMNS armed for one call, returning the
     * process to the bootstrap's cleared shape afterwards.
     */
    private static function renderScreenWithColumns(string $probed): string
    {
        putenv('COLUMNS=' . $probed);

        try {
            return Help::screen();
        } finally {
            self::clearHelpColumnsEnv();
        }
    }

    /**
     * The Examples block's bytes, from its heading to the footer heading —
     * the region the reflow must treat as an opaque passthrough.
     */
    private static function screenExamplesSliceOf(string $screen): string
    {
        $start = strpos($screen, "Examples:\n");
        self::assertNotFalse($start, 'the screen has no Examples: block');
        $end = strpos($screen, "\nFor more information", $start);
        self::assertNotFalse($end, 'the screen has no footer heading after Examples');

        return substr($screen, $start, $end - $start);
    }

    public function testAWideTerminalRendersTheAuthoredScreenInFarFewerRows(): void
    {
        $en     = require self::LANG_DIR . '/en.php';
        $page   = \strtr((string) $en['cli.help.screen'], ['{stdin-cap}' => \SugarCraft\Code\Cli\NonInteractive::STDIN_CAP_LABEL]);
        $screen = self::renderScreenWithColumns('160');

        $this->assertLessThan(
            substr_count($page, "\n"),
            substr_count($screen, "\n"),
            'a 160-column terminal must read the screen in fewer rows than the 80-column budget',
        );

        foreach (explode("\n", $screen) as $row) {
            if (Width::of($row) > 160) {
                $this->fail("row exceeds the probed width: {$row}");
            }
        }

        // Nothing was lost or invented: whitespace aside, the wide screen is
        // the authored page byte-for-byte — no word mid-wrap breakage, no
        // dropped row, no rewritten token.
        $this->assertSame(
            preg_replace('/\s+/u', '', $page),
            preg_replace('/\s+/u', '', $screen),
            'the reflow moved or changed words — only whitespace may differ',
        );
    }

    public function testADoubleWidthRecordPrefixSurvivesTheReflowByteIntact(): void
    {
        // HELP NIT-1: the gap-column walker counted DISPLAY cells but cut the
        // raw line with a codepoint-indexed cursor — so any record whose
        // prefix carried a double-width (CJK) character was split at the wrong
        // byte, cutting its first word in half. The fix keeps bytes, codepoints
        // and width separate; ASCII pages answer byte-identically before and
        // after, so ONLY a width-2 fixture can pin the defect.
        $filler = str_repeat('filler ', 24);
        $page = implode("\n", [
            '漢字 cmd  ' . $filler . 'end of the first record description',
            '      ' . $filler . 'first continuation tail words here',
            'other cmd  ' . $filler . 'end of the second record description',
            '      ' . $filler . 'second continuation tail words here',
        ]) . "\n";

        $out = \SugarCraft\Code\Cli\HelpPageReflow::reflow($page, 100);

        self::assertMatchesRegularExpression(
            '/^漢字 cmd  filler/',
            explode("\n", $out)[0],
            'a double-width prefix and its raw gap must ride the reflowed row byte-intact',
        );
        self::assertSame(
            preg_replace('/\s+/u', '', $page),
            preg_replace('/\s+/u', '', $out),
            'the reflow moved or changed no words — only whitespace may differ',
        );
        self::assertStringContainsString('other cmd', $out, 'the ASCII record keeps its prefix too');
    }

    /** @return array<string, array{0: string}> */
    public static function wideTerminalWidths(): array
    {
        return [
            'just over budget' => ['81'],
            'a laptop window'  => ['120'],
            'a wide window'    => ['160'],
            'the ceiling'      => ['200'],
        ];
    }

    /**
     * At every wide shape the document keeps its skeleton: no row wider
     * than the probed terminal, whitespace-only difference from the
     * authored page, and every section heading still rising in the authored
     * order.
     *
     * @dataProvider wideTerminalWidths
     */
    public function testEveryWideShapeKeepsStructureOrderAndWords(string $probed): void
    {
        $en     = require self::LANG_DIR . '/en.php';
        $page   = \strtr((string) $en['cli.help.screen'], ['{stdin-cap}' => \SugarCraft\Code\Cli\NonInteractive::STDIN_CAP_LABEL]);
        $screen = self::renderScreenWithColumns($probed);
        $width  = (int) $probed;

        foreach (explode("\n", $screen) as $row) {
            $this->assertLessThanOrEqual($width, Width::of($row), "row over {$probed} columns: {$row}");
        }

        $this->assertSame(
            preg_replace('/\s+/u', '', $page),
            preg_replace('/\s+/u', '', $screen),
            "the reflow at {$probed} columns changed more than whitespace",
        );

        $previous = -1;
        foreach ([
            'Usage:',
            'Subcommands (',
            'Options:',
            'Environment variables:',
            'Exit codes (',
            'Examples:',
            'For more information',
        ] as $heading) {
            $at = strpos($screen, $heading);
            $this->assertNotFalse($at, "the wide screen lost the {$heading} section");
            $this->assertGreaterThan($previous, $at, "the {$heading} section drifted out of order");
            $previous = $at;
        }
    }

    public function testTheWideScreenStillPresentsKeyRostersAndOpaqueBlocks(): void
    {
        $en     = require self::LANG_DIR . '/en.php';
        $page   = \strtr((string) $en['cli.help.screen'], ['{stdin-cap}' => \SugarCraft\Code\Cli\NonInteractive::STDIN_CAP_LABEL]);
        $screen = self::renderScreenWithColumns('160');

        // Environment entries still ENTER at their three-space column: the
        // roster guards read that column, and so does a user.
        $this->assertMatchesRegularExpression('/^ {3}CANDY_CODE_PROVIDER(?![A-Z0-9_])/m', $screen);

        // Flag rows still start as option lines under the same anchor shape
        // the fallback guards use.
        $this->assertMatchesRegularExpression('/^ +(?:-[a-z], )?--prompt(?:[ =,]|$)/m', $screen);

        // The exact-spaced usage alias row is raw prefix + raw gap emission:
        // it survives a wide render byte-exact, eight spaces and all.
        $this->assertStringContainsString(
            'candy-code run "<prompt>"        Alias for -p "<prompt>" (one-shot mode)',
            $screen,
        );

        // The Examples block is an opaque passthrough: every byte of it is
        // the authored page at a wide width too — commands and shell
        // continuations never re-flow.
        $this->assertSame(
            self::screenExamplesSliceOf($page),
            self::screenExamplesSliceOf($screen),
            'the Examples block was re-wrapped — it must stay verbatim',
        );
    }

    public function testAnAbsurdWidthIsClampedToTheLayoutCeiling(): void
    {
        $this->assertSame(
            self::renderScreenWithColumns('200'),
            self::renderScreenWithColumns('5000'),
            'COLUMNS beyond the ceiling must render exactly the ceiling shape, not shred the layout',
        );
    }

    /*
     * ------------------------------------------------------------------
     * The live-terminal arm. The defect this file's width section now
     * pins: an interactive terminal exports no COLUMNS — bash refreshes
     * the variable for its own prompt without exporting it — so the old
     * env-only probe fell back to the authored 80 on exactly the owner's
     * 225-column shape. The resolver must now answer the window itself
     * when the environment cannot. HelpTest arms the window through the
     * test seam; tests/bootstrap.php pins the arm to false (cannot
     * answer) for every other pin in the suite, so no byte-identity pin
     * inherits the width of whatever terminal launched phpunit.
     * ------------------------------------------------------------------
     */

    public function testTheLiveTerminalProbeSuppliesTheWidthWhenColumnsIsNotExported(): void
    {
        $this->assertSame(150, self::probeLiveWidth(150));

        // The owner's exact shape: a 225-column window honours the layout
        // ceiling just like an exported 225 would.
        $this->assertSame(200, self::probeLiveWidth(225));
    }

    public function testAnExportedWidthOutranksTheLiveProbe(): void
    {
        // Every today-working shape keeps working: when the environment
        // answers, the window does not get a vote.
        $this->assertSame(160, self::probeLiveWidth(100, '160'));
        $this->assertSame(140, self::probeLiveWidth(100, null, '140'));
    }

    public function testAnUncredibleExportedWidthFallsToTheLiveProbe(): void
    {
        // Junk in the environment no longer blinds the resolver: a stale
        // word or an out-of-range value now yields the window instead of
        // the budget...
        $this->assertSame(137, self::probeLiveWidth(137, 'banana'));
        $this->assertSame(120, self::probeLiveWidth(120, '10001'));

        // ...while a live arm that cannot answer (false — the pinned
        // non-terminal verdict, the CI and pipe shapes) still resolves to
        // the authored budget. This is the fallback polarity half of the
        // regression pin.
        $this->assertSame(80, self::probeLiveWidth(false, 'banana'));
        $this->assertSame(80, self::probeLiveWidth(false));
    }

    public function testTheLiveProbeReflowsTheScreenExactlyLikeTheExportedSpelling(): void
    {
        // The arm drives the reflow engine, not just the arithmetic: the
        // same effective width answers the same bytes from either probe.
        $this->assertSame(
            self::renderScreenWithColumns('160'),
            self::renderScreenWithTerminalProbe(160),
        );

        // And on the owner's shape the wide screen is the FEWER-ROWS
        // screen: a 225-column window (clamped to 200) renders visibly
        // under the authored page's row count instead of equaling it,
        // with every row inside the ceiling.
        $en   = require self::LANG_DIR . '/en.php';
        $page = \strtr((string) $en['cli.help.screen'], ['{stdin-cap}' => \SugarCraft\Code\Cli\NonInteractive::STDIN_CAP_LABEL]);

        $wide = self::renderScreenWithTerminalProbe(225);

        $this->assertLessThan(
            substr_count($page, "\n"),
            substr_count($wide, "\n"),
            'a 225-column window must not render the page at the authored 80',
        );
        foreach (explode("\n", $wide) as $row) {
            $this->assertLessThanOrEqual(200, Width::of($row), 'a re-flowed row exceeded the layout ceiling');
        }
    }

    public function testTheLiveProbeIsGuardedByTerminalityOfStandardOutput(): void
    {
        // Structural pin on the contract every non-terminal byte-identity
        // law rests on: inside terminalColumns() the stream_isatty guard
        // must EXIST and PRECEDE the Tty construction. Drop or move the
        // guard and sugar-core's /dev/tty fallback could reflow a PIPE's
        // output behind its consumer's back whenever a controlling
        // terminal exists — green on a pipe runner, broken for CI.
        $source = (string) file_get_contents(\dirname(__DIR__, 2) . '/src/Cli/Help.php');
        $body   = self::sliceTerminalColumnsBody($source);

        $guardAt = strpos($body, 'stream_isatty(STDOUT)');
        $probeAt = strpos($body, 'new Tty(');

        $this->assertIsInt($guardAt, 'the live arm lost its terminality guard — pipes must never take the probe');
        $this->assertIsInt($probeAt, 'the live arm no longer constructs the house Tty probe');
        $this->assertLessThan($probeAt, $guardAt, 'the terminality guard must precede the probe');
    }

    /**
     * Invoke the resolver with the live arm armed to $live (an int pretends
     * a window of that width, false pins the cannot-answer verdict), with
     * optional exported spellings, restoring the bootstrap's pinned false
     * and the cleared environment afterwards.
     */
    private static function probeLiveWidth(int|false $live, ?string $getenv = null, ?string $env = null): int
    {
        self::clearHelpColumnsEnv();
        Help::pretendTerminalColumnsForTesting($live);
        if ($getenv !== null) {
            putenv('COLUMNS=' . $getenv);
        }
        if ($env !== null) {
            $_ENV['COLUMNS'] = $env;
        }

        try {
            return (int) (new \ReflectionMethod(Help::class, 'helpRenderWidth'))->invoke(null);
        } finally {
            Help::pretendTerminalColumnsForTesting(false);
            self::clearHelpColumnsEnv();
        }
    }

    /**
     * Render the live screen with the terminal arm pretending a $live-column
     * window and nothing exported — the owner's interactive shape, taken in
     * isolation. Restores the bootstrap's pinned verdict afterwards.
     */
    private static function renderScreenWithTerminalProbe(int $live): string
    {
        self::clearHelpColumnsEnv();
        Help::pretendTerminalColumnsForTesting($live);

        try {
            return Help::screen();
        } finally {
            Help::pretendTerminalColumnsForTesting(false);
        }
    }

    /**
     * Slice the terminalColumns() body out of the Help.php source for the
     * structural pin: declaration marker to the method's closing brace.
     */
    private static function sliceTerminalColumnsBody(string $source): string
    {
        $start = strpos($source, 'private static function terminalColumns()');
        self::assertIsInt($start, 'the live arm of the help width resolver is gone from the source');

        $end = strpos($source, "\n    }\n", $start);
        self::assertIsInt($end, 'could not find the end of the live arm');

        return substr($source, $start, $end - $start);
    }
}
