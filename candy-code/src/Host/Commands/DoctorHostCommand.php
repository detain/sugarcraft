<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Cli\DoctorChecks;
use SugarCraft\Code\Commands\TranscriptTable;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tui\LoopHealth;

/**
 * `/doctor` — the install checks, read from inside the running session.
 *
 * `candy-code doctor` answers "is this install sound?" before a session
 * exists; this answers the same question once one is running, which is when it
 * starts getting asked: a config edit made mid-session has just changed what
 * the permission policy row reports, a `bashSandbox` spelling has stopped the
 * jail from starting, or the FTS5 probe has begun warning on a box that did not
 * before. Leaving for the shell to find out is the wrong shape of work, and
 * asking the model to run it is a worse one — {@see \SugarCraft\Code\Tools\BuiltIn\Doctor}
 * is the model-facing tool for that, and it reads this same roster through the
 * CLI it shells out to.
 *
 * Every install row comes from {@see DoctorChecks::run()}, so the two surfaces
 * cannot disagree: this method only formats. Three rows follow that only a
 * running session can answer ({@see loopChecks()}): how long the terminal
 * UI's last frame took, how late its loop is running, and when the loop last
 * stalled and on what. Arguments are IGNORED, for the reason
 * `/status` states — the report is already total, and an operand that asked for
 * LESS would read as a different answer from the same command rather than a
 * narrower one. A FAIL changes the verdict line, not the result: a command that
 * diagnosed a broken install has succeeded, and {@see CommandResult::reply()}
 * is the only honest carrier for a diagnosis the model must not be shown as an
 * error it caused.
 */
final class DoctorHostCommand implements HostCommand
{
    /** Row label of the last frame's duration. */
    public const FRAME_CHECK = 'tui frame';

    /** Row label of the loop lag. */
    public const LAG_CHECK = 'tui loop lag';

    /** Row label of the last slow frame and what held the loop. */
    public const STALL_CHECK = 'tui last stall';

    /**
     * Column ids are ENGLISH and never localised — the keys of
     * {@see self::headers()}; widths are the natural budget, overridable by
     * {@see TranscriptTable::fit()}. `Detail` is widest because it is the only
     * column that carries a sentence; `Check` is short because the labels are a
     * fixed roster, and `Status` is `FAIL`-wide by its floor — a clipped
     * `FAI…` is not a verdict.
     */
    private const COLUMNS = [
        'Status' => 8,
        'Check' => 20,
        'Detail' => 56,
    ];

    private const COLUMN_FLOORS = ['Status' => 6, 'Check' => 14];

    public function run(CommandContext $context, string $text): CommandResult
    {
        return CommandResult::reply($text, $this->report($context));
    }

    /**
     * The whole report as one transcript body: heading, one row per check, the
     * verdict line in the SAME words the CLI prints.
     */
    private function report(CommandContext $context): string
    {
        $checks = [...DoctorChecks::run($context->root), ...self::loopChecks()];
        $failed = \array_filter($checks, static fn (array $check): bool => $check['status'] === 'FAIL');

        $labels = self::headers();
        $columns = TranscriptTable::fit(
            TranscriptTable::relabel(self::COLUMNS, $labels),
            TranscriptTable::paneWidth($context),
            TranscriptTable::relabel(self::COLUMN_FLOORS, $labels),
        );
        $table = TranscriptTable::headed($columns);

        foreach ($checks as $check) {
            $table = $table->row(
                TranscriptTable::cell($check['status'], $columns[$labels['Status']]),
                TranscriptTable::cell($check['label'], $columns[$labels['Check']]),
                TranscriptTable::cell($check['detail'], $columns[$labels['Detail']]),
            );
        }

        return "\n  " . Lang::t('host.doctor.heading') . "\n\n"
            . $table->render() . "\n\n"
            . TranscriptTable::indented(match (\count($failed)) {
                0 => Lang::t('cli.doctor.no_problems'),
                1 => Lang::t('cli.doctor.failed.one', ['count' => 1]),
                default => Lang::t('cli.doctor.failed.many', ['count' => \count($failed)]),
            });
    }

    /**
     * The terminal loop's two figures ({@see LoopHealth}), each WARN above
     * {@see LoopHealth::WARN_SECONDS}, and its last stall with what held it,
     * WARN while the status bar still warns. Never FAIL: a slow UI is a diagnosis,
     * not a broken install, so the verdict line stays the install's. A
     * process with no terminal loop (serve, a headless host) says so instead
     * of reporting a zero it never measured.
     *
     * @return list<array{label: string, status: string, detail: string}>
     */
    private static function loopChecks(): array
    {
        $sample = LoopHealth::sample();
        if ($sample === null) {
            $detail = Lang::t('host.doctor.loop_unmeasured');

            return [
                ['label' => self::FRAME_CHECK, 'status' => 'OK', 'detail' => $detail],
                ['label' => self::LAG_CHECK, 'status' => 'OK', 'detail' => $detail],
                ['label' => self::STALL_CHECK, 'status' => 'OK', 'detail' => $detail],
            ];
        }

        $row = static fn (string $label, float $seconds, string $key): array => [
            'label' => $label,
            'status' => $seconds > LoopHealth::WARN_SECONDS ? 'WARN' : 'OK',
            'detail' => Lang::t($key, ['ms' => (int) round($seconds * 1000)]),
        ];

        $stall = LoopHealth::lastSlow();

        return [
            $row(self::FRAME_CHECK, $sample['frame'], 'host.doctor.loop_frame'),
            $row(self::LAG_CHECK, $sample['lag'], 'host.doctor.loop_lag'),
            [
                'label' => self::STALL_CHECK,
                // The last stall is history: it informs, and only a stall the
                // bar is still warning about counts against the loop now.
                'status' => LoopHealth::warning() !== null ? 'WARN' : 'OK',
                'detail' => $stall === null
                    ? Lang::t('host.doctor.loop_no_stall', ['ms' => (int) round(LoopHealth::WARN_SECONDS * 1000)])
                    : Lang::t('host.doctor.loop_stall', [
                        'ms' => (int) round($stall['seconds'] * 1000),
                        'ago' => (int) round($stall['ago']),
                        'cause' => LoopHealth::describe($stall['cause']),
                    ]),
            ],
        ];
    }

    /**
     * Each {@see COLUMNS} id's header in the active locale.
     *
     * @return array<string, string>
     */
    private static function headers(): array
    {
        return [
            'Status' => Lang::t('host.doctor.column_status'),
            'Check' => Lang::t('host.doctor.column_check'),
            'Detail' => Lang::t('host.doctor.column_detail'),
        ];
    }
}
