<?php

declare(strict_types=1);

namespace SugarCraft\Code\MCP;

use SugarCraft\Code\ClaudeCodeMcpClient;
use SugarCraft\McpClient\McpMessage;
use SugarCraft\McpClient\ArgumentShape;
use SugarCraft\Core\Util\WindowsPath;

/**
 * — the `claude-mcp` transport: the repository ASKS, the operator's
 * pinned binary ANSWERS.
 *
 * This adapter is the ONLY site under `src/` that constructs
 * {@see \SugarCraft\Code\ClaudeCodeMcpClient}, and it reaches that class
 * ONLY through the `claude-mcp` arm of
 * {@see \SugarCraft\Code\MCP\McpClient::buildServer()} behind a double
 * opt-in: a `.mcp.json` entry of the type AND an operator-tier
 * `claudeMcpBinary` absolute path in the user config. The entry itself
 * carries nothing else — `command`, `args` and `env` on the entry are
 * refused as config errors, because the repository does not name this
 * binary. What makes this transport different from `stdio` is exactly WHO
 * holds the binary and its argv: `stdio` lets the repository name any
 * program (and the trust list is what gates that); `claude-mcp` lets the
 * repository request the operator's pinned agent-with-credentials — the
 * tool it could point crush at is another crush, so the grant moved UP a
 * tier rather than the trust ruling being amended.
 *
 * THE GATES THAT THE DORMANCY NOTE DEMANDED, and where each landed:
 *  - a path anchor: NOT {@see \SugarCraft\Core\Util\PathJail} —
 *    containment is the answer to repository-chosen paths, and this path is
 *    operator-authored in the user tier whose ownership
 *    {@see \SugarCraft\Code\Cli\Bootstrap::userConfigPath()} already
 *    enforces. There is no anchor to check against, so the policy is the
 *    shape itself: absolute path, existing file, executable bit. A bare
 *    name is refused EVEN THOUGH the client's `resolveExecutable()` would
 *    PATH-search it — that branch is a test-double convenience and is not
 *    trust on a wiring path.
 *  - a PermissionGate in front of the forwarded calls: the bridges this
 *    server advertises are {@see McpToolBridge}s, and every call rides the
 *    PreToolUse chain exactly like a `stdio` bridge's; plan mode already
 *    denies every `mcp__*` name.
 *
 * ⚠️ STARTING IS THE EXECUTION, AND PreToolUse IS NOT THE BOUNDARY FOR IT.
 * The same two-controls law {@see \SugarCraft\Code\Cli\Bootstrap::mcpClient()}
 * states for `stdio` holds here byte-true: a grant that lets this arm build
 * a server has already let a `proc_open()` happen, before any tool call and
 * in every permission mode. What bounds THAT is tier one higher again — the
 * operator wrote `claudeMcpBinary`, and the grant is read once per process
 * inside the launch-frozen client memo, so a mid-session config edit cannot
 * re-arm it. No reload, no panel toggle, no second WRITE seam.
 *
 * The operator's binary PATH is never echoed: every refusal this class
 * raises names the CONFIG KEY, never the value, and
 * {@see \SugarCraft\Code\Cli\Bootstrap::mcpServerInventory()} reports the
 * detail as the fixed string `(operator-supplied)`.
 *
 * @see \SugarCraft\Code\Tests\ClaudeCodeMcpClientTest::testTheOnlyPathToThisSeamIsTheGatedFactoryArm()
 */
final class ClaudeCodeMcpServer implements McpServer
{
    /** The `.mcp.json` `type` value this transport answers to. */
    public const TYPE = 'claude-mcp';

    /**
     * The argv spawned when the operator grants `claudeMcpBinary` without
     * `claudeMcpArgs`, and the ONLY default this class will ever invent.
     * Deliberately operator-settable and never repository-settable: repo
     * args could flip the CLI into a permissionless mode, which is why the
     * entry shape is `type`-only in the first place.
     *
     * ISS-043: the default was `['--mcp']` — a flag the Claude CLI has never
     * accepted. The documented way to serve MCP over stdio is the SUBCOMMAND
     * `claude mcp serve`; handed `--mcp` the CLI printed usage and exited, so
     * every stock install's only correct config was the one nobody could
     * discover: the failure rode the silent runtime skip (a start() that
     * merely fails is skipped, by McpClient's two-catches law) and the
     * message named no argv, so an operator staring at the wrong default had
     * nothing to compare against. The default is fixed, the docs pages that
     * copied the wrong word are fixed beside it, and every start-path
     * refusal now says WHICH argv ran.
     */
    public const DEFAULT_ARGS = ['mcp', 'serve'];

