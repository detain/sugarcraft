<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\PathJail;

/**
 * C6 (wf-impl): the `key:=<json>` spelling of a run-context pair, shared by
 * `/workflow run` and the headless `workflow run --param` (httpie's `:=`).
 *
 * A plain `key=value` pair is always a STRING, so a stage reading a list —
 * `from: {context: files}` — could only be driven from the Workflow tool or
 * PHP. `files:='["src/A.php","src/B.php"]'` now carries the decoded JSON
 * value (list, object, number, boolean or null) instead. Malformed JSON is
 * refused naming the key, never passed through as the raw string.
 *
 * `rows:=@docs/rows.json` reads the JSON from a file of the project, since a
 * list of fifty rows does not belong on a command line. No JSON value starts
 * with `@`, so the two cannot be confused. What the file holds goes into the
 * run's record and to its agents, so it is read only where an agent might read:
 * no hidden file, no secret, nothing a rule of the session denies, and no more
 * than {@see MAX_FILE_BYTES}.
 */
final class RunContextValue
{
    /** The operator that marks a pair's value as JSON. */
    public const JSON_OPERATOR = ':=';

    /**
     * Split one `key=value` / `key:=json` token at its first `=`.
     *
     * @return array{0: string, 1: string, 2: bool}|null [key, raw value, isJson];
     *         null when the token has no `=` at all
     */
    public static function split(string $pair): ?array
    {
        $at = strpos($pair, '=');
        if ($at === false) {
            return null;
        }

        if ($at > 0 && $pair[$at - 1] === ':') {
            return [substr($pair, 0, $at - 1), substr($pair, $at + 1), true];
        }

        return [substr($pair, 0, $at), substr($pair, $at + 1), false];
    }

    /** What marks the value of a JSON pair as the name of a file that holds it. */
    public const FILE_MARK = '@';

    /** Every record of the run carries the context, so a file is a list and no data set. */
    public const MAX_FILE_BYTES = 1_048_576;

    /**
     * The decoded value of a `key:=json` or `key:=@file.json` pair.
     *
     * @param ?string $root the project root a file has to be inside of; null is the working directory
     * @param ?PermissionGate $gate the session's gate, whose Read rules hold for the file
     * @param ?\Closure(string): string $fileToRead for somebody the gate alone does not decide about: where the file is, or a throw
     * @throws \InvalidArgumentException naming the key, when $json does not parse or its file cannot be used.
     */
    public static function decode(string $key, string $json, ?string $root = null, ?PermissionGate $gate = null, ?\Closure $fileToRead = null): mixed
    {
        if (str_starts_with($json, self::FILE_MARK)) {
            return self::decodeFile($key, substr($json, \strlen(self::FILE_MARK)), $root ?? (getcwd() ?: '.'), $gate, $fileToRead);
        }
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(sprintf(
                '`%s:=` needs a JSON value (e.g. %s:=\'["a","b"]\'), got `%s` (%s)',
                $key,
                $key,
                $json,
                $e->getMessage(),
            ), 0, $e);
        }
    }

    /** @throws \InvalidArgumentException */
    private static function decodeFile(string $key, string $path, string $root, ?PermissionGate $gate, ?\Closure $fileToRead): mixed
    {
        $refuse = static fn (string $why, ?\Throwable $previous = null): \InvalidArgumentException => new \InvalidArgumentException("`{$key}:=@{$path}` " . $why, 0, $previous);
        if ($path === '') {
            throw $refuse("needs a file name after the @ (e.g. {$key}:=@docs/{$key}.json)");
        }
        $file = $fileToRead === null ? PathJail::resolve($root, $path) : $fileToRead($path);
        if ($file === null) {
            throw $refuse("names a file outside the project ({$root}); copy it inside");
        }
        // Judged where the path leads: a link in plain sight may point at a hidden file.
        $inside = strtr(substr($file, \strlen((string) realpath($root))), '\\', '/');
        if (str_contains($inside, '/.') || ProtectFilesHook::namesProtectedFile(escapeshellarg(ltrim($inside, '/')))) {
            throw $refuse("names a hidden or secret file, and what it holds would go into the run's record and to its agents; copy what the run needs to a plain file of the project");
        }
        if ($gate !== null && $gate->evaluate(new ToolCall('Read', ['file_path' => $file]), $root) === PermissionDecision::Deny) {
            throw $refuse('names a file that a rule of this session denies to Read; name another one, or change the rule');
        }
        if (!is_file($file)) {
            throw $refuse("names a file that does not exist: {$file}");
        }
        $json = @file_get_contents($file, length: self::MAX_FILE_BYTES + 1);
        if ($json === false) {
            throw $refuse("names a file that cannot be read: {$file}");
        }
        if (\strlen($json) > self::MAX_FILE_BYTES) {
            throw $refuse('names a file of more than ' . intdiv(self::MAX_FILE_BYTES, 1_048_576) . " MiB, which every record of the run would carry; hand over the file's path as text ({$key}={$path}) and let the agents read it");
        }
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw $refuse("names a file that does not hold JSON ({$e->getMessage()}): {$file}", $e);
        }
    }
}
