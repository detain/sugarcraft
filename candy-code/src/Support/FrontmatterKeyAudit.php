<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

use SugarCraft\Code\Tui\Components\PaneLabel;
use SugarCraft\Markdown\Frontmatter as MarkdownFrontmatter;

/**
 * Which frontmatter keys a markdown-plus-YAML file declares that candy-code
 * reads and then does nothing with — said once, at launch, instead of never.
 *
 * WHY IT EXISTS (Part II #37, step X-37a). Four formats carry frontmatter —
 * agent presets, skills, slash commands and rules — and every one of their
 * readers types the keys it knows and walks past the rest. Two kinds of key
 * fell through that silently:
 *
 *  - an INERT key: parsed, typed, carried on the value object, and consumed by
 *    nothing on a live path. `context: fork` on a skill was documented in the
 *    README as running the skill in an isolated sub-agent; no production code
 *    dispatched it. A skill's `effort:` rode onto the roster row with no live
 *    path applying it. Both have since moved: the map below is the truth of
 *    today, not the founding report.
 *  - an UNKNOWN key: a typo (`permisionMode`, `keyword`, `enable: false`) or
 *    another tool's field. The typo is the dangerous one — a rule written
 *    `enable: false` stays enabled — and nothing said so.
 *
 * Neither refuses the file. Imported `.claude`/`.opencode` files routinely
 * carry keys this port does not act on (`allowed-tools` is common), and a
 * file that loads with a key ignored is still the file its author wanted
 * loaded. What changes is that the launch says so, in ONE aggregated row per
 * format ({@see notice()}), with a did-you-mean when an unknown key is a near
 * miss of a known one ({@see suggestion()}).
 *
 * THE {@see INERT} MAP IS THE SINGLE SOURCE. The documentation's "Inert" rows
 * (`docs/SKILLS.md`'s field table, `docs/COMMANDS.md`'s frontmatter table,
 * `docs/AGENTS_AUTHORING.md`'s field table) are pinned to it by
 * `InertFrontmatterDocumentationDriftTest`, so the step that finally honours
 * a field (as 4.1 did for a preset's `model`/`effort`/`permissionMode`, as
 * C-EXT-2.b did for a skill's tool fields and `model`/`effort`, and as
 * C-EXT-2.c did for a skill's `context`/`agent`) deletes its
 * entry here and the docs go red until they stop calling it inert.
 */
final class FrontmatterKeyAudit
{
    public const AGENT = 'agent preset';
    public const SKILL = 'skill';
    public const COMMAND = 'command';
    public const RULE = 'rule';

    /**
     * Every key each format's reader recognises, inert ones included.
     *
     * Skill keys `name`, `license`, `compatibility` and `metadata` are the
     * agentskills.io spec's descriptive fields: a skill's name is its
     * directory, and the rest describe the file rather than ask for
     * behaviour, so declaring them is never a mistake worth a notice.
     *
     * Rule keys `globs` and `alwaysApply` are the INT-2 foreign-tree spellings
     * and they are ACTED ON, not carried: `globs:` is read as an alias of
     * `paths:` during {@see \SugarCraft\Code\Context\Rule}'s trigger build and
     * `alwaysApply:` decides at the parse boundary - beside a pattern the rule
     * stays enabled and path-scoped, without one it switches off. They belong in
     * KNOWN precisely so an imported rule using them earns no did-you-mean -
     * and in no INERT row, because both keys decide something.
     *
     * COMMAND keys `allowed-tools` and `disallowed-tools` are Claude Code's
     * command frontmatter and `template` is opencode's prompt body; all four
     * (with `agent`) joined the list when INT-3 started READING those trees,
     * under the same argument as the rule pair above: a file written for the
     * convention we chose to import must not pay a did-you-mean for its own
     * syntax. `template` is consumed — it substitutes for an empty body, see
     * {@see \SugarCraft\Code\Commands\CommandSpec::fromFile()}. Since
     * C-EXT-2.e `agent` is consumed too — it routes the expansion through the
     * delegation directive beside `subtask`, so it stands in KNOWN as an
     * ACTED-ON key, no longer part of the silent trio; that trio shrank to the
     * two tool-list keys plus `template`, whose no-op stays a property of THIS
     * port rather than of the file — the syntax is correct and the reader's
     * silence is ours, which is the skill side's descriptive-fields category,
     * not the "looks active but does nothing" one.
     */
    public const KNOWN = [
        self::AGENT => [
            'name', 'description', 'tools', 'disallowedTools', 'model', 'permissionMode', 'maxTurns',
            'skills', 'mcpServers', 'memory', 'background', 'effort', 'isolation', 'jailAllow', 'color', 'initialPrompt',
            'mode', 'timeout',
        ],
        self::SKILL => [
            'name', 'description', 'license', 'compatibility', 'metadata', 'user-invocable',
            'disable-model-invocation', 'allowed-tools', 'disallowed-tools', 'model', 'effort', 'context',
            'agent', 'paths', 'requires', 'os',
        ],
        self::COMMAND => ['description', 'argument-hint', 'model', 'subtask', 'allowed-tools', 'disallowed-tools', 'agent', 'template'],
        self::RULE => ['name', 'description', 'enabled', 'models', 'keywords', 'paths', 'globs', 'alwaysApply'],
    ];

