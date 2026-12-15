<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Config;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\LayeredSettings;
use SugarCraft\Code\Tests\Support\HostFs;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Tests\Config\Support\DocumentParagraphs;
use SugarCraft\Code\Tests\Support\RefusesAnUnreadableSourceTrait;

/**
 * `~/.candy-code/config.json` receives exactly two keys through Chat's
 * `$onConfigChange` door, and every document that says so ALSO enumerates
 * where those two keys come from. (The shell writes a third key, `layout`,
 * through {@see \SugarCraft\Code\App\App}'s own `onLayoutChange` hook
 * straight into `Bootstrap::writeUserConfig()` — pane docking phase 2. That
 * door deliberately rides a SEPARATE closure, so this census keeps its
 * exact-two shape for the alphabet it walks, and the docs sentence that used
 * to say "exactly two keys are ever written" was widened to disclose the
 * layout writer in the same commit set.) That
 * enumeration is the part that drifted: {@see LayeredSettings}' class
 * doc-block and `docs/SETTINGS.md` both credited the Ctrl+P palette's
 * "Switch Model" row for `provider` and stopped there, while `/model <name>`
 * reaches the identical write. `README.md`'s layer table credited `/model`.
 * Two documents disagreed and the less-read one was right — the same shape as
 * the `deprecated`-name drift {@see ReadmeSettingsTierClaimTest} pins, with
 * the roles of the documents swapped.
 *
 * THE ROUTE WAS FOLLOWED, NOT INFERRED, before any of this was written down:
 * {@see \SugarCraft\Code\Chat}'s `handleModelCommand()` ends in
 * `selectPaletteProvider($args[0])`, and `selectPaletteProvider()` holds the
 * only `$onConfigChange('provider', …)` call in the package. The palette row
 * and the slash command are not two writers — they are ONE writer with TWO
 * DOORS, which is also why a `/model` choice persists exactly as a palette
 * choice does and why no separate persistence code had to exist for it.
 * `testTheSlashCommandAndThePaletteRowReachTheSameWrite()` is that claim as an
 * assertion rather than as a sentence.
 *
 * WHY THE PROSE RULES ARE PARAGRAPH-SCOPED AND NOT ±N CHARACTERS. Round 42
 * established, by mutation, that a character window wide enough to reach a
 * retraction is wide enough for the restored false sentence to sit inside it
 * and inherit the retraction — the window gets pinned, not the claim. So the
 * two rules here are: (1) ONE paragraph must name all four doors, which the
 * pre-drift text fails because `/model` appears nowhere in it; and (2) the
 * retracted wording may appear only in a paragraph that retracts it, which is
 * the rule that survived round 42's mutation C.
 *
 * WHAT THIS CANNOT DO, stated so the next reader does not over-trust it: it
 * pins the doors that exist TODAY against the prose that describes them. A
 * FIFTH door — a new command routed into `selectPaletteProvider()` — would
 * leave every assertion here green while the enumeration went stale again.
 * There is no cheap oracle for "every user-facing route into this method",
 * because the routes are ordinary private-method calls. The census in
 * `testTheConfigChangeCallbackEverReceivesExactlyTwoKeys()` catches a new KEY, which is the
 * half that is mechanically derivable.
 *
 * THAT LAST SENTENCE WAS ONCE TRUE OF THE IDEA AND FALSE OF THE CODE, and the
 * correction is kept here because it is the more useful half of the lesson.
 * WHAT IT SAID: the census "catches a new KEY". WHAT WAS TRUE: it caught a new
 * key written in one syntax with one alphabet; two third keys were measured
 * straight past it. WHY THE CLAIM SURVIVES IN CORRECTED FORM: it is now derived
 * from the token stream rather than from a regex over reassembled source, an
 * argument it cannot read is recorded rather than skipped, and the alias routes
 * a token walk cannot follow are refused outright by
 * `testTheCallbackIsNeverInvokedThroughAnAliasThisCensusCannotFollow()`. The
 * generator behind the claim is named on {@see keysWrittenFromSource()}.
 *
 * @internal
 */
final class ConfigWriteProducerDocumentationDriftTest extends TestCase
{
    use RefusesAnUnreadableSourceTrait;

    private const SETTINGS_DOC = __DIR__ . '/../../docs/SETTINGS.md';
    private const README = __DIR__ . '/../../README.md';

