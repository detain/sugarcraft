<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Which words of a saved workflow are not the user's who saved it but those of
 * the agent that starts it: the values it hands over as context.
 *
 * A saved workflow keeps the lists its file declares, also for an agent that
 * is limited to less, because the user wrote what it does. Where the file takes
 * the command itself, or all that an agent is told, from the context, the user
 * wrote nothing of it, and {@see CallPlanLimits} holds that one stage to the
 * lists of the agent whose words they are.
 */
final readonly class CallerWords
{
    /** What an item of a fan-out is read by. */
    private const ITEM = ['item', 'path'];

    /**
     * @param list<string> $keys the context keys the caller gave
     * @param array<string, true> $stages the stages that work through items out of those
     */
    private function __construct(private array $keys, private array $stages) {}

    /** @param list<string> $keys the context keys the caller gave */
    public static function in(Workflow $workflow, array $keys): self
    {
        $own = new self($keys, []);
        $stages = [];
        foreach ($workflow->stages as $stage) {
            $from = is_array($stage) ? $stage['from'] ?? null : null;
            if (!is_array($from)) {
                continue;
            }
            $handed = \in_array($from['context'] ?? null, $keys, true);
            array_walk_recursive($from, static function (mixed $part) use ($own, &$handed): void {
                $handed = $handed || (is_string($part) && $own->fill($part, ''));
            });
            if ($handed) {
                $stages[(string) ($stage['name'] ?? '')] = true;
            }
        }

        return new self($keys, $stages);
    }

    /** Whether a token of $text, written in $stage, is filled in with what the caller handed over. */
    public function fill(string $text, string $stage): bool
    {
        $names = isset($this->stages[$stage]) ? [...$this->keys, ...self::ITEM] : $this->keys;
        preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}/', $text, $tokens);
        foreach ($tokens[1] as $token) {
            foreach ($names as $name) {
                if (preg_match('/^' . preg_quote($name, '/') . '(?:[.\/]|$)/D', $token) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /** Whether $prompt says nothing but what the caller handed over. */
    public function areAll(string $prompt, string $stage): bool
    {
        return $this->fill($prompt, $stage)
            && preg_match('/[\p{L}\p{N}]/u', (string) preg_replace('/\{\{[^{}]*\}\}/', '', $prompt)) !== 1;
    }

    /**
     * Whether the caller's words say anything of what $argv runs, as far as can
     * be told: they do unless each stands where {@see CommandData} knows a
     * word for data. The directory is his as well when a script is looked up in it.
     *
     * @param list<string> $argv as the file has it
     * @param ?string $cwd as the file has it
     * @param ?string $root the project's directory
     * @param ?list<string> $filled the words as they are run, once that is known
     */
    public function command(array $argv, string $stage, ?string $cwd = null, ?string $root = null, ?array $filled = null): bool
    {
        if ($cwd !== null && $this->fill($cwd, $stage) && !CommandData::anywhere($argv[0] ?? '')) {
            return true;
        }
        foreach ($argv as $at => $word) {
            if ($this->fill($word, $stage) && !CommandData::isData($argv, $at, $root, $cwd, $filled)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The keys of an included workflow whose value the caller filled in.
     *
     * @param array<array-key, mixed> $with
     * @return list<string>
     */
    public function handedOn(array $with, string $stage): array
    {
        $keys = [];
        foreach ($with as $key => $value) {
            $parts = [$value];
            array_walk_recursive($parts, function (mixed $part) use ($key, $stage, &$keys): void {
                if (is_string($part) && $this->fill($part, $stage)) {
                    $keys[(string) $key] = true;
                }
            });
        }

        return array_map('strval', array_keys($keys));
    }
}
