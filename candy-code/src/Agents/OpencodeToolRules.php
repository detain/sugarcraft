<?php

declare(strict_types=1);

namespace SugarCraft\Code\Agents;

use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Tools\Catalog\ToolCatalog;

/**
 * An opencode agent's `tools:` and `permission:` blocks, translated into the
 * `tools` / `disallowedTools` lists of an {@see AgentPreset}.
 *
 * THE TWO DIALECTS START FROM OPPOSITE ENDS. opencode lets an agent use every
 * tool, and `allow` means "without asking": `{edit: allow}` says nothing about
 * `read`. A preset's `tools` list is the whole roster. So an `allow` is only
 * carried over where it is an exception to a wider denial (`"*": deny`), which
 * is where it does name the roster, and otherwise records nothing: the agent
 * keeps the session's tools and the session's own gate asks its questions.
 *
 * SHELL PATTERNS that translate exactly become `Bash(pattern)` grants and
 * denials (user decision 2026-12-21). Everything else collapses to the
 * stricter reading and is reported in {@see $warnings}: a path map with a
 * denial in it to a denial of the tool, a pattern the rule dialect cannot hold
 * likewise. A map that only allows (`edit: {"src/*": allow}`) names, below a
 * catch-all denial, everything the tool may touch: those patterns are carried
 * over as they are, or the tool stays denied, never allowed as a whole.
 *
 * opencode applies the LAST matching rule. A catch-all denial therefore cancels
 * the allows written before it, and that is honored; a catch-all allow would
 * cancel earlier denials, and that is not: no denial the author wrote is ever
 * dropped.
 */
final class OpencodeToolRules
{
    /**
     * opencode's built-in tools, by the tools here that do the same work. A
     * capability split differently on the two sides maps to every tool that
     * has it: a `write: deny` that left ApplyPatch in place would deny nothing.
     */
    private const TOOL_NAMES = [
        'bash' => ['Bash'],
        'shell' => ['Bash'],
        'edit' => ['Edit', 'Write', 'ApplyPatch', 'NotebookEdit'],
        'write' => ['Edit', 'Write', 'ApplyPatch', 'NotebookEdit'],
        'multiedit' => ['Edit', 'Write', 'ApplyPatch', 'NotebookEdit'],
        'patch' => ['ApplyPatch'],
        'apply_patch' => ['ApplyPatch'],
        'read' => ['Read'],
        'glob' => ['Glob'],
        'list' => ['Ls', 'Glob'],
        'grep' => ['Grep'],
        'webfetch' => ['WebFetch'],
        'websearch' => ['WebSearch'],
        'task' => ['Task'],
        'subagent' => ['Task'],
        'skill' => ['Skill'],
        'question' => ['AskUser'],
        'todowrite' => ['Todo'],
        'todoread' => ['Todo'],
        'lsp' => ['Lsp'],
    ];

    /**
     * Names above that opencode files under another permission (`write` under
     * `edit`). A wildcard that allows does not reach them there: `"w*": allow`
     * is about webfetch and websearch, not about writing.
     */
    private const FILED_UNDER_ANOTHER = ['shell', 'write', 'multiedit', 'patch', 'apply_patch', 'subagent', 'todoread'];

    /** Permissions of opencode's own that govern no tool here. */
    private const NOT_TOOLS = [self::OUTSIDE_THE_PROJECT, 'doom_loop'];

    private const OUTSIDE_THE_PROJECT = 'external_directory';

    /**
     * Tools that run commands of their own, left out of the roster of an agent
     * whose shell is limited to patterns: neither is held to the patterns.
     */
    private const OTHER_RUNNERS = ['PtyRun', 'ShellSend'];

    /** Tools whose pattern there is a path in the project, and here too. */
    private const SCOPED_BY_PATH = ['Read', 'Edit', 'Write', 'ApplyPatch', 'NotebookEdit'];

    /** Tools whose pattern is one plain value on both sides: a url, a query, a name. */
    private const SCOPED_BY_VALUE = ['WebFetch', 'WebSearch', 'Skill', 'Task'];

    private const RANK = ['allow' => 0, 'ask' => 1, 'deny' => 2];

    /** How many rules a warning quotes before it only counts. */
    private const QUOTED_RULES = 3;

    /** @var list<string> */
    public array $tools = [];

    /** @var list<string> */
    public array $disallowedTools = [];

    /** @var list<string> */
    public array $warnings = [];

