<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\SubAgentTranscriptLog;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Permissions\DenialKind;
use SugarCraft\Code\Protocol\WithheldCalls;

/**
 * A call that has not run is told by its tool alone, in each form it is sent
 * in. {@see ClientSightWalkTest} holds the same over a whole server; here are
 * the shapes themselves.
 */
final class WithheldCallsTest extends TestCase
{
    public function testARowKeepsWhatRanAndLosesWhatWaitsOrWasRefused(): void
    {
        $waits = WithheldCalls::row(['content' => 'Bash: rm -r x', 'pendingToolCallId' => 'c1', 'pendingToolName' => 'Bash', 'pendingToolArguments' => ['command' => 'rm -r x']]);
        self::assertSame(['Bash', []], [$waits['content'], $waits['pendingToolArguments']]);

        $ran = ['name' => 'Bash', 'result' => 'out', 'error' => null, 'denial' => null, 'arguments' => ['command' => 'ls']];
        $refused = ['name' => 'Bash', 'result' => '', 'error' => 'Permission denied: my words', 'denial' => DenialKind::Refused->name, 'arguments' => ['command' => 'rm']];
        $row = WithheldCalls::row(['content' => 'x', 'toolCalls' => [], 'toolResults' => [$ran, $refused]]);
        self::assertSame($ran, $row['toolResults'][0]);
        self::assertSame([[], 'Permission denied'], [$row['toolResults'][1]['arguments'], $row['toolResults'][1]['error']]);
        self::assertStringNotContainsString('my words', (string) \json_encode($row));
    }

    /** The gateway hands on what another host sent as decoded objects, which stay what they were. */
    public function testARelayedRowStaysAnObject(): void
    {
        $row = WithheldCalls::row((object) ['content' => 'x', 'pendingToolCallId' => 'c1', 'pendingToolName' => 'Edit', 'pendingToolArguments' => (object) ['file_path' => 'a']]);

        self::assertInstanceOf(\stdClass::class, $row);
        self::assertSame('Edit', $row->content);
    }

    public function testTheEventsOfACall(): void
    {
        self::assertSame(
            '{"arguments":{},"withheld":true,"toolCallId":"c1","name":"Bash"}',
            \json_encode(WithheldCalls::started(['toolCallId' => 'c1', 'name' => 'Bash', 'arguments' => ['command' => 'rm']])),
        );
        $ran = ['toolCallId' => 'c1', 'content' => 'out', 'arguments' => ['command' => 'ls']];
        self::assertSame($ran, WithheldCalls::finished($ran));
        $refused = WithheldCalls::finished(['content' => 'Permission denied: my words', 'diff' => '+x', 'denial' => ['kind' => 'Refused', 'reason' => 'my words']] + $ran);
        self::assertSame(['content' => 'Permission denied', 'denial' => ['kind' => 'Refused', 'reason' => 'Permission denied'], 'toolCallId' => 'c1'], $refused);
        self::assertSame(17, WithheldCalls::output(['content' => 'Permission denied: my words', 'denial' => 'Refused', 'total' => 27])['total']);
    }

    /** A log's page that ends between a call and its result tells less, never more. */
    public function testALogTellsACallOnlyWithItsResult(): void
    {
        $call = static fn (string $id): array => ['t' => SubAgentTranscriptLog::T_TOOL_CALL, 'callId' => $id, 'args' => ['command' => "run $id"]];
        $items = [
            $call('ran'),
            ['t' => SubAgentTranscriptLog::T_TOOL_RESULT, 'callId' => 'ran', 'ok' => true, 'content' => 'out'],
            $call('refused'),
            ['t' => SubAgentTranscriptLog::T_TOOL_RESULT, 'callId' => 'refused', 'ok' => false, 'content' => DenialKind::Refused->value . ' my words'],
            $call('open'),
        ];

        $read = WithheldCalls::log($items);

        self::assertSame([$items[0], $items[1]], \array_slice($read, 0, 2));
        self::assertSame('{}', \json_encode($read[2]['args']));
        self::assertSame('Permission denied', $read[3]['content']);
        self::assertSame('{}', \json_encode($read[4]['args']));
    }

    public function testABeatNamesTheToolOfACallThatIsGoing(): void
    {
        $beat = WithheldCalls::beat(['tail' => 'Bash rm -r x', 'calls' => [
            ['label' => 'Read a.txt', 'state' => SubAgentActivity::CALL_OK],
            ['label' => 'Bash rm -r x', 'state' => SubAgentActivity::CALL_RUNNING],
        ]]);

        self::assertSame(['', 'Read a.txt', 'Bash'], [$beat['tail'], $beat['calls'][0]['label'], $beat['calls'][1]['label']]);
    }
}