    /**
     * Keys each format parses and no live path acts on, mapped to the values
     * that are no-ops anyway (lower-cased). A declared key whose value is one
     * of those is not reported. (`subtask: false` and `context: thread` held
     * those seats until C-EXT-2.c wired the skill fork half and C-EXT-2.e
     * wired the command delegation half, and both rows left the map.)
     *
     * - agent preset: `mode` left the inert map with C-AGT-4.b: the value
     *   is validated at read (`AgentPresetRegistry::parseAgentMode`) and
     *   presented on — the Alt+A primary-agent cycle offers only the presets
     *   whose `mode` faces it (`Chat::cyclePrimaryAgent()`), and the served
     *   web roster and badge honour the declared value. No key is inert here
     *   any more. `Task` honours `model`,
     *   `effort` and (narrow-only) `permissionMode` since roadmap 4.1,
     *   `background` since 4.3-2, and `isolation` since 4.9 (a worktree run,
     *   `/bg` too) ({@see \SugarCraft\Code\Tools\BuiltIn\TaskTool}); `color`
     *   went LIVE with P-AGENT.a: the agents strip, the Agent View header and
     *   activity line, and the dashboard row paint a run whose preset declared a
     *   colour this theme renders legibly; and `memory` went LIVE with
     *   C-AGT-3.b: it selects the agent's own note store, that store's index is
     *   appended to the delegated prompt, and the `Memory` tool in a delegation
     *   is re-bound to write that store (and granted when absent).
     * - skill: no key is inert here any more. `context: fork` went LIVE with
     *   C-EXT-2.c: {@see \SugarCraft\Code\Tools\BuiltIn\SkillTool} runs a fork
     *   skill's body on the turn's bound Task
     *   ({@see \SugarCraft\Code\Tools\BuiltIn\TaskTool::runForkedSkill()}) in
     *   the roster preset `agent` names (default `coder`), forwarding the
     *   skill's model and effort, and {@see \SugarCraft\Code\Skills\SkillMentions}
     *   attaches the invoke-directive instead of the body.
     *   `allowed-tools`/`disallowed-tools`, `model` and `effort`
     *   went LIVE with C-EXT-2.b (R-EXT-1):
     *   {@see \SugarCraft\Code\Skills\ActiveSkillEffects} reads them off the
     *   skills invoked in the turn, feeds the tool grants to the gate and the
     *   model and thinking effort to the step loop's next request.
     * - command: no key is inert here any more. `subtask` and `agent` went
     *   LIVE with C-EXT-2.e: {@see \SugarCraft\Code\Host\TurnController::wrapCommandDelegation()}
     *   wraps the expansion in the fenced delegation directive naming the
     *   `Task` agent, and `model` went LIVE beside them:
     *   {@see \SugarCraft\Code\Host\TurnController::commandTurnModel()} pins
     *   that one turn to the declared model under the same fall-back rule
     *   `Task` applies to a requested model.
     * - rule: `keywords` reaches {@see \SugarCraft\Code\Context\Rule::$models}'s
     *   sibling {@see \SugarCraft\Code\Context\Rule::$keywords} and no matcher
     *   consults it. `models` is LIVE (ISS-068, seam closed): the prompt
     *   assembly in `Runtime::buildSystemPrompt()` threads the session model
     *   into RuleLoader, where
     *   {@see \SugarCraft\Code\Context\RuleLoader::matchesSessionModel()} gates
     *   each rule; no session model known means every model-scoped rule is
     *   included, so a bare embedder never loses standing guidance.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const INERT = [
        self::AGENT => [],
        self::SKILL => [],
        self::COMMAND => [],
        self::RULE => [
            'keywords' => [],
        ],
    ];

    /**
     * One launch row per format. `%1$d %2$s` is "3 skills", `%3$s` the verb's
     * agreement, `%4$s` the `; `-joined groups.
     */
    public const NOTICE_FORMAT = '%d %s declare%s frontmatter candy-code ignores: %s';

    /** Names quoted per group before the rest are counted. */
    public const NAMES_PER_GROUP = 3;

    /** Characters one key, value or name may contribute to a row. */
    private const MAX_TOKEN_CHARS = 48;

