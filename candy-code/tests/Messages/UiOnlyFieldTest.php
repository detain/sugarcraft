<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Messages;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\ProviderFailureKind;
use SugarCraft\Code\Role;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Usage;

/**
 * Audit 15b-03: {@see Message::$uiOnly} marks a row the model must never see.
 * The flag is only as good as its survival - a wither that rebuilds the
 * message without it, or a resume that reads it back as false, puts the row
 * straight back on the wire - so every rebuild route is pinned here.
 */
final class UiOnlyFieldTest extends TestCase
{
    public function testTheFactoriesDefaultToAgentVisibleAndNoticeIsUiOnly(): void
    {
        $this->assertFalse(Message::user('u')->uiOnly);
        $this->assertFalse(Message::assistant('a')->uiOnly);
        $this->assertFalse(Message::system('s')->uiOnly);

        $notice = Message::notice('Queued (1 waiting)', 1_700_000_000);
        $this->assertTrue($notice->uiOnly);
        $this->assertSame(Role::System, $notice->role);
        $this->assertSame(1_700_000_000, $notice->createdAt);
    }

    public function testWithUiOnlySetsAndClearsTheFlagAndKeepsEverythingElse(): void
    {
        $message = Message::assistant('a', 5, 'thought');
        $flagged = $message->withUiOnly();

        $this->assertTrue($flagged->uiOnly);
        $this->assertFalse($message->uiOnly, 'immutable: the original is untouched');
        $this->assertSame([Role::Assistant, 'a', 5, 'thought'], [$flagged->role, $flagged->content, $flagged->createdAt, $flagged->reasoning]);
        $this->assertFalse($flagged->withUiOnly(false)->uiOnly);
    }

    public function testEveryWitherPreservesTheFlag(): void
    {
        $flagged = Message::assistant('a')->withUiOnly();

        $rebuilt = [
            'attachFile' => $flagged->attachFile('/tmp/x'),
            'attachImage' => $flagged->attachImage('/tmp/x.png'),
            'withToolCalls' => $flagged->withToolCalls([new ToolCall('bash', [], 'c1')]),
            'withToolResults' => $flagged->withToolResults([ToolResult::ok('bash', 'ok', 'c1')]),
            'withReasoning' => $flagged->withReasoning('r'),
            'withImage' => $flagged->withImage('bytes', 'kitty'),
            'withUsage' => $flagged->withUsage(Usage::reported(1, 0.0, 1, 0)),
            'withLengthStopped' => $flagged->withLengthStopped(true),
            'withStepsTruncated' => $flagged->withStepsTruncated(true),
        ];

        foreach ($rebuilt as $wither => $message) {
            $this->assertTrue($message->uiOnly, "{$wither}() dropped the flag");
        }
    }

    public function testTheFlagRoundTripsThroughThePersistedShape(): void
    {
        $row = Message::user('/help', 7)->withUiOnly()->jsonSerialize();

        $this->assertTrue($row['uiOnly']);
        $back = Message::fromArray(json_decode((string) json_encode($row), true));
        $this->assertTrue($back->uiOnly);
        $this->assertSame([Role::User, '/help', 7], [$back->role, $back->content, $back->createdAt]);
    }

    public function testAnAgentVisibleRowSerialisesExactlyAsBeforeTheFlag(): void
    {
        $row = Message::assistant('legacy')->jsonSerialize();

        $this->assertArrayNotHasKey('uiOnly', $row, 'pre-flag transcripts and new visible rows stay byte-identical');
        $this->assertFalse(Message::fromArray($row)->uiOnly, 'a row with no key is visible');
        $this->assertFalse(Message::fromArray(['role' => 'user', 'content' => 'x', 'uiOnly' => 'yes'])->uiOnly, 'only a real true counts');
    }

    public function testTheFlagNeverReachesTheWireShape(): void
    {
        $this->assertSame(['role' => 'system', 'content' => 'n'], Message::notice('n')->toWire());
    }

