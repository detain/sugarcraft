<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Commands;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\DoctorChecks;
use SugarCraft\Code\Cli\Subcommands;
use SugarCraft\Code\Commands\TranscriptTable;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\DoctorHostCommand;
use SugarCraft\Code\Host\Commands\HostCommand;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\TurnTicket;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tui\LoopBlame;
use SugarCraft\Code\Tui\LoopHealth;
use SugarCraft\Core\Util\Width;

/**
 * C-TUI-5.a. `/doctor` in a headless host — the shape a web or ACP client
 * drives — answers with the same rows `candy-code doctor` prints, because both
 * read {@see DoctorChecks::run()}. The point of these pins is that the command
 * grew no opinions of its own: not a roster, not a verdict wording, not a
 * second sandbox probe, and not an argument it pretends to honour.
 */
final class DoctorHostCommandTest extends TestCase
{
    private string $scratch;

    private EnhancedSessionStore $store;

    protected function setUp(): void
    {
        $this->scratch = sys_get_temp_dir() . '/c-tui-5a-doctor-' . bin2hex(random_bytes(6));
        mkdir($this->scratch, 0700, true);
        $this->store = new EnhancedSessionStore($this->scratch . '/session.db');
        $this->store->createSession('doc', 'project', 'echo');
    }

    protected function tearDown(): void
    {
        LoopHealth::attach(null);
        LoopHealth::useClockForTesting(null);
        foreach (glob($this->scratch . '/*') ?: [] as $leftover) {
            @unlink((string) $leftover);
        }
        @rmdir($this->scratch);
    }

    public function testDoctorIsAHostCommandBody(): void
    {
        self::assertTrue((new ReflectionClass(DoctorHostCommand::class))->isFinal());
        self::assertInstanceOf(HostCommand::class, new DoctorHostCommand());
        // Built with nothing: a client must not be able to hand it a narrower
        // question than the install can answer, so there is no seam to fill.
        self::assertNull(
            (new ReflectionClass(DoctorHostCommand::class))->getConstructor(),
            'DoctorHostCommand grew a constructor argument — a host builds these with no arguments',
        );
    }

    public function testTheHeadlessHostAnswersWithOneLocalReport(): void
    {
        $host = $this->doctorHost();
        $ticket = $host->submit('/doctor');

        self::assertSame(TurnTicket::HANDLED, $ticket->admitted);
        self::assertFalse($host->isBusy(), 'a report holds no turn — nothing reaches a provider');

        $rows = $host->history();
        self::assertCount(2, $rows, '/doctor is an echo and its answer');
        self::assertSame('/doctor', $rows[0]->content);
        self::assertTrue($rows[0]->uiOnly && $rows[1]->uiOnly, 'an install report is never sent to the model as a prompt');

        $report = $rows[1]->content;
        self::assertStringContainsString(Lang::t('host.doctor.heading'), $report);
        foreach (array_column(DoctorChecks::run(null), 'label') as $label) {
            self::assertStringContainsString($label, $report, "`/doctor` stopped printing the {$label} row the CLI prints");
        }
        self::assertStringContainsString(
            self::expectedVerdict(),
            $report,
            'the command contradicts the roster it just read — the verdict is DoctorChecks\' count, not its own',
        );
        $host->release();
    }

    public function testAnOperandIsIgnoredRatherThanNarrowingTheReport(): void
    {
        $plain = $this->doctorHost();
        $plain->submit('/doctor');
        $argued = $this->doctorHost();
        $argued->submit('/doctor --json --all sessions');

        self::assertSame(
            '/doctor --json --all sessions',
            $argued->history()[0]->content,
            'what the operator typed is echoed as typed',
        );
        self::assertSame(
            $plain->history()[1]->content,
            $argued->history()[1]->content,
            'the report is already total — an argument that silently narrowed it would read as a different answer from the same command',
        );
        $plain->release();
        $argued->release();
    }

    public function testTheTableIsPlainTextAndFitsThePane(): void
    {
        $host = $this->doctorHost();
        $host->submit('/doctor');
        $report = (string) $host->history()[1]->content;
        $host->release();

        // A transcript body is markdown-ish and the renderer styles it; the
        // cells themselves must carry no SGR bytes and no emphasis of their own,
        // or a detail like `bwrap` would come out as a style change.
        self::assertStringNotContainsString("\x1b[", $report, 'raw ANSI reached a transcript row');
        $pane = CommandContext::HEADLESS_COLS - TranscriptTable::CHROME_COLS;
        foreach (explode("\n", $report) as $line) {
            self::assertLessThanOrEqual(
                $pane,
                Width::string($line),
                'a /doctor line ran past the pane the headless host builds',
            );
        }
    }

    public function testDoctorAnswersInAReadOnlyWindow(): void
    {
        $allowlist = (new ReflectionClass(Chat::class))
            ->getReflectionConstant('READ_ONLY_COMMANDS')
            ->getValue();

        self::assertContains('doctor', $allowlist, 'the diagnosis an operator wants most in a read-only window must run there');
    }

