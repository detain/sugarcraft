<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools\Search;

/** What a Grep call answers with: the lines, the files, or how many lines per file. */
enum GrepMode: string
{
    case Content = 'content';
    case Files = 'files';
    case Count = 'count';

    /** The mode an `output_mode` argument names, or null when it names none. */
    public static function fromArgument(mixed $value): ?self
    {
        return match (true) {
            $value === null, $value === '' => self::Content,
            // The spelling models bring from other harnesses.
            $value === 'files_with_matches' => self::Files,
            \is_string($value) => self::tryFrom($value),
            default => null,
        };
    }
}
