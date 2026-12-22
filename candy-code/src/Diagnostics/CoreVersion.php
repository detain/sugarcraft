<?php

declare(strict_types=1);

namespace SugarCraft\Code\Diagnostics;

use Composer\InstalledVersions;
use SugarCraft\Code\Lang;
use SugarCraft\Core\Program;

/**
 * Whether the installed sugar-core has what the slow-UI warning reads.
 *
 * An install whose libraries were not updated together with candy-code still
 * runs, because every reader is looked for before it is called
 * ({@see \SugarCraft\Code\Tui\LoopHealth::probeOf()}). But it then reports
 * every stall as "busy", which reads like a finding. This is where the log
 * and `candy-code doctor` get the real reason, and the command that ends it.
 */
final class CoreVersion
{
    private const PACKAGE = 'sugarcraft/sugar-core';

    /** The Program methods the slow-UI warning reads. */
    private const READERS = ['lastFrameDuration', 'lastLoopLag', 'lastViewDuration', 'renderedFrames', 'lastBlockingWork'];

    private function __construct()
    {
    }

    /**
     * The readers $program does not have.
     *
     * @param object|class-string $program
     *
     * @return list<string>
     */
    public static function missingFrom(object|string $program): array
    {
        return array_values(array_filter(self::READERS, static fn (string $method): bool => !method_exists($program, $method)));
    }

    /** The installed sugar-core, e.g. `dev-master (3ce669b)`. */
    public static function installed(): string
    {
        try {
            $version = InstalledVersions::getPrettyVersion(self::PACKAGE);
            $reference = InstalledVersions::getReference(self::PACKAGE);
        } catch (\Throwable) {
            return 'unknown';
        }

        return ($version ?? 'unknown') . ($reference === null ? '' : ' (' . substr($reference, 0, 7) . ')');
    }

    /** What to run to bring the libraries up to date with candy-code. */
    public static function updateCommand(): string
    {
        try {
            $path = InstalledVersions::getRootPackage()['install_path'];
        } catch (\Throwable) {
            $path = '';
        }
        $root = $path === '' ? false : realpath($path);

        return ($root === false ? '' : 'cd ' . escapeshellarg($root) . ' && ') . "composer update 'sugarcraft/*'";
    }

    /**
     * The `sugar-core` row of `candy-code doctor` and `/doctor`.
     *
     * @param object|class-string $program
     *
     * @return array{status: string, detail: string}
     */
    public static function doctorRow(object|string $program = Program::class): array
    {
        $missing = self::missingFrom($program);
        if ($missing === []) {
            return ['status' => 'OK', 'detail' => self::installed()];
        }

        return ['status' => 'WARN', 'detail' => Lang::t('cli.doctor.core_outdated', [
            'version' => self::installed(),
            'methods' => implode(', ', $missing),
            'command' => self::updateCommand(),
        ])];
    }
}