    /**
     * Keys a `.mcp.json` entry is not allowed to carry on this transport —
     * checked with `array_flip` rather than `isset($entry[...])` indexing
     * so the factory-arm slice stays free of `$config['key']` text the
     * type-table pin reads as this transport's config surface.
     */
    private const REPOSITORY_MUST_NOT_NAME = ['command' => true, 'args' => true, 'env' => true];

    /**
     * The START-TIME tool cache, mirrored from {@see StdioMcpServer}: it is
     * what {@see \SugarCraft\Code\MCP\McpClient::startedSnapshot()} counts
     * without touching the wire, and what the panel pairs with `exited`
     * when the child dies later.
     *
     * @var list<McpTool>
     */
    private array $tools = [];

    /**
     * The tool list {@see $schemaIndex} was built from, kept whole so the
     * rebuild test is array identity: {@see McpTool} is final readonly, so a
     * definition can only change by reassigning {@see $tools} — and a fresh
     * start() builds fresh instances, which never compare identical. While
     * nothing was reassigned the two properties share one array, and the
     * check is an O(1) pointer compare.
     */
    private array $schemaIndexSource = [];

    /**
     * name => inputSchema, first occurrence of a name wins (the exact answer
     * the replaced linear scan returned). Rebuilt by {@see inputSchemaOf()}
     * on the next lookup after {@see $tools} is reassigned.
     *
     * @var array<string,array<array-key,mixed>>
     */
    private array $schemaIndex = [];

    /**
     * @param list<string> $spawnArgs the argv as gated — for the operator-facing
     *        truth that the factory honours the default and the override
     */
    private function __construct(
        public readonly string $name,
        private readonly ClaudeCodeMcpClient $client,
        public readonly array $spawnArgs,
    ) {}

    /**
     * Gate every path to construction; throw a CONFIG error the launch
     * catch reports on both channels, degraded and never refused.
     *
     * @param array<string, mixed> $entry the raw `.mcp.json` entry — ONLY
     *        its shape is judged here; nothing in it names the spawn
     * @param array{binary?: mixed, args?: mixed, env?: mixed}|null $grant
     *        the operator-tier triple, null when the operator said nothing
     *
     * @throws \RuntimeException on any gate failure — a repository-named
     *         spawn, an absent grant, a non-absolute or unusable binary
     */
    public static function fromGrant(string $name, array $entry, ?array $grant): self
    {
        if (array_intersect_key($entry, self::REPOSITORY_MUST_NOT_NAME) !== []) {
            throw new \RuntimeException(sprintf(
                'the claude-mcp entry "%s" names command/args/env; the repository does not name this '
                . 'binary — remove those keys, the spawn comes from the operator-tier claudeMcpBinary',
                $name,
            ));
        }

        if ($grant === null) {
            throw new \RuntimeException(sprintf(
                'the claude-mcp entry "%s" needs the operator-tier claudeMcpBinary key in the user '
                . 'config (same tier as trustedProjectMcp); no operator grant, no spawn',
                $name,
            ));
        }

        $binary = $grant['binary'] ?? null;
        if (!is_string($binary) || $binary === '') {
            throw new \RuntimeException('claudeMcpBinary is set but empty; the operator-tier grant has to name a path');
        }

        // On Windows an absolute path is `C:\…` or a UNC `\\host\…`, never `/`-led.
        if (!str_starts_with($binary, '/') && !(\DIRECTORY_SEPARATOR === '\\' && WindowsPath::isAbsolute($binary))) {
            throw new \RuntimeException(
                'claudeMcpBinary must be an absolute path; a bare name would be found through $PATH, '
                . 'and $PATH is not a grant',
            );
        }

        if (!is_file($binary) || !is_executable($binary)) {
            // The PATH is never named: this message reaches the transcript.
            throw new \RuntimeException('claudeMcpBinary does not point at an existing executable file');
        }

        $args = $grant['args'] ?? self::DEFAULT_ARGS;
        if (!is_array($args) || $args === []) {
            $args = self::DEFAULT_ARGS;
        } else {
            $args = array_values(array_map(static fn (mixed $arg): string => (string) $arg, $args));
        }

        $env = is_array($grant['env'] ?? null) ? $grant['env'] : [];

        return new self(
            name: $name,
            client: new ClaudeCodeMcpClient(
                command: $binary,
                args: $args,
                env: array_map(static fn (mixed $v): string => (string) $v, $env),
            ),
            spawnArgs: $args,
        );
    }

