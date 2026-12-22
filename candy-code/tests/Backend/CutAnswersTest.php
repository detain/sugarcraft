<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Backend;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\CutAnswers;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Permissions\PermissionReply;

/** What it is used for, a connection cut around an answer, is {@see RemoteBackendReconnectTest}'s. */
final class CutAnswersTest extends TestCase
{
    public function testAnAnswerIsAskedForOnceUnderTheKeyItWasSentWith(): void
    {
        $cut = CutAnswers::new();
        $first = new PermissionResolved('ask-1', PermissionReply::Once);
        $again = new PermissionResolved('ask-1', PermissionReply::Reject);
        $other = new PermissionResolved('ask-2', PermissionReply::Once);
        $cut->owe($first, 'key-1');
        $cut->owe($other, 'key-2');
        $cut->owe($again, 'key-3');

        self::assertSame(['ask-1' => [$again, 'key-3'], 'ask-2' => [$other, 'key-2']], $cut->take());
        self::assertSame([], $cut->take());
    }

    public function testWhatTheServerSaidOfAQuestionIsKeptByQuestion(): void
    {
        $cut = CutAnswers::new();
        $cut->heard('ask-1', ['reply' => 'once']);

        self::assertSame(['reply' => 'once'], $cut->settlementOf('ask-1'));
        self::assertNull($cut->settlementOf('ask-2'));
    }

    public function testTheTurnRunsOnceItWasHeard(): void
    {
        $cut = CutAnswers::new();
        self::assertFalse($cut->isTurnRunning());

        $cut->turnRuns();
        self::assertTrue($cut->isTurnRunning());
    }
}
