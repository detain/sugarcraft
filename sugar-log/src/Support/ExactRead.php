<?php

declare(strict_types=1);

namespace SugarCraft\Log\Support;

/**
 * The one exact-read loop shared by every buffered reader in this library.
 *
 * A single sized read on a stream can hand back fewer bytes than the stream
 * still holds — an interrupted drain ends the read early, and on a blocking
 * handle the stream then answers the empty string, so the short answer is
 * indistinguishable from a genuinely short tail. The looped shape from
 * {@see \SugarCraft\Log\LogReader::readExactly()} (now delegated here)
 * re-reads after each short answer until the budget is full or the stream
 * really is exhausted, which is the [SL-034] fix: silent short reads must
 * not decide what a window contains.
 *
 * When the stream stops yielding bytes before the budget is full, the bytes
 * actually read are the answer: a window truncated under us parses what it
 * got, exactly as {@see \SugarCraft\Log\LogReader} has always done.
 *
 * Original SugarCraft read side: charmbracelet/log has no reader.
 */
final class ExactRead
{
    private function __construct()
    {
    }

    /**
     * Up to $length bytes from $handle, re-reading after each short answer.
     *
     * A $length of zero answers ''; a stream with fewer bytes than the
     * budget answers what it has (the truncation law above). The read
     * consumes no more than $length bytes.
     *
     * @param resource $handle
     */
    public static function read(mixed $handle, int $length): string
    {
        $bytes = '';

        while (\strlen($bytes) < $length) {
            $chunk = \fread($handle, $length - \strlen($bytes));
            if ($chunk === false || $chunk === '') {
                break; // truncated under us: answer what we have
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }
}