    /** Whether the file refuses every shell command its patterns do not allow. */
    public bool $bashPatternsOnly = false;

    /** @var array<string, string> tool here => its strictest decision */
    private array $decisions = [];

    /**
     * Allowed wildcards that match no tool of opencode's own: they name MCP
     * tools as opencode spells them, and read as patterns here they could
     * reach something else (`mcp_*` is `mcp_call`, every server at once).
     *
     * @var array<string, true>
     */
    private array $foreignWildcards = [];

    /** @var array<string, list<string>> tool here => the only declarations it is allowed by */
    private array $scopes = [];

    /** The catch-all decision, or null when the file writes none. */
    private ?string $base = null;

    /** @var ?list<string> the tools a plain `tools:` list names: a roster nothing else widens */
    private ?array $listed = null;

    /** @var ?array{allow: list<string>, deny: list<string>, exclusive: bool} */
    private ?array $shell = null;

    private function __construct(private readonly string $agent) {}

    /** @param array<string, mixed> $data the file's frontmatter */
    public static function translate(array $data, string $agent): self
    {
        $rules = new self($agent);
        $rules->readTools($data['tools'] ?? []);
        foreach (['permission', 'permissions'] as $key) {
            $rules->readPermissions($data[$key] ?? []);
        }
        $rules->resolve();

        return $rules;
    }

    private function readTools(mixed $tools): void
    {
        foreach (is_string($tools) ? explode(',', $tools) : (array) $tools as $tool => $enabled) {
            // A YAML list parses to [0 => 'read']: the name is the value.
            if (is_int($tool) && is_string($enabled)) {
                if (trim($enabled) !== '') {
                    $this->listed = [...$this->listed ?? [], ...self::toolsNamed(trim($enabled), 'allow')];
                    $this->decide(trim($enabled), 'allow');
                }
                continue;
            }
            // Only a literal boolean is a decision; reading any truthy value
            // as "on" would let a malformed line grant a tool.
            if (!is_bool($enabled)) {
                $this->warn(sprintf('tools.%s was %s, not a boolean — ignored', (string) $tool, get_debug_type($enabled)));
                continue;
            }
            $this->decide((string) $tool, $enabled ? 'allow' : 'deny');
        }
    }

    private function readPermissions(mixed $permissions): void
    {
        // `permission: deny` is opencode's shorthand for `{"*": deny}`.
        foreach (is_array($permissions) ? $permissions : ['*' => $permissions] as $tool => $rule) {
            $tool = (string) $tool;
            if (strtolower($tool) === self::OUTSIDE_THE_PROJECT && self::decisionOf($rule) !== 'allow') {
                $this->warn(sprintf(
                    'permission.%s (%s) has no equivalent here — the session\'s own rules decide about files outside the project',
                    $tool,
                    is_array($rule) ? self::quoted($rule) : (is_scalar($rule) ? var_export($rule, true) : get_debug_type($rule)),
                ));
                continue;
            }
            if (is_array($rule)) {
                in_array(strtolower($tool), ['bash', 'shell'], true) ? $this->readShellRules($tool, $rule) : $this->readPathRules($tool, $rule);
                continue;
            }
            $decision = self::decisionOf($rule);
            if ($decision === null) {
                $this->warn(sprintf(
                    'permission.%s had an unrecognised value "%s" — ignored, so the session\'s own permissions decide',
                    $tool,
                    get_debug_type($rule) === 'string' ? $rule : get_debug_type($rule),
                ));
                continue;
            }
            $this->decide($tool, $decision);
        }
    }

    /**
     * A pattern map on a tool other than the shell: the tool takes the
     * strictest rule in it, except for a map that only allows below a
     * catch-all denial ({@see readScopedGrants()}).
     *
     * @param array<array-key, mixed> $rules
     */
    private function readPathRules(string $tool, array $rules): void
    {
        $strictest = $rules === [] ? 'ask' : 'allow';
        foreach ($rules as $rule) {
            // An unreadable rule may have been a restriction.
            $decision = self::decisionOf($rule) ?? 'ask';
            $strictest = self::RANK[$decision] > self::RANK[$strictest] ? $decision : $strictest;
        }
        $everything = array_filter(array_keys($rules), static fn (int|string $pattern): bool => trim((string) $pattern, '* ') === '');
        if ($strictest === 'allow' && $this->base === 'deny' && $everything === [] && !in_array(strtolower($tool), self::NOT_TOOLS, true)) {
            $this->readScopedGrants($tool, array_map(strval(...), array_keys($rules)));

            return;
        }
        if (!in_array(strtolower($tool), self::NOT_TOOLS, true)) {
            $this->warn(sprintf('permission.%s had pattern rules (%s) — collapsed to "%s"', $tool, self::quoted($rules), $strictest));
        }
        $this->decide($tool, $strictest);
    }