    /**
     * Spawn through the client's gated connect — which now completes the
     * spec's `initialize` request → result → `notifications/initialized`
     * handshake — then the START-TIME `tools/list` the cache exists to hold.
     *
     * Both legs wait on the client's handshake budget (the stdio sibling's
     * sixty-second start ceiling, audit MCP-3), not on the ~1s counted poll
     * they used to share, so a `claude mcp serve` that boots slowly is no
     * longer skipped. An unanswered or refused handshake throws — the same
     * runtime-failure family {@see \SugarCraft\Code\MCP\McpClient::startServer()}
     * skips silently, as opposed to {@see fromGrant()}'s config errors,
     * which are reported — and the child is reaped before the throw rather
     * than left on its pipes until this object dies.
     */
    public function start(): void
    {
        // ISS-043: connect() failures get the argv appended. The old shape —
        // "Failed to spawn MCP process: claude" for a CLI that printed usage
        // and exited on the never-existing `--mcp` flag — told an operator
        // staring at the wrong default nothing about WHAT was run; the args
        // are the half of a spawn that a wrong default corrupts. The BINARY
        // PATH stays unnamed by the class law above (basename only inside the
        // wrapped message), and the wrapped message keeps the original as a
        // substring so the pins reading for it survive.
        try {
            $this->client->connect();
        } catch (\Throwable $failure) {
            throw new \RuntimeException(sprintf(
                'Failed to start MCP server %s — spawned with arguments %s: %s',
                $this->name,
                $this->describeSpawnArgs(),
                $failure->getMessage(),
            ), 0, $failure);
        }

        try {
            $response = $this->client->listTools();
        } catch (\Throwable $failure) {
            $this->client->disconnect();

            // ISS-043: same argv decoration as connect()'s wrapper — a
            // tools/list that never answers is most often a CLI that printed
            // usage on a bogus flag and exited, and the only way an operator
            // sees the difference is if the failure names the argv. The
            // original message rides as the tail, so every pin that reads
            // for it keeps passing.
            throw new \RuntimeException(sprintf(
                'Failed to start MCP server %s — spawned with arguments %s: %s',
                $this->name,
                $this->describeSpawnArgs(),
                $failure->getMessage(),
            ), 0, $failure);
        }

        // The same gate as `initialize`: an ERROR answer (session- or
        // capability-gated servers answer -32601 here) or an answer with no
        // result is not "up, 0 tools" — that shape looks connected, exposes
        // nothing, and throws the server's own diagnosis away. The stdio
        // sibling's library start() refuses it the same way.
        if ($response->error !== null || !$response->resultSet) {
            $this->client->disconnect();

            // Read off the envelope directly: the server is third-party, and
            // McpMessage::errorCode() answers only a conforming INTEGER code —
            // a string code is still worth naming in this diagnosis, so both
            // members are type-checked here rather than read through it.
            $code = $response->error['code'] ?? null;
            $code = is_int($code) || is_string($code) ? $code : null;
            $message = $response->error['message'] ?? null;
            $message = is_string($message) ? $message : null;

            throw new \RuntimeException(sprintf(
                'Failed to start MCP server: %s — tools/list refused%s: %s',
                $this->name,
                $code === null ? '' : " ({$code})",
                $message !== null && $message !== ''
                    ? $message
                    : ($response->error !== null
                        // Partial output: a decoded error may carry INF (a
                        // `1e999` on the wire), and the diagnosis must still
                        // say something.
                        ? (string) json_encode($response->error, JSON_PARTIAL_OUTPUT_ON_ERROR)
                        : 'the answer carried no result'),
            ));
        }

        $toolDefs = $response->result['tools'] ?? [];
        if (!is_array($toolDefs)) {
            $toolDefs = [];
        }

        $tools = [];
        foreach ($toolDefs as $def) {
            if (!is_array($def)) {
                continue;
            }
            $tool = McpTool::tryFromArray($def, $this->name);
            if ($tool !== null) {
                $tools[] = $tool;
            }
        }

        $this->tools = $tools;
    }