    public function testTheVerdictWordingIsTheSubcommandsWordForWord(): void
    {
        // Two readers, one catalogue: the CLI and the command must not grow
        // separate sentences for the same count, which is how a doc page ends up
        // quoting a verdict nobody prints.
        $command = (string) file_get_contents((new ReflectionClass(DoctorHostCommand::class))->getFileName());
        $cli = (string) file_get_contents((new ReflectionClass(Subcommands::class))->getFileName());
        foreach (['cli.doctor.no_problems', 'cli.doctor.failed.one', 'cli.doctor.failed.many'] as $key) {
            self::assertSame(
                1,
                substr_count($command, "'" . $key . "'"),
                "`/doctor` no longer words its {$key} verdict like `candy-code doctor` does",
            );
            self::assertStringContainsString("Lang::t('" . $key . "'", $cli, "the CLI stopped using the shared {$key} sentence");
        }

        self::assertStringContainsString('DoctorChecks::run(', $command, 'the command must read the shared roster, not name probes itself');
        foreach (['sandboxProbe(', 'bwrap', 'sessionStore('] as $ownOpinion) {
            self::assertSame(0, substr_count($command, $ownOpinion), "`/doctor` grew its own {$ownOpinion} — that is a second answer to one question");
        }
    }

    // ---- fixtures -------------------------------------------------------------

    /**
     * The two rows only a running session has: the terminal loop's last frame
     * and its lag, each WARN above the slow line, and neither able to change
     * the install verdict.
     */
    public function testTheLoopRowsReportBothFiguresAndWarnAboveTheSlowLine(): void
    {
        LoopHealth::attach(static fn (): array => ['frame' => 0.012, 'lag' => 0.3]);
        $host = $this->doctorHost();
        $host->submit('/doctor');
        $report = (string) $host->history()[1]->content;
        $host->release();

        $frameRow = self::rowOf($report, DoctorHostCommand::FRAME_CHECK);
        $lagRow = self::rowOf($report, DoctorHostCommand::LAG_CHECK);
        self::assertStringContainsString('OK', $frameRow);
        self::assertStringContainsString(Lang::t('host.doctor.loop_frame', ['ms' => 12]), $frameRow);
        self::assertStringContainsString('WARN', $lagRow);
        self::assertStringContainsString(Lang::t('host.doctor.loop_lag', ['ms' => 300]), $lagRow);
        self::assertStringContainsString(self::expectedVerdict(), $report, 'a slow UI is a WARN, never a failed install');
    }

    public function testWithoutATerminalLoopTheRowsSayNotMeasured(): void
    {
        LoopHealth::attach(null);
        $host = $this->doctorHost();
        $host->submit('/doctor');
        $report = (string) $host->history()[1]->content;
        $host->release();

        self::assertStringContainsString(DoctorHostCommand::FRAME_CHECK, $report);
        self::assertStringContainsString(DoctorHostCommand::LAG_CHECK, $report);
        self::assertStringContainsString(DoctorHostCommand::STALL_CHECK, $report);
        self::assertSame(3, substr_count(self::unwrapped($report), Lang::t('host.doctor.loop_unmeasured')));
    }

    /**
     * The stall row names the last frame over the line and what held the
     * loop, and says so plainly when there has been none.
     */
    public function testTheStallRowNamesTheLastSlowFrameAndItsCause(): void
    {
        $now = 50.0;
        LoopHealth::useClockForTesting(static function () use (&$now): float {
            return $now;
        });
        LoopBlame::useClockForTesting(static function () use (&$now): float {
            return $now;
        });
        $reading = ['frame' => 0.01, 'lag' => 0.0, 'frames' => 1];
        LoopHealth::attach(static function () use (&$reading): array {
            return $reading;
        });
        LoopHealth::observe();
        $quiet = $this->doctorReport();
        self::assertStringContainsString(Lang::t('host.doctor.loop_no_stall', ['ms' => 250]), self::unwrapped($quiet));

        LoopBlame::during(LoopBlame::TRANSCRIPT_SAVE, static function () use (&$now): void {
            $now += 0.6;
        });
        $reading = ['frame' => 0.01, 'lag' => 0.6, 'frames' => 2];
        LoopHealth::observe();
        $now += 12.0;
        $report = $this->doctorReport();
        LoopBlame::useClockForTesting(null);

        self::assertStringContainsString(
            Lang::t('host.doctor.loop_stall', ['ms' => 600, 'ago' => 12, 'cause' => LoopHealth::describe(LoopBlame::TRANSCRIPT_SAVE)]),
            self::unwrapped($report),
        );
        self::assertStringContainsString('OK', self::rowOf($report, DoctorHostCommand::STALL_CHECK), 'a stall the bar no longer warns about is history');
    }

    private function doctorReport(): string
    {
        $host = $this->doctorHost();
        $host->submit('/doctor');
        $report = (string) $host->history()[1]->content;
        $host->release();

        return $report;
    }

    private static function rowOf(string $report, string $label): string
    {
        foreach (explode("\n", $report) as $line) {
            if (str_contains($line, $label)) {
                return $line;
            }
        }
        self::fail("no {$label} row in the report");
    }

    /** The report with the table's wrapped cells joined back up, for whole-sentence checks. */
    private static function unwrapped(string $report): string
    {
        return (string) preg_replace('/\s+/u', ' ', $report);
    }

    private function doctorHost(): SessionHost
    {
        return SessionHost::new(
            'doc',
            WorkspaceContext::new(root: $this->scratch, sessionStore: $this->store),
        );
    }

    /** The verdict the shipped roster earns right now, spelled the shared way. */
    private static function expectedVerdict(): string
    {
        $failed = array_values(array_filter(
            DoctorChecks::run(null),
            static fn (array $row): bool => ($row['status'] ?? '') === 'FAIL',
        ));

        return match (true) {
            $failed === [] => Lang::t('cli.doctor.no_problems'),
            \count($failed) === 1 => Lang::t('cli.doctor.failed.one', ['count' => 1]),
            default => Lang::t('cli.doctor.failed.many', ['count' => \count($failed)]),
        };
    }
}