    public function testAgentVisibleDropsUiOnlyRowsAndReindexes(): void
    {
        $history = [
            3 => Message::notice('launch warning'),
            7 => Message::user('/help')->withUiOnly(),
            9 => Message::user('real'),
            11 => Message::assistant('answer'),
        ];

        $visible = Message::agentVisible($history);

        $this->assertSame([0, 1], array_keys($visible));
        $this->assertSame(['real', 'answer'], array_map(static fn(Message $m): string => $m->content, $visible));
        $this->assertSame([], Message::agentVisible([]));
    }

    /**
     * ISS-097 sibling pin: {@see Message::$error} marks the row the renderer
     * must paint as a failure. Like $uiOnly its value is its survival - a
     * dropped flag puts a provider error back under the `assistant` label.
     */
    public function testWithErrorSetsAndClearsTheFlagAndKeepsEverythingElse(): void
    {
        $message = Message::assistant('a', 5, 'thought');
        $flagged = $message->withUiOnly()->withError();

        $this->assertTrue($flagged->error);
        $this->assertFalse($message->error, 'immutable: the original is untouched');
        $this->assertSame([Role::Assistant, 'a', 5, 'thought'], [$flagged->role, $flagged->content, $flagged->createdAt, $flagged->reasoning]);
        $this->assertTrue($flagged->uiOnly, 'the two axes are independent: flagging error does not clear uiOnly');
        $this->assertFalse($flagged->withError(false)->error);
    }

    public function testEveryWitherPreservesTheErrorFlag(): void
    {
        $flagged = Message::assistant('a')->withError();

        $rebuilt = [
            'attachFile' => $flagged->attachFile('/tmp/x'),
            'attachImage' => $flagged->attachImage('/tmp/x.png'),
            'withToolCalls' => $flagged->withToolCalls([new ToolCall('bash', [], 'c1')]),
            'withToolResults' => $flagged->withToolResults([ToolResult::ok('bash', 'ok', 'c1')]),
            'withReasoning' => $flagged->withReasoning('r'),
            'withImage' => $flagged->withImage('bytes', 'kitty'),
            'withUsage' => $flagged->withUsage(Usage::reported(1, 0.0, 1, 0)),
            'withLengthStopped' => $flagged->withLengthStopped(true),
            'withStepsTruncated' => $flagged->withStepsTruncated(true),
            'withUiOnly' => $flagged->withUiOnly(true),
        ];

        foreach ($rebuilt as $wither => $message) {
            $this->assertTrue($message->error, "{$wither}() dropped the flag");
        }
    }

    public function testTheErrorFlagRoundTripsThroughThePersistedShape(): void
    {
        $row = Message::assistant('_[error: boom]_')->withUiOnly()->withError()->jsonSerialize();

        $this->assertTrue($row['error']);
        $back = Message::fromArray(json_decode((string) json_encode($row), true));
        $this->assertTrue($back->error);
        $this->assertTrue($back->uiOnly);
    }

    public function testTheFailureKindLivesAndRoundTripsWithTheErrorFlag(): void
    {
        $failed = Message::assistant('_[error: HTTP 401: no]_')->withError(kind: ProviderFailureKind::Access);

        $this->assertSame(ProviderFailureKind::Access, $failed->withUiOnly()->errorKind);
        $this->assertNull($failed->withError(false)->errorKind, 'a row that is no error has no kind');
        $this->assertSame(ProviderFailureKind::Access, Message::fromArray(json_decode((string) json_encode($failed), true))->errorKind);
        $this->assertArrayNotHasKey('errorKind', Message::assistant('x')->withError()->jsonSerialize());
        $this->assertNull(Message::fromArray(['role' => 'assistant', 'content' => 'x', 'errorKind' => 'nonsense'])->errorKind);
    }

    public function testAnUnflaggedRowSerialisesWithoutTheErrorKey(): void
    {
        $this->assertArrayNotHasKey('error', Message::assistant('fine')->jsonSerialize(), 'a clean row - and every pre-ISS-097 transcript - encodes exactly as before');
        $this->assertFalse(Message::fromArray(['role' => 'assistant', 'content' => 'x', 'error' => 'yes'])->error, 'only a real true counts');
    }

    public function testTheErrorFlagNeverReachesTheWireShape(): void
    {
        $this->assertSame(['role' => 'assistant', 'content' => 'x'], Message::assistant('x')->withError()->toWire());
    }
}
