<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization\Cli;

/**
 * Says on stderr that a program died, and where, but not why: PHP's own message
 * can quote a value. Without this the programs, which keep PHP quiet for that
 * reason, would end with no output at all.
 *
 * The programs load this file by hand before Composer's autoloader, so that a
 * broken installation is reported too. It must not use any other class.
 */
final class FatalReport
{
    private const FATAL = [
        \E_ERROR => 'E_ERROR',
        \E_PARSE => 'E_PARSE',
        \E_CORE_ERROR => 'E_CORE_ERROR',
        \E_COMPILE_ERROR => 'E_COMPILE_ERROR',
        \E_USER_ERROR => 'E_USER_ERROR',
        \E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
    ];

    /** @param int $status the exit status of a program that died */
    public static function install(string $program, int $status): void
    {
        \ini_set('display_errors', '0');
        \ini_set('log_errors', '0');
        \set_exception_handler(static function (\Throwable $e) use ($program, $status): never {
            \fwrite(\STDERR, "{$program}: internal error (" . self::describe($e) . ")\n");
            exit($status);
        });
        \register_shutdown_function(static function () use ($program, $status): void {
            $error = \error_get_last();
            $kind = self::FATAL[$error['type'] ?? 0] ?? null;
            if ($error !== null && $kind !== null) {
                \fwrite(\STDERR, "{$program}: internal error ({$kind}, {$error['file']}:{$error['line']})\n");
                exit($status);
            }
        });
    }

    /** The kind and the place of an error nobody foresaw, without its message. */
    public static function describe(\Throwable $e): string
    {
        // The name of an anonymous class holds a NUL byte and more.
        $class = \explode("\0", $e::class)[0];

        return "{$class}, {$e->getFile()}:{$e->getLine()}";
    }
}
