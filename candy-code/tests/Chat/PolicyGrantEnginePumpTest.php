<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Chat;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PolicyGrantDecision;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Tools\ToolCall as WireToolCall;

/**
 * The pump's side of the policy answer: a relayed sub-agent or child run
 * carries its question as a PendingAsk FRAME, and the frame keeps the
 * canonical subjects the guard computed. An answered directory must then
 * settle the next frame without a human — pinned here at the decision the
 * pump itself consults ({@see PolicyGrantDecision::coversAsk()}), on frames
 * stamped by the REAL hook rather than hand-built shapes.
 */
final class PolicyGrantEnginePumpTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/u1bc-pump-' . \bin2hex(\random_bytes(6));
        \mkdir($this->root . '/project/.candy-code/skills', 0700, true);
        \mkdir($this->root . '/project/.candy-code/workflows', 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (['/project/.candy-code/skills', '/project/.candy-code/workflows', '/project/.candy-code', '/project', ''] as $suffix) {
            @\rmdir($this->root . $suffix);
        }
        @\rmdir($this->root);
    }

    public function testTheRelayedFrameCarriesTheSubjectsTheHookStamped(): void
    {
        $result = $this->pumpResultFor('a.md');
        $scope = $result->policyScope;
        $this->assertNotNull($scope, 'the guard stamps its subjects on the question');

        $frame = PendingAsk::describe(
            new WireToolCall('call_pump', 'Edit', ['file_path' => $this->pumpPath('a.md')]),
            $result,
            PermissionMode::Default->value,
            $this->root . '/project',
        );
        $ask = PendingAsk::fromFrame($frame, static function (): void {
        });
        $this->assertNotNull($ask);
        $this->assertTrue($ask->isPolicyAsk(), 'the frame is a policy question for the pump');
        $this->assertStringContainsString('protect-files', $ask->source, 'the frame names its asker');
        $this->assertSame($scope->files(), $ask->policyScope['files'], 'the frame keeps the file subjects');
        $this->assertSame($scope->roots(), $ask->policyScope['dirs'], 'the frame keeps the protected roots');
    }

    public function testADirectoryGrantAnswersTheRelayedFrame(): void
    {
        $ask = $this->pumpFrameFor('a.md');
        $scope = $this->pumpResultFor('a.md')->policyScope;
        $this->assertNotNull($scope);
        $grants = PolicyPathGrants::new()->withDir((string) $scope->roots()[0]);

        $this->assertTrue(
            PolicyGrantDecision::coversAsk($grants, [], $ask, $this->root . '/project'),
            'a recorded directory settles the next frame under it without a human',
        );
        $this->assertFalse(
            PolicyGrantDecision::coversAsk(PolicyPathGrants::new(), [], $ask, $this->root . '/project'),
            'nothing settles when no answer was recorded',
        );

        $sibling = $this->pumpFrameFor('b.md');
        $fileGrants = PolicyPathGrants::new()->withFile($this->pumpPath('a.md'));
        $this->assertFalse(
            PolicyGrantDecision::coversAsk($fileGrants, [], $sibling, $this->root . '/project'),
            'a file answer never settles a different file — that answer was for one path',
        );
        $this->assertTrue(
            PolicyGrantDecision::coversAsk($fileGrants, [], $ask, $this->root . '/project'),
            'the file answer does settle its own path',
        );
    }

    public function testTheTuiPumpNeverAnswersAPolicyQuestionWithAnOrdinaryGrant(): void
    {
        // An ordinary session grant that covers the call — the `a` the user
        // gave an Edit elsewhere — must leave the policy question for a human.
        $ask = $this->pumpFrameFor('a.md');
        $this->assertTrue($ask->offers(\SugarCraft\Code\Permissions\PermissionReply::Always), 'fixture: the policy question offers always');
        $grants = \SugarCraft\Code\Permissions\SessionPermissionMemo::new()
            ->withPattern('Edit(**)', 'Edit', ['file_path' => $this->pumpPath('a.md')], $this->root . '/project')
            ?->grants() ?? [];
        $this->assertNotSame([], $grants, 'fixture: an Edit(**) session grant');

        $inbox = new \ArrayObject();
        $chat = (new \SugarCraft\Code\Chat(
            history: [\SugarCraft\Code\Message::user('go')],
            backend: new \SugarCraft\Code\Backend\EchoBackend(),
            inFlight: true,
            generation: 7,
            liveToolEvents: $inbox,
            projectRoot: $this->root . '/project',
            permissionGrants: $grants,
        ))->withSize(120, 40);
        $inbox[] = [7, new \SugarCraft\Code\Events\PermissionAsked($ask)];

        [$pumped] = $chat->update(new \SugarCraft\Code\App\ToolEventPumpMsg());

        $this->assertFalse($ask->isSettled(), 'no prompt-less answer');
        $this->assertSame($ask, $pumped->pendingPermission()?->pendingAsk, 'the question goes up to the human');
    }

    private function pumpPath(string $name): string
    {
        return $this->root . '/project/.candy-code/skills/' . $name;
    }

    private function pumpResultFor(string $name): \SugarCraft\Code\Hooks\HookResult
    {
        $chain = new \SugarCraft\Code\Hooks\HookManager(new \SugarCraft\Code\Hooks\HookRegistry());
        $chain->register(new ProtectFilesHook());

        return $chain->preToolUse(new HookContext(
            sessionId: 'pump-session',
            toolName: 'Edit',
            toolArgs: ['file_path' => $this->pumpPath($name)],
            toolInput: '',
            toolOutput: '',
            model: 'pump-model',
            provider: 'pump-provider',
            projectRoot: $this->root . '/project',
        ));
    }

    private function pumpFrameFor(string $name): PendingAsk
    {
        $ask = PendingAsk::fromFrame(
            PendingAsk::describe(
                new WireToolCall('call_pump', 'Edit', ['file_path' => $this->pumpPath($name)]),
                $this->pumpResultFor($name),
                PermissionMode::Default->value,
                $this->root . '/project',
            ),
            static function (): void {
            },
        );
        $this->assertNotNull($ask);

        return $ask;
    }
}