    /**
     * The patterns a tool is allowed by where everything else is denied. Two
     * maps for one tool (`edit` and `write`) leave what both allow.
     *
     * @param list<string> $patterns
     */
    private function readScopedGrants(string $tool, array $patterns): void
    {
        $lost = [];
        foreach (self::toolsNamed($tool, 'allow') as $name) {
            $declarations = [];
            foreach ($patterns as $pattern) {
                $declaration = self::scopedDeclaration($name, trim($pattern));
                if ($declaration === null) {
                    $lost[$pattern] = $pattern;
                } else {
                    $declarations[] = $declaration;
                }
            }
            $this->scopes[$name] = isset($this->scopes[$name])
                ? array_values(array_intersect($this->scopes[$name], $declarations))
                : $declarations;
        }
        if ($lost !== []) {
            $this->warn(sprintf('permission.%s allows %s, which no pattern here can express — left denied', $tool, implode(', ', $lost)));
        }
        $this->decide($tool, 'allow');
    }

    /** `$name($pattern)` when it allows no more here than the pattern does there, else null. */
    private static function scopedDeclaration(string $name, string $pattern): ?string
    {
        $byPath = in_array($name, self::SCOPED_BY_PATH, true);
        if (!$byPath && !in_array($name, self::SCOPED_BY_VALUE, true)) {
            return null;
        }
        // opencode matches the path as seen from the project. A rule here is
        // also tried on the absolute path, so a pattern that could match the
        // directories above the project (`*test*`) would allow too much; only
        // `*.md`, a plain ending of the file's name, cannot.
        if ($byPath && (preg_match('#^(/|~|\$HOME)|(^|/)\.\.(/|$)#', $pattern) === 1
            || (preg_match('/^[*?]/', $pattern) === 1 && preg_match('#^\*+[^*?/]+$#', $pattern) !== 1))) {
            return null;
        }
        // `domain:` is a dialect of our own.
        if ($name === 'WebFetch' && str_starts_with($pattern, 'domain:')) {
            return null;
        }
        $declaration = $name . '(' . addcslashes($pattern, '\\[') . ')';

        return PermissionRule::patternRejectionReason($declaration) === null ? $declaration : null;
    }

    /** @param array<array-key, mixed> $rules */
    private function readShellRules(string $tool, array $rules): void
    {
        $base = null;
        $patterns = ['allow' => [], 'ask' => [], 'deny' => []];
        $unreadable = [];
        foreach ($rules as $pattern => $rule) {
            $pattern = trim((string) $pattern);
            $decision = self::decisionOf($rule);
            if ($decision === null) {
                $unreadable[$pattern] = $rule;
                $decision = 'ask';
            }
            if (trim($pattern, '*') === '') {
                if ($decision !== 'allow') {
                    $patterns['allow'] = [];
                }
                $base = $base === null || self::RANK[$decision] > self::RANK[$base] ? $decision : $base;
                continue;
            }
            $patterns[$decision][] = $pattern;
        }
        if ($unreadable !== []) {
            $this->warn(sprintf('permission.%s had unrecognised rule value(s) (%s) — not read as permission', $tool, self::quoted($unreadable)));
        }

        // A map without its own catch-all falls back to the file's.
        $base ??= $this->base === 'deny' ? 'deny' : null;

        // Where everything else is refused, a question has no list to go in:
        // the pattern is refused too, or a wider allow would let it run.
        if ($base === 'deny') {
            $patterns['deny'] = [...$patterns['deny'], ...$patterns['ask']];
        }
        [$denied, $lostDenials] = self::shellDeclarations($patterns['deny']);
        if ($lostDenials !== []) {
            $this->warn(sprintf('permission.%s denies %s, which no Bash pattern here can express — the whole tool is denied', $tool, implode(', ', $lostDenials)));
            $this->decide($tool, 'deny');

            return;
        }
        [$allowed, $lostGrants] = self::shellDeclarations($patterns['allow']);
        if ($base === 'deny') {
            if ($lostGrants !== []) {
                $this->warn(sprintf('permission.%s allows %s, which no Bash pattern here can express — left denied', $tool, implode(', ', $lostGrants)));
            }
            if ($allowed === []) {
                $this->decide($tool, 'deny');

                return;
            }
        } elseif ($patterns['ask'] !== [] && $base !== 'ask') {
            $this->warn(sprintf('permission.%s asks before %s — the session\'s own permissions decide instead', $tool, implode(', ', $patterns['ask'])));
        }

        $scope = ['allow' => $base === 'deny' ? $allowed : [], 'deny' => $denied, 'exclusive' => $base === 'deny'];
        if ($this->shell !== null && $this->shell !== $scope) {
            // Two differing maps (`bash` and `shell`): only what both say is certain.
            $this->warn(sprintf('permission.%s differs from the other shell rules — the whole tool is denied', $tool));
            $this->decide($tool, 'deny');

            return;
        }
        $this->shell = $scope;
        $this->decide($tool, $base === 'ask' || $rules === [] || $patterns['ask'] !== [] && $base !== 'deny' ? 'ask' : 'allow');
    }