    /**
     * Every key literal handed to `onConfigChange`, read from CODE ONLY.
     *
     * `token_get_all()` rather than a plain `preg_match_all()` over the file:
     * {@see \SugarCraft\Code\Chat}'s `handleModelCommand()` doc-block writes
     * `$onConfigChange('provider', …)` in prose, so a text scan reports a call
     * site that is a sentence. A census that counts documentation as evidence
     * cannot then be used to check documentation.
     *
     * STRUCTURAL, AND THIS PARAGRAPH REPLACES A REGEX THAT WAS NOT.
     * WHAT IT SAID: the first cut tokenised the file only to strip comments and
     * then ran `/onConfigChange\s*(?:\?)?->__invoke\(\s*['"]([A-Za-z]+)['"]/`
     * over the reassembled text, with the doc-block claiming this "catches a new
     * KEY, which is the half that is mechanically derivable".
     * WHAT IS TRUE NOW: it caught a new key only if the key was spelled in one
     * particular way through one particular call syntax. Two third keys were
     * MEASURED past it on PHP 8.3.6, 2026-08-22, each leaving the whole file
     * green: `($this->onConfigChange)('titleModel', …)`, the ordinary
     * parenthesised-closure call, which the regex has no arm for; and
     * `$this->onConfigChange?->__invoke('title_model', …)`, the canonical
     * spelling, whose underscore `[A-Za-z]+` rejects — and rejecting the KEY
     * silently skipped the whole CALL, so a key class too narrow to name a key
     * hid the call site as well.
     * WHY THE CENSUS STILL EARNS ITS PLACE: the failure was the oracle, not the
     * idea. A key reaching `config.json` is still mechanically derivable, and it
     * is still the half of this file that does not depend on prose. It is now
     * derived from the TOKEN STREAM: a `T_STRING` `onConfigChange` is treated as
     * a call only in the two shapes PHP has for invoking a closure property, and
     * an argument that is not a literal is recorded as {@see UNRESOLVED_KEY}
     * rather than skipped — a call this method cannot read must red, not vanish.
     *
     * THE TWO SHAPES ARE THE WHOLE COVERAGE, and the remaining ways to reach a
     * closure through a variable are closed by
     * {@see testTheCallbackIsNeverInvokedThroughAnAliasThisCensusCannotFollow()}
     * rather than left as a stated hope.
     *
     * @return list<string>
     */
    private function keysWrittenFromSource(): array
    {
        $found = [];
        foreach ($this->sourceFiles() as $path) {
            $tokens = $this->codeTokens($path);
            foreach ($tokens as $i => $token) {
                if (!\is_array($token) || $token[0] !== T_STRING || $token[1] !== 'onConfigChange') {
                    continue;
                }
                $key = $this->invokedKeyAt($tokens, $i);
                if ($key !== null) {
                    $found[$key] = true;
                }
            }
        }

        $keys = array_keys($found);
        sort($keys);

        return $keys;
    }

    /**
     * Recorded in place of a key whose argument is not a literal string.
     *
     * A census that cannot read an argument must SAY SO in its result. The
     * regex this replaced returned the same value for "no third key exists" and
     * for "a third key exists in a shape I do not parse", which is the property
     * that let two of them through.
     */
    private const UNRESOLVED_KEY = '<not a literal>';

    /** @return list<string> */
    private function sourceFiles(): array
    {
        $root = realpath(__DIR__ . '/../../src');
        self::assertIsString($root);

        $paths = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::KEY_AS_PATHNAME | \FilesystemIterator::CURRENT_AS_FILEINFO | \FilesystemIterator::UNIX_PATHS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }
        sort($paths);

