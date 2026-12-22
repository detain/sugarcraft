<?php

declare(strict_types=1);

namespace SugarCraft\Code\Cli;

/**
 * Immutable value-object returned by {@see ArgvParser::parse()}.
 * All fields are readonly — use ArgvParser::parse() to construct.
 */
final readonly class ParsedArgs
{
    /**
     * Mirrors {@see NonInteractive::FORMAT_TEXT} — duplicated as a literal
     * (rather than referencing the constant directly) so this file has no
     * compile-time dependency on NonInteractive; the values are kept in
     * sync by {@see ArgvParserTest::testOutputFormatDefaultsToText()}.
     */
    public const DEFAULT_OUTPUT_FORMAT = 'text';

    /**
     * Every value `--output-format` accepts, in help-text order. Mirrors
     * {@see NonInteractive::FORMAT_TEXT}, {@see NonInteractive::FORMAT_JSON}
     * and {@see NonInteractive::FORMAT_STREAM_JSON}
     * as literals for the same no-compile-time-dependency reason as
     * {@see self::DEFAULT_OUTPUT_FORMAT}; kept in sync by
     * {@see ArgvParserTest::testOutputFormatsMirrorNonInteractiveConstants()}.
     *
     * Matched CASE-SENSITIVELY by {@see ArgvParser::parse()} -- see the
     * comment at that check for why.
     *
     * @var list<string>
     */
    public const OUTPUT_FORMATS = ['text', 'json', 'stream-json'];

    /**
     * What piped stdin means when nothing overrides it: {@see
     * NonInteractive::run()} prepends it as context to the one typed
     * prompt. Duplicated as a literal for the same
     * no-compile-time-dependency reason as
     * {@see self::DEFAULT_OUTPUT_FORMAT}.
     */
    public const DEFAULT_INPUT_FORMAT = 'text';

    /**
     * Every value `--input-format` accepts, in help-text order. The
     * input vocabulary is deliberately narrower than the output one —
     * there is no bare-`json` whole-document INPUT mode; the one
     * structured mode mirrors, in the reading direction, the NDJSON
     * event grammar {@see \SugarCraft\Code\Cli\StreamJsonEmitter}
     * writes out, so a driver can feed the same shapes it consumes.
     *
     * Matched CASE-SENSITIVELY by {@see ArgvParser::parse()} — the same
     * law as {@see self::OUTPUT_FORMATS}.
     *
     * @var list<string>
     */
    public const INPUT_FORMATS = ['text', 'stream-json'];

    /**
     * Every subcommand VERB {@see ArgvParser::parse()} recognises, in help-text
     * order. The verb only; each one's own operands (`list`, `delete <id>`,
     * `bash|zsh|fish`) are carried unvalidated in {@see self::$subcommandArgs}
     * and decided by {@see Subcommands}, which owns their messages.
     *
     * The split is deliberate and is the same one {@see
     * ArgvParser::rootError()} and {@see ArgvParser::configError()} already
     * make: `parse()` stays a pure argv->value-object transform with no
     * filesystem access and no per-command semantics, so the class that has to
     * open the session database is also the class that decides what a missing
     * session id means.
     *
     * `run` is NOT in this list. It is the pre-existing alias for `-p` and
     * lives on its own branch in `parse()`, because it takes a PROMPT rather
     * than operands and dispatches to {@see NonInteractive::run()} rather than
     * to {@see Subcommands}.
     *
     * @var list<string>
     */
    public const SUBCOMMANDS = ['acp', 'attach', 'bundles', 'completion', 'config', 'doctor', 'gc', 'import', 'login', 'lsp', 'mcp', 'models', 'permissions', 'self-update', 'serve', 'session', 'usage', 'workflow'];

    /**
     * The flags each subcommand verb owns, keyed by verb: `true` when the flag
     * takes a value (`--limit 5`, `--limit=5`), `false` for a bare switch.
     *
     * SCOPED, not global: {@see ArgvParser::parse()} recognises one of these
     * only once its verb has been seen, so `candy-code session list --all` is
     * a listing of every row while `candy-code --all` is still an unknown
     * option at exit 2. Before this table every `-x` after a verb was recorded
     * as unknown, which is why `session list --archived` could not exist
     * (Appendix P §3.4). The parser only checks the SHAPE (a value flag needs
     * a value); which ACTION a flag applies to is {@see Subcommands}' call,
     * for the reason {@see self::SUBCOMMANDS} gives.
     *
     * @var array<string, array<string, bool>>
     */
    public const SUBCOMMAND_FLAGS = [
        // `config show` (#29): `--sources` names the layer each value came from,
        // `--json` answers as the one contract document.
        'config' => [
            '--json' => false,
            '--sources' => false,
        ],
        // `permissions list` (#29): the gate's rules, as a document with `--json`.
        'permissions' => [
            '--json' => false,
        ],
        // `attach` (roadmap O-8a): the server to attach to, when it is not
        // the one this user's `serve` state directory records.
        'attach' => [
            '--url' => true,
        ],
        // `bundles install` (PLG-2a): where the bundle lands. Bare = the user
        // bundle root; `--project` = `<root>/.candy-code/bundles`; both at once
        // is refused by the verb. Every other `bundles` verb refuses them.
        'bundles' => [
            '--project' => false,
            '--user' => false,
        ],
        // `gc` (gc-cli-1106 B1+B2+B3): storage inspection, per-session fold
        // and reclaim. `-f` is the alias of `--force` and `-n` of `--dry-run`;
        // which ACTION each flag belongs to is
        // {@see Subcommands::GC_ACTION_FLAGS}, not the parser's concern. B2
        // adds the `sessions` fold flags; B3 adds the `purge` family — its
        // filters, its five `--strip-*` row-preservers and its eight
        // `--clean-*` census-follower flags. `--session` is REPEATABLE for
        // `gc` (self::REPEATABLE_SUBCOMMAND_FLAGS): repeats COMMA-JOIN into
        // one string, and `gc purge` splits them back apart.
        'gc' => [
            '--archived' => false,
            '--check' => false,
            '--children' => false,
            '--clean-duplicate-blobs' => false,
            '--clean-expired-tombstones' => false,
            '--clean-imports' => false,
            '--clean-locks' => false,
            '--clean-orphan-events' => false,
            '--clean-orphan-journals' => false,
            '--clean-orphan-usage' => false,
            '--clean-shadows' => false,
            '--clean-shares' => false,
            '-n' => false,
            '--dry-run' => false,
            '-f' => false,
            '--force' => false,
            '--format' => true,
            '--include-named' => false,
            '--incremental' => false,
            '--keep-latest' => true,
            '--larger-than' => true,
            '--limit' => true,
            '--older-than' => true,
            '--session' => true,
            '--sort' => true,
            '--strip-checkpoints' => false,
            '--strip-events' => false,
            '--strip-fts' => false,
            '--strip-journal' => false,
            '--strip-usage' => false,
            '--subagents' => false,
            '--top' => true,
        ],
        // `import` (C-TUI-5.b): `--project` adds the project's own
        // `.claude/settings.json` to the read; `--yes` skips the interactive
        // confirm and lets the verb write. Both bare switches — they name nothing.
        'import' => [
            '--project' => false,
            '--yes' => false,
        ],
        // `login`: `--keychain` keeps the pasted secret in the OS
        // keychain and stores only a `${keychain:<provider>}` reference in the
        // config. A bare switch — it takes nothing, and the verb decides which
        // provider kinds can honour it.
        'login' => [
            '--keychain' => false,
        ],
        // `lsp`: the verb family — `lsp install <language>` and
        // `lsp list` — owns NO flags, so the entry is empty. It is spelled out
        // rather than omitted because the table is the roster of what each
        // verb recognises: an empty map says "the parser knows this verb and
        // nothing after it is a flag", which is the answer a reader of
        // `lsp list --all` needs (unknown option, not silently swallowed).
        'lsp' => [],
        // `mcp` (C-MCP-4.d): `mcp import --write user` is the only value
        // flag the verb family takes. The parser checks the SHAPE (a value
        // follows); WHICH tier is honoured is `Subcommands::mcpImport()`'s
        // judgement — the project tier is never written, so `--write project`
        // is a usage answer the verb gives, not a parse error, and the parser
        // keeps its no-filesystem posture by not knowing the difference.
        'mcp' => [
            '--write' => true,
        ],
        // `serve` (Appendix O §4.7): every flag scoped, none global — a
        // `--port` before the verb is an unknown option, not a server setting.
        // `--allowed-origin`, `--allowed-host` and `--allowed-ips` take a comma-separated list
        // and, unlike every other value flag here, ACCUMULATE across repeats
        // (self::REPEATABLE_SUBCOMMAND_FLAGS). The management actions'
        // flags (`stop --force`, `logs -f`, `token --rotate`; O-4a) share the
        // verb's table; which action each belongs to is `Serve::ACTION_FLAGS`.
        'serve' => [
            '--allow-bypass' => false,
            '--allow-dir-browse' => false,
            '--allow-remote' => false,
            '--allow-root' => false,
            '--allowed-host' => true,
            '--allowed-ips' => true,
            '--allowed-origin' => true,
            '--browse-root' => true,
            '--detach' => false,
            '--follow' => false,
            '--force' => false,
            '--host' => true,
            '--no-dir-browse' => false,
            '--no-web' => false,
            '--parent-pid' => true,
            '--port' => true,
            '--qr' => false,
            '--rotate' => false,
            '--tls-cert' => true,
            '--tls-key' => true,
            '--web-root' => true,
            '-f' => false,
        ],
        // `self-update` (DST-3): a phar-only verb; all switches are bare,
        // and taking --check with either other one is a usage error the verb
        // itself decides. `--allow-unsigned` skips only the pinned-key
        // signature leg (dev/test for a release whose signing has not
        // landed); the sha256 leg is never bypassable.
        'self-update' => [
            '--allow-unsigned' => false,
            '--channel' => true,
            '--check' => false,
            '--rollback' => false,
        ],
        'session' => [
            '--all' => false,
            '--archived' => false,
            '--children' => false,
            '--force' => false,
            // C-SES-7.b: value flags of `session import`. Which action a flag
            // means something to is decided by Subcommands::SESSION_ACTION_FLAGS,
            // not here — the parser only admits them after the verb.
            '--format' => true,
            '--limit' => true,
            '--name' => true,
            '--with-children' => false,
        ],
        // `usage` (C-SES-8.e): the ledger roll-up takes one optional window
        // OPERAND (7|30|all, decided by the verb — the parser never interprets
        // operands) and this one scoped flag naming the session to fold.
        'usage' => [
            '--session' => true,
        ],
        // `workflow` (W-1 native headless verb): `--param k=v` is REPEATABLE
        // (self::REPEATABLE_SUBCOMMAND_FLAGS): repeats COMMA-JOIN into one
        // string, and the verb splits them back apart quote-aware. Which ACTION
        // a flag belongs to is {@see Subcommands::WORKFLOW_ACTION_FLAGS}.
        'workflow' => [
            '--format' => true,
            '--param' => true,
        ],
    ];

    /**
     * The value flags of {@see self::SUBCOMMAND_FLAGS} whose repeats are
     * joined with commas (`--allowed-host a --allowed-host b` is `a,b`)
     * rather than the last one winning: each names a list. `gc --session`
     * joins the same way and `gc purge` splits the string back apart, so
     * one flag spelling carries either a single id or a whole list.
     *
     * @var array<string, list<string>>
     */
    public const REPEATABLE_SUBCOMMAND_FLAGS = [
        'serve' => ['--allowed-host', '--allowed-ips', '--allowed-origin'],
        'gc' => ['--session'],
        'workflow' => ['--param'],
    ];

    /**
     * @param list<string> $unknownFlags Unrecognised `-`-prefixed arguments,
     *   in the order given. Non-empty means the invocation is a usage error.
     * @param bool $promptRequested True when `-p`/`--prompt`/`--prompt=`/`run`
     *   appeared at all, even without a value — distinct from
     *   `$prompt !== null`, which is only true when a value followed.
     * @param bool $version True when `--version`/`-v` appeared. Dispatched by
     *   `bin/candy-code` the same way `$help` is: print and exit before any
     *   TUI/backend wiring is touched.
     * @param string|null $usageError A malformed invocation that is neither an
     *   unknown flag nor a bad `--root` — "a prompt option was handed a flag"
     *   (follow-up #48) or an `--output-format` value nothing implements
     *   (Phase 4 item 6). Non-null means the binary must fail
     *   with exit 2 rather than run anything.
     * @param string|null $usageHint The remedy line printed under
     *   `$usageError`, chosen by whichever check produced that error — a
     *   single hard-coded hint in the binary was wrong for every error but
     *   the first one.
     * @param string|null $configPath The config file named by `--config`, or
     *   null to let {@see \SugarCraft\Code\Cli\Bootstrap} discover
     *   `~/.candy-code/config.json` itself. Names a FILE, not the config
     *   directory: the agents/, skills/ and hooks trees are still discovered.
     *   Filesystem validity is NOT checked here — see
     *   {@see ArgvParser::configError()}.
     * @param string|null $subcommand The subcommand VERB, one of
     *   {@see self::SUBCOMMANDS}, or null when the invocation is a plain TUI /
     *   one-shot run. `bin/candy-code` dispatches a non-null value to
     *   {@see Subcommands::dispatch()} before Program is ever constructed.
     * @param list<string> $subcommandArgs The verb's own operands in the order
     *   given (`['delete', '<id>']`), NOT validated here.
     * @param array<string, string|true> $subcommandFlags The verb's own
     *   {@see self::SUBCOMMAND_FLAGS} that appeared after it, flag => value
     *   (`true` for a switch). A repeated flag keeps its last value.
     * @param list<string> $positionals Every bare operand of the invocation
     *   itself (not a subcommand's) that nothing claimed, in the order given:
     *   not a flag's value, not `run`'s prompt, and not the path-shaped
     *   operand {@see ArgvParser::parse()} made the root. Carried rather than
     *   dropped (audit CLI-2) so {@see ArgvParser::resolveOperands()} can do
     *   the filesystem half -- an existing directory becomes the root -- and
     *   turn what is left into {@see $initialPrompt} (or refuse it on a
     *   `-p`/`run` or subcommand run), instead of `candy-code fix the login
     *   bug` silently opening the TUI in the cwd.
     */
    private function __construct(
        public bool $help,
        public ?string $prompt,
        public ?string $root,
        public string $outputFormat = self::DEFAULT_OUTPUT_FORMAT,
        public array $unknownFlags = [],
        public bool $promptRequested = false,
        public bool $version = false,
        public ?string $usageError = null,
        public ?string $usageHint = null,
        public ?string $configPath = null,
        public ?string $subcommand = null,
        public array $subcommandArgs = [],
        /** The model `--model` named, or null. Not validated — any string is a
         *  plausible model name to a provider this binary does not know. */
        public ?string $model = null,
        /** The RAW string `--permission-mode` named, or null. Validated by
         *  {@see \SugarCraft\Code\Cli\Bootstrap::permissionGate()}, not here. */
        public ?string $permissionMode = null,
        /** `-c`/`--continue`: open the most recently used session. */
        public bool $continueSession = false,
        /** The id or name `--resume` named, or null (bare `--resume` opens the picker). */
        public ?string $resumeSession = null,
        /** Whether `--resume` appeared at all, with or without a value. */
        public bool $resumeRequested = false,
        public array $positionals = [],
        /**
         * The leftover words of a TUI launch, joined with single spaces —
         * `candy-code fix the login bug` — which the TUI submits as its first
         * prompt (audit CLI-2(b)). Set only by
         * {@see ArgvParser::resolveOperands()}; null when there were none.
         */
        public ?string $initialPrompt = null,
        public array $subcommandFlags = [],
        /** The RAW string `--max-cost` named, or null. Validated by
         *  {@see \SugarCraft\Code\Cli\Bootstrap::maxCostUsd()}, not here —
         *  the same raw-store-and-later-judge shape as {@see $permissionMode}. */
        public ?string $maxCost = null,
        /** The RAW string `--max-turns` named, or null. Validated by
         *  {@see \SugarCraft\Code\Cli\Bootstrap::maxTurns()}, not here —
         *  the same raw-store-and-later-judge shape as {@see $maxCost}. */
        public ?string $maxTurns = null,
        /** The RAW string `--json-schema` named — inline JSON or a file
         *  path, AUT-4. Decoded and judged at
         *  {@see \SugarCraft\Code\Cli\NonInteractive}'s boundary, not here:
         *  the parser performs no filesystem read (same shape as
         *  {@see $maxCost}'s raw-store-and-later-judge law). */
        public ?string $jsonSchema = null,
        /** Whether `--worktree` appeared at all, with or without a name
         *  (C-AGT-6.c). The tree itself is entered by
         *  {@see MainWorktree::enter()} in `bin/candy-code` — the parser
         *  performs no git access, the same no-filesystem law that keeps
         *  {@see $root} unresolved here. */
        public bool $worktreeRequested = false,
        /** The name `--worktree` carried, or null for a bare one — which
         *  auto-names. Not validated here; {@see MainWorktree::enter()}
         *  judges the charset because it is the code that turns the name
         *  into a path component and a branch name. */
        public ?string $worktreeName = null,
        /** The RAW token `--append-system-prompt` named — inline text or an
         *  `@file` path (C-CTX-4.g). Resolved and bounded at
         *  {@see \SugarCraft\Code\Cli\NonInteractive}'s boundary, not here:
         *  the parser performs no filesystem read (the same raw-store-and-
         *  later-judge law as {@see $jsonSchema}). */
        public ?string $appendSystemPrompt = null,
        /** C-SES-7.c: `--incognito` — the launch writes no session row and
         *  runs with every automatic durable pass off. Carried as a plain
         *  bool; the refusal against `--continue`/`--resume` is decided in
         *  {@see ArgvParser::parse()} because both legs open a stored row. */
        public bool $incognito = false,
        /** `--restricted` — the launch drops every code-running
         *  tool from the model-facing set (the shell-subject pair plus
         *  `Task`, `Workflow`, `ShellStop` and `mcp_call`); file tools stay,
         *  confined by the existing `WritePathScope`. The judgement is made
         *  at {@see \SugarCraft\Code\Cli\Bootstrap::filterToolSet()} because
         *  that is the one funnel every launch path's tool set passes
         *  through; the parser only carries the bool. */
        public bool $restricted = false,
        /** `--safe-mode` — the process ignores everything the
         *  trust lists could have granted: no trusted project roots (hooks,
         *  project MCP and project command shells all answer untrusted), no
         *  bundles, and no foreign skills, commands or agent presets. Set at
         *  launch only; like the roots it refuses, it is not negotiable
         *  mid-session because the trust memos read the same static. */
        public bool $safeMode = false,
        /** D1 (RS-DRIVER a): the RAW value `--session-id` named, or null.
         *  The headless driver's pre-allocation of the lineage address — it
         *  chooses the id the run will carry so the envelope's `session_id`
         *  is known before the process finishes. Shape-judged at
         *  {@see ArgvParser::parse()} (the same 16-hex grammar
         *  {@see \SugarCraft\Code\Cli\Bootstrap::openSession()} mints with);
         *  the store collision is a later pre-flight by {@see
         *  \SugarCraft\Code\Cli\Bootstrap::sessionLaunchError()} because the
         *  parser performs no filesystem read (the same raw-store-and-
         *  later-judge law as {@see $jsonSchema}). */
        public ?string $sessionId = null,
        /** D2 (RS-DRIVER b): what `--input-format` named, default
         *  `text`. Whitelist-judged at {@see ArgvParser::parse()}
         *  against {@see self::INPUT_FORMATS}; the mode's semantics
         *  (stdin prepended as context vs stdin read as NDJSON
         *  `{"type":"user"}` input events) live in {@see
         *  \SugarCraft\Code\Cli\NonInteractive::run()}, and the unset
         *  default keeps the legacy stdin path byte-identical. */
        public string $inputFormat = self::DEFAULT_INPUT_FORMAT,
        /** C3 (RS-AGENT): the agent preset name `--agent` named, or null.
         *  Stored RAW, like {@see $model} — the judgement belongs to the one
         *  primary-agent switch {@see \SugarCraft\Code\Chat} travels at
         *  launch, which resolves the name against THIS launch's roster and
         *  answers an unknown name with a transcript refusal row exactly as
         *  `/agent use <name>` does mid-session. The flag applies that
         *  switch; it mints no second one. */
        public ?string $agent = null,
        /** BM-1 (RS-DRIVER, owner ruled BUILD — smallest shape): each
         *  `--input-format stream-json` user event executes as its OWN
         *  sequential turn in this one process and session, instead of the
         *  default history-seed role. The argv prompt, when given, runs as
         *  the FINAL row. A row that fails records its error envelope and
         *  the run proceeds to the next row; only a first-turn failure
         *  stops the batch (the backend itself is answering badly). Turns
         *  are strictly sequential — this mints no parallelism, which the
         *  probe says the N-process fan-out already covers. */
        public bool $batch = false,
        /** True when {@see $root} came from a bare path-shaped operand rather
         *  than `--root`, so {@see ArgvParser::rootError()} can echo the form
         *  the user actually typed instead of naming a flag they never wrote. */
        public bool $rootIsOperand = false,
    ) {
    }

    /**
     * A copy whose root is $root and whose unclaimed operands are
     * $positionals -- the result of {@see ArgvParser::resolveOperands()}
     * turning a bare directory operand into the root.
     *
     * @param list<string> $positionals
     */
    public function withRoot(string $root, array $positionals): self
    {
        return $this->copyWith(['root' => $root, 'positionals' => $positionals]);
    }

    /**
     * A copy whose leftover operands became the TUI's first prompt — see
     * {@see $initialPrompt}. The operands are consumed: nothing is left for a
     * later step to refuse.
     */
    public function withInitialPrompt(string $prompt): self
    {
        return $this->copyWith(['initialPrompt' => $prompt, 'positionals' => []]);
    }

    /**
     * A copy carrying a usage error raised after parsing -- the leftover
     * operand refusal in {@see ArgvParser::resolveOperands()} -- so the
     * binary reports it through the same `usageError`/`usageHint` pair the
     * parser's own errors use.
     */
    public function withUsageError(string $usageError, string $usageHint): self
    {
        return $this->copyWith(['usageError' => $usageError, 'usageHint' => $usageHint]);
    }

    /**
     * Every promoted property is a constructor parameter of the same name, so
     * the current state spreads back in as named arguments with the changed
     * fields laid over it. Spelling each field out instead re-listed eighteen
     * positionals per wither (one missed field silently resets it) and read
     * `$this->permissionMode` by name, which ForeignAgentPresetWiringTest's
     * census of Agent::$permissionMode readers cannot tell apart from a read
     * of an agent's mode.
     *
     * @param array<string, mixed> $changes
     */
    private function copyWith(array $changes): self
    {
        return new self(...[...get_object_vars($this), ...$changes]);
    }

    /**
     * Construct a ParsedArgs instance.
     *
     * @param list<string> $unknownFlags
     * @param list<string> $subcommandArgs
     * @param list<string> $positionals
     * @param array<string, string|true> $subcommandFlags
     *
     * @internal
     */
    public static function from(
        bool $help,
        ?string $prompt,
        ?string $root,
        string $outputFormat = self::DEFAULT_OUTPUT_FORMAT,
        array $unknownFlags = [],
        bool $promptRequested = false,
        bool $version = false,
        ?string $usageError = null,
        ?string $usageHint = null,
        ?string $configPath = null,
        ?string $subcommand = null,
        array $subcommandArgs = [],
        ?string $model = null,
        ?string $permissionMode = null,
        bool $continueSession = false,
        ?string $resumeSession = null,
        bool $resumeRequested = false,
        array $positionals = [],
        array $subcommandFlags = [],
        ?string $maxCost = null,
        ?string $maxTurns = null,
        ?string $jsonSchema = null,
        bool $worktreeRequested = false,
        ?string $worktreeName = null,
        ?string $appendSystemPrompt = null,
        bool $incognito = false,
        bool $restricted = false,
        bool $safeMode = false,
        ?string $sessionId = null,
        string $inputFormat = ParsedArgs::DEFAULT_INPUT_FORMAT,
        ?string $agent = null,
        bool $batch = false,
        bool $rootIsOperand = false,
    ): self {
        return new self($help, $prompt, $root, $outputFormat, $unknownFlags, $promptRequested, $version, $usageError, $usageHint, $configPath, $subcommand, $subcommandArgs, $model, $permissionMode, $continueSession, $resumeSession, $resumeRequested, $positionals, null, $subcommandFlags, $maxCost, $maxTurns, $jsonSchema, $worktreeRequested, $worktreeName, $appendSystemPrompt, $incognito, $restricted, $safeMode, $sessionId, $inputFormat, $agent, $batch, $rootIsOperand);
    }
}
