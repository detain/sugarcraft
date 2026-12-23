<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Channels;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Tests\Channels\Support\DiscordChain;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\DrainsSharedLoopTrait;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * {@see MsTeamsChatChainTest} for Discord, as far as its way to the host is
 * one of its own. Alice is the approver, Bob is not.
 */
final class DiscordChatChainTest extends TestCase
{
    use DrainsSharedLoopTrait;
    use HomeSandboxTrait;

    private string $dir;

    private ?DiscordChain $chain = null;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/candy-code-chain-' . bin2hex(random_bytes(6));
        $this->useHomeSandbox($this->dir . '/home');
        $this->chain = DiscordChain::open(new PermissionGate(PermissionMode::Default, [
            new PermissionRule('Bash(touch *)', PermissionAction::Ask),
        ]));
    }

    protected function tearDown(): void
    {
        $this->chain?->close();
        $this->chain = null;
        $this->restoreHomeSandbox();
        gc_collect_cycles();
        ProtocolFixture::removeTree($this->dir);
    }

    public function testAShellLineHasTheRightOfItsSender(): void
    {
        $this->chain->say('alice', '!touch by-alice');
        $this->chain->say('bob', '!touch by-bob');
        $this->chain->settle(DiscordChain::CHANNEL);

        self::assertFileExists($this->chain->path('by-alice'));
        self::assertFileDoesNotExist($this->chain->path('by-bob'));
        $texts = $this->chain->texts();
        self::assertCount(3, $texts);
        self::assertStringStartsWith('```', $texts[0]);
        self::assertStringContainsString('needs an approval', str_replace('\\', '', $texts[1]));
    }

    /** The hub closes a session nobody has used for a while, and the chat goes on in it all the same. */
    #[TestWith(['crowdOut'])]
    #[TestWith(['closeSessions'])]
    public function testAnAnswerArrivesOnceAlsoAfterTheSessionWasClosed(string $close): void
    {
        $chain = $this->chain;
        $chain->say('bob', 'first');
        $chain->hear('first', DiscordChain::CHANNEL);
        $chain->{$close}();
        $chain->say('bob', 'second');
        $chain->hear('second', DiscordChain::CHANNEL);
        $chain->{$close}();
        $chain->say('bob', 'what was said?');
        self::assertMatchesRegularExpression('/first.* second.* what was said\?$/s', $chain->hear('People said', DiscordChain::CHANNEL));
        $chain->untilNothingRuns();

        self::assertCount(3, $chain->texts());
    }

    public function testOnlyTheApproverAnswersAnApproval(): void
    {
        $this->chain->say('bob', 'please run: touch ran');
        $button = $this->chain->button('once');
        self::assertStringContainsString('touch ran', $this->chain->approvals());

        $this->chain->click('bob', $button);
        $this->chain->hear('not yours', DiscordChain::CHANNEL);
        self::assertFileDoesNotExist($this->chain->path('ran'));

        $this->chain->click('alice', $button);
        $this->chain->hear('The command answered', DiscordChain::CHANNEL);
        self::assertFileExists($this->chain->path('ran'));
        self::assertStringContainsString('Approved once (Alice)', $this->chain->outcome());
    }
}
