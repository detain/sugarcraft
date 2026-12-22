<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\Edit\PatchParser;
use SugarCraft\Code\Tools\FileToolConfinement;

/**
 * A rule that matches a tool call and specifies what action to take.
 *
 * THE PATTERN LANGUAGE LIVES HERE, and it did not before: this class was a
 * two-field DTO whose doc-block advertised `Bash(composer update *)` and
 * `Read(./.env)` while the only matcher in the package — a private
 * `PermissionGate::ruleMatches()`, deleted by this change and deliberately NOT
 * cited as a `{@see}` here, since a reference to a symbol that no longer exists
 * reads as a pointer and is a dead end — compared the TOOL NAME and nothing
 * else. Measured on the unfixed build, `Deny Bash(rm -rf *)` against
 * `Bash(command: "rm -rf /tmp/mine")` returned `allow`, and so did
 * `Deny Read(./.env)` against `Read(file_path: "./.env")`: the first ends with
 * `*`, so the name was prefix-matched against `Bash(rm -rf ` and missed; the
 * second was compared for equality against `Read` and missed. Both spellings
 * the documentation offered therefore denied NOTHING while reading as a
 * control. The grammar and the matching now live in one class so the sentence
 * that documents them and the code that enforces them cannot drift again.
 *
 * ## Grammar
 *
 *     pattern  := name-glob [ "(" argument-glob ")" ]
 *     name-glob     := fnmatch() pattern, matched against ToolCall::$name —
 *                      with one proxy exception: a restrictive name-glob
 *                      naming a shell tool binds its shell siblings too,
 *                      see {@see namesCall()}
 *     argument-glob := fnmatch() pattern, matched against the call's SUBJECT
 *                      argument (see SUBJECT_ARGUMENTS)
 *
 * `fnmatch()` rather than the old "trailing `*` means prefix" rule, and it is a
 * strict SUPERSET of it: `Bash*` is still a prefix match, a metacharacter-free
 * `Bash` is still an exact match, and `mcp__*__push` now works where it
 * previously matched nothing. `fnmatch()` is also the wildcard dialect the rest
 * of this package already speaks — {@see \SugarCraft\Code\MCP\McpRouter},
 * {@see \SugarCraft\Code\Skills\SkillRegistry},
 * {@see \SugarCraft\Code\Agents\WorktreeManager} — so `*`, `?` and `[abc]`
 * mean here what they mean there. `FNM_PATHNAME` is deliberately NOT set, so a
 * single `*` crosses `/`: `Read(./secrets/*)` covers a nested path, which is the
 * reading a user writing a deny expects.
 *
 * The two degenerate spellings, both chosen so that no pattern can be silently
 * unmatchable:
 *
 * - `Tool()` and `Tool(   )` mean the bare `Tool` — an EMPTY argument glob is
 *   "any arguments", not "the empty argument". The alternative reading makes a
 *   rule that can never fire, which is the defect this class was rewritten for.
 * - A pattern with an unbalanced parenthesis (`Bash(rm -rf`, `Bash)`) is
 *   MALFORMED. {@see isWellFormedPattern()} answers false for it and
 *   {@see \SugarCraft\Code\Cli\Bootstrap} warns on stderr and skips the entry,
 *   the same item-wise discipline it already applies to a missing `action`.
 *   Should one reach a gate anyway (a hand-built rule in a test, a future
 *   caller), it degrades to a NAME-only pattern that matches no real tool —
 *   never to a deny-everything, because a typo must not be able to brick a
 *   session, and never to an allow-everything either.
 *
 * ## What a pattern is ABOUT: the subject argument
 *
 * One argument per tool, named in {@see SUBJECT_ARGUMENTS}, so that
 * `Tool(<glob>)` means one thing rather than "whichever argument happens to
 * match". For every filesystem-reaching tool that argument is a PATH, which is
 * what makes `Read(./.env)`, `Write(dist/*)` and `Grep(/etc/*)` the same kind
 * of rule.
 *
 * ## HONEST LIMITS — EVERY argument-scoped deny is ADVISORY, shell and path both
 *
 * A pattern over a tool argument is a pattern over a SPELLING, and the same
 * capability has more spellings than a glob can enumerate. That is true of both
 * subject kinds, and an earlier draft of this block said it only of `Bash` —
 * which by omission implied a path deny was tight. It is not. Both halves,
 * measured:
 *
 * SHELL subjects (`Bash`). Closed: leading/trailing whitespace, whitespace RUNS
 * inside the command (`rm   -rf  x`), and hiding the command behind a
 * separator — `;`, `&`, `|` AND a bare NEWLINE, which is as much a shell
 * separator as `;` is and which the first cut of this class silently dropped
 * (it collapsed whitespace BEFORE splitting, so `\n` became a space and
 * `echo hi\nrm -rf x` walked past `Deny Bash(rm -rf *)`;
 * {@see matchesShellSubject()} now splits first for exactly that reason). NOT
 * closed, and not closable without executing the shell: `/bin/rm -rf x`,
 * `$(echo rm) -rf x`, `bash -c 'rm -rf x'`, `eval "rm -rf x"`,
 * `alias`/function indirection, `find . -delete`.
 *
 * PATH subjects (`Read`, `Edit`, `Write`, `Glob`, `Grep`, `Lsp`, and each
 * path of an `ApplyPatch` — {@see matchesPatch()}). Closed by
 * {@see matchesPathSubject()}: the `./` prefix, `//` runs, and `.`/`..`
 * segments, all normalised away on BOTH sides — so `Deny Read(./.env)` now also
 * covers `.env`, `.//.env` and `./foo/../.env`, which it did not before and
 * which are the spellings a model is likelier to emit than the documented one.
 * Additionally, for a RESTRICTIVE rule only, a relative pattern reads as "at
 * any depth", so that same deny covers `/home/u/proj/.env`. And when the caller
 * supplies the workspace root the tools resolve against (audit F-J3 — the live
 * hook chain does, from `HookContext::$projectRoot`), the call is ALSO read the
 * way the tool will read it: anchored at that root and resolved on disk. That
 * closes the two holes this paragraph used to list as open — an ABSOLUTE
 * pattern (`Deny Read(/proj/secret.txt)`) against a relative spelling
 * (`secret.txt`, `./secret.txt`, `sub/../secret.txt`), and a symlink
 * (`notes -> secret.txt`). STILL NOT closed: a hard link (a second name for
 * the inode, which no path resolution can map back), a bind mount, a path
 * swapped between this decision and the tool's open (the gate resolves, the
 * tool resolves again; a race between them is the path jails' problem, and
 * they resolve at use), and every call judged WITHOUT a root — a gate an
 * embedder builds without one matches spellings only. (The sub-agent gate is
 * handed the root since F-J3-rem(a); a declaration check needs none, having no
 * path to spell.)
 *
 * So treat any `Tool(...)` deny as a guard rail against the model doing
 * something by ACCIDENT, not as a containment boundary against something trying
 * to get past it. The boundaries that do not depend on a spelling are
 * {@see PermissionMode::Plan}, which refuses whole tool KINDS, and the path
 * jails, which resolve. Be precise about one that reads like a third and is
 * not: the unconditional `rm -rf /` breaker in {@see PermissionGate} is
 * mode-independent, but it reads `arguments['command']` and tokenises it
 * without expanding anything, so it is shell-text matching too: since audit
 * F-P1 it catches `/bin/rm -rf /` and `rm '-rf' ~`, and `bash -c 'rm -rf /'`
 * and `$(echo rm) -rf /` are still past it (both measured). (Its own
 * newline-separator hole — measured: under `bypass-permissions`,
 * `echo hi\nrm -rf /` was ALLOWED where `echo hi && rm -rf /` was denied — is
 * closed in this change alongside this class's.) Saying all of this here rather
 * than implying otherwise is the point: a control advertised as airtight and
 * not being airtight is worse than one documented as advisory.
 *
 * ## Asymmetry: a restrictive rule fires on the union, a permissive one on the
 * ## intersection
 *
 * The one rule that makes every fallback in this class safe by construction,
 * stated once and applied everywhere below:
 *
 * - `Deny` / `Ask` (they take capability away, or defer it to a human) fire
 *   when ANY reading of the call matches — whole command or any single segment
 *   of a chain, and they fire when the subject is UNKNOWABLE.
 * - `Allow` (it grants) fires only when EVERY reading matches, and never when
 *   the subject is unknowable.
 *
 * Without the asymmetry the segment handling would be a hole rather than a
 * hardening: `fnmatch('git *', 'git log && rm -rf /')` is TRUE, because `*` is
 * greedy, so a whole-command match is not evidence that a chain is safe.
 * `Allow Bash(git *)` therefore requires `git log` AND `rm -rf /` to both match
 * `git *`, and refuses. A permissive pattern that itself spans a shell
 * separator (`Allow Bash(cd x && make *)`, `Allow Bash(sed * | sort *)`) is
 * matched by STRUCTURE instead: the line must have the same operators in the
 * same order, and each command must match its own segment — see
 * {@see allowCoversShellStructure()}. (It used to never fire at all.)
 *
 * Separators were not the only thing a greedy `*` swallows (audit F-P5): a
 * command substitution, a backtick, a process substitution and an output
 * redirection all sit INSIDE one segment, so `Allow Bash(git *)` granted
 * `git log $(id)` and `git log > ~/.bashrc`. The `Allow` arm therefore also
 * refuses — falls through to the mode — any line that holds one of those
 * outside single quotes, or does not parse, unless the pattern itself spells
 * the construct; see {@see allowCoversShellSubject()}.
 *
 * @see PermissionGate for where rules sit in the decision order (first match
 *      wins, after the unconditional `rm -rf /` breaker and before the mode).
 */
