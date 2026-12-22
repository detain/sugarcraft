<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Lang;

/**
 * The `modelAliases` user setting: a map from a model NAME a preset, a
 * workflow task, a `Task` call or a command asks for (`sonnet`, `gpt-4o`, …)
 * to the model this operator's provider actually serves.
 *
 * Presets copied from Claude Code say `model: sonnet`, and no self-hosted
 * server answers to that; the map lets the operator route such names once,
 * in config, instead of editing every preset. Keys match trimmed and
 * case-insensitively. A target of `inherit` means "run on the session's
 * model, and say nothing" — the explicit opt-in that silences the fallback
 * notice for a name the operator knows about.
 *
 * One hop only: a target is never looked up again. A target that is itself
 * a key would make the answer depend on how many doors re-resolve a pin
 * (the workflow parent resolves, then the forked child sees the pin), so
 * {@see self::problem()} refuses that shape and the lenient reader skips it.
 * A target that is a Claude Code tier name (`fast: opus`) is refused and
 * skipped the same way: one hop would dial the tier name itself.
 */
final class ModelAliases
{
    public const SETTINGS_KEY = 'modelAliases';

    public const INHERIT = 'inherit';

    /** @param array<string, string> $map folded key => trimmed target */
    private function __construct(private readonly array $map)
    {
    }

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * The map from a config array, skipping any entry {@see self::problem()}
     * would refuse: a hand-edited config must not stop a run over one bad
     * row, and the settings writer refuses the bad rows before they land.
     *
     * @param array<array-key, mixed> $config
     */
    public static function fromConfig(array $config): self
    {
        $raw = $config[self::SETTINGS_KEY] ?? null;
        if (!\is_array($raw)) {
            return self::none();
        }

        $map = [];
        foreach ($raw as $name => $target) {
            if (self::entryProblem($name, $target) !== null) {
                continue;
            }
            // `Inherit`, `INHERIT`: one spelling for every reader, so a strict
            // comparison downstream cannot turn it into a model id to dial.
            $target = trim((string) $target);
            $map[self::fold((string) $name)] = self::fold($target) === self::INHERIT ? self::INHERIT : $target;
        }
        foreach ($map as $key => $target) {
            if (isset($map[self::fold($target)]) && self::fold($target) !== $key) {
                unset($map[$key]);
            }
        }

        return new self($map);
    }

    /**
     * The operator's saved map, read per call (the user config is the only
     * tier that may set it), or none when the config cannot be read.
     *
     * @param array<array-key, mixed>|null $config
     */
    public static function current(?array $config = null): self
    {
        if ($config === null) {
            try {
                $config = Bootstrap::readUserConfig();
            } catch (\Throwable) {
                return self::none();
            }
        }

        return self::fromConfig($config);
    }

    /**
     * Why a value cannot be saved as `modelAliases`, or null when it can.
     */
    public static function problem(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!\is_array($value) || ($value !== [] && array_is_list($value))) {
            return 'must be an object of model name => model id';
        }

        $folded = [];
        foreach ($value as $name => $target) {
            $problem = self::entryProblem($name, $target);
            if ($problem !== null) {
                return $problem;
            }
            $key = self::fold((string) $name);
            if (isset($folded[$key])) {
                return sprintf('"%s" is listed twice (names match case-insensitively)', trim((string) $name));
            }
            $folded[$key] = trim((string) $target);
        }
        foreach ($folded as $key => $target) {
            if (self::fold($target) !== $key && isset($folded[self::fold($target)])) {
                return sprintf('"%s" maps to "%s", which is itself a name in the map; map each name straight to a model id (one hop)', $key, $target);
            }
        }

        return null;
    }

    /**
     * The names the map gives $model, for a picker to find it under.
     *
     * @return list<string>
     */
    public function namesOf(string $model): array
    {
        return $model === '' ? [] : array_map('strval', array_keys($this->map, $model, true));
    }

    /** The target the map gives this name (`inherit` included), or null when it does not map it. */
    public function resolve(string $asked): ?string
    {
        return $this->map[self::fold($asked)] ?? null;
    }

    /**
     * The model NAME a user spoke, turned into what to actually dial.
     *
     * A name the launch seam reads (`--model`, `$CANDY_CODE_MODEL`, a
     * persisted per-provider pick, `titleModel`, `autoReviewModel`, `/model`)
     * is a request, and the map is how the config gives that request a
     * meaning the provider catalog answers to. One hop, exactly as the
     * delegated-run ladder takes it: a mapped name becomes its target. Null
     * means THIS NAME IS NOT A CHOICE, and the caller falls through to its
     * own next link (the session's model, an auxiliary default) rather than
     * dialing it: a target of `inherit`, silently, and a Claude Code tier
     * name the map does not route ({@see self::unmappedTier()}), which no
     * provider serves, so it takes the session-model fallback the Task, stage
     * and command doors give it, with {@see self::tierNotice()} where the
     * door has somewhere to say so. Any other unmapped name comes back
     * verbatim: an explicit typed id is not a guess to quietly rewrite, and
     * if the provider cannot answer for it, that is the provider's loud error.
     */
    public function dialed(string $asked): ?string
    {
        $target = $this->resolve($asked);

        if ($target === null) {
            return $this->unmappedTier($asked) ? null : $asked;
        }

        return $target === self::INHERIT ? null : $target;
    }

    /**
     * Whether $asked is a Claude Code tier name ({@see ModelChoice::ALIASES})
     * that this map gives no target: a name no provider serves.
     */
    public function unmappedTier(string $asked): bool
    {
        return $this->resolve($asked) === null && \in_array(self::fold($asked), ModelChoice::ALIASES, true);
    }

    /**
     * The one-line notice for a door that fell back because $asked is an
     * unmapped tier name, or null when it did not. $source names the door
     * the way the user spelled it (`--model`, `autoReviewModel`, `/model`).
     */
    public function tierNotice(string $asked, string $source): ?string
    {
        if (!$this->unmappedTier($asked)) {
            return null;
        }

        return Lang::t('cli.warn.model_tier_unmapped', ['model' => trim($asked), 'source' => $source]);
    }

    public function isEmpty(): bool
    {
        return $this->map === [];
    }

    private static function entryProblem(int|string $name, mixed $target): ?string
    {
        $key = trim((string) $name);
        if ($key === '' || self::fold($key) === self::INHERIT) {
            return sprintf('"%s" cannot be a name in the map', $key);
        }
        if (!\is_string($target) || trim($target) === '') {
            return sprintf('"%s" must map to a model id, or to "inherit"', $key);
        }
        if (preg_match('/[\s[:cntrl:]]/', trim($target)) === 1) {
            return sprintf('"%s" maps to "%s", which is not a model id (no spaces or control characters)', $key, trim($target));
        }
        // A tier name is what the map exists to translate: as a target it would
        // be dialed as-is, one hop, and no provider serves it.
        if (\in_array(self::fold($target), ModelChoice::ALIASES, true)) {
            return sprintf('"%s" maps to "%s", a Claude Code tier name no provider serves; map it to a model id, or to "inherit"', $key, trim($target));
        }

        return null;
    }

    private static function fold(string $name): string
    {
        return strtolower(trim($name));
    }
}