    /**
     * opencode shell patterns as `Bash(...)` declarations. Its `*` and `?` are
     * the ones here; a character that is only special here is escaped, and a
     * trailing ` *` also matches the command without arguments there.
     *
     * @param list<string> $patterns
     *
     * @return array{list<string>, list<string>} [declarations, patterns that do not translate]
     */
    private static function shellDeclarations(array $patterns): array
    {
        $lost = [];
        $declarations = [];
        foreach ($patterns as $pattern) {
            foreach (str_ends_with($pattern, ' *') ? [$pattern, rtrim(substr($pattern, 0, -2))] : [$pattern] as $form) {
                $declaration = 'Bash(' . addcslashes($form, '\\[') . ')';
                // opencode expands a leading home directory; a rule here does not.
                if (trim($form, '* ') === '' || preg_match('#^(~|\$HOME)(/|$)#', $form) === 1 || PermissionRule::patternRejectionReason($declaration) !== null) {
                    $lost[] = $pattern;
                    continue 2;
                }
                $declarations[$declaration] = true;
            }
        }

        return [array_map(strval(...), array_keys($declarations)), $lost];
    }

    private function decide(string $tool, string $decision): void
    {
        if (trim($tool, '*') === '') {
            if ($decision === 'deny') {
                $this->decisions = array_filter($this->decisions, static fn (string $d): bool => $d === 'deny');
                $this->shell = $this->shell === null ? null : [...$this->shell, 'allow' => [], 'exclusive' => true];
                $this->foreignWildcards = [];
                $this->scopes = [];
            }
            $this->base = $this->base === null || self::RANK[$decision] > self::RANK[$this->base] ? $decision : $this->base;

            return;
        }
        $names = self::toolsNamed($tool, $decision);
        if ($decision === 'allow' && $names === [$tool] && strpbrk($tool, '*?[') !== false && !str_starts_with($tool, 'mcp__')) {
            $this->foreignWildcards[$tool] = true;

            return;
        }
        foreach ($names as $name) {
            $current = $this->decisions[$name] ?? null;
            if ($current === null || self::RANK[$decision] > self::RANK[$current]) {
                $this->decisions[$name] = $decision;
            }
        }
    }

    /**
     * The tools here that an opencode permission key covers.
     *
     * @return list<string>
     */
    private static function toolsNamed(string $key, string $decision): array
    {
        $lower = strtolower($key);
        if (in_array($lower, self::NOT_TOOLS, true)) {
            return [];
        }
        $names = [];
        $exact = isset(self::TOOL_NAMES[$lower]);
        foreach (self::TOOL_NAMES as $theirs => $ours) {
            if (!fnmatch($lower, $theirs) || ($decision === 'allow' && !$exact && in_array($theirs, self::FILED_UNDER_ANOTHER, true))) {
                continue;
            }
            // `list` reads one directory: refusing it takes Glob too, allowing
            // it does not hand out a search.
            $names = [...$names, ...($theirs === 'list' && $decision === 'allow' ? ['Ls'] : $ours)];
        }
        // An MCP tool is `<server>_<tool>` there and `mcp__<server>__<tool>`
        // here, and where the server name ends is not in the key. A denial may
        // cover too much; a grant may not, so it keeps its own spelling.
        if ($decision === 'deny' && strpbrk($key, '_*?') !== false && !isset(self::TOOL_NAMES[$lower]) && !str_starts_with($key, 'mcp__')) {
            $names = [...$names, $key, 'mcp__' . str_replace('_', '*', (string) preg_replace('/^mcp_/', '', $key))];
        }

        return $names === [] ? [$key] : array_values(array_unique($names));
    }

