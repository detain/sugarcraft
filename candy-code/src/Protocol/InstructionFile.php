<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Context\InstructionFileLoader;
use SugarCraft\Code\Support\AtomicFileWriter;

/**
 * The writing half of `context.instructionWrite`: puts text into an instruction
 * file that was found and judged ({@see InstructionDocument}).
 *
 * It is the user's file, so it stays the file it is: its mode, owner, group and
 * other hard links are kept, and one that is write-protected is refused, which
 * a rename over it would not notice. The path is not followed when it became a
 * link after it was judged.
 */
final class InstructionFile
{
    private function __construct()
    {
    }

    /**
     * Make $contents the whole text of the file.
     *
     * @throws RpcError          instruction_changed / instruction_symlink / instruction_read_only
     * @throws \RuntimeException when it could not be written
     */
    public static function replace(string $path, string $contents): void
    {
        self::judge($path);
        AtomicFileWriter::replace($path, $contents, throughLinks: false);
    }

    /**
     * Add $text at the end, in place and under the lock the terminal's own
     * quick-add takes, so neither loses the other's line.
     *
     * @param InstructionDocument|null $document the row the path was found by, judged again once the file is open
     *
     * @throws RpcError          instruction_changed / instruction_symlink / instruction_read_only / instruction_too_large
     * @throws \RuntimeException when it could not be written
     */
    public static function append(string $path, string $text, ?InstructionDocument $document = null): void
    {
        self::judge($path);
        // Neither created nor cut by opening it: a file that is not the one
        // that was judged must be left as it was.
        $handle = @\fopen($path, 'r+b');
        if ($handle === false) {
            throw new \RuntimeException('the instruction document could not be opened');
        }
        try {
            if (!\flock($handle, \LOCK_EX)) {
                throw new \RuntimeException('the instruction document could not be locked');
            }
            $document?->verify();
            $named = self::judge($path);
            $open = \fstat($handle);
            if ($open === false || $open['dev'] !== $named['dev'] || $open['ino'] !== $named['ino']) {
                throw self::changed();
            }
            if ($open['size'] + \strlen($text) > InstructionFileLoader::MAX_DOCUMENT_BYTES) {
                throw self::tooLarge();
            }
            if (\fseek($handle, 0, \SEEK_END) !== 0 || \fwrite($handle, $text) !== \strlen($text) || !\fflush($handle)) {
                throw new \RuntimeException('append failed');
            }
        } finally {
            \fclose($handle);
        }
    }

    public static function tooLarge(): RpcError
    {
        return RpcError::invalidParams('an instruction document may not grow past ' . InstructionFileLoader::MAX_DOCUMENT_BYTES . ' bytes', 'instruction_too_large');
    }

    /**
     * @return array<int|string, int> what the path itself names now, no link followed
     *
     * @throws RpcError
     */
    private static function judge(string $path): array
    {
        \clearstatcache(true, $path);
        $named = @\lstat($path);
        if ($named === false) {
            throw self::changed();
        }
        if (\is_link($path)) {
            throw RpcError::of(ErrorCode::Forbidden, 'that instruction path became a symlink and will not be written through', 'instruction_symlink');
        }
        if (!\is_writable($path)) {
            throw RpcError::of(ErrorCode::Forbidden, 'that instruction document is write-protected', 'instruction_read_only');
        }

        return $named;
    }

    private static function changed(): RpcError
    {
        return RpcError::of(ErrorCode::Conflict, 'the file on disk is no longer the one that was opened', 'instruction_changed');
    }
}
