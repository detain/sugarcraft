<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Commands;

use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Chat\QueuedPrompt;
use SugarCraft\Code\Commands\CommandLoader;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * ISS-037: a draft that LOOKS like an advertised slash command but is claimed
 * by nothing is refused LOCALLY, with the popup's own anchored matcher as the
 * did-you-mean source — not shipped to the model as an expensive essay topic.
 *
 * The refusals and the prose survivors are pinned TOGETHER, in one file,
 * because the defect class was a boundary nobody wrote down: every prose
 * half of the rule (paths, the `//` escape, digit-leading words, claimed names
 * declining their argument) is exactly as load-bearing as
 * the refusal half, and either one can be broken without touching the other.
 *
 * Driven through the real `submit()` path, per this family's standing
 * convention: a refusal is a behavior of the whole chain, and a test that
 * called `Chat::unknownSlashNotice()` directly could stay green while the
 * call site went missing.
 */
final class UnknownSlashCommandTest extends TestCase
{
    use HomeSandboxTrait;

    private string $sandbox = '';

    private string $project = '';

    protected function setUp(): void
    {
        $this->sandbox = sys_get_temp_dir() . '/crush-unknown-' . bin2hex(random_bytes(6));
        $this->project = $this->sandbox . '/project';
        mkdir($this->project . '/.candy-code/commands', 0700, true);
        $this->useHomeSandbox($this->sandbox . '/home');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        if (is_dir($this->sandbox)) {
            exec('rm -rf ' . escapeshellarg($this->sandbox));
        }
    }

    private function chat(string $draft): Chat
    {
        return new Chat(
            history: [Message::user('hello'), Message::assistant('hi')],
            inputBuf: $draft,
            backend: new EchoBackend(),
            projectRoot: $this->project,
            commandLoader: new CommandLoader(),
        );
    }

    private function pressEnter(string $draft): Chat
    {
        [$next] = $this->chat($draft)->update(new KeyMsg(KeyType::Enter));

        return $next;
    }

    /** The messages $draft appended to the two-message fixture history. */
    private function added(Chat $next): array
    {
        return array_slice($next->history, 2);
    }

    // ── the refusal ──────────────────────────────────────────────────────

    public function testAnUnclaimedSlashWordIsRefusedWithoutCostingATurn(): void
    {
        $next = $this->pressEnter('/hepl');

        $this->assertFalse($next->inFlight, 'a typo must not start a model turn');
        $added = $this->added($next);
        $this->assertCount(1, $added, 'the refusal is the only row the submit appends');
        $this->assertSame(Role::System, $added[0]->role, 'the refusal is a notice, not a prompt');
        $this->assertStringContainsString('Nothing is named `/hepl`', $added[0]->content);
        $this->assertStringContainsString('Did you mean /help?', $added[0]->content);
    }

