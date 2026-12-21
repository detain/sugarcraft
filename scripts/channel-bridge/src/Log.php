<?php

declare(strict_types=1);

namespace ChannelBridge;

/**
 * Structured file log. One JSON object per line, no transcript text: the
 * serve side already logs conversation content in its own log; the bridge
 * logs only what the bridge knows — session ids, seqs, key handles, byte
 * counts, error names. Message bodies never enter a log line.
 *
 * MUTABLE ON PURPOSE: it is the one open file handle of the process.
 */
final class Log
{
    private const LEVELS = ['debug' => 0, 'info' => 1, 'warn' => 2, 'error' => 3];

    /** @var resource|null */
    private $handle = null;

    /** Per-file ceiling before the in-process rotator rolls (tooling-022). */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** Rotated generations kept beside the live file; 0 disables rotation. */
    public const KEEP = 4;

    public function __construct(
        private readonly string $path,
        private readonly string $level = 'info',
        private readonly int $maxBytes = self::MAX_BYTES,
        private readonly int $keep = self::KEEP,
    ) {
    }

    public function open(): void
    {
        $dir = \dirname($this->path);
        if (!\is_dir($dir) && !@mkdir($dir, 0o700, true) && !\is_dir($dir)) {
            throw new \RuntimeException("log directory not creatable: {$dir}");
        }
        $handle = @fopen($this->path, 'ab');
        if ($handle === false) {
            throw new \RuntimeException("log not writable: {$this->path}");
        }
        @chmod($this->path, 0o600);
        $this->handle = $handle;
    }

    /** @param array<string, scalar|null> $fields */
    public function info(string $event, array $fields = []): void
    {
        $this->write('info', $event, $fields);
    }

    /** @param array<string, scalar|null> $fields */
    public function warn(string $event, array $fields = []): void
    {
        $this->write('warn', $event, $fields);
    }

    /** @param array<string, scalar|null> $fields */
    public function error(string $event, array $fields = []): void
    {
        $this->write('error', $event, $fields);
    }

    /** @param array<string, scalar|null> $fields */
    public function debug(string $event, array $fields = []): void
    {
        $this->write('debug', $event, $fields);
    }

    private function write(string $level, string $event, array $fields): void
    {
        if (self::LEVELS[$level] < (self::LEVELS[$this->level] ?? 1)) {
            return;
        }
        if ($this->handle === null) {
            $this->open();
        }
        $line = \json_encode(
            ['ts' => \date('c'), 'level' => $level, 'event' => $event] + $fields,
            \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE,
        );
        if ($line === false) {
            $line = '{"ts":"' . \date('c') . '","level":"error","event":"log_encode_failed"}';
        }
        \fwrite($this->handle, $line . "\n");
        $this->maybeRotate();
    }

    /**
     * Size-based rotation, in-process: the append-forever JSON line file was
     * one unbounded growth axis of tooling-022. The live file becomes `.1`,
     * the generation chain shifts, the oldest kept generation falls off.
     *
     * WHY @-SUPPRESSED although the doctrine says fail loud: this runs on
     * the write path of a daemon whose log is its only diagnostic — a roll
     * refused by a filesystem hiccup must degrade to "the log keeps
     * growing" (the pre-STEP-21 status quo), not crash the bridge between
     * two channel messages.
     */
    private function maybeRotate(): void
    {
        if ($this->handle === null || $this->keep < 1 || $this->maxBytes < 1) {
            return;
        }
        $stat = \fstat($this->handle);
        if ($stat === false || (int) $stat['size'] < $this->maxBytes) {
            return;
        }
        $this->close();
        @\unlink($this->path . '.' . $this->keep);
        for ($gen = $this->keep - 1; $gen >= 1; $gen--) {
            if (\is_file($this->path . '.' . $gen)) {
                @\rename($this->path . '.' . $gen, $this->path . '.' . ($gen + 1));
            }
        }
        // A failed rename leaves the live file in place, and open() reopens
        // it in append mode: unbounded, but lossless.
        @\rename($this->path, $this->path . '.1');
        $this->open();
    }

    public function close(): void
    {
        if ($this->handle !== null) {
            \fclose($this->handle);
            $this->handle = null;
        }
    }
}