final class PermissionRule
{
    /**
     * The argument a `Tool(<glob>)` pattern is matched against, per tool.
     *
     * MEASURED FROM THE SCHEMAS, not assumed: every name below is a property of
     * that tool's `inputSchema()` in `src/Tools/BuiltIn/` and is listed in its
     * `required` array, so a real call always carries it and no rule
     * fail-closes on a routinely-absent argument.
     * {@see \SugarCraft\Code\Tests\Permissions\PermissionRulePatternTest::testEverySubjectArgumentIsARequiredPropertyOfThatToolsSchema()}
     * re-derives that from `inputSchema()` at test time, so a schema rename
     * breaks a test instead of silently turning a deny back into a no-op.
     *
     * THE SUBJECT IS WHAT THE TOOL REACHES, NOT WHAT IT LOOKS FOR, which is why
     * `Glob` and `Grep` map to `path` and not to the `pattern` they search
     * with — even though `Deny Grep(*password*)` is the more tempting spelling.
     * A search regex is not a capability a gate can withhold: the same bytes
     * come back through `Read` on a path the caller may already read, so a
     * rule about the regex would look like a secrets control while being
     * trivially bypassable, and the path — which IS the reach — would then have
     * no spelling at all. The cost is that a Grep rule cannot talk about the
     * regex. That is the correct thing to lose.
     *
     * `doctor` is ABSENT on purpose rather than mapped to something: its schema
     * declares no properties at all, so it has no subject, and an
     * argument-scoped rule naming it resolves through the unknowable-subject
     * branch of {@see matches()}. `mcp__*` tools are absent for a different
     * reason with the same effect — their schemas are server-defined and
     * unknowable in this process.
     *
     * @var array<string, string>
     */
    public const SUBJECT_ARGUMENTS = [
        'Bash' => 'command',
        'PtyRun' => 'command',
        'Read' => 'file_path',
        'Edit' => 'file_path',
        'Write' => 'file_path',
        // In-step: NotebookEdit edits one cell of a notebook file —
        // the mapped argument IS the path, exactly as for Edit and Write, so a
        // path-scoped rule names it the same way.
        'NotebookEdit' => 'file_path',
        'Glob' => 'path',
        'Grep' => 'path',
        'Lsp' => 'path',
        'Ls' => 'path',
        'WebFetch' => 'url',
        'WebSearch' => 'query',
        'Skill' => 'name',
    ];

    /**
     * Tools whose subject argument is SHELL TEXT, and therefore gets the
     * segment treatment in {@see matchesShellSubject()}.
     *
     * A list rather than `$name === 'Bash'` so that the property being relied
     * on — "this string is parsed by a shell, so `;`/`&`/`|`/newline hide a
     * second command in it" — is named where a future tool can join it.
     *
     * `PtyRun` joined because it runs its `command` through the very same
     * `/bin/sh -c` (via {@see \SugarCraft\Code\Support\ProcessContainment}), so
     * the property above holds verbatim. That holds TWO ways now, and
     * {@see namesCall()} enforces both: membership in this list makes a tool's
     * subject read through {@see matchesShellSubject()} — the argument half of
     * any `Bash(...)`/`PtyRun(...)` rule is matched against the command text
     * with the same segment readings — AND it puts the tool inside the shell
     * proxy: a RESTRICTIVE (`Deny`/`Ask`) rule naming ANY member binds calls
     * to EVERY member, in either direction, so `Deny Bash(rm *)` keeps its
     * force when the model reaches for the interactive driver and a
     * `Deny PtyRun(...)` rule binds `Bash` too. `Allow` stays per-tool: a
     * grant covers only what it names, and widening across two tools that
     * differ in what a human sees must be spelled out.
     *
     * The names themselves live in one place now, {@see ShellSubjectTools}
     * (rv-php-2); this const stays as the local reading, and the completeness
     * test fails if the roster and the five sibling sites ever drift apart.
     *
     * @var list<string>
     */
    private const SHELL_SUBJECT_TOOLS = ShellSubjectTools::NAMES;

    /**
     * Tools whose subject argument is a FILESYSTEM PATH, and therefore gets the
     * normalisation treatment in {@see matchesPathSubject()}.
     *
     * The property being relied on, named for the same reason its shell sibling
     * above is: one file has MANY spellings (`./x`, `x`, `.//x`, `a/../x`,
     * `/abs/x`), so a pattern that matches one spelling of a path is not a rule
     * about that path. Derived from {@see SUBJECT_ARGUMENTS} by what the mapped
     * argument IS rather than by what its key is called — `Glob`, `Grep` and
     * `Ls` map to `path` and `Read`/`Edit`/`Write`/`Lsp` to `file_path`, and
     * all seven are paths. (`Ls` joined on the owner ruling of 2026-10-19,
     * closing the omission three review lanes independently flagged: it lists
     * the filesystem under `PathJail` exactly like its siblings, so a
     * path-scoped rule must bind it the same way — before that, `Deny Ls(…)`
     * over-blocked every listing and `Allow Ls(…)` never fired, the
     * unknowable-subject shape.)
     *
     * The three that are in NEITHER list are the point of having lists at all:
     * `WebFetch`'s `url`, `WebSearch`'s `query` and `Skill`'s `name` are each
     * one opaque value with no separator and no alternative spellings this
     * process can enumerate, so they are matched literally. A url arguably has
     * spellings too (trailing slash, percent-encoding, a host's case) — it is
     * left literal because normalising it correctly is a URL parser's job, and
     * a half-normaliser here would be a claim of tightness that the
     * {@see \SugarCraft\Code\Tools\BuiltIn\WebFetch} allowlist does not
     * need this class to make. The one exception is the `domain:` form
     * (`WebFetch(domain:github.com)`, audit F-P6), which does not normalise
     * the url but hands it to a real parser — {@see FetchTarget}, the same
     * one the tool dials by — and matches the host alone; see
     * {@see matchesFetchDomain()}.
     *
     * @var list<string>
     */
    private const PATH_SUBJECT_TOOLS = ['Read', 'Edit', 'Write', 'NotebookEdit', 'Glob', 'Grep', 'Lsp', 'Ls'];

    /** The path tools whose `path` may be left out, meaning the root. */
    private const DEFAULT_PATH_TOOLS = ['Glob', 'Grep', 'Ls'];