    /**
     * The ignored keys $meta declares, as display labels — "`allowed-tools`
     * is not acted on", "`permisionMode` is not an agent preset field (did you
     * mean `permissionMode`?)". Inert labels first, in {@see INERT} order, then
     * unknown keys in file order. Empty when nothing is ignored.
     *
     * @param array<mixed> $meta the parsed frontmatter mapping
     *
     * @return list<string>
     *
     * @throws \InvalidArgumentException for a format this class does not know
     */
    public static function inspect(string $format, array $meta): array
    {
        if (!isset(self::KNOWN[$format])) {
            throw new \InvalidArgumentException(sprintf('unknown frontmatter format "%s"', $format));
        }

        $labels = [];
        foreach (self::INERT[$format] as $key => $noOps) {
            if (!array_key_exists($key, $meta) || $meta[$key] === null) {
                continue;
            }

            $value = self::scalarText($meta[$key]);
            if ($value !== null && in_array(strtolower(trim($value)), $noOps, true)) {
                continue;
            }

            // A key with no-op values is only ignored for SOME values, so the
            // value is part of what is being reported (`context: fork`).
            $shown = $noOps !== [] && $value !== null ? $key . ': ' . self::token($value) : $key;
            $labels[] = sprintf('`%s` is not acted on', $shown);
        }

        foreach (array_keys($meta) as $key) {
            $key = (string) $key;
            if (in_array($key, self::KNOWN[$format], true)) {
                continue;
            }

            $guess = self::suggestion($format, $key);
            $labels[] = sprintf('`%s` is not %s %s field', self::token($key), self::article($format), $format)
                . ($guess === null ? '' : sprintf(' (did you mean `%s`?)', $guess));
        }

        return $labels;
    }

    /**
     * The closest known key to an unknown one, or null when nothing is close.
     *
     * Two kinds of near miss: a spelling of the same word (`PermissionMode`,
     * `disallowed_tools`, `allowedTools` for `allowed-tools`) compared with
     * case, `-` and `_` folded away; and a typo within a Levenshtein distance
     * of two (one for keys of four characters or fewer, so `os` does not
     * suggest itself for every two-letter key).
     */
    public static function suggestion(string $format, string $key): ?string
    {
        $fold = static fn (string $s): string => strtolower(str_replace(['-', '_'], '', $s));
        $folded = $fold($key);

        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach (self::KNOWN[$format] ?? [] as $known) {
            $candidate = $fold($known);
            if ($candidate === $folded) {
                return $known;
            }

            $limit = strlen($candidate) <= 4 ? 1 : 2;
            $distance = levenshtein($folded, $candidate);
            if ($distance <= $limit && $distance < $bestDistance) {
                $best = $known;
                $bestDistance = $distance;
            }
        }

        return $best;
    }

    /**
     * The launch row for one format, or null when no file declared anything
     * ignored.
     *
     * Grouped by label so twelve imported skills that all set
     * `allowed-tools` are one clause naming three of them and counting the
     * rest, not twelve sentences.
     *
     * @param array<string, list<string>> $findings name => {@see inspect()} labels
     */
    public static function notice(string $format, array $findings): ?string
    {
        $groups = [];
        $files = 0;
        foreach ($findings as $name => $labels) {
            if ($labels === []) {
                continue;
            }

            ++$files;
            foreach ($labels as $label) {
                $groups[$label][] = self::token((string) $name);
            }
        }

        if ($groups === []) {
            return null;
        }

        $clauses = [];
        foreach ($groups as $label => $names) {
            $shown = array_slice($names, 0, self::NAMES_PER_GROUP);
            $rest = \count($names) - \count($shown);
            $clauses[] = sprintf(
                '%s (%s%s)',
                $label,
                implode(', ', $shown),
                $rest > 0 ? sprintf(' +%d more', $rest) : '',
            );
        }

        return sprintf(
            self::NOTICE_FORMAT,
            $files,
            $format . ($files === 1 ? '' : 's'),
            $files === 1 ? 's' : '',
            implode('; ', $clauses),
        );
    }

    /**
     * The frontmatter mapping at the head of $content, or [] when there is no
     * block or it does not parse into a mapping. The readers that own each
     * format decide whether a broken block refuses the file; this only reads
     * what a file that loaded declared, so it never throws.
     *
     * @return array<mixed>
     */
    public static function metaOf(string $content): array
    {
        $split = MarkdownFrontmatter::split($content);
        if ($split === null) {
            return [];
        }

        try {
            $parsed = Frontmatter::parse($split->meta);
        } catch (\Throwable) {
            return [];
        }

        return is_array($parsed) && ($parsed === [] || !array_is_list($parsed)) ? $parsed : [];
    }

    private static function article(string $noun): string
    {
        return in_array($noun[0] ?? '', ['a', 'e', 'i', 'o', 'u'], true) ? 'an' : 'a';
    }

    /** A scalar value as text, null for a list or map. */
    private static function scalarText(mixed $value): ?string
    {
        return match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_string($value), is_int($value), is_float($value) => (string) $value,
            default => null,
        };
    }

    /**
     * Repository text made safe for one launch row: escapes and control bytes
     * gone ({@see PaneLabel::safe()}) and clipped, since a key, value or file
     * name is whatever the file's author wrote.
     */
    private static function token(string $raw): string
    {
        $flat = PaneLabel::safe($raw);

        return mb_strlen($flat, 'UTF-8') > self::MAX_TOKEN_CHARS
            ? mb_substr($flat, 0, self::MAX_TOKEN_CHARS - 1, 'UTF-8') . '…'
            : $flat;
    }
}
