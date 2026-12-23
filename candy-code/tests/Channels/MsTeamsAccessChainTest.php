<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Channels;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Tests\Channels\Support\TeamsChain;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * {@see MsTeamsChatChainTest} with access control on: who may do what in one room and in
 * direct messages comes from a program that is asked about each person, and nothing between
 * the webhook, that program, the host and the tools is a stand-in.
 *
 * Alice may do everything. Bob may read and work with files by name. Carol is not in the
 * directory. The directory breaks down when it is asked about Dave, and Teams when it is asked
 * about Erin.
 */
final class MsTeamsAccessChainTest extends TestCase
{
    use HomeSandboxTrait;

    private const PEOPLE = [
        'alice' => ['aaaaaaaa-0000-4000-8000-000000000001', 'alice@example.com'],
        'bob' => ['aaaaaaaa-0000-4000-8000-000000000002', 'bob@example.com'],
        'carol' => ['aaaaaaaa-0000-4000-8000-000000000003', 'carol@example.com'],
        'dave' => ['aaaaaaaa-0000-4000-8000-000000000004', 'dave@example.com'],
        'erin' => ['aaaaaaaa-0000-4000-8000-000000000005', null],
    ];

    /** Answers from `directory.json` beside it, and fails for whoever that has a `null` for. */
    private const AUTHORIZER = <<<'PHP'
        <?php
        $asked = json_decode(stream_get_contents(STDIN), true);
        $people = json_decode(file_get_contents(__DIR__ . '/directory.json'), true);
        $email = $asked['email'];
        if (array_key_exists($email, $people) && $people[$email] === null) {
            exit(1);
        }
        echo json_encode(empty($people[$email])
            ? ['version' => 1, 'allowed' => false]
            : ['version' => 1, 'allowed' => true, 'account' => ['id' => 'acc ' . $email, 'label' => $asked['name']], 'grants' => $people[$email]]);
        PHP;

    private string $dir;

    private ?TeamsChain $chain = null;

    /** @var list<string> */
    private array $readerCommands = [];