    /**
     * How many symlinks {@see resolveOnDisk()} follows by hand before it stops —
     * Linux's `MAXSYMLINKS`, so a link loop ends where the kernel would end it.
     */
    private const MAX_SYMLINK_HOPS = 40;

    /** PHP's hard limit on a string handed to fnmatch(). */
    private const FNMATCH_CEILING = 4096;

    /**
     * `$source` and `$file` say where the rule was written, for the prompt and
     * `/permissions explain`. They never affect matching: two rules that differ
     * only here decide a call identically.
     */
    public function __construct(
        public readonly string $pattern,
        public readonly PermissionAction $action,
        public readonly RuleSource $source = RuleSource::Unknown,
        public readonly ?string $file = null,
    ) {}

    /**
     * Is this pattern one the grammar above can parse?
     *
     * A thin `=== null` over {@see patternRejectionReason()} so there is one
     * grammar and not two. Called by
     * {@see \SugarCraft\Code\Cli\Bootstrap::permissionRules()} so a typo is
     * reported on stderr rather than becoming a rule that quietly matches
     * nothing — which is precisely how the argument-scoped patterns in this
     * class's own documentation went unnoticed.
     */
    public static function isWellFormedPattern(string $pattern): bool
    {
        return self::patternRejectionReason($pattern) === null;
    }

    /**
     * WHY a pattern is rejected, in words a stderr line can use — or null when
     * it is not rejected.
     *
     * THE REASON EXISTS BECAUSE THE CALLER WAS ASSERTING THE WRONG ONE. The
     * first cut of the Bootstrap warning said "has an unbalanced parenthesis"
     * for every rejection, and measured, that was false for half of them:
     * `''` has no parenthesis at all and `'(rm *)'` has a balanced pair. Two
     * rejection reasons, one message naming one of them — the project's
     * recurring defect (a claim true of one domain written next to another)
     * inside a warning whose whole job is to tell a user what they got wrong.
     * Returning the reason from the class that owns the grammar is the only
     * shape in which the message cannot drift from the check again.
     */
    public static function patternRejectionReason(string $pattern): ?string
    {
        $open = strpos($pattern, '(');
        $closes = str_ends_with($pattern, ')');

        if ($open === false) {
            if ($pattern === '') {
                return 'is empty, so it names no tool';
            }

            // A trailing `)` with no opener is a typo, not a name.
            return $closes
                ? 'ends with `)` but never opens one, so its argument pattern has no start'
                : null;
        }

        if ($open === 0) {
            return 'starts with `(`, so it has no tool-name half to match a tool by';
        }

        if (!$closes) {
            // `strpos` gives the FIRST `(` and the close must be the LAST
            // character, so an argument glob may itself contain parentheses
            // (`Bash(echo (x))`).
            return 'opens `(` but does not end with `)`, so its argument pattern is unterminated';
        }

        return null;
    }

    /**
     * The tool-name half of the pattern — everything before the first `(` of a
     * well-formed argument-scoped pattern, or the whole pattern otherwise.
     */
    public function toolNamePattern(): string
    {
        if (!self::isWellFormedPattern($this->pattern)) {
            // Degrade to the literal, which matches no real tool name. See the
            // class doc-block on why a malformed pattern must not fail closed.
            return $this->pattern;
        }

        $open = strpos($this->pattern, '(');

        return $open === false ? $this->pattern : substr($this->pattern, 0, $open);
    }

    /**
     * The argument half, or null when this pattern is not argument-scoped —
     * which includes both a bare `Tool` and the degenerate `Tool()` spellings
     * the class doc-block defines as "any arguments".
     */
    public function argumentPattern(): ?string
    {
        if (!self::isWellFormedPattern($this->pattern)) {
            return null;
        }

        $open = strpos($this->pattern, '(');
        if ($open === false) {
            return null;
        }

        $inner = substr($this->pattern, $open + 1, -1);

        return trim($inner) === '' ? null : $inner;
    }

    /**
     * `fnmatch()` with PHP's 4096-character ceiling made explicit: past it the
     * native call emits a warning and answers false, which on a Deny/Ask rule
     * would be a silent escape. A too-long text never matches here (so an Allow
     * falls through to a redundant ask, the safe direction); the restrictive
     * actions are failed CLOSED up front in {@see matchesSubject()}.
     */
    private static function glob(string $pattern, string $text): bool
    {
        if (strlen($pattern) > self::FNMATCH_CEILING || strlen($text) > self::FNMATCH_CEILING) {
            return false;
        }

        return fnmatch($pattern, $text);
    }

    /**
     * Glob a tool NAME against a name-half pattern.
     *
     * Static and public because {@see \SugarCraft\Code\Cli\Bootstrap::tools()}
     * filters the model-facing tool set by name with the same dialect
     * (`allowedTools`/`disabledTools`), and two name matchers would be two
     * places for `mcp__git__*` to mean different things.
     */
    public static function matchesToolName(string $namePattern, string $toolName): bool
    {
        return self::glob($namePattern, $toolName);
    }

    /**
     * The subject argument's NAME for a tool, or null when this process cannot
     * know it ({@see SUBJECT_ARGUMENTS}).
     */
    public static function subjectArgumentName(string $toolName): ?string
    {
        return self::SUBJECT_ARGUMENTS[$toolName] ?? null;
    }

    /**
     * The argument a `Tool(<glob>)` pattern is matched against, or null: the
     * {@see SUBJECT_ARGUMENTS} and `Task(worker)`, a rule on the agent's name.
     *
     * Task is not in that table because the table also decides what an
     * "always" answer remembers, and one about Task covers the tool.
     */
    public static function patternArgumentName(string $toolName): ?string
    {
        return $toolName === self::TASK_TOOL ? 'agent' : self::subjectArgumentName($toolName);
    }

    private const TASK_TOOL = 'Task';

    /** The value a pattern is matched against, or null when the call has none that is text. */
    private static function patternSubject(ToolCall $call): ?string
    {
        $argument = self::patternArgumentName($call->name);
        $subject = $argument === null ? null : ($call->arguments[$argument] ?? null);
        if ($call->name === self::TASK_TOOL && ($subject === null || is_string($subject))) {
            // The tool's own reading ({@see \SugarCraft\Code\Tools\BuiltIn\TaskTool::execute()}):
            // trimmed, and `subagent_type` stands in for a blank `agent`.
            $alias = $call->arguments['subagent_type'] ?? null;
            $subject = trim((string) $subject) !== '' ? $subject : $alias;

            return is_string($subject) && trim($subject) !== '' ? trim($subject) : null;
        }

        if (in_array($call->name, self::DEFAULT_PATH_TOOLS, true)) {
            // A call without a path searches the root, and is judged as that.
            $subject = FileToolConfinement::searchPath($subject);
        }

        return is_string($subject) ? $subject : null;
    }