    private function resolve(): void
    {
        $denied = array_keys($this->decisions, 'deny', true);
        if (!in_array('Bash', $denied, true)) {
            $denied = [...$denied, ...$this->shell['deny'] ?? []];
        }
        $this->disallowedTools = array_map(strval(...), $denied);

        $roster = $this->base === 'deny' || $this->listed !== null;
        $scopedShell = ($this->shell['exclusive'] ?? false) && ($this->decisions['Bash'] ?? 'deny') !== 'deny'
            && ($this->listed === null || in_array('Bash', $this->listed, true));
        if (!$roster && !$scopedShell) {
            return;
        }

        if ($roster) {
            $names = array_map(strval(...), array_keys($this->decisions, 'allow', true));
            $names = $this->listed === null ? $names : array_values(array_intersect($names, $this->listed));
            $names = array_merge(...array_map(fn (string $name): array => $this->scopes[$name] ?? [$name], $names));
            $asked = array_keys($this->decisions, 'ask', true);
            if ($asked !== []) {
                $this->warn(sprintf('asks before %s, and refuses everything it does not name — left out', implode(', ', $asked)));
            }
        } else {
            // The shell patterns can only be granted by naming the roster, and
            // the file restricts nothing else: every other tool stays.
            $names = array_values(array_diff(ToolCatalog::names(), self::OTHER_RUNNERS, $this->disallowedTools));
            $names[] = 'mcp__*';
        }
        if ($scopedShell) {
            $this->bashPatternsOnly = true;
            $names = [...$this->shell['allow'] ?? [], ...array_values(array_diff($names, ['Bash']))];
        }

        [$this->tools, $unknown] = self::withoutUnknown($names);
        $unknown = [...$unknown, ...array_map(strval(...), array_keys($this->foreignWildcards))];
        if ($unknown !== []) {
            $this->warn(sprintf('allows %s, which is no tool here — left out', implode(', ', $unknown)));
        }
        if ($this->tools === []) {
            // An empty list would mean "every tool".
            $this->disallowedTools = array_values(array_unique([...$this->disallowedTools, '*']));
        }
    }

    /**
     * An imported allow list split into the entries that name a tool of this
     * build and the rest. A foreign file lists tools of its own program; one
     * of those here is not the typo it would be in a preset written for us.
     *
     * @param list<string> $declarations
     *
     * @return array{list<string>, list<string>} [known, unknown]
     */
    public static function withoutUnknown(array $declarations): array
    {
        $known = [];
        $unknown = [];
        foreach ($declarations as $declaration) {
            $name = strtok($declaration, '(');
            $matches = $name !== false && (str_starts_with($name, 'mcp__') || array_filter(
                ToolCatalog::names(),
                static fn (string $tool): bool => PermissionRule::matchesToolName($name, $tool),
            ) !== []);
            if ($matches) {
                $known[] = $declaration;
            } else {
                $unknown[] = $declaration;
            }
        }

        return [$known, $unknown];
    }

    private static function decisionOf(mixed $rule): ?string
    {
        if (is_bool($rule)) {
            return $rule ? 'allow' : 'deny';
        }
        $word = is_string($rule) ? strtolower(trim($rule)) : '';

        return isset(self::RANK[$word]) ? $word : null;
    }

    /** @param array<array-key, mixed> $rules */
    private static function quoted(array $rules): string
    {
        $shown = [];
        foreach (array_slice($rules, 0, self::QUOTED_RULES, true) as $pattern => $rule) {
            $shown[] = $pattern . ': ' . (is_scalar($rule) ? (is_bool($rule) ? ($rule ? 'true' : 'false') : (string) $rule) : get_debug_type($rule));
        }
        $rest = \count($rules) - \count($shown);

        return ($shown === [] ? 'none' : implode(', ', $shown)) . ($rest > 0 ? " and {$rest} more" : '');
    }

    private function warn(string $message): void
    {
        $this->warnings[] = sprintf('opencode agent "%s": %s.', $this->agent, $message);
    }
}
