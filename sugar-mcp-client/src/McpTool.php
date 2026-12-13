<?php

declare(strict_types=1);

namespace SugarCraft\McpClient;

/**
 * One tool definition advertised by an MCP server: name, description,
 * JSON-Schema input contract, and the owning server.
 *
 * Extracted from the candy-code MCP stack (src/MCP/McpTool.php).
 *
 * WHY `tryFromArray()` gates construction: a misbehaving server used to be
 * able to send `{"tools":[{"name":5}]}`, and the resulting TypeError escaped
 * the per-server RuntimeException handling and killed every registered server
 * instead of dropping one bogus definition. Well-typed-or-nothing is the fixed
 * contract: a definition we cannot build safely is a definition we did not
 * receive.
 */
final class McpTool
{
    /**
     * Wire type contract for each tool definition field, mirroring the
     * subscripts in fromArray(). serverName is deliberately absent: it is the
     * second parameter of fromArray(), never a wire field.
     *
     * @var array<string,string>
     */
    private const TOOL_DEFINITION_TYPES = [
        'name' => 'is_string',
        'description' => 'is_string',
        'inputSchema' => 'is_array',
        'annotations' => 'is_array',
    ];

    /**
     * @param array<string,mixed> $inputSchema
     * @param array<string,mixed> $annotations the definition's MCP
     *        `annotations` object (`readOnlyHint`, `destructiveHint`,
     *        `idempotentHint`, `openWorldHint`, `title`), carried verbatim so
     *        a consumer can apply its own policy to the server's claims —
     *        nothing here verifies them. Empty when the server sent none.
     *        `annotations` arrived with spec `2025-03-26` while this client
     *        speaks `2024-11-05`: accepting it from a 2024-11-05 server is
     *        deliberate forward-compat, and hint keys from any future
     *        revision ride through the same verbatim law untouched.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly array $inputSchema,
        public readonly string $serverName,
        public readonly array $annotations = [],
    ) {
    }

    /**
     * Build from a wire tool definition. Absent or explicitly-null fields
     * collapse to their defaults (`''`, `[]`) — the `??` reads match the
     * well-typedness gate below, which uses isset() semantics.
     *
     * This is the raw-cast door: it force-casts every field, so a wrong-typed
     * wire value arrives as a PHP-cast artifact (the string "5", an "Array"
     * name). Prefer {@see tryFromArray()} — it refuses the same input
     * instead — and reserve this method for definitions you have already
     * validated or build yourself.
     *
     * @param array<string,mixed> $definition
     */
    public static function fromArray(array $definition, string $serverName): self
    {
        return new self(
            name: (string) ($definition['name'] ?? ''),
            description: (string) ($definition['description'] ?? ''),
            inputSchema: (array) ($definition['inputSchema'] ?? []),
            serverName: $serverName,
            annotations: (array) ($definition['annotations'] ?? []),
        );
    }

    /**
     * Parse-then-trust factory: null unless every wire field carries its
     * declared type, so a malformed definition degrades to "skipped" instead
     * of an exception at the construction subscript.
     *
     * @param array<string,mixed> $definition
     */
    public static function tryFromArray(array $definition, string $serverName): ?self
    {
        if (!self::toolDefinitionIsWellTyped($definition)) {
            return null;
        }

        return self::fromArray($definition, $serverName);
    }

    /**
     * The STREAMABLE FAMILY's filter (P3-7 S5): name-absent and schema-absent
     * definitions ride `fromArray()`'s `??` defaults instead of being refused.
     *
     * TWO GATES, TWO FAMILIES, AND NEITHER IS sloppiness. The stdio gate
     * ({@see self::tryFromArray()}) hardened around a measured kill — a bare
     * `{}` landing as a tool named '' — and refuses a schema-less tool
     * because it cannot be called correctly at all. The HTTP/SSE transports
     * predate that hardening and shipped the isset-lenient shape (the old
     * product-side `McpTool::tryFromArray`); their pinned wire behavior —
     * tools without `inputSchema` surfacing with an empty schema — moved
     * WITH the transports. Loosening the stdio gate would reopen its kill;
     * tightening these transports would silently drop real servers' rosters
     * mid-move. So the library names both laws, once each, on this class.
     *
     * @param array<string,mixed> $definition
     */
    public static function tryFromWireDefinition(array $definition, string $serverName): ?self
    {
        foreach (self::TOOL_DEFINITION_TYPES as $field => $predicate) {
            if (isset($definition[$field]) && !$predicate($definition[$field])) {
                return null;
            }
        }

        return self::fromArray($definition, $serverName);
    }