    /**
     * Does this rule match a call?
     *
     * @param bool $argumentsKnown FALSE when the caller holds a
     *        {@see ToolDeclaration} rather than a real call, so the arguments
     *        are not merely absent but UNKNOWABLE. An argument-scoped rule then
     *        never matches, in either direction — see below.
     * @param string|null $projectRoot The workspace root the TOOL resolves a
     *        relative path against (`--root`). Only path subjects read it — see
     *        {@see matchesPathSubject()} — and null (or `''`) keeps the purely
     *        lexical matching every root-less caller had before audit F-J3.
     */
    public function matches(ToolCall $call, bool $argumentsKnown = true, ?string $projectRoot = null): bool
    {
        if ($call->name === self::PATCH_TOOL) {
            return $this->matchesPatch($call, $argumentsKnown, $projectRoot === '' ? null : $projectRoot);
        }

        if (!$this->namesCall($call)) {
            return false;
        }

        $argumentPattern = $this->argumentPattern();
        if ($argumentPattern === null) {
            // A name-only rule; the name matched.
            return true;
        }

        // A DECLARATION IS NOT A CALL WITH MISSING ARGUMENTS, and this branch is
        // the bundle's central design decision: an argument-scoped rule does not
        // refuse a bare declaration, for any action.
        //
        // Both answers are defensible and this one is chosen on cost. Refusing
        // would mean a single `Deny Bash(rm -rf *)` in a user's config makes
        // EVERY workflow stage and agent preset that declares `Bash` unusable —
        // an over-block whose only fix is deleting the deny rule, and a security
        // control that gets deleted protects nothing. Not refusing leaves a
        // declaration through that a real call may still be denied for, which is
        // acceptable precisely because that per-call denial NOW WORKS: before
        // this class was rewritten it did not, and the same choice would have
        // been a fail-open. It also makes {@see PermissionGate::refuses()}'s
        // long-standing claim — "argument-sensitive rules cannot match a
        // declaration; left to the call site that has them" — true BY
        // CONSTRUCTION rather than by the accident of a broken matcher, and it
        // matches how the unconditional `rm -rf /` breaker already behaves on a
        // declaration for the identical reason.
        if (!$argumentsKnown) {
            return false;
        }

        $subject = self::patternSubject($call);
        if ($subject === null) {
            // UNKNOWABLE SUBJECT — an unmapped tool (`doctor`, any `mcp__*`), or
            // a mapped one whose subject argument is absent or not a string.
            // The class doc-block's asymmetry decides it: a restrictive rule
            // fires (fail closed, over-blocking that tool), a permissive one
            // does not (fail closed, falling through to the mode evaluator
            // rather than granting on a value nobody read).
            return $this->action !== PermissionAction::Allow;
        }

        return $this->matchesSubject(
            $subject,
            $argumentPattern,
            $call->name,
            $projectRoot === '' ? null : $projectRoot,
            $call->arguments,
        );
    }

