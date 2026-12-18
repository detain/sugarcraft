<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Sessions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Background\BackgroundShellRegistry;
use SugarCraft\Code\Background\ShellEndAnnouncement;
use SugarCraft\Code\Chat\ShellEndNotice;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tools\BuiltIn\Bash;

/**
 * A background shell's end is handed to the session that started it once,
 * and never for a shell its caller stopped, another session's or an untagged
 * one, or one an earlier launch spawned ({@see BackgroundShellRegistry::takeEnded()}), and
 * {@see ShellEndAnnouncement} says it to the model and {@see ShellEndNotice}
 * to the human.
 */
final class BackgroundShellEndTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = (string) sys_get_temp_dir() . '/shell-end-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $dir = $this->root . '/' . $entry;
            foreach (scandir($dir) ?: [] as $file) {
                @unlink($dir . '/' . $file);
            }
            @rmdir($dir);
        }
        @rmdir($this->root);
    }

    public function testAnEndedShellIsHandedOverOnce(): void
    {
        $registry = $this->table();
        $id = $this->start($registry, 'echo out-line; echo err-line >&2; exit 3', 'Run the failing step', 'mine');
        $this->awaitEnd($registry, $id);
        self::assertTrue($registry->hasUnannouncedFor('mine'), 'ended but not yet handed over');

        $ended = $registry->takeEnded('mine');
        self::assertCount(1, $ended);
        self::assertSame($id, $ended[0]['id']);
        self::assertSame(3, $ended[0]['exitCode']);
        self::assertSame('Run the failing step', $ended[0]['label']);
        self::assertSame("out-line\n", $ended[0]['stdoutTail']);
        self::assertSame("err-line\n", $ended[0]['stderrTail']);
        self::assertSame(9, $ended[0]['stdoutBytes']);

        self::assertSame([], $registry->takeEnded('mine'), 'handed over exactly once');
        self::assertFalse($registry->hasUnannouncedFor('mine'));
    }

    public function testARunningShellIsPendingButNotHandedOver(): void
    {
        $registry = $this->table();
        $id = $this->start($registry, 'sleep 120', 'Wait a long time', 'mine');
        try {
            self::assertTrue($registry->hasUnannouncedFor('mine'));
            self::assertSame([], $registry->takeEnded('mine'));
        } finally {
            $registry->stop($id, 'mine');
        }
    }

    public function testAShellItsCallerStoppedIsNeverHandedOver(): void
    {
        $registry = $this->table();
        $id = $this->start($registry, 'sleep 120', 'Wait a long time', 'mine');
        $registry->stop($id, 'mine');

        self::assertFalse($registry->hasUnannouncedFor('mine'));
        self::assertSame([], $registry->takeEnded('mine'));
    }

    /**
     * A forked turn brings its copy of the table home when it settles: the
     * `stopped` mark it made survives the merge whichever copy wins, and a
     * less-informed copy merged later cannot undo it.
     */
    public function testAStopMadeInAnotherCopySurvivesEveryMerge(): void
    {
        $registry = $this->table();
        $id = $this->start($registry, 'exit 0', 'Quick', 'mine');
        $this->awaitEnd($registry, $id);
        $stale = $registry->toArray();
        $stale[$id]['exitCode'] = null; // a copy that never saw the end

        $stoppedCopy = $stale;
        $stoppedCopy[$id]['stopped'] = true;
        $registry->merge($stoppedCopy);
        $registry->merge($stale);

        self::assertFalse($registry->hasUnannouncedFor('mine'));
        self::assertSame([], $registry->takeEnded('mine'));
        self::assertTrue($registry->toArray()[$id]['stopped']);
    }

    /**
     * A turn child that stops a shell and dies before its result frame is
     * written (Esc Esc, a crash) never brings the `stopped` mark home; the
     * marker file it left beside the shell's other files still keeps the
     * parent quiet.
     */
    public function testAStopWhoseMarkNeverCameHomeIsStillNotAnnounced(): void
    {
        $parent = $this->table();
        $id = $this->start($parent, 'sleep 30', 'Long', 'mine');
        $child = $this->table();
        $child->merge($parent->toArray());

        self::assertTrue($child->stop($id, 'mine')['found']);
        $this->awaitEnd($parent, $id);

        self::assertSame([], $parent->takeEnded('mine'));
        self::assertTrue($parent->toArray()[$id]['stopped'], 'the marker is folded into the row');
        self::assertFalse($parent->hasUnannouncedFor('mine'));
    }

    public function testAMergedCopyDoesNotRollBackHumanInput(): void
    {
        $registry = $this->table();
        $id = $this->start($registry, 'sleep 30', 'Long', 'mine');
        try {
            $before = $registry->toArray();
            $before[$id]['humanInputs'] = 0;
            $before[$id]['lastInputAt'] = null;
            $now = $registry->toArray();
            $now[$id]['humanInputs'] = 2;
            $now[$id]['lastInputAt'] = 1234.5;
            $registry->merge($now);

            $registry->merge($before);

            self::assertSame(2, $registry->toArray()[$id]['humanInputs']);
            self::assertSame(1234.5, $registry->toArray()[$id]['lastInputAt']);
        } finally {
            $registry->teardown();
        }
    }

    public function testOnlyTheOwningSessionsShellIsHandedOver(): void
    {
        $registry = $this->table();
        $theirs = $this->start($registry, 'exit 0', 'Theirs', 'theirs');
        $untagged = $this->start($registry, 'exit 0', 'Nobody\'s', null);
        $this->awaitEnd($registry, $theirs);
        $this->awaitEnd($registry, $untagged);

        self::assertFalse($registry->hasUnannouncedFor('mine'));
        self::assertSame([], $registry->takeEnded('mine'), 'neither another session\'s nor an untagged shell');
        self::assertSame([$theirs], array_column($registry->takeEnded('theirs'), 'id'));
    }

    public function testARowFromAnEarlierTableIsNotNews(): void
    {
        $earlier = $this->table();
        $id = $this->start($earlier, 'exit 0', 'Before the restore', 'mine');
        $this->awaitEnd($earlier, $id);

        $later = $this->table();
        $later->merge($earlier->toArray());

        self::assertSame([$id], $later->ownedBy('mine'), 'precondition: the row was restored');
        self::assertFalse($later->hasUnannouncedFor('mine'));
        self::assertSame([], $later->takeEnded('mine'));
    }

    public function testEndsAreAnnouncedOnlyToAnOwnerSomethingListensFor(): void
    {
        $registry = $this->table();
        self::assertFalse($registry->endsAreAnnouncedFor('mine'), 'a launch with no poll makes no promise');

        $registry->hasUnannouncedFor('mine');
        self::assertTrue($registry->endsAreAnnouncedFor('mine'));
        self::assertFalse($registry->endsAreAnnouncedFor('sub-agent'), 'a session the poll does not read is promised nothing');
        self::assertFalse($registry->endsAreAnnouncedFor(null));

        $other = $this->table();
        $other->takeEnded('mine');
        self::assertTrue($other->endsAreAnnouncedFor('mine'), 'the poll itself listens too');
    }

    /**
     * Bash promises the model a message when a shell ends only where a poll
     * keeps that promise; the sentence rides the tool text and every
     * roster's `run_in_background` description.
     */
    public function testBashPromisesTheEndOnlyWhereItIsAnnounced(): void
    {
        $promise = 'When the shell ends you are told';
        $registry = $this->table();
        $full = (new Bash(registry: $registry))->withShellOwner('mine');
        $noSend = $full->withShellCompanions(['Bash', 'ShellOutput', 'ShellStop']);

        self::assertStringNotContainsString($promise, $full->description());
        self::assertStringNotContainsString($promise, (string) $full->inputSchema()['properties']['run_in_background']['description']);
        self::assertStringNotContainsString($promise, (string) $noSend->inputSchema()['properties']['run_in_background']['description']);

        $registry->hasUnannouncedFor('sub-agent');
        self::assertStringNotContainsString($promise, $full->description(), 'another session listened for, not this one');

        $registry->hasUnannouncedFor('mine');

        self::assertStringContainsString($promise, $full->description());
        self::assertStringContainsString($promise, (string) $full->inputSchema()['properties']['run_in_background']['description']);
        self::assertStringContainsString($promise, (string) $noSend->inputSchema()['properties']['run_in_background']['description']);
    }

    public function testTheTailCarriesOnlyTheLastBytes(): void
    {
        $registry = $this->table();
        $id = $this->start($registry, 'head -c 4000 /dev/zero | tr "\\0" a; printf END', 'Spew', 'mine');
        $this->awaitEnd($registry, $id);

        $ended = $registry->takeEnded('mine');
        self::assertCount(1, $ended);
        self::assertSame(4003, $ended[0]['stdoutBytes']);
        self::assertSame(BackgroundShellRegistry::END_TAIL_BYTES, \strlen($ended[0]['stdoutTail']));
        self::assertStringEndsWith('aaaEND', $ended[0]['stdoutTail']);
        self::assertSame('', $ended[0]['stderrTail']);
    }

    public function testTheAnnouncementNamesTheOutcomeTheTailsAndTheRead(): void
    {
        $text = ShellEndAnnouncement::text([
            'id' => 'sh-0123abcd',
            'label' => 'Launch fix-round f1218b',
            'exitCode' => 0,
            'expired' => false,
            'ageSeconds' => 454.2,
            'stdoutTail' => "booked 2\n",
            'stdoutBytes' => 72766,
            'stderrTail' => '',
            'stderrBytes' => 0,
        ]);

        self::assertSame(
            "[Background shell sh-0123abcd ('Launch fix-round f1218b') exited with code 0 (started 7m 34s ago)]\n"
            . "stdout (72766 bytes, last 9 shown):\nbooked 2\n"
            . "stderr: (empty)\n"
            . 'Read its whole output with ShellOutput {shell_id: "sh-0123abcd", cursor: "0.0"}.',
            $text,
        );
    }

    public function testTheAnnouncementSaysAnExpiryAnUnknownCodeAndTheOutputCap(): void
    {
        $expired = ShellEndAnnouncement::text([
            'id' => 'sh-0123abcd', 'label' => '', 'exitCode' => 137, 'expired' => true,
            'lifetimeSeconds' => 1800, 'ageSeconds' => 3605.0,
            'stdoutTail' => 'x', 'stdoutBytes' => 1, 'stderrTail' => '', 'stderrBytes' => 0,
        ]);
        self::assertStringStartsWith('[Background shell sh-0123abcd was killed at its 1800 s lifetime wall (exit code 137) (started 1h 00m ago)]', $expired);
        self::assertStringContainsString("stdout (1 bytes):\nx", $expired);

        $unknown = ShellEndAnnouncement::text([
            'id' => 'sh-0123abcd', 'label' => 'Gone', 'exitCode' => null, 'expired' => false, 'ageSeconds' => 3.0,
            'exitNote' => 'the output reached its cap',
        ]);
        self::assertStringStartsWith("[Background shell sh-0123abcd ('Gone') ended (exit code unknown) (started 3s ago)]\nNote: the output reached its cap", $unknown);
    }

    public function testTheNoticeIsTheUsersLanguage(): void
    {
        $row = ['id' => 'sh-0123abcd', 'label' => 'Build', 'exitCode' => 2, 'expired' => false];

        self::assertSame(Lang::t('chat.background.shell.exited', ['shell' => "sh-0123abcd ('Build')", 'code' => '2']), ShellEndNotice::line($row));
        self::assertSame("Background shell sh-0123abcd ('Build') exited with code 2.", ShellEndNotice::line($row));
        self::assertSame('Background shell sh-0123abcd was killed at its lifetime limit.', ShellEndNotice::line(['id' => 'sh-0123abcd', 'expired' => true, 'exitCode' => 137]));
        self::assertSame('Background shell sh-0123abcd ended; its exit code is unknown.', ShellEndNotice::line(['id' => 'sh-0123abcd', 'exitCode' => null]));
    }

    private function table(): BackgroundShellRegistry
    {
        return BackgroundShellRegistry::forSession('shell-end-test', $this->root);
    }

    private function start(BackgroundShellRegistry $registry, string $command, string $label, ?string $owner): string
    {
        $started = $registry->start($command, $label, [], $owner);
        self::assertTrue($started['ok'], (string) ($started['error'] ?? ''));

        return (string) $started['shell']['id'];
    }

    private function awaitEnd(BackgroundShellRegistry $registry, string $id): void
    {
        $deadline = microtime(true) + 8.0;
        while (($registry->status($id)['state'] ?? null) === 'running') {
            if (microtime(true) >= $deadline) {
                self::fail('the shell did not end within 8 s');
            }
            usleep(20_000);
        }
    }
}
