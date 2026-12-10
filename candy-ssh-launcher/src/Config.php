<?php

declare(strict_types=1);

namespace SugarCraft\SshLauncher;

use SugarCraft\Core\Util\Json;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Codec\BlockListYaml;

/**
 * Loads a wishlist directory from disk.
 *
 * Mirrors charmbracelet/wishlist `store.Get`: the where-semantics carry —
 * the caller names the file and this reads exactly that file, nothing
 * else; the discovery ladder (CLI flag ▸ current directory ▸ home) belongs
 * to the entry point, as it does upstream where flag resolution happens
 * before the store is built. The schema divergence (flat top-level list,
 * not endpoint-name-keyed nesting) is deliberate — see README
 * ## Divergences.
 *
 * Two formats are accepted (detected by extension, then content-sniffed):
 *
 *   - **JSON** (`wishlist.json`) — a top-level array of objects:
 *     ```json
 *     [
 *       { "name": "production", "host": "prod.example.com", "port": 2222, "user": "deploy" },
 *       { "name": "staging",    "host": "stage.example.com" }
 *     ]
 *     ```
 *   - **YAML-ish flat list** (`wishlist.yml`, `wishlist.yaml`) — one
 *     endpoint per `- name:` block. Parsed by a tiny built-in
 *     reader so we don't drag in `ext-yaml` for what's effectively
 *     a config file:
 *     ```yaml
 *     - name: production
 *       host: prod.example.com
 *       port: 2222
 *       user: deploy
 *     - name: staging
 *       host: stage.example.com
 *     ```
 *
 * Entry keys are checked against a versioned allowlist ({@see self::KNOWN_FIELDS}):
 * an unknown key is warned by name on stderr and ignored (it used to vanish
 * without a word — a dropped `proxy_jump:` silently removed the bastion,
 * -004); spellings that case-fold onto a documented field after `_`-removal
 * get a louder near-miss warning naming the field. Documented aliases
 * ({@see self::FIELD_ALIASES}: `proxy_jump`, plural/snake identity spellings)
 * resolve behind their canonical key — canonical wins when both appear.
 * A block mapping indented under a list field is refused by name (field and
 * line) — it used to flatten silently (F-19).
 */
final class Config
{
    /**
     * Versioned entry-key allowlist (v1 = every field buildEndpoint reads).
     * Keys outside this set — and outside the alias table — warn by name and
     * are ignored (-004: silence turned a typo into a wrong connection).
     * New fields land here in the same commit that implements them.
     *
     * @var list<string>
     */
    private const KNOWN_FIELDS = [
        'name', 'host', 'port', 'user', 'description', 'options',
        'identityFiles', 'proxyJump', 'flags', 'remoteCommand', 'command',
    ];

    /**
     * -016: read ceiling for every file this class ingests. A config past
     * this size is a wrong path (a device, a redirect of someone else's
     * log), not a wishlist — and the loader refuses BEFORE slurping the
     * bytes into memory.
     */
    private const MAX_CONFIG_BYTES = 4 * 1024 * 1024;

    /**
     * -016: cap on items collected into one value-less list field
     * (options:, flags:, repeated ssh_config keys). Past this the file
     * has stopped being a hosts directory; a silent multi-thousand-entry
     * argv is not worth building, so the loader refuses by name instead.
     * Shared with {@see SshConfigParser::appendList()}.
     */
    public const MAX_LIST_ITEMS = BlockListYaml::MAX_LIST_ITEMS;

    /**
     * Documented alternative spellings, resolved BEHIND their canonical key
     * (canonical wins when both are present): `proxy_jump`/`identity_files`
     * are the upstream array spellings (-004's migration footgun),
     * `identity_file`/`identityFile` the historically accepted singulars,
     * `remote_command` the ssh-config-ish snake of `remoteCommand` (-007),
     * `transport` the readable synonym of `command` (-027, the custom-transport lane).
     *
     * @var array<string,string>
     */
    private const FIELD_ALIASES = [
        'identity_files' => 'identityFiles',
        'identity_file'  => 'identityFiles',
        'identityFile'   => 'identityFiles',
        'proxy_jump'     => 'proxyJump',
        'remote_command' => 'remoteCommand',
        'transport'      => 'command',
    ];