    /**
     * The typed view over this tool's raw `annotations` array (BO #28).
     *
     * The verbatim-carry law stays exactly where it was: this method adds
     * no state, changes no wire shape, and coerces nothing — it hands the
     * consumer the {@see ToolAnnotations} reader so the five spec hints
     * (`title`, `readOnlyHint`, `destructiveHint`, `idempotentHint`,
     * `openWorldHint`) become checked property reads instead of hand-rolled
     * `isset()` probes on an untyped bag. Unknown hint keys still ride in
     * {@see ToolAnnotations::extra()} verbatim.
     */
    public function typedAnnotations(): ToolAnnotations
    {
        return ToolAnnotations::fromArray($this->annotations);
    }

    /**
     * The spec-required fields must be present, and every field that IS
     * present must carry its declared type.
     *
     * WHY isset() and not array_key_exists(): fromArray() reads every field
     * with `??`, which supplies the typed default for an ABSENT key and for an
     * explicit `null` alike — so `{"name":"write","description":null}` is
     * perfectly well-typed as far as the constructor is concerned.
     * array_key_exists() would call that key present, find `null` failing
     * `is_string()`, and drop a legitimate tool on the floor. isset() is false
     * for both shapes, which is exactly the question this method asks — for
     * the genuinely optional fields. The two the MCP spec makes required
     * (`name`, `inputSchema`) carry their own presence arms below.
     *
     * @param array<string,mixed> $definition
     */
    private static function toolDefinitionIsWellTyped(array $definition): bool
    {
        // The MCP wire contract requires two fields: name and inputSchema
        // (spec `required: ["name", "inputSchema"]`, 2024-11-05). An absent or
        // empty name would mint a phantom tool the router cannot address
        // (measured: a bare `{}` definition landed as a tool named '').
        // Require it present, a string, and non-empty.
        if (!isset($definition['name']) || !is_string($definition['name']) || $definition['name'] === '') {
            return false;
        }

        // A server-authored name is the LAST place that knows it is
        // server-authored: control characters (NUL, the CSI/OSC openers, the
        // C1 block) in a tool name poison every transcript, TUI frame, and
        // downstream registry that trusts the name to be displayable. The
        // gate's null rides StdioMcpServer's malformed-tools SKIP: the
        // poisoned definition is counted and announced, never registered,
        // and the rest of the roster boots — instead of minting a roster of
        // invisible landmines.
        //
        // Fail-closed law, learned from the `=== 1` polarity trap: under /u,
        // preg_match() returns FALSE — not 0 — when the SUBJECT fails to
        // decode, so testing only for `=== 1` reads undecodable bytes as
        // clean. The encoding check is therefore its own arm, and the class
        // reaches past C0/C1: the format-control block (\p{Cf} — U+202E RLO
        // alone can invert how a name reads in any transcript) and the
        // private-use planes (\p{Co} — glyphs no font renders).
        if (!mb_check_encoding($definition['name'], 'UTF-8')) {
            return false;
        }

        if (preg_match('/[\x00-\x1F\x7F-\x9F\p{Cf}\p{Co}]/u', $definition['name']) === 1) {
            return false;
        }

        // inputSchema is the contract's other required member: a schema-less
        // tool cannot be called correctly in the first place, so the old
        // isset()-leniency that serves description/annotations was WRONG here.
        // The refused definition rides the same skip-and-count rails into
        // StdioMcpServer's malformedToolDefinitions() ledger as any wrong-typed
        // field does.
        if (!isset($definition['inputSchema'])) {
            return false;
        }

        // The refusal is deliberately NAME-scoped. A description is
        // free-form prose the server authors for humans — tabs and newlines
        // are legitimate inside a multi-line paragraph — and fromArray()
        // passes it through verbatim, so a blanket control-byte sweep here
        // would reject valid rosters, not protect them. The description's
        // hazard is display-side: the contract the README quick start
        // demonstrates is that renderers sweep it through
        // SugarCraft\Core\Util\Sanitize::untrusted(), exactly as diagnostics
        // already are.
        foreach (self::TOOL_DEFINITION_TYPES as $field => $predicate) {
            if (!isset($definition[$field])) {
                continue;
            }

            if (!$predicate($definition[$field])) {
                return false;
            }
        }

        // The loop has now proven inputSchema an array; its one inner shape
        // law: a tool's argument schema describes an object. `type` is absent
        // in the wild — legal, carried through untouched — but a present,
        // non-`object` one is a malformed definition we never route calls to.
        if (($definition['inputSchema']['type'] ?? 'object') !== 'object') {
            return false;
        }

        return true;
    }
}