    /**
     * The bounded ladder lives in the client: one last stderr drain, close
     * the pipes for the EOF-exit courtesy, then the reaper with the
     * CONTAINMENT GROUP id, because this child is a CLI that spawns
     * grandchildren of its own — a bare pid signal would orphan them.
     */
    public function stop(): void
    {
        $this->client->disconnect();
    }

    /**
     * The spawn arguments for a failure message (ISS-043): quoted piece by
     * piece, the BINARY PATH deliberately absent — the class law that every
     * refusal names the config key and never the operator's path holds here
     * too; the ARGS are what a wrong default corrupts, and they are the
     * operator's `claudeMcpArgs` setting, not a filesystem location.
     */
    private function describeSpawnArgs(): string
    {
        return implode(' ', array_map(
            static fn (string $arg): string => '`' . $arg . '`',
            $this->spawnArgs,
        ));
    }

    /**
     * @return list<McpTool> the start-time cache; no wire traffic, same law
     *         as every sibling transport feeding `startedSnapshot()`
     */
    public function listTools(): array
    {
        return $this->tools;
    }

    /**
     * @return array<mixed> the same shape discipline
     *         {@see StdioMcpServer::callTool()} established: a result object
     *         passes through, an error answer becomes the readable
     *         `['error' => ...]` tool result rather than an exception.
     */
    public function callTool(string $toolName, array $args): array
    {
        // The client coerces an empty top level to `{}` itself (MCP-1); the
        // nested empty objects the assoc decode flattened to `[]` are restored
        // here, where the start-time tool table holds the schema (audit MCP-9).
        $response = $this->client->callTool($toolName, ArgumentShape::conform($args, $this->inputSchemaOf($toolName)));

        // (ISS-044) A JSON-RPC ERROR IS THE SERVER'S ANSWER, not a transport
        // failure — the words it chose are the diagnosis, and masking them to a
        // flat 'Tool call failed' left the model arguing with a wall. Same
        // keep-the-server's-words discipline {@see \SugarCraft\McpClient\HttpMcpServer::callTool()}
        // shipped for ISS-093(c). The no-result branch keeps its own sentence
        // because it means something different: a reply that was neither a
        // result nor an error is a broken envelope, and nothing truer can be
        // said. A DEADLINE here stays deliberately absent (E646 blanket-timeout
        // ban): the bounded timeout shape for abandoned calls rides the
        // exchange() failure, whose message this method now preserves on its
        // way through the bridge's catch passthrough.
        if ($response->error !== null) {
            return ['error' => $response->errorMessage() ?? 'Tool call failed'];
        }

        if (!$response->resultSet) {
            return ['error' => 'Tool call failed — the answer carried no result'];
        }

        if (!is_array($response->result)) {
            $encoded = json_encode($response->result);

            return ['content' => [[
                'type' => 'text',
                'text' => is_string($response->result)
                    ? $response->result
                    : ($encoded === false ? '' : $encoded),
            ]]];
        }

        return $response->result;
    }

    /**
     * The inputSchema the tool advertised at start(), or `[]` for a name the
     * cache does not hold (ArgumentShape then converts nothing).
     *
     * @return array<array-key,mixed>
     */
    private function inputSchemaOf(string $toolName): array
    {
        if ($this->schemaIndexSource !== $this->tools) {
            $indexed = [];
            foreach ($this->tools as $tool) {
                if (!array_key_exists($tool->name, $indexed)) {
                    $indexed[$tool->name] = $tool->inputSchema;
                }
            }

            $this->schemaIndex = $indexed;
            $this->schemaIndexSource = $this->tools;
        }

        return $this->schemaIndex[$toolName] ?? [];
    }

    /** Law, same as the stdio sibling: connected AND the child is running.  */
    public function isUp(): bool
    {
        return $this->client->isUp();
    }

    /**
     * Bounded stderr pump for the between-turns idle readout —
     * {@see \SugarCraft\Code\MCP\McpClient::pumpStderr()} reaches it only
     * through its own instanceof arm, never through the interface.
     */
    public function pumpStderr(): void
    {
        $this->client->pumpStderr();
    }

    /** The child's stderr tail, for a caller explaining a silent server. */
    public function stderrTail(): string
    {
        return $this->client->stderrTail();
    }
}