    /**
     * Load-time diagnostics stream (duplicate names, unknown keys). STDERR
     * unless a test swaps in a capture handle — warnings must not need an
     * opt-in at the call site or they degrade to silence, the very failure
     * -004/-100 close.
     *
     * @var resource|null
     */
    private static $warningStream = null;

    /** Test seam: route load warnings to $stream (null restores STDERR). */
    public static function setWarningStream($stream): void
    {
        self::$warningStream = $stream;
    }

    private static function warn(string $message): void
    {
        fwrite(self::$warningStream ?? STDERR, $message . "\n");
    }

    /**
     * Report every per-entry key outside the allowlist before the row is
     * built (-004). The key is sanitized as untrusted config bytes: it
     * reaches the terminal verbatim, not only through bin's boundary.
     *
     * @param array<string,mixed> $row
     */
    private static function auditRowKeys(array $row): void
    {
        foreach (array_keys($row) as $key) {
            $key = (string) $key;
            if (in_array($key, self::KNOWN_FIELDS, true) || isset(self::FIELD_ALIASES[$key])) {
                continue;
            }
            $fold = strtolower(str_replace('_', '', $key));
            $nearmiss = null;
            foreach (self::KNOWN_FIELDS as $field) {
                if (strtolower($field) === $fold) {
                    $nearmiss = $field;
                    break;
                }
            }
            self::warn($nearmiss === null
                ? Lang::t('config.unknown_key', ['key' => Sanitize::untrusted($key)])
                : Lang::t('config.unknown_key_nearmiss', [
                    'key'   => Sanitize::untrusted($key),
                    'field' => $nearmiss,
                ]));
        }
    }

