<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host\Commands;

use SugarCraft\Code\Background\Schedule;
use SugarCraft\Code\Background\ScheduleFactory;
use SugarCraft\Code\Background\ScheduleRegistry;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Permissions\PermissionMode;

/**
 * One change to the schedule roster and what to tell whoever asked for it.
 *
 * `/schedules` and the protocol's `schedules.set` both change rows, and both
 * must create them through {@see ScheduleFactory}, write a file row back before
 * they answer, and leave a `/loop` row in memory. So the change is made here
 * and each surface only shows the sentence.
 */
final class ScheduleEdit
{
    /** No row of that name. */
    public const UNKNOWN = 'unknown';

    /** What was asked for is not allowed or not well formed. */
    public const REFUSED = 'refused';

    /** The change stands in this process but did not reach schedules.json. */
    public const UNWRITTEN = 'unwritten';

    /** @param self::UNKNOWN|self::REFUSED|self::UNWRITTEN|null $failure null when the change was made */
    private function __construct(
        public readonly string $message,
        public readonly ?string $failure = null,
    ) {
    }

    public static function setEnabled(ScheduleRegistry $registry, string $name, bool $enable): self
    {
        $row = $registry->setEnabled($name, $enable);
        if ($row === null) {
            return self::unknown($name);
        }
        if (!$row->persisted) {
            return new self(Lang::t($enable ? 'host.schedules.enabled_loop' : 'host.schedules.disabled_loop', ['name' => $name]));
        }

        return self::persist($registry, $name)
            ?? new self(Lang::t($enable ? 'host.schedules.enabled' : 'host.schedules.disabled', ['name' => $name]));
    }

    public static function delete(ScheduleRegistry $registry, string $name): self
    {
        $row = $registry->get($name);
        if ($row === null) {
            return self::unknown($name);
        }
        $registry->remove($name);
        if (!$row->persisted) {
            // Only in-process: the row never touched disk, and this host's
            // clock is where it lived.
            return new self(Lang::t('host.schedules.deleted_loop', ['name' => $name]));
        }

        return self::persist($registry, $name) ?? new self(Lang::t('host.schedules.deleted', ['name' => $name]));
    }

    /**
     * Create a row of the project $root. Everything the factory refuses (shape,
     * mode ceiling, cap, missing root) reaches the caller in the factory's own
     * words.
     *
     * @param string $interval `/loop`'s grammar: seconds, or `90s`, `15m`, `2h`, `1d`
     * @param PermissionMode $ceiling the mode the row may not be looser than
     */
    public static function add(
        ScheduleRegistry $registry,
        ?string $root,
        PermissionMode $ceiling,
        string $name,
        string $interval,
        string $prompt,
        bool $heartbeat = false,
        ?string $mode = null,
        ?string $provider = null,
    ): self {
        $seconds = LoopCommand::intervalSeconds($interval);
        if ($seconds === null) {
            return new self(Lang::t('host.schedules.add_bad_interval', ['interval' => $interval]), self::REFUSED);
        }
        try {
            $schedule = ScheduleFactory::new(
                [
                    'name' => $name,
                    'every' => $seconds,
                    'prompt' => $prompt,
                    'provider' => $provider,
                    'permission_mode' => $mode,
                    'kind' => $heartbeat ? Schedule::KIND_HEARTBEAT : Schedule::KIND_TASK,
                ],
                $root,
                $ceiling,
                $registry,
                time(),
            );
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            return new self($e->getMessage(), self::REFUSED);
        }

        return new self(Lang::t('host.schedules.added', [
            'name' => $schedule->name,
            'every' => LoopCommand::everyLabel($schedule->everySeconds),
            'prompt' => $schedule->prompt,
            'next' => date('Y-m-d H:i:s', $schedule->nextDue),
        ]));
    }

    /** The answer for a row there is none of. */
    public static function unknown(string $name): self
    {
        return new self(Lang::t('host.schedules.unknown', ['name' => $name]), self::UNKNOWN);
    }

    /** Write the file rows back; the failure to report, or null when they are on disk. */
    private static function persist(ScheduleRegistry $registry, string $name): ?self
    {
        try {
            $registry->persist();
        } catch (\Throwable $e) {
            return new self(Lang::t('host.schedules.persist_failed', ['name' => $name, 'error' => $e->getMessage()]), self::UNWRITTEN);
        }

        return null;
    }
}
