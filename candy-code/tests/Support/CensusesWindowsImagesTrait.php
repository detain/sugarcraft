<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

/**
 * The tasklist census the tests\Windows smoke legs share: record the pids of
 * each watched image before a leg, report the ones that appeared during it,
 * and end whatever the leg left running, so a red leg cannot leave its
 * processes to the next leg or to the runner.
 *
 * The census is scoped in time, not to a process tree: a pid counts as the
 * leg's when it was not alive at the baseline. On the windows-smoke runner
 * the suite runs serially on its own VM, so nothing else starts these images
 * during a leg; on a shared host the count would include another owner's.
 */
trait CensusesWindowsImagesTrait
{
    /**
     * How long {@see newImagePidsAfterSettling()} lets a leg's process leave
     * the listing before it counts as left behind. Windows ends a process
     * asynchronously, so one already confirmed gone, or seen to exit, can
     * still be read once more by a census taken at once; a process the leg
     * failed to end (a 40 s sleep, a bash waiting on it) is still counted.
     */
    private const CENSUS_SETTLE_SECONDS = 5.0;

    /**
     * Pids of each watched image alive before the leg ran.
     *
     * @var array<string, list<int>>
     */
    private array $imageBaseline = [];

    /**
     * @param list<string> $images
     */
    private function recordImageBaseline(array $images): void
    {
        $this->imageBaseline = [];
        foreach ($images as $image) {
            $this->imageBaseline[$image] = $this->imagePids($image);
        }
    }

    /**
     * End every pid of a watched image that appeared during the leg and is
     * still alive. Only pids that were not alive at the baseline are named.
     */
    private function endNewImagePids(): void
    {
        foreach (\array_keys($this->imageBaseline) as $image) {
            $left = $this->newImagePids($image);
            if ($left === []) {
                continue;
            }
            $argv = ['taskkill', '/F'];
            foreach ($left as $pid) {
                $argv[] = '/PID';
                $argv[] = (string) $pid;
            }
            $pipes = [];
            $kill = \proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (\is_resource($kill)) {
                \fclose($pipes[0]);
                \stream_get_contents($pipes[1]);
                \stream_get_contents($pipes[2]);
                \fclose($pipes[1]);
                \fclose($pipes[2]);
                \proc_close($kill);
            }
        }
        $this->imageBaseline = [];
    }

    /**
     * The pids of $image that are alive now and were not before the leg.
     *
     * @return list<int>
     */
    private function newImagePids(string $image): array
    {
        return \array_values(\array_diff($this->imagePids($image), $this->imageBaseline[$image] ?? []));
    }

    /**
     * {@see newImagePids()} after giving the leg's processes up to $seconds
     * to leave the listing, for a leg whose child was seen to exit but whose
     * process may still be listed for a moment while Windows tears it down.
     *
     * @return list<int>
     */
    private function newImagePidsAfterSettling(string $image, float $seconds): array
    {
        $deadline = \microtime(true) + $seconds;
        $left = $this->newImagePids($image);
        while ($left !== [] && \microtime(true) < $deadline) {
            \usleep(250000);
            $left = $this->newImagePids($image);
        }

        return $left;
    }

    /**
     * tasklist's pids for $image, read from its CSV rows.
     *
     * @return list<int>
     */
    private function imagePids(string $image): array
    {
        $pids = [];
        foreach (\preg_split('/\R/', $this->census($image)) ?: [] as $row) {
            $fields = \str_getcsv($row, ',', '"', '');
            if (\count($fields) >= 2 && \strcasecmp((string) $fields[0], $image) === 0 && \ctype_digit((string) $fields[1])) {
                $pids[] = (int) $fields[1];
            }
        }

        return $pids;
    }

    /**
     * tasklist's raw CSV census of $image.
     */
    private function census(string $image): string
    {
        $pipes = [];
        $probe = \proc_open(
            ['tasklist', '/FI', 'IMAGENAME eq ' . $image, '/FO', 'CSV', '/NH'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($probe, 'tasklist must start on a Windows runner');
        \fclose($pipes[0]);
        $census = (string) \stream_get_contents($pipes[1]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);
        \proc_close($probe);

        return $census;
    }
}