    /**
     * @return list<Endpoint>
     */
    public static function load(string $path): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException(Lang::t('config.not_found', ['path' => $path]));
        }
        $raw = self::readOrThrow($path);
        return self::parse($raw, $path);
    }

    /**
     * Read a config file or refuse loudly. The old `(string) file_get_contents`
     * cast turned a read failure (permissions, I/O error, race with a
     * deletion) into an empty string, which parsed into ZERO endpoints and
     * surfaced as a confusing 'cancelled.' with exit 130 — the user could
     * not tell a broken file from an aborted picker (2026-10-23). The call
     * is @-suppressed because file_get_contents emits an E_WARNING before
     * returning false; the false check below is the loud channel by design
     * (PHPUnit's failOnWarning is blind to suppressed diagnostics, so the
     * pin tests exercise the refusal, not the warning).
     */
    private static function readOrThrow(string $path): string
    {
        // -016: ceiling first. file_get_contents has no length contract,
        // and a misconfigured --config /dev/zero (or a log redirected into
        // the wishlist name) would have the parser malloc the whole file
        // before the first line could error. Fail fast, naming the limit.
        $size = @filesize($path);
        if ($size !== false && $size > self::MAX_CONFIG_BYTES) {
            throw new \RuntimeException(Lang::t('config.too_large', [
                'path'  => $path,
                'limit' => (string) self::MAX_CONFIG_BYTES,
            ]));
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException(Lang::t('config.unreadable', ['path' => $path]));
        }
        // -017: encoding gate at the single read choke (load() and
        // importFromSshConfig() both arrive here). A leading UTF-8 BOM
        // poisoned the first key — `\xEF\xBB\xBF- name:` no longer
        // matches `^-`, surfacing as an unparseable line 1 with bytes
        // no terminal can show. Strip it. A UTF-16 file can never parse
        // into a first key either, but its real failure is unreadable
        // gibberish, so refuse it BY NAME with the fix spelled out —
        // silently transcoding would paper over what the reader is.
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        } elseif (str_starts_with($raw, "\xFF\xFE") || str_starts_with($raw, "\xFE\xFF")) {
            throw new \RuntimeException(Lang::t('config.encoding_utf16', ['path' => $path]));
        }
        return $raw;
    }

    /**
     * @return list<Endpoint>
     */
    public static function parse(string $raw, string $hintPath = 'wishlist'): array
    {
        $ext = strtolower((string) pathinfo($hintPath, PATHINFO_EXTENSION));
        $rows = match ($ext) {
            'json' => self::parseJson($raw),
            'yml', 'yaml' => self::parseYaml($raw),
            default => str_starts_with(ltrim($raw), '[') || str_starts_with(ltrim($raw), '{')
                ? self::parseJson($raw)
                : self::parseYaml($raw),
        };
        $endpoints = [];
        $names = [];
        foreach ($rows as $index => $row) {
            // -052: the throw names the position and the missing field —
            // the only config error that used to point at nothing.
            if (!isset($row['name'], $row['host'])) {
                throw new \RuntimeException(Lang::t('config.entry_missing_field', [
                    'index' => (string) ($index + 1),
                    'field' => isset($row['name']) ? 'host' : 'name',
                ]));
            }
            $endpoint = self::buildEndpoint($row);
            // -100: names are identifiers (upstream); duplicate rows still
            // load — the picker cannot tell them apart, so the file must.
            if (isset($names[$endpoint->name])) {
                self::warn(Lang::t('config.duplicate_name', ['name' => Sanitize::untrusted($endpoint->name)]));
            }
            $names[$endpoint->name] = true;
            $endpoints[] = $endpoint;
        }
        return $endpoints;
    }

    /**
     * @return list<array<string,mixed>>
     */
    private static function parseJson(string $raw): array
    {
        // Guarded decode via sugar-core's SSOT helper: JSON_THROW_ON_ERROR
        // rejects malformed input (\JsonException) and a non-array top level
        // is rejected loudly (\RuntimeException) instead of silently becoming
        // a surprising shape. Both map back to the localized config error the
        // old json_decode()->!is_array() check raised, with the original
        // failure chained as the cause.
        try {
            $decoded = Json::decodeArray($raw);
        } catch (\JsonException | \RuntimeException $e) {
            throw new \RuntimeException(Lang::t('config.json_top_level'), 0, $e);
        }
        $out = [];
        foreach ($decoded as $row) {
            if (!is_array($row)) {
                throw new \RuntimeException(Lang::t('config.json_entry_object'));
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Parse the app's block-list YAML dialect through sugar-codec's
     * {@see BlockListYaml} — the verbatim home of this grammar (the
     * NL-codec extraction of this reader; leg 2 of P4-11 retired the
     * hand-rolled copy, so the dialect lives in ONE place).
     *
     * The dialect is the subset documented in the class doc — one
     * `- key: value` block per endpoint, optional 2-space-indented
     * continuation keys, optional 4-space-indented `- value` items
     * under a value-less key (used for `options:` lists), and `#`
     * line comments. Anything more sophisticated (anchors, multi-doc,
     * nested mappings) belongs in a real YAML lib; we don't need it
     * for a hosts directory. Scalar resolution follows YAML 1.2 CORE
     * (-013): only the true/false family means bool, yes/no are
     * strings, and digit runs stay strings for parsePort to validate.
     *
     * The codec names its refusals in English (a library cannot reach
     * this app's catalog); this seam re-localises every refusal back
     * into the same config.* Lang::t() message it threw before the
     * fold — the user-visible refusal text is byte-for-byte preserved
     * (YamlCodecFoldTest pins each family, including hostile payloads
     * that embed another family's sentence).
     *
     * @return list<array<string,mixed>>
     */
    private static function parseYaml(string $raw): array
    {
        try {
            /** @var list<array<string,mixed>> $rows */
            $rows = BlockListYaml::parse($raw);

            return $rows;
        } catch (\RuntimeException $failure) {
            throw new \RuntimeException(
                self::relocaliseYamlFailure($failure->getMessage()),
                0,
                $failure
            );
        }
    }

    /**
     * Anchors pairing each BlockListYaml refusal with its localized key:
     * [prefix that opens the codec's template, app lang key]. A prefix is
     * a byte-exact substring of the codec's sprintf template shared by
     * every message in the family, and no other family's template contains
     * it — so the FIRST anchored family to match always names the family
     * that actually threw, even when a hostile payload embeds another
     * family's full sentence. The continuation template is a literal-only
     * sentence (no placeholders), so the exact message doubles as its own
     * anchor and param slice.
     *
     * @return list<array{0:string,1:string}>
     */
    private static function yamlRefusalAnchors(): array
    {
        return [
            ["block-list yaml: continuation before any '- name:' block", 'config.yaml_continuation'],
            ['block-list yaml: block mapping under `', 'config.yaml_block_mapping'],
            ['block-list yaml: field [', 'config.list_too_long'],
            ['block-list yaml: inline flow collection not supported: ', 'config.yaml_inline_flow'],
            ['block-list yaml: unterminated quote in value: ', 'config.yaml_unterminated_quote'],
            ['block-list yaml: unparseable line ', 'config.yaml_unparseable'],
        ];
    }

    /**
     * Re-localise one English codec refusal into the app's message
     * (-011/-013/-016/-026 contract). Each family is parsed BY POSITION,
     * not by greedy regex: digit runs are closed only by the template's
     * own next separator (no hostile payload can lie before it), raw
     * payloads (the found/value params) slice to the end of the message
     * or to the LAST occurrence of their fixed tail — a found fragment
     * that embeds the separator itself therefore round-trips verbatim.
     * An unknown RuntimeException rides through unchanged — loud, never
     * silent.
     */
    private static function relocaliseYamlFailure(string $message): string
    {
        foreach (self::yamlRefusalAnchors() as [$anchor, $key]) {
            $at = strpos($message, $anchor);
            if ($at === false) {
                continue;
            }
            $body = substr($message, $at + strlen($anchor));

            return match ($key) {
                'config.yaml_continuation' => Lang::t($key),
                'config.yaml_block_mapping' => Lang::t($key, self::yamlBlockMappingParams($body)),
                'config.list_too_long' => Lang::t($key, self::yamlListTooLongParams($body)),
                'config.yaml_inline_flow' => Lang::t($key, ['value' => self::yamlFlowValue($body)]),
                'config.yaml_unterminated_quote' => Lang::t($key, ['found' => $body]),
                'config.yaml_unparseable' => Lang::t($key, self::yamlUnparseableParams($body)),
                default => $message,
            };
        }

        return $message;
    }

    /**
     * `field [%s] carries more than the %d list items the loader allows`
     * minus the anchor. The field slot is a \\w+ list key — it cannot
     * contain the template's ']' tail byte — so the FIRST occurrence of
     * the separator is the real boundary, and the limit is a digit run.
     *
     * @return array{field:string,limit:string}
     */
    private static function yamlListTooLongParams(string $body): array
    {
        $separator = '] carries more than the ';
        $at = strpos($body, $separator);
        $field = $at === false ? $body : substr($body, 0, $at);
        $rest = $at === false ? '' : substr($body, $at + strlen($separator));
        preg_match('/^\d+/', $rest, $m);

        return ['field' => $field, 'limit' => $m[0] ?? ''];
    }

    /**
     * `block mapping under `%s:` on line %d: %s — this field must be a
     * list of `- value` items` minus the anchor. Same shape: field is a
     * \\w+ capture, line is digits, and the found payload may embed the
     * em-dash separator of its own template — so the LAST occurrence of
     * the fixed tail is the true boundary (greedy from the right is the
     * only cut that round-trips such payloads).
     *
     * @return array{field:string,line:string,found:string}
     */
    private static function yamlBlockMappingParams(string $body): array
    {
        $fieldEnd = strpos($body, ':` on line ');
        $field = $fieldEnd === false ? $body : substr($body, 0, $fieldEnd);
        $rest = $fieldEnd === false ? '' : substr($body, $fieldEnd + strlen(':` on line '));
        preg_match('/^\d+/', $rest, $m);
        $afterDigits = substr($rest, strlen($m[0] ?? ''));
        $foundText = str_starts_with($afterDigits, ': ') ? substr($afterDigits, 2) : $afterDigits;
        $separator = ' — this field must be a list of `- value` items';
        $at = strrpos($foundText, $separator);

        return [
            'field' => $field,
            'line'  => $m[0] ?? '',
            'found' => $at === false ? $foundText : substr($foundText, 0, $at),
        ];
    }

    /**
     * `unparseable line %d: %s` minus the anchor: the line slot holds a
     * digit run (nothing else can precede the real ': '), and the found
     * payload runs verbatim to the end of the message — it may itself be
     * a copy of a codec sentence, and re-localising must reproduce it.
     *
     * @return array{line:string,found:string}
     */
    private static function yamlUnparseableParams(string $body): array
    {
        preg_match('/^\d+/', $body, $m);
        $digits = $m[0] ?? '';
        $afterDigits = substr($body, strlen($digits));
        $found = str_starts_with($afterDigits, ': ') ? substr($afterDigits, 2) : $afterDigits;

        return ['line' => $digits, 'found' => $found];
    }

    /**
     * `inline flow collection not supported: %s (use a nested list)`
     * minus the anchor. The raw value starts with '[' or '{' and may
     * embed the fixed tail as ordinary text; the message ENDS with the
     * template's tail, so the LAST occurrence is the boundary.
     */
    private static function yamlFlowValue(string $body): string
    {
        $at = strrpos($body, ' (use a nested list)');

        return $at === false ? $body : substr($body, 0, $at);
    }

    /**
     * @param array<string,mixed> $row
     */
    private static function buildEndpoint(array $row): Endpoint
    {
        // -004: keys outside the allowlist (and the documented aliases) are
        // named on stderr before the row is built — an ignored typo must be
        // visible, not silently wrong.
        self::auditRowKeys($row);
        // Reject non-scalar field shapes BEFORE the (string)/(int) casts below.
        // Without these guards a nested array (e.g. `name: [foo]`) would silently
        // cast to the literal "Array", smuggling `ssh user@Array` into the argv —
        // the same silent-cast footgun the candy-minesweeper Board scalar-shape guards
        // close. isset() already excludes null, so the optional fields are only
        // checked when actually present.
        self::assertScalar('name', $row['name']);
        self::assertScalar('host', $row['host']);
        if (isset($row['port'])) {
            self::assertScalar('port', $row['port']);
        }
        if (isset($row['user'])) {
            self::assertScalar('user', $row['user']);
        }
        if (isset($row['description'])) {
            self::assertScalar('description', $row['description']);
        }
        // proxyJump resolves through the alias chain: canonical first, the
        // upstream `proxy_jump` spelling behind it (FIELD_ALIASES precedence).
        $proxyJump = isset($row['proxyJump']) && $row['proxyJump'] !== null
            ? $row['proxyJump']
            : ($row['proxy_jump'] ?? null);
        if ($proxyJump !== null) {
            self::assertScalar('proxyJump', $proxyJump);
        }
        $opts = [];
        foreach (self::normalizeList($row['options'] ?? null, 'options') as $o) {
            self::assertScalar('options', $o);
            $opts[] = (string) $o;
        }
        // -033: the `flags` lane is the same list shape as `options`, but the
        // entries are ssh(1) flag LETTERS (`t`, `N`) — the dash is added at
        // argv build, where the leading-dash guard rejects payload smuggling.
        $flags = [];
        foreach (self::normalizeList($row['flags'] ?? null, 'flags') as $f) {
            self::assertScalar('flags', $f);
            $flags[] = (string) $f;
        }
        // -007: remoteCommand resolves through the alias chain like proxyJump:
        // canonical first, upstream-ish `remote_command` spelling behind it.
        $remoteCommand = isset($row['remoteCommand']) && $row['remoteCommand'] !== null
            ? $row['remoteCommand']
            : ($row['remote_command'] ?? null);
        if ($remoteCommand !== null) {
            self::assertScalar('remoteCommand', $remoteCommand);
        }
        // -027: the custom-transport binary. Scalar-only (a list would cast
        // to "Array" in the exec path); `transport` is the accepted synonym
        // behind the canonical key.
        $command = isset($row['command']) && $row['command'] !== null
            ? $row['command']
            : ($row['transport'] ?? null);
        if ($command !== null) {
            self::assertScalar('command', $command);
        }
        $identityFiles = [];
        // F-4: a leading ~ on an identity path expands here, against $HOME
        // (passwd fallback, loud refusal) — the same semantics the ssh_config
        // importer applies, now shared via IdentityPath. Everything else,
        // including every other field, passes verbatim to the argv.
        if (isset($row['identityFiles']) && $row['identityFiles'] !== null) {
            foreach (self::normalizeList($row['identityFiles'], 'identityFiles') as $f) {
                self::assertScalar('identityFiles', $f);
                $identityFiles[] = IdentityPath::expand((string) $f);
            }
        } elseif (isset($row['identity_files']) && $row['identity_files'] !== null) {
            foreach (self::normalizeList($row['identity_files'], 'identity_files') as $f) {
                self::assertScalar('identity_files', $f);
                $identityFiles[] = IdentityPath::expand((string) $f);
            }
        } elseif (isset($row['identity_file']) && $row['identity_file'] !== null) {
            self::assertScalar('identity_file', $row['identity_file']);
            $identityFiles[] = IdentityPath::expand((string) $row['identity_file']);
        } elseif (isset($row['identityFile']) && $row['identityFile'] !== null) {
            self::assertScalar('identityFile', $row['identityFile']);
            $identityFiles[] = IdentityPath::expand((string) $row['identityFile']);
        }
        return new Endpoint(
            name:         (string) $row['name'],
            host:         (string) $row['host'],
            // parsePort (not a bare (int) cast) refuses "notanumber"→0,
            // -1 and out-of-range values loudly, naming the host.
            port:         isset($row['port']) ? Endpoint::parsePort((string) $row['name'], $row['port']) : 22,
            user:         isset($row['user']) ? (string) $row['user'] : null,
            identityFiles: $identityFiles,
            description:  isset($row['description']) ? (string) $row['description'] : null,
            proxyJump:     $proxyJump !== null ? (string) $proxyJump : null,
            options:      $opts,
            flags:        $flags,
            remoteCommand: $remoteCommand !== null ? (string) $remoteCommand : null,
            command:      $command !== null ? (string) $command : null,
        );
    }

    /**
     * Guard that a config field is a scalar before it is `(string)`/`(int)`
     * cast into the ssh(1) argv. A non-scalar value (array/object) would
     * otherwise cast silently — an array becomes the literal "Array", which
     * is a config-injection footgun; throw loudly instead.
     *
     * Booleans are `is_scalar` but have no sane string form here: the tiny
     * YAML parser maps the true/false family to bool (YAML 1.2 core —
     * -013 dropped the 1.1 yes/no habit), and without this leg a config
     * `name: true` reached ssh as the literal host user "1" (2026-10-23).
     * Numeric fields go through parsePort which rejects bools too.
     *
     * @throws \InvalidArgumentException when $value is not a usable scalar
     */
    private static function assertScalar(string $field, mixed $value): void
    {
        if (!is_scalar($value) || is_bool($value)) {
            throw new \InvalidArgumentException(
                Lang::t('config.field_not_scalar', ['field' => $field, 'type' => get_debug_type($value)])
            );
        }
    }

    /**
     * Accept both the documented nested-list form and the scalar shorthand
     * (`options: ServerAliveInterval=30` is one item, not silently dropped).
     * null and the empty list-mode placeholder both normalize to []
     * (2026-10-23 ruling: previously a scalar value here vanished without a
     * word — a documented config key must never no-op silently).
     *
     * -013: list SHAPE is part of the contract. A key-value map under a
     * list field used to survive this function with its keys discarded —
     * the items became bare VALUES, silently re-spelling the user's
     * config. Refuse the shape, naming the field.
     *
     * @return list<mixed>
     */
    private static function normalizeList(mixed $value, string $field): array
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                throw new \InvalidArgumentException(Lang::t('config.field_not_list', ['field' => $field]));
            }
            return $value;
        }
        if ($value === null) {
            return [];
        }
        return [$value];
    }

    /**
     * Import endpoints from an OpenSSH config file (~/.ssh/config).
     *
     * Parses `Host` blocks (whitespace or equals form) and their
     * HostName/User/Port/IdentityFile/ProxyJump options. Precedence is
     * POSITIONAL first-obtained across all matching blocks in file order —
     * `Host *` is not a global-defaults section that per-host options
     * "override"; a `Host *` written before a specific block supplies the
     * first-obtained value and WINS for every host (see SshConfigParser's
     * class docblock, 2026-10-23 truth rewrite). Host patterns become the
     * endpoint `name`; HostName (or the pattern itself if no HostName is
     * given) becomes the `host`.
     *
     * @return list<Endpoint>
     */
    public static function importFromSshConfig(string $path): array
    {
        if (!is_file($path)) {
            throw new \RuntimeException(Lang::t('config.not_found', ['path' => $path]));
        }
        $raw = self::readOrThrow($path);
        $parser = new SshConfigParser();
        return $parser->parse($raw);
    }
}
