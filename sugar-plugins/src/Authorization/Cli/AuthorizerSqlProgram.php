<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization\Cli;

use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerRequest;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\PrivateFile;
use SugarCraft\Plugins\Authorization\PrivateFileException;
use SugarCraft\Plugins\Authorization\Sql\SqlDirectory;
use SugarCraft\Plugins\Authorization\Sql\SqlDirectoryConfig;
use SugarCraft\Plugins\Authorization\Sql\SqlDirectoryException;

/**
 * `authorizer-sql --config=<file>`: an authorizer that looks people up in a database.
 *
 * It reads one request from stdin and writes one answer to stdout, and nothing else
 * goes there. Whatever fails ends in exit status 1 with one line on stderr that
 * names the step, never a value.
 */
final class AuthorizerSqlProgram
{
    private const MAX_REQUEST_BYTES = 65_536;

    /**
     * @param list<string> $arguments without the program's name
     * @param resource $in
     * @param resource $out
     * @param resource $err
     */
    public static function run(array $arguments, $in, $out, $err): int
    {
        $path = self::configPath($arguments);
        if ($path === null) {
            \fwrite($err, "usage: authorizer-sql --config=<file> < request.json\n");

            return 2;
        }

        try {
            $config = self::config($path);
            $request = AuthorizerRequest::fromJson((string) \stream_get_contents($in, self::MAX_REQUEST_BYTES + 1));
            $answer = SqlDirectory::connect($config)->find($request)->toJson();
            if (\strlen($answer) > AuthorizerAnswer::MAX_BYTES) {
                throw new SqlDirectoryException('this person has more grants than an answer can hold');
            }
        } catch (InvalidShapeException|PrivateFileException|SqlDirectoryException $e) {
            \fwrite($err, "authorizer-sql: {$e->getMessage()}\n");

            return 1;
        } catch (\Throwable $e) {
            // Unforeseen, so nothing is known about what its message contains.
            \fwrite($err, 'authorizer-sql: internal error (' . FatalReport::describe($e) . ")\n");

            return 1;
        }

        return \fwrite($out, $answer) === \strlen($answer) ? 0 : 1;
    }

    /**
     * The file the arguments name, or null when they are not exactly `--config=<file>`.
     *
     * @param list<string> $arguments
     */
    public static function configPath(array $arguments): ?string
    {
        $path = \count($arguments) === 1 && \str_starts_with($arguments[0], '--config=')
            ? \substr($arguments[0], \strlen('--config='))
            : '';

        return $path === '' ? null : $path;
    }

    private static function config(string $path): SqlDirectoryConfig
    {
        $json = PrivateFile::read($path, 'the configuration file');
        try {
            return SqlDirectoryConfig::fromJson($json);
        } catch (InvalidShapeException $e) {
            throw new InvalidShapeException('', "the configuration file: {$e->getMessage()}");
        }
    }
}