        return $paths;
    }

    /** @var array<string, list<array{0: int, 1: string}|string>> */
    private array $codeTokenCache = [];

    /**
     * One file's tokens with comments AND whitespace dropped, so index+1 is the
     * next thing PHP actually reads rather than a space.
     *
     * @return list<array{0: int, 1: string}|string>
     */
    private function codeTokens(string $path): array
    {
        if (isset($this->codeTokenCache[$path])) {
            return $this->codeTokenCache[$path];
        }

        $out = [];
        foreach (token_get_all((string) file_get_contents($path)) as $token) {
            if (\is_array($token) && \in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                continue;
            }
            $out[] = \is_array($token) ? [$token[0], $token[1]] : $token;
        }

        return $this->codeTokenCache[$path] = $out;
    }

    /**
     * The key argument of the call at `$i`, or `null` when `$i` is a mere
     * reference to the property rather than an invocation of it.
     *
     * PHP has exactly two shapes for calling a closure held in a property, and
     * both are here:
     *
     *   `$this->onConfigChange?->__invoke('theme', …)`   — the one `src/` uses
     *   `($this->onConfigChange)('theme', …)`            — the one it does not
     *
     * The second is included precisely BECAUSE `src/` does not use it: a census
     * that only knows the spelling already in the tree cannot catch the day
     * someone writes the other one, and that day is the only day it matters.
     *
     * @param list<array{0: int, 1: string}|string> $tokens
     */
    private function invokedKeyAt(array $tokens, int $i): ?string
    {
        $isOp = static fn(mixed $t, int $id): bool => \is_array($t) && $t[0] === $id;
        $isPunct = static fn(mixed $t, string $c): bool => $t === $c;

        // `?->__invoke(` / `->__invoke(`
        if (
            (($tokens[$i + 1] ?? null) !== null)
            && ($isOp($tokens[$i + 1], T_NULLSAFE_OBJECT_OPERATOR) || $isOp($tokens[$i + 1], T_OBJECT_OPERATOR))
            && $isOp($tokens[$i + 2] ?? null, T_STRING)
            && ($tokens[$i + 2][1] ?? '') === '__invoke'
            && $isPunct($tokens[$i + 3] ?? null, '(')
        ) {
            return $this->literalAt($tokens[$i + 4] ?? null);
        }

        // `)(` — the parenthesised-closure call.
        if ($isPunct($tokens[$i + 1] ?? null, ')') && $isPunct($tokens[$i + 2] ?? null, '(')) {
            return $this->literalAt($tokens[$i + 3] ?? null);
        }

        return null;
    }

    /** @param array{0: int, 1: string}|string|null $token */
    private function literalAt(mixed $token): string
    {
        if (\is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
            $raw = $token[1];
            $unquoted = substr($raw, 1, -1);

            return $unquoted === '' ? self::UNRESOLVED_KEY : $unquoted;
        }

        return self::UNRESOLVED_KEY;
    }

    /**
     * The shared paragraph window.
     *
     * WHAT THIS SAID: three suites each carried a byte-identical private
     * `paragraphs()` with its own copy of the same justification — the claims
     * being checked are line-wrapped, so a raw `str_contains()` reports a line
     * break as a defect.
     *
     * WHAT IS TRUE NOW: that justification still holds and has not been
     * deleted; it moved, in full and with the measurements behind it, to
     * {@see DocumentParagraphs}. What changed there is the rule itself — a
     * fenced code block, a table row and a list item are each their own unit
     * now, because markdown puts no blank line between them and the old rule
     * therefore handed every guard one unit where a reader sees several.
     *
     * WHY THIS METHOD STILL EARNS ITS PLACE: it is the seam. Every call site
     * reads `$this->paragraphs(...)`, so the window can be changed in one place
     * and the change measured against
     * {@see \SugarCraft\Code\Tests\Config\DocumentParagraphsTest}'s fixture
     * table rather than three times by hand.
     *
     * @return list<string>
     */
    private function paragraphs(string $text): array
    {
        return DocumentParagraphs::of($text);
    }

    private function layeredSettingsDocBlock(): string
    {
        $doc = (new \ReflectionClass(LayeredSettings::class))->getDocComment();
        self::assertIsString($doc, 'LayeredSettings lost its class doc-block');

        return $doc;
    }

    // ── mechanism ────────────────────────────────────────────────────────

    /**
     * The census. This is the assertion that reds the day a third key becomes
     * persistable, before any of the prose checks below are reached.
     */
    public function testTheConfigChangeCallbackEverReceivesExactlyTwoKeys(): void
    {
        $this->assertSame(
            ['provider', 'theme'],
            $this->keysWrittenFromSource(),
            'a third key now reaches onConfigChange; update LayeredSettings, docs/SETTINGS.md and README.md together',
        );
    }

    /**
     * THE CENSUS FOLLOWS TOKENS, SO THE WAYS OF LOSING THE TOKEN ARE REFUSED.
     *
     * {@see keysWrittenFromSource()} recognises a call only where the property
     * itself is the callee. Two spellings would move the invocation somewhere a
     * token walk cannot follow it — `$cb = $this->onConfigChange; $cb('k', …)`,
     * and `call_user_func($this->onConfigChange, 'k', …)` — and in both the key
     * literal sits beside a name the census has never heard of.
     *
     * Rather than record that as a blind spot and hope, this makes the blind
     * spot unreachable: neither spelling may appear in `src/` at all. That is a
     * real constraint on future code and it is the cheaper half of the trade —
     * the property is private, there is no legitimate reason to hand it to
     * `call_user_func()`, and the day someone needs to, this test is the note
     * telling them the census must grow an arm first.
     */
    public function testTheCallbackIsNeverInvokedThroughAnAliasThisCensusCannotFollow(): void
    {
        $offenders = [];
        foreach ($this->sourceFiles() as $path) {
            $code = '';
            foreach ($this->codeTokens($path) as $token) {
                $code .= \is_array($token) ? $token[1] : $token;
            }

            if (preg_match('/call_user_func(?:_array)?\(\$this->onConfigChange/', $code) === 1) {
                $offenders[] = basename($path) . ': handed to call_user_func()';
            }
            if (preg_match('/=\$this->onConfigChange;/', $code) === 1) {
                $offenders[] = basename($path) . ': aliased to a local variable';
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'onConfigChange is now invoked through a route the key census cannot follow; '
            . 'teach keysWrittenFromSource() that shape before shipping this',
        );
    }

    /**
     * The claim the doc-block now makes about `provider`, as a measurement:
     * `/model <name>` and the palette row are the same write.
     */
    public function testTheSlashCommandAndThePaletteRowReachTheSameWrite(): void
    {
        $viaCommand = [];
        $chat = (new Chat(inputBuf: '/model custom', backend: new EchoBackend()))
            ->withSize(100, 30)
            ->withOnConfigChange(function (string $k, string $v) use (&$viaCommand): void {
                $viaCommand[] = [$k, $v];
            });
        $chat->update(new KeyMsg(KeyType::Enter, ''));

        $this->assertSame(
            [['provider', 'custom']],
            $viaCommand,
            '/model <name> must persist the provider exactly as the palette row does',
        );

        $viaPalette = [];
        $palette = (new Chat(backend: new EchoBackend()))
            ->withSize(100, 30)
            ->withOnConfigChange(function (string $k, string $v) use (&$viaPalette): void {
                $viaPalette[] = [$k, $v];
            });

        [$opened] = $palette->update(new KeyMsg(KeyType::Char, 'p', ctrl: true));
        $current = $opened;
        foreach (str_split('switch model') as $ch) {
            [$current] = $current->update(new KeyMsg(KeyType::Char, $ch));
        }
        [$inProviders] = $current->update(new KeyMsg(KeyType::Enter, ''));
        foreach (str_split('custom') as $ch) {
            [$inProviders] = $inProviders->update(new KeyMsg(KeyType::Char, $ch));
        }
        $inProviders->update(new KeyMsg(KeyType::Enter, ''));

        $this->assertSame(
            $viaCommand,
            $viaPalette,
            'the two doors must produce an identical write, or they are two writers and the doc-block is wrong',
        );
    }

    // ── prose ────────────────────────────────────────────────────────────

    /**
     * THE ENUMERATION OF THE PERSISTED KEYS MUST BE COMPLETE PER KEY.
     *
     * WHAT THIS SAID, until round 45: "ONE paragraph must name all four
     * doors. Scattering them across a page is how a reader ends up counting
     * three." The rule was `$this->paragraphs()` plus `stripos()` for each of
     * the four names, satisfied by any single unit holding all four.
     *
     * WHAT IS TRUE NOW: the window got finer. A markdown or doc-block list has
     * no blank line between its items, so the old window handed this guard the
     * WHOLE list as one unit — and the `LayeredSettings` doc-block enumerates
     * the two keys as two bullets, one per key. Under the finer window that
     * document has no single unit naming all four, and the old assertion reds
     * on prose nobody has touched. That is the consolidation moving a verdict
     * on a real document, and it is a finding rather than a detail: the old
     * rule was satisfiable by two adjacent half-claims, exactly the shape it
     * existed to refuse.
     *
     * WHY THIS STILL EARNS ITS PLACE, in a stronger form: the requirement is
     * now PER KEY — some unit inside the enumeration must name the key AND
     * both of its doors. Two bullets each naming one key and its two doors
     * pass; one bullet naming `provider` and only the palette row does not,
     * which is the original defect. The old form could not tell those apart.
     * The "AND" in that sentence was ITSELF false for one of the two keys when
     * it was first written, because `Switch Theme` and `/theme` each contain
     * the word `theme`; {@see unitNamesKeyWithBothDoors()} carries the
     * measurement and the repair, and {@see doorUnits()} keeps the surviving
     * mutation as a fixture.
     *
     * THE ENUMERATION IS A SPAN, NOT A UNIT, and it has to be, because the
     * finer window is what split it. It is the sole unit containing
     * {@see ENUMERATION_LEAD_IN} plus the consecutive item units following it.
     * SCOPING IT MATTERS AND IS MEASURED: the doc-block's rule-7 retraction
     * paragraph, several units later, names `provider`, `Switch Model` AND
     * `/model` all by itself. Without the span, deleting `/model <name>` from
     * the `provider` bullet — the exact defect — passes, because the paragraph
     * explaining that the defect was fixed satisfies the rule instead.
     * VERIFIED by mutation on PHP 8.3.6 at round 45.
     *
     * @return iterable<string, array{0: string}>
     */
    public static function enumeratingDocuments(): iterable
    {
        yield 'LayeredSettings class doc-block' => ['docblock'];
        yield 'docs/SETTINGS.md' => ['settings'];
    }

    /**
     * The phrase that identifies the enumeration's lead-in sentence.
     *
     * Both documents open the enumeration with it, and it must pick out
     * exactly one unit in each — asserted, not assumed.
     */
    private const ENUMERATION_LEAD_IN = 'two producers';

    /**
     * `provider` and `theme`, each with the palette row and the slash command
     * that write it.
     *
     * @var array<string, list<string>>
     */
    private const DOORS = [
        'provider' => ['Switch Model', '/model'],
        'theme' => ['Switch Theme', '/theme'],
    ];

    /** @dataProvider enumeratingDocuments */
    public function testTheEnumerationNamesBothDoorsOfEveryPersistedKey(string $which): void
    {
        $span = $this->enumerationSpan($which);

        foreach (self::DOORS as $key => $doors) {
            $complete = null;
            foreach ($span as $unit) {
                if ($this->unitNamesKeyWithBothDoors($unit, $key, $doors)) {
                    $complete = $unit;

                    break;
                }
            }

            $this->assertNotNull(
                $complete,
                $which . ': the enumeration of the persisted keys has no single claim naming `' . $key
                . '` together with both of its producers (' . implode(' + ', $doors) . '). '
                . 'Naming one door and leaving the other to a neighbouring sentence is the omission '
                . 'that credited the palette alone for `provider`',
            );
        }
    }

    /**
     * Does this unit name `$key` IN ITS OWN RIGHT, and both of its doors?
     *
     * THE KEY IS LOOKED FOR IN THE UNIT WITH THE DOOR SPANS CUT OUT, and that
     * is the whole substance of this method rather than a tidy-up.
     * WHAT IT SAID, until this round: the rule was `stripos($unit, $key)`
     * followed by a `stripos()` per door, described as "some unit must name the
     * key AND both of its doors".
     * WHAT IS TRUE NOW: for `theme` the first conjunct was SUBSUMED by the
     * second. `Switch Theme` and `/theme` both contain the string `theme`, so a
     * bullet that had lost its key name entirely still satisfied every clause.
     * MEASURED on PHP 8.3.6 at round 45: deleting `` `theme`: `` from
     * {@see LayeredSettings}' theme bullet left this test — and 149 tests
     * across the Config and Chat doc-drift suites — entirely green. The
     * round-45 mutation table missed it because all three of its mutations
     * deleted DOOR names, never a KEY name, so the surviving conjunct was never
     * the one under test.
     * WHY THE RULE STILL EARNS ITS PLACE: the defect it exists to refuse is a
     * bullet crediting one door and leaving the other to a neighbour, and that
     * is unchanged. What changed is that the key half is now falsifiable for
     * both keys instead of one. Cutting the doors out rather than requiring a
     * particular spelling (`` `theme` ``, `"theme"`) keeps the rule indifferent
     * to how a document quotes its keys, which is what
     * {@see testTheRetractedProviderCreditAppearsOnlyInsideItsRetraction()}
     * learned the hard way about quote characters.
     *
     * @param list<string> $doors
     */
    private function unitNamesKeyWithBothDoors(string $unit, string $key, array $doors): bool
    {
        $withoutDoors = $unit;
        foreach ($doors as $door) {
            if (stripos($unit, $door) === false) {
                return false;
            }
            $withoutDoors = str_ireplace($door, ' ', $withoutDoors);
        }

        return stripos($withoutDoors, $key) !== false;
    }

    /**
     * The predicate above, over units whose answer is known.
     *
     * A GUARD WHOSE ONLY EXERCISE IS THE LIVE DOCUMENT CANNOT DISTINGUISH "the
     * prose is correct" FROM "the rule accepts anything". Row 2 is the mutation
     * that survived the whole suite before this round — the theme bullet with
     * its key name deleted — kept here as a fixture so it cannot survive again
     * silently if the predicate is ever loosened back.
     *
     * @return iterable<string, array{0: string, 1: string, 2: bool}>
     */
    public static function doorUnits(): iterable
    {
        yield 'the shipped theme bullet' => [
            '- `theme`: the Ctrl+P palette\'s "Switch Theme" row, and `/theme <name>`.', 'theme', true,
        ];
        yield 'the theme bullet with its key name deleted' => [
            '- the Ctrl+P palette\'s "Switch Theme" row, and `/theme <name>`.', 'theme', false,
        ];
        yield 'the theme bullet missing the slash command' => [
            '- `theme`: the Ctrl+P palette\'s "Switch Theme" row.', 'theme', false,
        ];
        yield 'the shipped provider bullet' => [
            '- `provider`: the Ctrl+P palette\'s "Switch Model" row, and `/model <name>`.', 'provider', true,
        ];
        yield 'the provider bullet with its key name deleted' => [
            '- the Ctrl+P palette\'s "Switch Model" row, and `/model <name>`.', 'provider', false,
        ];
        yield 'the pre-drift provider sentence, palette only' => [
            '- `provider`, from the Ctrl+P palette\'s "Switch Model" action.', 'provider', false,
        ];
    }

    /** @dataProvider doorUnits */
    public function testThePerKeyPredicateAnswersKnownUnitsCorrectly(string $unit, string $key, bool $expected): void
    {
        $this->assertSame(
            $expected,
            $this->unitNamesKeyWithBothDoors($unit, $key, self::DOORS[$key]),
            'the per-key door predicate no longer gives the answer this row records',
        );
    }

    /**
     * The enumeration span of `$which`: its lead-in unit and the item units
     * that follow it.
     *
     * @return list<string>
     */
    private function enumerationSpan(string $which): array
    {
        $units = $this->paragraphs($this->enumeratingText($which));

        $leadIn = [];
        foreach ($units as $i => $unit) {
            if (stripos($unit, self::ENUMERATION_LEAD_IN) !== false) {
                $leadIn[] = $i;
            }
        }

        $this->assertCount(
            1,
            $leadIn,
            $which . ': "' . self::ENUMERATION_LEAD_IN . '" no longer identifies exactly one unit, '
            . 'so the span this test asserts inside is not the enumeration any more',
        );

        $span = [$units[$leadIn[0]]];
        for ($i = $leadIn[0] + 1; $i < \count($units); $i++) {
            if (!DocumentParagraphs::startsAnItem($units[$i])) {
                break;
            }
            $span[] = $units[$i];
        }

        return $span;
    }

    private function enumeratingText(string $which): string
    {
        return $which === 'docblock'
            ? $this->layeredSettingsDocBlock()
            : self::readOrFail(self::SETTINGS_DOC);
    }

    /**
     * And the retracted wording may appear only where it is being retracted.
     *
     * PARAGRAPH-SCOPED for round 42's measured reason. The needle is the
     * distinctive half of the old sentence — the palette credited as the sole
     * source — so restoring it verbatim reds even though the corrected text
     * quotes it a few lines away.
     */
    public function testTheRetractedProviderCreditAppearsOnlyInsideItsRetraction(): void
    {
        // QUOTE-INSENSITIVE, and the exemption below is why. The retracted
        // sentence used `"Switch Model"`; the retraction quoting it writes
        // `'Switch Model'`, because it is itself already inside double quotes.
        // With a literal needle the exemption branch could never fire — it was
        // dead code guarding a case that could not arise, so the day someone
        // re-quoted the sentence verbatim (which rule 7's three-part form
        // actively invites) this would have redded against CORRECT prose.
        // Folding both quote characters together makes the exemption real, and
        // the test now passes BECAUSE of it rather than despite it.
        $fold = static fn(string $t): string => str_replace(['"', "'", '\u{2018}', '\u{2019}', '\u{201C}', '\u{201D}'], '"', $t);
        $needle = $fold('`provider`, from the Ctrl+P palette\'s "Switch Model" action');

        $offenders = [];
        foreach ($this->paragraphs($this->layeredSettingsDocBlock()) as $para) {
            if (stripos($fold($para), $needle) === false) {
                continue;
            }
            if (!str_contains($para, 'WHAT IT SAID')) {
                $offenders[] = mb_substr($para, 0, 90);
            }
        }

        // The exemption is LOAD-BEARING, not decorative: the retraction
        // paragraph must actually match the needle, or this test is passing
        // because it found nothing rather than because it forgave the right
        // thing — and would keep passing after the retraction was deleted.
        $quoting = array_values(array_filter(
            $this->paragraphs($this->layeredSettingsDocBlock()),
            static fn(string $p): bool => stripos($fold($p), $needle) !== false,
        ));
        $this->assertCount(
            1,
            $quoting,
            'exactly one paragraph should quote the retracted wording — its retraction',
        );

        $this->assertSame(
            [],
            $offenders,
            'the retracted "palette alone writes provider" wording is back outside its retraction',
        );
    }

    /**
     * AND THE README'S OWN COUNTERFACTUAL, which had the identical omission one
     * section below the table that did not.
     *
     * "Ranked the other way, a `settings.json` naming `theme` would outrank
     * what Ctrl+P 'Switch theme' had just written" credited the palette alone
     * for `theme`, exactly as the {@see LayeredSettings} doc-block had for
     * `provider`. The table three lines above it named `/theme`. That is the
     * whole E81 shape reproduced inside one page: the ROSTER stayed right and
     * the PROSE that explains the roster drifted, and prose is what a reader
     * who is debugging actually reads.
     *
     * Pinned separately from the table row because they fail separately — the
     * table is generated from constants and this is a sentence.
     */
    public function testTheReadmeCounterfactualCreditsTheSlashCommandAndNotThePaletteAlone(): void
    {
        $readme = (string) file_get_contents(self::README);

        $hits = [];
        foreach ($this->paragraphs($readme) as $para) {
            if (str_contains($para, 'would outrank what')) {
                $hits[] = $para;
            }
        }

        $this->assertCount(1, $hits, "README.md's reversed-ordering counterfactual is gone or no longer unique");

        // THE SENTENCE, NOT THE PARAGRAPH — and this narrowing was forced by a
        // measurement, not chosen. Written against the whole paragraph, the
        // assertion passed with the palette-alone wording restored, because the
        // RETRACTION that follows the claim also names `/theme` and the needle
        // found it there. A guard whose own explanatory prose satisfies it is
        // the round's recurring shape (see this file's key census, and
        // `docs/SETTINGS.md`'s list of stale sites), so the window stops at the
        // full stop that ends the claim.
        $sentences = preg_split('/(?<=\.)\s+/', $hits[0]) ?: [];
        $claims = array_values(array_filter(
            $sentences,
            static fn(string $sentence): bool => str_contains($sentence, 'would outrank what'),
        ));
        $this->assertCount(1, $claims, 'the counterfactual claim is no longer exactly one sentence');

        $this->assertStringContainsString(
            'Switch theme',
            $claims[0],
            "README.md's counterfactual stopped naming the palette door",
        );
        $this->assertStringContainsString(
            '/theme',
            $claims[0],
            "README.md's counterfactual credits the palette alone again — the /theme door reaches the same write",
        );
    }

    /**
     * The README's layer table is the accurate document here, and it is the one
     * a user actually opens — so pin the row rather than leaving it to survive
     * on being right so far. Structural: the layer-4 row, located by the file
     * it names, must credit BOTH slash commands.
     */
    public function testTheReadmeLayerTableStillCreditsBothSlashCommands(): void
    {
        $readme = (string) file_get_contents(self::README);

        // preg_match_ALL for the reason {@see ReadmeRosterDriftTest}'s class
        // doc-block records at length: `assertSame(1, preg_match(…))` is a
        // presence check, and a second layer-4 row would be read past.
        $matched = preg_match_all('/^\| 4 \| `~\/\.candy-code\/config\.json` \|([^|]*)\|/m', $readme, $m);
        $this->assertSame(1, $matched, 'the layer-4 row of the README precedence table is not uniquely locatable');

        $this->assertStringContainsString('/theme', $m[1][0], 'the layer-4 row stopped crediting /theme');
        $this->assertStringContainsString('/model', $m[1][0], 'the layer-4 row stopped crediting /model');
    }

    /**
     * G1-L7 (CCOPS-6, OD-29): the managed tier is READ-ONLY BY CONSTRUCTION,
     * and this is the machinery that makes "by construction" mean something.
     *
     * THE PATH IS ONE LITERAL. `/etc/candy-code/config.json` is spelled exactly
     * once across all of `src/` — the {@see LayeredSettings::SYSTEM_CONFIG_PATH}
     * constant. A writer that "just needed" the same path would have to spell
     * it again, and this census reddens on the second spelling before the code
     * is even read. (The project tier's SHARED_PATH/LOCAL_PATH consts follow the
     * same one-literal law for the same reason; `ProjectTierRefusalInventory`
     * watches that family, this watches the new one.)
     *
     * THE FUNCTIONS THAT NAME THE TIER CANNOT WRITE ANYTHING. Every function in
     * `src/` whose body mentions `systemConfigPath`, `systemLayer` or
     * `SYSTEM_CONFIG_PATH` is scanned for writer calls — `file_put_contents(`,
     * `rename(`, `tempnam(`, `fopen(`, `unlink(`, `mkdir(`, `chmod(`, `touch(`,
     * `writeUserConfig(`, `SettingsWriter`. The managed seam was introduced by
     * readers only; if a future edit drags a writer into one of those bodies,
     * it has to pass this sentence first.
     *
     * AND THE DOORS THAT DO WRITE ARE BEHAVIOURALLY CONFINED. With the managed
     * path pinned by the test seam, `Bootstrap::writeUserConfig()` lands in the
     * user file it was always aimed at, a `--config` override moves layer 4 and
     * not the managed path, and the one project file a writer may publish to
     * ({@see LayeredSettings::projectLocalPath()}) stays inside the project
     * root. Absence of a writer is proved three ways on purpose: the literal
     * census catches a new spell, the token census catches new code in the
     * reader family, and the behaviour test catches a repointed door.
     */
    public function testTheManagedConfigPathIsSpelledByExactlyOneLiteralInSrc(): void
    {
        $spellings = [];
        foreach ($this->sourceFiles() as $path) {
            foreach ($this->codeTokens($path) as $token) {
                if (!\is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                    continue;
                }
                if (trim($token[1], "'\"") === '/etc/candy-code/config.json') {
                    $spellings[] = $path;
                }
            }
        }

        self::assertSame(
            HostFs::slashed([realpath(__DIR__ . '/../../src/Config/LayeredSettings.php') ?: __DIR__ . '/../../src/Config/LayeredSettings.php']),
            HostFs::slashed($spellings),
            'the managed path must live in exactly one src literal — the SYSTEM_CONFIG_PATH constant'
        );
    }

    public function testTheManagedTierSeamsAreReaderOnlyFunctions(): void
    {
        $writers = [
            'file_put_contents(', 'rename(', 'tempnam(', 'fopen(', 'unlink(',
            'mkdir(', 'rmdir(', 'chmod(', 'touch(', 'symlink(', 'link(',
            'writeUserConfig(', 'SettingsWriter',
        ];

        $seen = 0;
        foreach ($this->sourceFiles() as $path) {
            $tokens = $this->codeTokens($path);
            foreach ($this->functionBodies($tokens) as $name => $body) {
                if (!preg_match('/systemConfigPath|systemLayer|SYSTEM_CONFIG_PATH/', $body)) {
                    continue;
                }
                ++$seen;
                foreach ($writers as $writer) {
                    self::assertStringNotContainsString(
                        $writer,
                        $body,
                        sprintf('%s::%s() names the managed tier and a writer in the same body', $path, $name)
                    );
                }
            }
        }

        self::assertGreaterThan(
            0,
            $seen,
            'no src function body names the managed tier — the reader-only census went vacuous'
        );
    }

    public function testNoWriterDoorResolvesIntoTheManagedTier(): void
    {
        $tmp = sys_get_temp_dir() . '/managed_readonly_' . uniqid('', true);
        $managedPath = $tmp . '/etc/candy-code/config.json';
        $userTarget = $tmp . '/home/.candy-code/config.json';
        $root = $tmp . '/repo';
        mkdir($tmp . '/etc/candy-code', 0o755, true);
        mkdir($tmp . '/home/.candy-code', 0o700, true);
        mkdir($root . '/' . LayeredSettings::dir(), 0o700, true);
        file_put_contents($managedPath, '{"theme":"managed-pin"}');
        $managedBytes = (string) file_get_contents($managedPath);

        try {
            Bootstrap::useSystemConfigPath($managedPath);
            Bootstrap::useConfigPath($userTarget);

            Bootstrap::writeUserConfig(['theme' => 'user-pick']);

            self::assertSame(
                'user-pick',
                json_decode((string) file_get_contents($userTarget), true)['theme'] ?? null,
                'the CLI write landed in its own file'
            );
            self::assertSame(
                $managedBytes,
                file_get_contents($managedPath),
                'writeUserConfig() moved bytes that belong to the user door only — the managed file is untouched'
            );

            // A `--config` override moves layer 4 and NOT the managed path.
            Bootstrap::useConfigPath($tmp . '/elsewhere/config.json');
            self::assertSame($managedPath, Bootstrap::systemConfigPath());
            self::assertNotSame(
                Bootstrap::systemConfigPath(),
                Bootstrap::userConfigPath(),
                'the two doors are never the same file, whatever --config says'
            );

            // The only project file a writer may publish to stays inside the root.
            // (projectLocalPath() answers only for an EXISTING local file — seed one.)
            file_put_contents($root . '/' . LayeredSettings::LOCAL_PATH, '{}');
            $localTarget = LayeredSettings::projectLocalPath($root, true);
            self::assertIsString($localTarget);
            self::assertStringStartsWith($root, $localTarget);
            self::assertNotSame($managedPath, $localTarget);
        } finally {
            Bootstrap::useConfigPath(null);
            Bootstrap::useSystemConfigPath(null);
            $entries = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($entries as $entry) {
                $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
            }
            @rmdir($tmp);
        }
    }

    /**
     * Brace-matched bodies of every T_FUNCTION in a comment-stripped token
     * stream, keyed by name. Openers counted three ways (`{`, T_CURLY_OPEN,
     * T_DOLLAR_OPEN_CURLY_BRACES) so string interpolation cannot desync the
     * walk; closers are literal `}` only, which is exactly the asymmetry PHP
     * itself has.
     *
     * @param list<array{0: int, 1: string}|string> $tokens
     * @return array<string, string>
     */
    private function functionBodies(array $tokens): array
    {
        $bodies = [];
        $count = \count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!\is_array($token) || $token[0] !== T_FUNCTION) {
                continue;
            }
            $name = '';
            for ($j = $i + 1; $j < $count; $j++) {
                if (\is_array($tokens[$j]) && $tokens[$j][0] === T_STRING) {
                    $name = $tokens[$j][1];
                    break;
                }
            }
            // Walk to the body's opening brace (parameter arrays use brackets,
            // and return types carry no braces before it).
            $k = $j ?? $i;
            while ($k < $count && $tokens[$k] !== '{') {
                $k++;
            }
            if ($k >= $count) {
                continue; // abstract/interface member — no body to read
            }
            $depth = 0;
            $body = '';
            for (; $k < $count; $k++) {
                $token = $tokens[$k];
                if (\is_array($token) && \in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                    $depth++;
                } elseif ($token === '{') {
                    $depth++;
                } elseif ($token === '}') {
                    $depth--;
                }
                $body .= \is_array($token) ? $token[1] : $token;
                if ($depth === 0) {
                    break;
                }
            }
            if ($name !== '') {
                $bodies[$name] = $body;
            }
        }

        return $bodies;
    }

    /**
     * G1-L7 (CCOPS-6): the docs must sell the managed tier exactly as the code
     * enforces it — row five present in BOTH pages' layer tables, and the words
     * "read-only" on that row in each. A row without the promise, or a promise
     * without the row, is the drift this family exists to catch.
     */
    public function testTheManagedTierIsNamedReadOnlyInBothDocs(): void
    {
        $pattern = '/^\| 5 \| `' . preg_quote('/etc/candy-code/config.json', '/') . '` \|.*read-only.*\|/m';

        foreach ([self::README, self::SETTINGS_DOC] as $doc) {
            self::assertSame(
                1,
                preg_match_all($pattern, (string) file_get_contents($doc)),
                $doc . ' must carry the row-5 managed tier naming it read-only'
            );
        }
    }
}
