<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

use SugarCraft\Code\Support\NearestName;

/**
 * What looks like a token and is none: `{{ find.output }}`, `{{stages.find.output}}`,
 * `${find.output}`. The engine leaves such text as it is, so an agent reads the
 * braces and a command gets them as an argument, and nothing fails.
 */
final class PlanTokenLint
{
    public const NAME = '[a-zA-Z_][a-zA-Z0-9_]*';

    private const POINTER = '[A-Za-z0-9_~\/.\-]+';

    /** Heads other template languages put before a stage's name. */
    private const STAGE_HEADS = '/^(?:stages?|steps?|tasks?|agents?|jobs?|nodes?|needs|outputs?|results?|workflow)\./i';

    /** Heads other template languages put before a value handed to the run. */
    private const CONTEXT_HEADS = '/^(?:context|ctx|inputs?|params?|args?|vars?|variables?|env)\./i';

    /** Words that mean what `output` says. */
    private const OUTPUT_WORDS = ['output', 'outputs', 'out', 'result', 'text', 'response', 'answer', 'reply', 'content', 'stdout', 'value', 'message'];

    private function __construct() {}

    /**
     * The braces in $text that no rule of the engine fills in, each with what
     * to write instead.
     *
     * @param list<string> $stages names of stages, steps and results
     * @param list<string> $keys names the run's context or the engine sets here
     * @param list<string> $plain those of $stages that answer in text
     * @return list<string>
     */
    public static function findings(string $text, array $stages, array $keys, array $plain = []): array
    {
        $messages = [];
        preg_match_all('/\{\{([^{}\n":]{1,200})\}\}/', $text, $double);
        foreach (array_unique($double[1]) as $inner) {
            if (preg_match('/^' . self::NAME . '(?:\.' . self::POINTER . ')?$/', $inner) === 1) {
                continue;
            }
            $right = self::corrected($inner, $stages, $keys, $plain);
            $messages[] = "{{{$inner}}} is no token the engine fills in, so it is passed on with its braces. " . ($right !== null
                ? "Write {$right}."
                : 'A token is {{name.output}} for a stage\'s output, {{name.capture}} for the path of a file with it, {{name.member}} for a member of its JSON answer, {{item}} or {{item.member}} in a fan-out, or {{key}} for a value of the context: letters, digits and _ only, no spaces.');
        }
        preg_match_all('/(?<![{\w])\$?\{\s*(' . self::NAME . '\.' . self::POINTER . ')\s*\}(?!\})/', $text, $single, PREG_SET_ORDER);
        foreach (array_column($single, 1, 0) as $token => $inner) {
            // One pair of braces is common in code and prose; a stage's own name in it is not.
            $right = in_array(strstr($inner, '.', true), $stages, true) ? self::corrected($inner, $stages, $keys, $plain) : null;
            if ($right !== null) {
                $messages[] = "{$token} is no token the engine fills in, so it is passed on as it is. Write {$right}.";
            }
        }

        return $messages;
    }

    /**
     * What to write for a token whose name nothing in this place carries; null
     * when nothing is near enough to propose.
     *
     * @param list<string> $stages
     * @param list<string> $keys
     * @param list<string> $plain those of $stages that answer in text, and so have no members
     */
    public static function corrected(string $inner, array $stages, array $keys, array $plain = []): ?string
    {
        $path = (string) preg_replace(['/\s*\|.*$/s', '/\[["\']?([\w-]+)["\']?\]/'], ['', '.$1'], trim($inner));
        $path = ltrim($path, '$.');
        $run = in_array($path, $keys, true) || in_array(strstr($path, '.', true) ?: $path, $stages, true) ? null : RunTokens::meant($path);
        if ($run !== null) {
            return $run;
        }
        $bare = preg_replace(self::CONTEXT_HEADS, '', $path);
        if ($bare !== $path && in_array($bare, $keys, true)) {
            return "{{{$bare}}}";
        }
        $head = strstr($path, '.', true) ?: $path;
        if ($head === 'item' && in_array('item', $keys, true)) {
            $member = str_replace('.', '/', substr($path, 5));

            return $member === '' ? '{{item}}' : self::checked("item.{$member}");
        }
        if (!in_array($head, $stages, true)) {
            $path = (string) preg_replace(self::STAGE_HEADS, '', $path);
        }
        [$name, $tail] = explode('.', $path, 2) + [1 => 'output'];
        if ($tail === 'output' && !str_contains($path, '.') && !in_array($name, $stages, true)) {
            $key = in_array($name, $keys, true) ? $name : NearestName::of($name, $keys);
            if ($key !== null) {
                return self::checked($key);
            }
        }
        $stage = in_array($name, $stages, true) ? $name : NearestName::of($name, $stages);
        if ($stage === null) {
            return null;
        }
        if (in_array(strtolower($tail), self::OUTPUT_WORDS, true)) {
            $tail = 'output';
        } elseif (RunTokens::meansCapture($tail)) {
            $tail = 'capture';
        }
        $tail = (string) preg_replace('/^(?:outputs?|results?|data|json)[.\/](?=.)/', '', $tail);
        if (in_array($stage, $plain, true) && !in_array($tail, ['output', 'results', 'capture', 'failed', 'votes'], true)) {
            $tail = 'output';
        }

        return self::checked($stage . '.' . ($tail === 'results' ? $tail : str_replace('.', '/', $tail)));
    }

    private static function checked(string $token): ?string
    {
        return preg_match('/^' . self::NAME . '(?:\.' . self::POINTER . ')?$/', $token) === 1 ? "{{{$token}}}" : null;
    }
}