    /** @return iterable<string, array{0: string, 1: ?string}> */
    public static function typos(): iterable
    {
        yield 'two letters swapped' => ['/modle', 'model'];
        yield 'two letters swapped at the end' => ['/exti', 'exit'];
        yield 'a wrong letter' => ['/thene', 'theme'];
        yield 'a letter too many' => ['/undoo', 'undo'];
        yield 'near an alias, which is what was meant' => ['/quti', 'quit'];
        yield 'a wrong accent' => ['/modèle', 'model'];
        yield 'a tab before the argument' => ["/modle\tgpt", 'model'];
        yield 'a line break before the argument' => ["/modle\ngpt", 'model'];
        yield 'a full stop after it' => ['/modle.', 'model'];
        yield 'a question mark after it' => ['/modle?', 'model'];
        yield 'a real name and a tab' => ["/theme\tdark", 'theme'];
        yield 'a real name and a full stop' => ['/exit.', 'exit'];
        yield 'a real name in capitals' => ['/KEYS', 'keys'];
        yield 'capitals with an argument it takes' => ['/CoMpAcT now', 'compact'];
        yield 'near nothing' => ['/zzzzzz', null];
        yield 'too short to tell' => ['/zq', null];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('typos')]
    public function testATypoNamesTheNearestCommandAndRunsNothing(string $draft, ?string $nearest): void
    {
        $next = $this->pressEnter($draft);
        $added = $this->added($next);

        $this->assertFalse($next->inFlight, 'not sent to the model');
        $this->assertSame($draft, $next->inputBuf, 'and not run: the draft is still there');
        $this->assertCount(1, $added);
        if ($nearest === null) {
            $this->assertStringNotContainsString('Did you mean', $added[0]->content);
        } else {
            $this->assertStringContainsString("Did you mean /{$nearest}?", $added[0]->content);
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('typos')]
    public function testATypoMadeWhileATurnRunsIsAnsweredTheSameWay(string $draft, ?string $nearest): void
    {
        $chat = $this->chat($draft);
        [$next] = (new \ReflectionMethod($chat, 'mutate'))->invoke($chat, ['inFlight' => true])->update(new KeyMsg(KeyType::Enter));
        $last = $next->history[count($next->history) - 1]->content;

        $this->assertSame($draft, $next->inputBuf);
        $this->assertStringContainsString('Nothing is named', $last);
        if ($nearest !== null) {
            $this->assertStringContainsString("Did you mean /{$nearest}?", $last);
        }
    }

    /**
     * Where the completion popup CANNOT follow — a colon form whose popup
     * query `key:status` no command name contains — the anchored matcher
     * still gets a clean vote on the name before the colon, and the refusal
     * says so. This is the one shape where "did you mean" is not redundant
     * with what Enter would have done; the `/compac` spelling, by contrast,
     * is completion's territory (pinned by SlashMenuTest) and reaches
     * neither the refusal nor this sentence.
     */
    public function testTheColonFormStillGetsADidYouMeanFromTheNameAlone(): void
    {
        $added = $this->added($this->pressEnter('/key:status'));

        $this->assertStringContainsString('Nothing is named', $added[0]->content);
        $this->assertStringContainsString('Did you mean /keys', $added[0]->content);
    }

    public function testTheColonFormOfANamingNothingIsRefusedToo(): void
    {
        $added = $this->added($this->pressEnter('/nosuchthing:x'));

        $this->assertFalse($this->pressEnter('/nosuchthing:x')->inFlight);
        $this->assertStringContainsString('Nothing is named', $added[0]->content);
    }

    /**
     * `new-picker` is the palette twin of `/new` with `slashVisible: false`, so
     * it is not in the row set `slashCommandRows()` advertises and "did you
     * mean" can never recommend a spelling the popup does not list.
     */

    public function testTheDidYouMeanNeverRecommendsAPaletteOnlyRow(): void
    {
        $added = $this->added($this->pressEnter('/new-pick'));

        $this->assertStringContainsString('Nothing is named `/new-pick`', $added[0]->content);
        $this->assertStringNotContainsString('Did you mean', $added[0]->content);
    }

    /**
     * VIS-5 moved the live half of this behavior into the mention channel:
     * a typed `/name` now dispatches when the session's registry answers the
     * name (pinned by `Skills\SlashSkillInvocationTest`). This harness has
     * NO workspace, so the registry gate declines and the namesake notice is
     * what a user with no live session gets — the fail-closed half.
     */
    public function testAWordNamingAProjectSkillSaysSoWithoutInvokingIt(): void
    {
        mkdir($this->project . '/.candy-code/skills/shipit', 0700, true);
        file_put_contents(
            $this->project . '/.candy-code/skills/shipit/SKILL.md',
            "---\ndescription: Ship it\n---\nShip the checked-in work.",
        );

        $added = $this->added($this->pressEnter('/shipit'));

        $this->assertFalse($this->pressEnter('/shipit')->inFlight, 'the namesake is still not a prompt');
        $this->assertStringContainsString('Nothing is named', $added[0]->content);
        $this->assertStringContainsString('`shipit` names a skill', $added[0]->content);
    }

    /**
     * The one non-prose, non-refusal slash shape the issue left alone: a bare
     * "/" is the popup trigger and Enter COMPLETES its highlighted row rather
     * than submitting anything. Pinned here so ISS-037's boundary is closed
     * world: "/" is the popup's, "//" is prose's, "/word" is either a claim
     * or a refusal, and nothing else exists.
     */
    public function testABareSlashBelongsToThePopupNotTheRefusal(): void
    {
        $next = $this->pressEnter('/');

        $this->assertFalse($next->inFlight, 'the popup completion consumed the Enter');
        $this->assertSame([], $this->added($next), 'and nothing was appended');
    }

    public function testTheDraftSurvivesTheRefusal(): void
    {
        $next = $this->pressEnter('/hepl');

        $this->assertSame('/hepl', $next->inputBuf, 'a refused draft is still in the box to fix');
    }

    // ── the prose that must STAY prose ───────────────────────────────────

    /** @return iterable<string, array{0: string}> */
    public static function draftsThatAreNotCommandShaped(): iterable
    {
        // The declared escape: a second slash says "this line is prose".
        yield '//keep this as prose' => ['//keep this as prose'];
        yield '/etc/hosts, the issue\'s own example' => ['/etc/hosts look at /etc/hosts please'];
        // A command name never starts with a digit.
        yield '/2fa' => ['/2fa'];
        // Not a slash draft at all.
        yield 'ordinary prose' => ['please compact this'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('draftsThatAreNotCommandShaped')]
    public function testWordsTheRefusalCannotClaimStillReachTheModel(string $draft): void
    {
        $next = $this->pressEnter($draft);

        $this->assertTrue($next->inFlight, "{$draft} must go to the model as before");
        $added = $this->added($next);
        $this->assertSame($draft, $added[0]->content, 'and verbatim, as the prompt it is');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('draftsThatAreNotCommandShaped')]
    public function testTheSameWordsAreAMessageWhileATurnRuns(string $draft): void
    {
        $chat = $this->chat($draft);
        $busy = (new \ReflectionMethod($chat, 'mutate'))->invoke($chat, ['inFlight' => true]);

        [$sent] = $busy->update(new KeyMsg(KeyType::Enter));
        $this->assertSame('', $sent->inputBuf, 'taken, not refused');
        $this->assertSame([$draft], $sent->queuedPrompts());

        $this->assertTrue($busy->queueOwnsTab());
        [$held] = $busy->update(new KeyMsg(KeyType::Tab));
        $this->assertSame([QueuedPrompt::FOLLOWUP], array_map(static fn($entry): string => $entry->kind, $held->queuedEntries()));
    }

    public function testAClaimedNameDecliningItsArgumentStaysProse(): void
    {
        // `/exit now` is the pinned case: `exit` is claimed, its `accepts()`
        // gate declines the trailing word, and the draft is prose exactly as
        // it was before ISS-037 drew the boundary.
        $next = $this->pressEnter('/exit now');

        $this->assertTrue($next->inFlight, 'a claimed name must not be refused as unknown');
        $this->assertSame('/exit now', $this->added($next)[0]->content);
    }

    public function testCapitalsAheadOfAnArgumentTheCommandDoesNotTakeStayProse(): void
    {
        $this->assertTrue($this->pressEnter('/HELP me name this variable')->inFlight, 'the same sentence as in lower case');
    }

    public function testAFileCommandOfTheSessionIsNeverRefused(): void
    {
        // GIT-1 displaced the fixture's former name: `/review` is a built-in
        // spelling now, and built-ins winning over file commands is the
        // pinned precedence, so the fixture names itself something no
        // built-in claims.
        file_put_contents($this->project . '/.candy-code/commands/changelog.md', 'Review it.');

        $next = $this->pressEnter('/changelog');

        $this->assertTrue($next->inFlight, 'the file command runs, ISS-037 not withstanding');
        $this->assertSame('Review it.', $this->added($next)[0]->content);
    }

    public function testTheSuggestionIsTheCommandFewestSlipsAwayOrNone(): void
    {
        $rows = \SugarCraft\Code\Commands\CommandRegistry::slashCommands();
        foreach (['modle' => 'model', 'compac' => 'compact', 'THEEM' => 'theme', 'xyzzy' => null, 'zq' => null] as $typed => $expected) {
            self::assertSame($expected, \SugarCraft\Code\Commands\CommandSuggestion::for($typed, $rows), $typed);
        }
    }
}