    /** @var array<string, null|list<string>> */
    private array $directory = [
        'alice@example.com' => ['role:admin'],
        'bob@example.com' => ['role:reader'],
        'dave@example.com' => null,
    ];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candy-code-access-' . bin2hex(random_bytes(6));
        $this->useHomeSandbox($this->dir . '/home');
        file_put_contents($this->dir . '/authorizer.php', self::AUTHORIZER);
        $this->writeDirectory();
    }

    protected function tearDown(): void
    {
        $this->chain?->close();
        $this->chain = null;
        $this->restoreHomeSandbox();
        gc_collect_cycles();
        ProtocolFixture::removeTree($this->dir);
    }

    private function writeDirectory(): void
    {
        file_put_contents($this->dir . '/directory.json', json_encode($this->directory, JSON_THROW_ON_ERROR));
    }

    /**
     * @param int $cacheSeconds how long an answer about somebody is good for
     * @param array<string, mixed> $settings of the channel, beside those here
     */
    private function open(int $cacheSeconds = 300, array $settings = []): TeamsChain
    {
        $chain = $this->chain = TeamsChain::open(new PermissionGate(PermissionMode::Default, [
            new PermissionRule('Bash(echo *)', PermissionAction::Allow),
            new PermissionRule('Bash(touch *)', PermissionAction::Allow),
            new PermissionRule('Bash(printf *)', PermissionAction::Ask),
        ]), ['notes.txt' => 'a blue lobster'], $settings + [
            'access' => ['dmPolicy' => 'directory', 'botName' => 'candy'],
            // It would make Bob an approver, and has no say here.
            'approvals' => ['approvers' => [self::PEOPLE['bob'][0]]],
            'authorization' => [
                'enabled' => true,
                'authorizer' => ['type' => 'command', 'argv' => [PHP_BINARY, $this->dir . '/authorizer.php'], 'timeoutSeconds' => 30],
                'cacheSeconds' => $cacheSeconds,
                'profiles' => [
                    'admin' => ['tools' => ['Bash', 'Read', 'Write'], 'commands' => ['new', 'model', 'permissions'], 'approve' => 'any'],
                    'reader' => ['tools' => ['Read'], 'commands' => $this->readerCommands, 'approve' => 'own'],
                ],
                'assign' => [
                    ['grant' => 'role:admin', 'profile' => 'admin'],
                    ['grant' => 'role:reader', 'profile' => 'reader'],
                ],
            ],
        ]);
        foreach (self::PEOPLE as $who => [$objectId, $email]) {
            $chain->enroll($who, $objectId, $email);
        }

        return $chain;
    }

    public function testInOneRoomEverybodyHasTheirOwnRights(): void
    {
        $chain = $this->open();
        $this->eachOnTheirOwn($chain, array_fill_keys(array_keys(self::PEOPLE), TeamsChain::ROOM));
    }

    public function testInDirectMessagesEverybodyHasTheirOwnRights(): void
    {
        $chain = $this->open();
        $dms = [];
        foreach (array_keys(self::PEOPLE) as $who) {
            $dms[$who] = 'a:dm-' . $who;
        }
        $this->eachOnTheirOwn($chain, $dms);
    }

    /** @param array<string, string> $where who → the conversation they write in */
    private function eachOnTheirOwn(TeamsChain $chain, array $where): void
    {
        foreach ($where as $who => $conversation) {
            $chain->say($who, "!touch by-{$who}", $conversation);
            $chain->say($who, "please run: touch asked-by-{$who}", $conversation);
            $chain->say($who, "hello from {$who}", $conversation);
            $chain->say($who, '/new', $conversation);
        }
        $chain->hear('do not have access', $where['carol']);
        $chain->hear('could not be checked', $where['dave']);
        $chain->hear('could not be checked', $where['erin'], \count(array_keys($where, $where['dave'], true)) > 1 ? 1 : 0);
        $chain->hear('hello from alice', $where['alice']);
        $chain->hear('hello from bob', $where['bob']);
        $chain->hear('You may not use /new here', $where['bob']);
        $chain->untilNothingRuns();

        $made = array_values(array_filter(
            ['by-alice', 'by-bob', 'by-carol', 'by-dave', 'by-erin', 'asked-by-alice', 'asked-by-bob', 'asked-by-carol', 'asked-by-dave', 'asked-by-erin'],
            static fn (string $name): bool => file_exists($chain->path($name)),
        ));
        self::assertSame(['by-alice', 'asked-by-alice'], $made);
        $all = implode("\n", array_merge(...array_map($chain->texts(...), array_values(array_unique($where)))));
        foreach (['carol', 'dave', 'erin'] as $who) {
            self::assertStringNotContainsString("hello from {$who}", $all);
        }
        self::assertSame(1, substr_count($all, 'do not have access'), 'once, however much Carol writes');
        self::assertSame(2, substr_count($all, 'could not be checked'));
    }

    public function testWhoeverMayReadReads(): void
    {
        $chain = $this->open();
        $chain->say('bob', 'see @notes.txt');

        self::assertStringEndsWith('I can read: blue lobster', $chain->hear('see @notes.txt'));
    }

    public function testAnApprovalIsAnsweredByWhoeverMayAnswerIt(): void
    {
        $chain = $this->open();
        $chain->say('alice', 'please run: printf x >> ran');
        $card = $chain->card();

        $chain->click('carol', $card, 'once');
        $chain->hear('do not have access');
        $chain->click('dave', $card, 'once');
        $chain->hear('could not be checked');
        // Bob may answer for himself, and stands on the roster that no longer counts.
        $chain->click('bob', $card, 'once');
        $chain->hear('not yours to answer');
        self::assertFileDoesNotExist($chain->path('ran'));
        self::assertSame([$card], $chain->cards(), 'the question is still open');

        $chain->click('alice', $card, 'once');
        $chain->hear('The command answered');
        self::assertStringEqualsFile($chain->path('ran'), 'x');
    }

    #[TestWith([['queue'], false])]
    #[TestWith([['stop'], true])]
    public function testOnlyWhoeverIsAllowedToStopsSomebodyElse(array $commands, bool $may): void
    {
        $this->readerCommands = $commands;
        $chain = $this->open();
        $chain->hold();
        $chain->say('alice', 'hold the line');
        $chain->untilATurnRuns();
        $chain->say('bob', '/stop');
        $chain->hear($may ? 'Turn cancelled' : 'somebody who may use /stop');
        $chain->release();
        if (!$may) {
            $chain->hear('hold the line');
        }
        $chain->untilNothingRuns();
        self::assertSame(!$may, str_contains(implode("\n", $chain->texts()), 'hold the line'));
    }

    public function testEverybodyMayStopTheirOwnTurn(): void
    {
        $chain = $this->open();
        $chain->hold();
        $chain->say('bob', 'hold the line');
        $chain->untilATurnRuns();
        $chain->say('bob', '/stop');
        $chain->hear('Turn cancelled');
        $chain->release();
        $chain->untilNothingRuns();
        $chain->say('bob', '/whoami');
        $chain->hear('You are Bob');

        self::assertStringNotContainsString('hold the line', implode("\n", $chain->texts()));
    }

    public function testSomebodyRemovedDuringTheirTurnIsStopped(): void
    {
        $this->removeAliceDuringATurn($this->open(cacheSeconds: 1));
    }

    private function removeAliceDuringATurn(TeamsChain $chain): void
    {
        $chain->hold();
        $chain->say('alice', 'hold the line');
        $chain->untilATurnRuns();
        $chain->say('alice', '!touch waited');

        unset($this->directory['alice@example.com']);
        $this->writeDirectory();
        $chain->hear('The running answer was stopped');
        $chain->release();
        $chain->untilNothingRuns();
        $chain->say('alice', '!touch afterwards');
        $chain->hear('do not have access');

        self::assertFileDoesNotExist($chain->path('waited'));
        self::assertFileDoesNotExist($chain->path('afterwards'));
        self::assertStringNotContainsString('hold the line', implode("\n", $chain->texts()));
    }

    /** The hub closes a session nobody has used for a while, and the chat goes on in it all the same. */
    #[TestWith(['crowdOut'])]
    #[TestWith(['closeSessions'])]
    public function testAnAnswerArrivesOnceAlsoAfterTheSessionWasClosed(string $close): void
    {
        $chain = $this->open();
        $chain->say('bob', 'first');
        $chain->hear('first');
        $chain->{$close}();
        $chain->say('bob', 'second');
        $chain->hear('second');
        $chain->{$close}();
        $chain->say('bob', 'what was said?');
        self::assertMatchesRegularExpression('/first.* second.* what was said\?$/s', $chain->hear('People said'));
        $chain->untilNothingRuns();

        self::assertCount(3, $chain->texts());
    }

    public function testSomebodyRemovedDuringTheirTurnIsStoppedAlsoAfterTheSessionWasClosed(): void
    {
        $chain = $this->open(cacheSeconds: 1);
        $chain->say('alice', 'hello');
        $chain->hear('hello');
        $chain->crowdOut();
        $this->removeAliceDuringATurn($chain);
    }

    public function testRightsHoldAcrossARestart(): void
    {
        $chain = $this->open();
        foreach ([0, 1] as $round) {
            if ($round === 1) {
                $chain->restart();
            }
            $chain->say('alice', "!touch alice-{$round}");
            $chain->say('bob', "!touch bob-{$round}");
            $chain->say('bob', "round {$round}");
            $chain->hear("round {$round}");
            $chain->untilNothingRuns();

            self::assertFileExists($chain->path("alice-{$round}"));
            self::assertFileDoesNotExist($chain->path("bob-{$round}"));
        }
        // The conversation went on, and was not started anew because nobody was known any more.
        $chain->say('bob', 'what was said?');
        self::assertStringContainsString('round 0', $chain->hear('People said'));
    }

    public function testASessionOfAccessControlIsNotOpenToEverybodyOnceItIsSwitchedOff(): void
    {
        $chain = $this->open();
        $chain->say('alice', 'the secret of alice');
        $chain->hear('the secret of alice');
        $chain->untilNothingRuns();

        $chain->configure(['access' => ['dmPolicy' => 'open'], 'authorization' => ['enabled' => false]]);
        $chain->restart();
        $chain->say('carol', 'what was said?');
        $chain->say('carol', '!touch by-carol');
        $chain->say('carol', '/new');
        $chain->say('carol', 'hello from carol');
        self::assertStringNotContainsString('secret', $chain->hear('hello from carol'));

        self::assertFileDoesNotExist($chain->path('by-carol'));
        self::assertStringNotContainsString('People said', implode("\n", $chain->texts()));
    }

    public function testNobodyTakesOverAnAccountByItsAddress(): void
    {
        $chain = $this->open();
        $chain->say('alice', 'hello');
        $chain->hear('hello');
        $chain->enroll('carol', self::PEOPLE['carol'][0], 'alice@example.com');
        $chain->restart();
        $chain->say('carol', '!touch by-carol');
        $chain->hear('do not have access');

        self::assertFileDoesNotExist($chain->path('by-carol'));
    }

    public function testWhatStrangersSayToEachOtherNeverReachesTheModel(): void
    {
        $chain = $this->open(settings: ['ambient' => ['enabled' => true]]);
        $chain->say('bob', 'good morning');
        $chain->hear('good morning');
        $chain->untilNothingRuns();
        $chain->chat('carol', 'the blue lobster says yes');
        $chain->chat('bob', 'the red herring says no');
        $chain->say('alice', 'and now?');

        self::assertStringEndsWith('I can read: red herring', $chain->hear('and now?'));
    }

    public function testWhoAmI(): void
    {
        $chain = $this->open();
        $chain->say('bob', '/whoami');

        self::assertStringContainsString('Profiles: reader', $chain->hear('You are Bob'));
    }
}