    /**
     * Does this rule's tool-name half bind this call?
     *
     * Exact glob first — a rule naming the tool the call arrives as binds it
     * like it always has. Then the SHELL PROXY, mirroring
     * {@see matchesPatch()}'s `$named` derivation for a second family: every
     * member of {@see SHELL_SUBJECT_TOOLS} runs its `command` through the same
     * `/bin/sh -c`, so a RESTRICTIVE rule (`Deny`/`Ask`) naming ANY member of
     * that list binds calls to EVERY member, in either direction. `Bash(rm *)`
     * denied the shell, not the tool labelled `Bash`; letting the model reach
     * the same shell through the interactive driver was the second door this
     * class's own history calls a deny that denies nothing (measured before
     * this branch: `new PermissionRule('Bash(rm *)', Deny)` did NOT match
     * `PtyRun{command: "rm foo"}`, so under `bypass-permissions` the string
     * denied `Bash` and Allowed the identical `PtyRun` call).
     *
     * An `Allow` is NOT carried over, for the same two reasons the patch proxy
     * states them: a grant covers what it names — and the fail-closed law at
     * the top of this class says permissive rules fire only on the reading the
     * user spelled out. Permission WIDENING must stay explicit: `Allow
     * Bash(ls *)` is a statement about the plain tool, and a tool that paints
     * an interactive screen under the same string is a bigger grant than the
     * glob's author agreed to. A user who wants both writes both.
     *
     * The proxy never reaches outside the list: a restrictive `Edit(.env)`
     * still cannot bind a `PtyRun` call — different subject, different
     * capability. And the call's OWN subject is what gets matched, via the
     * unchanged extraction path below, so the rule's argument glob is
     * evaluated against the target call's `command` through
     * {@see matchesShellSubject()} with all of its segment readings.
     */
    private function namesCall(ToolCall $call): bool
    {
        $namePattern = $this->toolNamePattern();

        if (self::matchesToolName($namePattern, $call->name)) {
            return true;
        }

        // AN EXACT ALLOW SEES THROUGH THE DEFERRED SPELLING. `Allow
        // mcp__git__commit` names ONE tool; whether that server rides
        // first-class or the schema floor defers it and the model reaches it
        // as `mcp_call{server: git, tool: commit}` is the host's routing
        // choice, not a second capability the user never granted. The call's
        // arguments spell the named tool EXACTLY, which is what keeps the
        // translation narrow: a GLOB allow (`Allow mcp__git__*`, `Allow
        // mcp__*`) is a reading over a family, and permissive rules fire
        // only on the reading the user spelled out — the glob is not
        // re-derived from the arguments. A bare `Allow mcp_call` names the
        // dispatcher and translates neither way, and an argument-scoped
        // allow (`mcp__git__commit(x)`) keeps its argument half — mcp tools
        // map no subject, so the exact leg above is its only door.
        if ($this->action === PermissionAction::Allow
            && $call->name === \SugarCraft\Code\Tools\BuiltIn\McpCallTool::NAME
            && $this->argumentPattern() === null) {
            $wire = \SugarCraft\Code\Tools\McpToolBridge::dispatchedWireName($call->arguments);

            if ($wire !== null && $namePattern === $wire) {
                return true;
            }
        }

        if ($this->action === PermissionAction::Allow) {
            return false;
        }

        // MCP-7 parity leg — the dispatcher and the wire spelling are ONE
        // capability seen twice, never twice granted. A server is either
        // bridged (`mcp__server__tool` first-class) or dispatched (reached as
        // `mcp_call` with `server`/`tool` arguments); when the schema floor
        // defers a server, a `Deny mcp__server__tool` the user wrote for the
        // bridged world must still bind the deferred one, and a
        // `Deny mcp_call` must bind the bridged tools a `eager: true` server
        // kept first-class. Like the shell proxy below, translation stays
        // narrow on the permissive side (fix-1017 doctrine: a grant covers
        // what it names): the ONLY Allow this leg reads through is the exact
        // argument-free wire name handled above the blanket Allow return —
        // globs and bare `Allow mcp_call` keep their literal spelling.
        if ($call->name === \SugarCraft\Code\Tools\BuiltIn\McpCallTool::NAME) {
            $wire = \SugarCraft\Code\Tools\McpToolBridge::dispatchedWireName($call->arguments);
            if ($wire !== null && self::matchesToolName($namePattern, $wire)) {
                return true;
            }
        } elseif (str_starts_with($call->name, \SugarCraft\Code\Tools\McpToolBridge::NAME_PREFIX)
            && self::matchesToolName($namePattern, \SugarCraft\Code\Tools\BuiltIn\McpCallTool::NAME)) {
            return true;
        }

        if (!in_array($call->name, self::SHELL_SUBJECT_TOOLS, true)) {
            return false;
        }

        foreach (self::SHELL_SUBJECT_TOOLS as $sibling) {
            if ($sibling !== $call->name && self::matchesToolName($namePattern, $sibling)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The one tool whose subject is SEVERAL paths: `ApplyPatch` (roadmap
     * 3.I-3) adds, changes, moves and deletes every file its patch names.
     */
    private const PATCH_TOOL = 'ApplyPatch';

    /**
     * The tools whose RESTRICTIVE rules also bind a patch. A patch is an
     * `Edit` and a `Write` by another name, so `Deny Edit(.env)` that let
     * `ApplyPatch` rewrite `.env` would be a deny with a second door.
     *
     * @var list<string>
     */
    private const PATCH_PROXY_TOOLS = ['Edit', 'Write'];

    /**
     * Does this rule match an `ApplyPatch` call?
     *
     * Two ways in. A rule naming `ApplyPatch` itself (`Deny ApplyPatch`,
     * `Allow ApplyPatch(src/*)`) binds it like any tool, its argument glob
     * read against each path. A restrictive rule naming `Edit` or `Write`
     * ({@see PATCH_PROXY_TOOLS}) binds it too, name-only or by path: the
     * patch writes files, and the user's `Deny Edit(.env)` is a statement
     * about `.env`, not about which tool spells the write. An `Allow` for
     * `Edit`/`Write` is NOT carried over — a grant covers what it names,
     * and a patch can also delete and move, which neither of them can.
     *
     * The class doc-block's asymmetry over the path list: a restrictive rule
     * fires when ANY path matches, an `Allow` only when EVERY path does. A
     * patch whose paths do not parse is an unknowable subject — a restrictive
     * argument-scoped rule fires (fail closed), a grant does not.
     */
    private function matchesPatch(ToolCall $call, bool $argumentsKnown, ?string $projectRoot): bool
    {
        $namePattern = $this->toolNamePattern();
        $named = self::matchesToolName($namePattern, self::PATCH_TOOL);
        if (!$named && $this->action !== PermissionAction::Allow) {
            foreach (self::PATCH_PROXY_TOOLS as $proxy) {
                if (self::matchesToolName($namePattern, $proxy)) {
                    $named = true;
                    break;
                }
            }
        }
        if (!$named) {
            return false;
        }

        $argumentPattern = $this->argumentPattern();
        if ($argumentPattern === null) {
            return true;
        }
        if (!$argumentsKnown) {
            return false;
        }

        $paths = PatchParser::paths($call->arguments['patch'] ?? null);
        if ($paths === null || $paths === []) {
            return $this->action !== PermissionAction::Allow;
        }

        foreach ($paths as $path) {
            $hit = $this->matchesPathSubject($path, $argumentPattern, $projectRoot);
            if ($this->action === PermissionAction::Allow && !$hit) {
                return false;
            }
            if ($this->action !== PermissionAction::Allow && $hit) {
                return true;
            }
        }

        return $this->action === PermissionAction::Allow;
    }

    /**
     * @param array<string,mixed> $arguments
     */
    private static function exceedsCeiling(string $subject, string $toolName, array $arguments): bool
    {
        if (strlen($subject) > self::FNMATCH_CEILING) {
            return true;
        }
        if (in_array($toolName, self::SHELL_SUBJECT_TOOLS, true)) {
            foreach (ShellSubjectTools::stepTexts($toolName, $arguments) as $step) {
                if (strlen($step) > self::FNMATCH_CEILING) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Match one subject string against the argument glob.
     *
     * THREE SUBJECT KINDS, dispatched on the tool name rather than on a bool,
     * because there are now three answers and a bool can only carry two:
     * shell text ({@see SHELL_SUBJECT_TOOLS}), a filesystem path
     * ({@see PATH_SUBJECT_TOOLS}), and everything else — a url, a search query,
     * a skill name — which is one opaque value and is matched literally after
     * whitespace normalisation.
     *
     * Whitespace is normalised — trimmed, and internal runs collapsed to one
     * space — in all three, so `rm   -rf  x` cannot walk past `rm -rf *`. That
     * widens every action's matching equally and is therefore safe in the
     * restrictive direction and, for `Allow`, a grant the user already spelled
     * out with single spaces; the alternative was a deny defeated by a double
     * space. The cost, stated because it is real and applies to paths too: a
     * file whose name genuinely contains a double space is matched under its
     * single-spaced spelling. That direction is safe for both actions — a deny
     * over-blocks, and an `Allow` written with the real double space simply
     * fails to fire — but it is a coercion, not an identity.
     */
    private function matchesSubject(
        string $subject,
        string $argumentPattern,
        string $toolName,
        ?string $projectRoot,
        array $arguments = [],
    ): bool {
        // A subject past fnmatch()'s ceiling cannot be consulted, and "a guard
        // that cannot be consulted has not allowed anything": Deny/Ask match
        // (a 5 KB `rm -rf ...` must not slip a `Deny Bash(rm *)`), Allow falls
        // through to the ask. Step texts (PtyRun keystrokes) count too.
        if ($this->action !== PermissionAction::Allow && self::exceedsCeiling($subject, $toolName, $arguments)) {
            return true;
        }

        if (in_array($toolName, self::SHELL_SUBJECT_TOOLS, true)) {
            // ISS-001 (crush-review-1014): a `PtyRun` step is a keystroke typed
            // INTO the terminal this rule's subject just started — `vim` under
            // `Allow Bash(vim *)` driven to `:!/bin/sh` was the hole. When step
            // texts exist they join the judgement: a RESTRICTIVE rule fires if
            // ANY judged text matches (over-blocking is the safe direction for
            // Deny/Ask, exactly like matchesShellSubject()'s union readings);
            // an ALLOW rule must cover EVERY judged text, because a grant for
            // the command alone never spoke for the keystrokes. Bash has no
            // steps, so its path stays byte-identical.
            $steps = ShellSubjectTools::stepTexts($toolName, $arguments);
            if ($steps === []) {
                return $this->matchesShellSubject($subject, $argumentPattern);
            }
            if ($this->action !== PermissionAction::Allow) {
                foreach (array_merge([$subject], $steps) as $text) {
                    if ($this->matchesShellSubject($text, $argumentPattern)) {
                        return true;
                    }
                }

                return false;
            }
            // The Enter key is a CR, and the terminal hands it on as a newline.
            foreach ([$subject, ...str_replace("\r", "\n", $steps)] as $text) {
                if (!$this->matchesShellSubject($text, $argumentPattern)) {
                    return false;
                }
            }

            return true;
        }

        if (in_array($toolName, self::PATH_SUBJECT_TOOLS, true)) {
            return $this->matchesPathSubject($subject, $argumentPattern, $projectRoot);
        }

        if ($toolName === 'WebFetch' && str_starts_with($argumentPattern, self::DOMAIN_PREFIX)) {
            return $this->matchesFetchDomain($subject, substr($argumentPattern, strlen(self::DOMAIN_PREFIX)));
        }

        return self::glob($argumentPattern, self::collapseWhitespace($subject));
    }

    /**
     * The `domain:` form of a `WebFetch` argument pattern —
     * `WebFetch(domain:github.com)`, Claude Code's spelling, which
     * {@see \SugarCraft\Code\Agents\ForeignAgentPresetRegistry} already
     * passes through from imported presets byte-identically.
     */
    private const DOMAIN_PREFIX = 'domain:';

    /**
     * Match a `WebFetch` URL's HOST against a `domain:` pattern (audit F-P6).
     *
     * WHY A HOST AND NOT THE URL GLOB: once `WebFetch` left the read-only
     * class, a user who trusts a site needs a way to say so, and a glob over
     * the whole URL is the wrong instrument for a grant —
     * `Allow WebFetch(https://github.com*)` also grants
     * `https://github.com.evil.example/` and `https://github.com@evil.example/`,
     * both of which dial `evil.example`, and even the slash-anchored spelling
     * is safe only while the glob and the URL parser agree on where a host
     * ends. A grant must not depend on that, so the host is read by
     * {@see FetchTarget}, the same parse the tool dials.
     *
     * The class doc-block's asymmetry again, twice:
     * - an UNPARSEABLE url (the tool would refuse it too) is an unknowable
     *   subject: a restrictive rule fires, a grant does not;
     * - a restrictive rule covers subdomains, a grant only what it spells —
     *   see {@see FetchTarget::matchesDomain()}.
     */
    private function matchesFetchDomain(string $url, string $domainPattern): bool
    {
        $target = FetchTarget::fromUrl(trim($url));
        if ($target === null) {
            return $this->action !== PermissionAction::Allow;
        }

        return $target->matchesDomain($domainPattern, includeSubdomains: $this->action !== PermissionAction::Allow);
    }

    /**
     * Match a SHELL subject: the whole command, and each command in a chain.
     *
     * The class doc-block's asymmetry decides the shape — union for
     * `Deny`/`Ask`, intersection for `Allow` — and the two arms read the
     * command differently because they fail in opposite directions.
     *
     * SPLIT FIRST, COLLAPSE PER SEGMENT, and that ORDER is the fix rather than
     * an implementation detail: collapsing whitespace before splitting turned
     * every newline into a space, so `echo hi\nrm -rf x` reached the matcher as
     * one command beginning `echo` and walked past `Deny Bash(rm -rf *)`.
     */
    private function matchesShellSubject(string $subject, string $argumentPattern): bool
    {
        $parsed = ShellWords::parse($subject);

        if ($this->action === PermissionAction::Allow) {
            return self::allowCoversShellSubject($parsed, $argumentPattern);
        }

        // UNION for the restrictive actions: ANY reading of ANY segment. The
        // whole-command reading is kept (unlike the Allow arm) because for a
        // deny a greedy `*` erring towards MORE matches is the safe direction,
        // and it is what makes a pattern that spans a separator
        // (`Deny Bash(* && rm *)`) work at all — a pattern no single segment
        // can match, since the split removed the `&&` it is written around.
        //
        // The raw `[;&|\r\n]` split is kept beside the quote-aware one because
        // it is the reading that still works when the line does NOT parse
        // (`ShellWords::$complete` false), and because over-splitting a quoted
        // `;` only ever adds readings — which for a deny is over-blocking, the
        // safe direction. The tokeniser's readings add the quote-removed words
        // (`'rm' -rf x` IS `rm -rf x` to the process) and the per-command
        // source text.
        $readings = [self::collapseWhitespace($subject)];
        foreach (preg_split('/[;&|\r\n]+/', $subject) ?: [] as $segment) {
            $readings[] = self::collapseWhitespace($segment);
        }
        foreach ($parsed->commands as $index => $words) {
            $readings[] = self::collapseWhitespace(implode(' ', $words));
            $readings[] = self::collapseWhitespace($parsed->sources[$index] ?? '');
        }

        // A compound statement's body commands open with its keywords
        // (`do wc -l x`, `then rm y`): each reading is also tried with a
        // leading run of them removed, so `Deny Bash(rm *)` sees the `rm` a
        // loop runs. Only ever MORE readings — the safe direction here.
        foreach ($readings as $reading) {
            $readings[] = (string) preg_replace('/^(?:(?:do|then|else|elif|if|while|until|time|!|\{)\s+)+/', '', $reading);
        }

        foreach (array_unique($readings) as $reading) {
            if ($reading !== '' && self::glob($argumentPattern, $reading)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The `Allow` arm of {@see matchesShellSubject()}: FAIL CLOSED, so that a
     * grant written as `Bash(git *)` grants `git` commands and nothing the
     * glob's `*` happens to swallow (audit F-P5).
     *
     * Before this, the subject was split on `[;&|\r\n]` alone, and `*` matched
     * whatever stayed inside a segment. Measured under `dont-ask` with
     * `Allow Bash(git *)`: `git log $(python3 -c …)`, ``git log `id` `` and
     * `git log > /home/u/.bashrc` were all ALLOW — a command substitution runs
     * an arbitrary program BEFORE git starts, and a redirection writes a file
     * git never opens, so none of the three is "a git command" in any sense a
     * user granting `git *` meant. Four refusals now, in order:
     *
     * 1. A line {@see ShellWords} cannot parse completely (an unterminated
     *    quote or substitution, a dangling redirection) grants nothing: the
     *    split it would be judged by is a guess.
     * 2. A command / process substitution (`$(`, a backtick, `<(`, `>(`) or a
     *    `${…}` / `$[…]` expansion (which can run a substitution held in a
     *    variable's value) anywhere outside single quotes grants nothing —
     *    single-quoted text is literal, so `git log --format='$(x)'` is fine.
     * 3. A redirection that is not inert ({@see ShellWords::isInertRedirection()}:
     *    `2>/dev/null`, `2>&1` and `< file` are; `> file`, `>> file`, `<>`
     *    and a here-doc are not) grants nothing.
     * 4. EVERY simple command must match the glob — the intersection — split on
     *    UNQUOTED operators only, so `git commit -m "a; b"` is one command (the
     *    regex split made it two and refused it) while `git log && rm x` is
     *    still two and refused.
     *
     * "UNLESS THE RULE EXPLICITLY COVERS IT": refusals 2 and 3 are lifted for a
     * construct whose own operator text appears in the pattern — a user who
     * writes `Allow Bash(git log > /tmp/*)` or `Allow Bash(echo $(date))` asked
     * for exactly that. The segments are then matched against their RAW source
     * only, because the quote-removed word list has the redirection removed
     * and the quotes stripped: matched against it, `git log '>' /tmp/x 2> f`
     * would read `git log > /tmp/x` and grant the real `2> f` on the strength
     * of a quoted literal. Without such a construct either reading may grant —
     * the words (`'git' log` IS `git log`) or the source (`git commit -m "*"`
     * is a pattern written with quotes) — since both then describe one plain
     * program invocation and differ only in quoting.
     *
     * The honest limit: this is per RULE. `Allow Bash(git *)` plus
     * `Allow Bash(grep *)` does not grant `git log | grep x`, because rules are
     * first-match-wins and no one rule covers both commands; spell such a
     * pipeline as its own rule — which {@see allowCoversShellStructure()}
     * matches segment by segment. (A session's remembered grants, which only
     * ever answer an `Ask`, may cover a line part by part:
     * {@see SessionPermissionMemo::coversBySegments()}.)
     */
    private static function allowCoversShellSubject(ShellWords $parsed, string $argumentPattern): bool
    {
        if (!$parsed->complete || $parsed->commands === []) {
            return false;
        }

        $structured = self::allowCoversShellStructure($parsed, $argumentPattern);
        if ($structured !== null) {
            return $structured;
        }

        $rawOnly = false;
        foreach ([...$parsed->substitutions, ...$parsed->parameterExpansions] as $opener) {
            if ($opener === '((' && $argumentPattern === '*') {
                continue; // arithmetic is no command of another name to a grant on all of them
            }
            if (!str_contains($argumentPattern, $opener)) {
                return false;
            }
            $rawOnly = true;
        }
        foreach ($parsed->redirections as $redirection) {
            if (ShellWords::isInertRedirection($redirection)) {
                continue;
            }
            if (!str_contains($argumentPattern, $redirection['op'])) {
                return false;
            }
            $rawOnly = true;
        }

        foreach ($parsed->commands as $index => $words) {
            $source = self::collapseWhitespace($parsed->sources[$index] ?? '');
            if ($source !== '' && self::glob($argumentPattern, $source)) {
                continue;
            }
            $dequoted = self::collapseWhitespace(implode(' ', $words));
            if (!$rawOnly && $dequoted !== '' && self::glob($argumentPattern, $dequoted)) {
                continue;
            }

            return false;
        }

        return true;
    }

    /**
     * Control operators a STRUCTURED `Allow` pattern may be written around
     * ({@see allowCoversShellStructure()}). A background `&`, `|&`, a newline,
     * a subshell's parentheses and `;;` are not among them: a pattern spelling
     * one of those is matched the per-segment way, which no such line passes.
     */
    private const STRUCTURE_OPERATORS = ['|', '&&', '||', ';'];

    /**
     * The `Allow` arm for a pattern that is itself a pipeline or chain —
     * `Bash(sed * | sort * | uniq *)`, `Bash(git add * && git commit *)` —
     * or null when the pattern is one simple command (the per-segment rule of
     * {@see allowCoversShellSubject()} applies).
     *
     * Such a pattern used to grant NOTHING: every command of the line was
     * matched against the whole pattern, and no single command can match text
     * written around a separator. It is what "always" remembers for a
     * compound command ({@see SessionPermissionMemo::patternsFor()}), so it is
     * matched by STRUCTURE, failing closed:
     *
     * - the pattern splits ({@see ShellWords}, unquoted operators only) into
     *   N segments joined by `|` `&&` `||` `;`, and the line must split into
     *   exactly N commands joined by the SAME operators in the same order —
     *   `a | b` is not `a && b`, `a; b` is not covered by `a && b`, and a
     *   newline, `&` or subshell in the line matches no structured pattern;
     * - a substitution or `${…}` expansion anywhere, or a writing redirection
     *   on a command whose segment pattern does not spell that operator,
     *   grants nothing — the refusals the per-segment rule makes;
     * - command i must match segment i, by its source or (without a spelled
     *   construct) its quote-removed words, and a segment written `prog *`
     *   also matches `prog` with no arguments at all.
     *
     * Restrictive rules never come here: a `Deny`/`Ask` keeps its union over
     * every reading ({@see matchesShellSubject()}).
     */
    private static function allowCoversShellStructure(ShellWords $parsed, string $argumentPattern): ?bool
    {
        $pattern = ShellWords::parse($argumentPattern);
        if ($pattern->operators === []) {
            return null;
        }
        foreach ($pattern->operators as $operator) {
            if (!in_array($operator, self::STRUCTURE_OPERATORS, true)) {
                return null;
            }
        }
        $segments = $pattern->sources;
        if (!$pattern->complete || \count($segments) !== \count($pattern->operators) + 1
            || \count($pattern->commands) !== \count($segments)) {
            return false;
        }

        if ($parsed->operators !== $pattern->operators
            || \count($parsed->commands) !== \count($segments)
            || \count($parsed->sources) !== \count($segments)) {
            return false;
        }

        foreach ([...$parsed->substitutions, ...$parsed->parameterExpansions] as $opener) {
            if (!str_contains($argumentPattern, $opener)) {
                return false;
            }
        }

        foreach ($segments as $index => $segment) {
            $segment = self::collapseWhitespace($segment);
            $rawOnly = $parsed->substitutions !== [] || $parsed->parameterExpansions !== [];
            foreach ($parsed->redirections as $redirection) {
                if ($redirection['command'] !== $index || ShellWords::isInertRedirection($redirection)) {
                    continue;
                }
                // The operator AND its target must be spelled: `sort * > out.txt`
                // must not let the `*` swallow a second `> ~/.bashrc`.
                if (!str_contains($segment, $redirection['op'])
                    || !str_contains($segment, (string) $redirection['target'])) {
                    return false;
                }
                $rawOnly = true;
            }

            $readings = [self::collapseWhitespace($parsed->sources[$index])];
            if (!$rawOnly) {
                $readings[] = self::collapseWhitespace(implode(' ', $parsed->commands[$index]));
            }
            if (!self::segmentMatches($segment, $readings)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether one reading of a command matches one segment of a structured
     * pattern, where `prog *` covers `prog` with no arguments too.
     *
     * @param list<string> $readings
     */
    private static function segmentMatches(string $segment, array $readings): bool
    {
        $bare = str_ends_with($segment, ' *') ? substr($segment, 0, -2) : null;
        foreach ($readings as $reading) {
            if ($reading === '') {
                continue;
            }
            if (self::glob($segment, $reading) || ($bare !== null && $bare !== '' && self::glob($bare, $reading))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Match a PATH subject.
     *
     * THREE STEPS THAT ARE NOT THE SAME KIND OF THING, and keeping them apart is
     * what lets each go only where it is safe:
     *
     * 1. LEXICAL NORMALISATION of both the pattern and the subject
     *    ({@see normalisePath()}). This maps different spellings of the SAME
     *    path onto one — `./x`, `x`, `.//x` and `a/../x` are one file by
     *    definition, not by policy — so it applies to `Allow` as well. It is
     *    not a widening; it is the removal of a distinction that was never
     *    real. It is also what closes the embarrassment in this class's own
     *    advertised example: `Deny Read(./.env)` used to miss `.env`, and `.env`
     *    is the spelling a model actually emits.
     *
     * 2. THE DEPTH READING, restrictive actions only: a RELATIVE pattern also
     *    matches at any depth, so `Deny Read(.env)` covers
     *    `/home/u/proj/.env`. This one DOES map different paths together, so it
     *    is a widening, and the class doc-block's asymmetry decides where a
     *    widening may go — a union reading for `Deny`/`Ask`, never for `Allow`.
     *    Without the split, `Allow Read(.env)` would have granted `/etc/.env`.
     *    An ABSOLUTE pattern is excluded because the user anchored it
     *    themselves; reading `/etc/passwd` as "any `etc/passwd` at any depth"
     *    would be inventing an intent the leading `/` denies.
     *
     * 3. THE TOOL'S OWN READING, only when a root is supplied (audit F-J3).
     *    The tools resolve a relative path against `--root` and then open
     *    whatever the filesystem says it names
     *    ({@see \SugarCraft\Code\Tools\PathJail::resolve()}), so steps 1-2
     *    alone judged a string the tool never opens: with
     *    `Deny Read(/proj/secret.txt)`, `secret.txt` and `./secret.txt` were
     *    ALLOWED (measured), and so was a symlink `notes -> secret.txt` under
     *    any path deny at all. The extra spellings are the call anchored at the
     *    root, and where it really lands on disk — {@see resolvedPathSpellings()},
     *    the same realpath-or-realpath(parent) move as
     *    {@see \SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook}.
     *
     * WHY THIS NOW TOUCHES THE FILESYSTEM, when this block used to promise it
     * never would. The promise rested on two worries — a decision that depends
     * on the process's cwd, and a gate racing the tool it gates — and neither
     * survives contact with the alternative. The root is passed in, not read
     * from `getcwd()` (a RELATIVE root is resolved the way the tool resolves
     * it, which is against the cwd — mirroring the tool is the point), and no
     * root means no resolution, so a root-less caller decides exactly as
     * before. The race is real but one-sided: it can only make the gate judge a
     * spelling the tool then does not open, and the tool's own jail resolves
     * again at use. Against that, a deny that a symlink defeats is not a rule
     * about the FILE — it is a rule about one of the file's names, and the
     * model picks the name.
     *
     * THE ASYMMETRY, applied to the new spellings:
     *
     * - `Deny` / `Ask` fire on the UNION — any lexical spelling, any resolved
     *   one, each with the depth reading. Over-blocking (a deny catching a
     *   symlink the user did not think of) is the safe direction.
     * - `Allow` fires on the INTERSECTION: a lexical spelling (the call's own,
     *   or the call anchored at the root, so `Allow Write(/proj/src/*)` covers
     *   `src/a.php`, or an absolute call counted from the root, so
     *   `Allow Write(src/*)` covers `/proj/src/a.php`) must match AND a
     *   resolved spelling must match too. So a
     *   symlink cannot LAUNDER a grant — `src/link -> /etc/passwd` passes the
     *   lexical half of `Allow Write(/proj/src/*)` and fails the resolved half,
     *   and falls through to the mode. The cost, stated because it is real: a
     *   symlink inside an allowed tree whose target lies outside it is no
     *   longer granted by the rule, even when the user meant it to be; it gets
     *   the mode's answer (usually a prompt) instead. The resolved half also
     *   uses only the absolute real path, the real path re-spelled under the
     *   root as the caller wrote it, and the root-relative remainder — never
     *   the depth reading — so it narrows and never widens.
     */
    private function matchesPathSubject(string $subject, string $argumentPattern, ?string $projectRoot): bool
    {
        $pattern = self::normalisePath($argumentPattern);
        $lexical = self::normalisePath(self::collapseWhitespace($subject));

        if ($projectRoot === null) {
            return $this->matchesAnyPathSpelling($pattern, [$lexical]);
        }

        $lexicalSpellings = [$lexical];
        if (!str_starts_with($lexical, '/')) {
            $lexicalSpellings[] = self::normalisePath($projectRoot . '/' . $lexical);
        } else {
            foreach ([$projectRoot, (string) @realpath($projectRoot)] as $root) {
                $below = rtrim(self::normalisePath($root), '/') . '/';
                if ($root !== '' && str_starts_with($lexical, $below)) {
                    $lexicalSpellings[] = substr($lexical, \strlen($below));
                }
            }
        }
        $resolvedSpellings = self::resolvedPathSpellings($subject, $projectRoot);

        if ($this->action === PermissionAction::Allow) {
            return $this->matchesAnyPathSpelling($pattern, $lexicalSpellings)
                && $this->matchesAnyPathSpelling($pattern, $resolvedSpellings);
        }

        return $this->matchesAnyPathSpelling($pattern, [...$lexicalSpellings, ...$resolvedSpellings]);
    }

    /**
     * Does ANY spelling match — exactly, or (restrictive action, relative
     * pattern) at any depth? Step 2 of {@see matchesPathSubject()}, applied
     * per spelling.
     *
     * @param list<string> $spellings normalised path spellings
     */
    private function matchesAnyPathSpelling(string $pattern, array $spellings): bool
    {
        $depth = $this->action !== PermissionAction::Allow && !str_starts_with($pattern, '/');

        foreach (array_unique($spellings) as $spelling) {
            if (self::glob($pattern, $spelling)) {
                return true;
            }
            if (!$depth) {
                continue;
            }
            foreach (self::trailingPathSuffixes($spelling) as $suffix) {
                if (self::glob($pattern, $suffix)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Where the TOOL will land for this subject, spelled every way a pattern
     * might name it: the absolute real path, and — when it lies inside the
     * root — the same path re-spelled under the root AS THE CALLER WROTE IT,
     * plus the root-relative remainder.
     *
     * The re-spelling is what keeps a symlinked root working: with `--root
     * /home/u/proj` where `proj -> /srv/proj`, the real path of `secret.txt` is
     * `/srv/proj/secret.txt`, while the user wrote their deny as
     * `Read(/home/u/proj/secret.txt)` — so the real path alone would miss it.
     *
     * Anchored at the REAL root exactly as {@see \SugarCraft\Code\Tools\PathJail::resolve()}
     * anchors it. Returns nothing for a value no filesystem call can take (a
     * NUL byte), which leaves a deny with its lexical spellings and an `Allow`
     * with no resolved half — no grant, the fail-closed direction.
     *
     * @return list<string>
     */
    private static function resolvedPathSpellings(string $subject, string $projectRoot): array
    {
        if (str_contains($subject, "\0") || str_contains($projectRoot, "\0")) {
            return [];
        }

        $rootAbsolute = str_starts_with($projectRoot, '/')
            ? $projectRoot
            : (getcwd() ?: '') . '/' . $projectRoot;
        $rootReal = self::resolveOnDisk($rootAbsolute);

        $resolved = self::resolveOnDisk(
            str_starts_with($subject, '/') ? $subject : $rootReal . '/' . $subject,
        );
        $spellings = [$resolved];

        $prefix = rtrim($rootReal, '/') . '/';
        if ($resolved === $rootReal || str_starts_with($resolved, $prefix)) {
            $relative = $resolved === $rootReal ? '' : substr($resolved, strlen($prefix));
            $spellings[] = self::normalisePath($projectRoot . '/' . $relative);
            $spellings[] = $relative;
        }

        return $spellings;
    }

    /**
     * The canonical absolute path an ABSOLUTE path names, whether or not the
     * leaf (or several trailing segments) exists yet.
     *
     * `realpath()` when it answers; otherwise the nearest existing ancestor is
     * canonicalised and the missing remainder re-attached lexically — the walk
     * {@see \SugarCraft\Code\Tools\PathJail::resolveForCreate()} does for a
     * `Write` into a directory that does not exist yet. A DANGLING symlink on
     * the way is followed to its target (a `Write` through it creates the
     * target, so the target is what the write is about), bounded by the
     * kernel's own `MAXSYMLINKS` so a link loop terminates.
     */
    private static function resolveOnDisk(string $absolute, int $hops = 0): string
    {
        $real = realpath($absolute);
        if ($real !== false) {
            return $real;
        }

        $tail = [];
        $probe = $absolute;
        while (true) {
            if ($hops < self::MAX_SYMLINK_HOPS && is_link($probe)) {
                $target = readlink($probe);
                if ($target !== false) {
                    $base = str_starts_with($target, '/') ? $target : dirname($probe) . '/' . $target;

                    return self::resolveOnDisk(
                        $tail === [] ? $base : $base . '/' . implode('/', array_reverse($tail)),
                        $hops + 1,
                    );
                }
            }

            $parent = dirname($probe);
            if ($parent === $probe) {
                return self::normalisePath($probe . '/' . implode('/', array_reverse($tail)));
            }

            $tail[] = basename($probe);
            $probe = $parent;

            $real = realpath($probe);
            if ($real !== false) {
                // The remainder may still hold `..`; normalising it lexically is
                // sound here because it is applied on top of a REAL path, which
                // has no symlink left for a `..` to climb out of.
                return self::normalisePath($real . '/' . implode('/', array_reverse($tail)));
            }
        }
    }

    /**
     * Resolve `.`, `..`, `//` and a leading `./` LEXICALLY, preserving whether
     * the path was absolute.
     *
     * Applied to the PATTERN as well as to the subject, which is the only way
     * the two can be compared at all: normalising one side would make
     * `Read(./.env)` unable to match its own normalised subject. Glob
     * metacharacters survive because they never appear as a whole segment that
     * this function removes — `secrets/*` normalises to `secrets/*`.
     *
     * A leading `..` on a relative path is KEPT (`../x` cannot be resolved
     * without a cwd, and this function has none), and a `..` that would climb
     * above `/` on an absolute path is dropped, since there is nothing above it.
     */
    private static function normalisePath(string $value): string
    {
        $absolute = str_starts_with($value, '/');
        $out = [];

        foreach (explode('/', $value) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($out !== [] && end($out) !== '..') {
                    array_pop($out);

                    continue;
                }

                if ($absolute) {
                    continue;
                }

                $out[] = '..';

                continue;
            }

            $out[] = $segment;
        }

        return ($absolute ? '/' : '') . implode('/', $out);
    }

    /**
     * Every SEGMENT-ALIGNED trailing suffix of a normalised path, shortest
     * spelling last, excluding the whole path (the caller already tried that).
     *
     * Segment-aligned rather than substring: `/x/notes.env` must not be read as
     * containing `.env`, or `Deny Read(.env)` would over-block every file whose
     * name merely ends that way. That is the difference between "the same file
     * spelled differently" and "a different file".
     *
     * @return list<string>
     */
    private static function trailingPathSuffixes(string $path): array
    {
        $segments = explode('/', ltrim($path, '/'));
        $suffixes = [];

        for ($i = 1, $count = count($segments); $i < $count; ++$i) {
            $suffixes[] = implode('/', array_slice($segments, $i));
        }

        return $suffixes;
    }

    private static function collapseWhitespace(string $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $value));
    }
    /**
     * Translate Claude Code's documented `(prefix:*)` rule tail into this
     * product's native prefix form: `Bash(rm:*)` becomes `Bash(rm *)`
     * (ISS-012). Accepted here by the grammar yet matched by NOTHING — the
     * colon is not a separator any subject matcher reads — so a settings
     * file migrated from Claude silently denied nothing.
     *
     * ONLY the `:*` tail is touched. Every other shape passes through
     * byte-identically, including `WebFetch(domain:github.com)` (a colon
     * with no `*` tail — matched natively against the url's host) and
     * already-native `Bash(git *)`. This is a boundary translation, not a
     * general dialect parser: {@see \SugarCraft\Code\Agents\ForeignAgentPresetRegistry}
     * applies the same one at preset-import time, and a settings file is
     * read by {@see \SugarCraft\Code\Cli\Bootstrap::permissionRules()}
     * instead of the registry, so the translation lives beside the grammar
     * both readers share.
     */
    public static function fromClaudePrefixDialect(string $pattern): string
    {
        $translated = preg_replace('/\(([^()]*):\*\)$/', '($1 *)', $pattern, 1);

        return is_string($translated) ? $translated : $pattern;
    }

    /**
     * The same translation without a loss: Claude's `Bash(git push:*)` also
     * covers `git push` with nothing after it, which `Bash(git push *)` does
     * not, so a prefix of a shell command becomes two patterns. A `deny` with
     * the second alone would leave the plain command open.
     *
     * @return non-empty-list<string>
     */
    public static function fromClaudePrefix(string $pattern): array
    {
        $withArguments = self::fromClaudePrefixDialect($pattern);

        return $withArguments !== $pattern && preg_match('/^Bash\(([^()]*[^()* ][^()]*):\*\)$/D', $pattern, $parts) === 1
            ? ["Bash({$parts[1]})", $withArguments]
            : [$withArguments];
    }
}