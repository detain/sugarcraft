<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tools;

/**
 * S-X06 (2026-11-13): this class's with*() methods hand-carry their constructor
 * inputs (fewer than seven, so exempt from the mutate() sweep); the ruling and
 * its guard live in tests/Support/MutateDriftGuardTest.php.
 */
final readonly class ToolCall
{
    /** Bytes of the raw payload quoted back in {@see argumentsErrorFor()}'s message. */
    private const ERROR_EXCERPT_LIMIT = 200;

    /**
     * Audit A23: the provider's verbatim `function.arguments` JSON, kept only
     * while it decodes EXACTLY to {@see $arguments} - see {@see rawArguments()}.
     */
    private ?string $rawArguments;

    /**
     * @param ?string $argumentsError audit A11: set when the provider received
     *                                an `arguments` payload it could not decode
     *                                into an argument map. The call then
     *                                carries `[]` arguments only so its shape
     *                                stays valid; {@see \SugarCraft\Code\Runtime}
     *                                refuses to run it and answers the model
     *                                with this text instead, so the model
     *                                learns its JSON was broken rather than
     *                                reading a misleading "missing parameter"
     *                                error from a tool that ran with nothing.
     * @param ?string $rawArguments   audit A23: the wire `function.arguments`
     *                                string the model sent, when there was one.
     *                                Providers pass it unconditionally; it is
     *                                kept only if it is a JSON object that
     *                                decodes to exactly `$arguments`, so a
     *                                broken, scalar or list payload - or one a
     *                                caller paired with different arguments -
     *                                is dropped here and never replayed.
     */
    public function __construct(
        private string $id,
        private string $name,
        private array $arguments,
        private ?string $argumentsError = null,
        ?string $rawArguments = null,
    ) {
        $this->rawArguments = self::faithfulRaw($rawArguments, $arguments);
    }

    public function id(): string
    {
        return $this->id;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function arguments(): array
    {
        return $this->arguments;
    }

    /**
     * Why this call's wire arguments could not be used, or null when they
     * decoded (including a genuine zero-argument call).
     *
     * `??` rather than a plain read: a call `serialize()`d before this
     * property existed (a suspended delegation's transcript, see
     * {@see \SugarCraft\Code\Agents\SuspendedDelegations}) unserializes with
     * it uninitialized, and a typed read of that would throw.
     */
    public function argumentsError(): ?string
    {
        return $this->argumentsError ?? null;
    }

    /**
     * The same call, marked as carrying undecodable arguments (or cleared,
     * with null).
     */
    public function withArgumentsError(?string $argumentsError): self
    {
        return new self($this->id, $this->name, $this->arguments, $argumentsError, $this->rawArguments());
    }

    /**
     * The same call under another id — every other field, the faithful wire
     * arguments included, carried unchanged. Used by
     * {@see \SugarCraft\Code\Support\ToolCallIdAllocator} (step 0.2) to give a
     * turn's calls unique ids before anything sees them.
     */
    public function withId(string $id): self
    {
        return new self($id, $this->name, $this->arguments, $this->argumentsError(), $this->rawArguments());
    }

    /**
     * The same call carrying $arguments instead — what
     * {@see \SugarCraft\Code\Tools\ArgumentCheck::coerce()} hands the gate
     * and the tool once it has undone a shape slip. The wire text is kept
     * only while it still decodes to $arguments (the constructor checks), so
     * a rewritten call never replays bytes that say something else.
     *
     * @param array<array-key, mixed> $arguments
     */
    public function withArguments(array $arguments): self
    {
        return new self($this->id, $this->name, $arguments, $this->argumentsError(), $this->rawArguments());
    }

    /**
     * The arguments exactly as the model sent them on the wire, or null when
     * there is no faithful wire form to replay (a recovered textual call, a
     * pre-decoded payload, a blank or broken one).
     *
     * Audit A23: replaying a call re-encoded from {@see arguments()} cannot be
     * faithful, because an associative `json_decode()` maps `{}` and `[]` to
     * the same empty PHP array - `{"opts":{}}` went back to the model as
     * `{"opts":[]}`, contradicting the tool's schema on every later step, and
     * models copy what they see themselves doing. The original string carries
     * no such ambiguity, so the history formatter
     * ({@see \SugarCraft\Code\Providers\Concerns\ToolSchema::formatToolCalls()})
     * sends it verbatim and re-encodes only when this is null.
     *
     * Non-null implies it decodes to exactly {@see arguments()}: the
     * constructor checks, so a call rebuilt with rewritten arguments can
     * never replay text that says something else.
     *
     * `??` for the same reason as {@see argumentsError()}: a call serialized
     * before this property existed unserializes with it uninitialized.
     */
    public function rawArguments(): ?string
    {
        return $this->rawArguments ?? null;
    }

    /**
     * Classify a raw `function.arguments` wire value: null when it is usable
     * as an argument map, else the model-facing reason it is not.
     *
     * Usable: an already-decoded array (servers that pre-decode), an absent
     * or blank payload (how a genuine zero-argument call arrives), JSON
     * `null` (some servers' spelling of the same), and any JSON object or
     * array. Everything else - invalid JSON, or a JSON scalar - is a call the
     * model asked for with arguments that cannot reach the tool, and running
     * it with `[]` would answer a question the model never asked.
     *
     * Pure: no logging. Providers keep their own UI diagnostics; this only
     * decides what the call carries to Runtime.
     */
    public static function argumentsErrorFor(mixed $raw): ?string
    {
        if (is_array($raw) || $raw === null) {
            return null;
        }

        if (!is_string($raw)) {
            return sprintf('arguments were %s, not a JSON object', get_debug_type($raw));
        }

        if (trim($raw) === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return sprintf(
                'arguments were not valid JSON (%s): %s',
                json_last_error_msg(),
                self::excerpt($raw),
            );
        }

        if ($decoded === null || is_array($decoded)) {
            return null;
        }

        return sprintf(
            'arguments decoded to %s, not a JSON object: %s',
            get_debug_type($decoded),
            self::excerpt($raw),
        );
    }

    /**
     * Why $name cannot name a tool, or null when it can.
     *
     * A name carrying `<` or a line break is tool-call markup a server's
     * parser folded into the name — `B\n\n<tool_call` is two calls the model
     * ran together — and no tool is ever called that. Flagged as an argument
     * error too ({@see fromArray()}), so a reply made only of such calls is
     * re-asked like any other wholly broken reply rather than run.
     */
    public static function nameErrorFor(string $name): ?string
    {
        if (strpbrk($name, "<\n\r") === false) {
            return null;
        }

        return sprintf(
            'name "%s" carries tool-call markup, so it names no tool (two calls look to have run together)',
            self::excerpt(trim((string) preg_replace('/\s+/', ' ', $name))),
        );
    }

    /**
     * The objects of a `function.arguments` payload that is several whole
     * JSON objects back to back (`{"a":1}{"b":2}`), in order, or null when it
     * is anything else — one object, broken JSON, or a sequence whose pieces
     * are not all objects. A model that ran two calls of one tool together
     * sends this shape; each object is the arguments of one call.
     *
     * @return list<array<array-key, mixed>>|null
     */
    public static function concatenatedObjects(mixed $raw): ?array
    {
        if (!is_string($raw)) {
            return null;
        }
        $raw = trim($raw);
        if (!str_starts_with($raw, '{') || json_decode($raw) !== null || json_last_error() === JSON_ERROR_NONE) {
            return null;
        }

        // Each piece is the SHORTEST run from its start to a closing brace
        // that decodes: a proper prefix of an object never decodes, so that
        // run is exactly the first whole object, braces inside strings and
        // all, with the JSON parser doing the bracket and string bookkeeping.
        // Only a brace that the end or another object's opening brace
        // follows can close a piece, so every other one — the nested and
        // quoted braces of a large payload — is passed over without a decode.
        $pieces = [];
        $offset = 0;
        $length = strlen($raw);
        while ($offset < $length) {
            $piece = null;
            $end = $offset;
            while (($end = strpos($raw, '}', $end)) !== false) {
                $next = $end + 1 + strspn($raw, " \t\r\n", $end + 1);
                if ($next < $length && strspn($raw, '{', $next, 1) === 0) {
                    $end++;
                    continue;
                }
                $decoded = json_decode(substr($raw, $offset, $end - $offset + 1), true);
                if (is_array($decoded)) {
                    $piece = $decoded;
                    break;
                }
                $end++;
            }
            if ($piece === null || $end === false || ($piece !== [] && array_is_list($piece))) {
                return null;
            }
            $pieces[] = $piece;
            $offset = $end + 1;
            $offset += strspn($raw, " \t\r\n", $offset);
        }

        return count($pieces) >= 2 ? $pieces : null;
    }

    /**
     * The calls one wire call stands for: itself, or — when its arguments
     * are {@see concatenatedObjects()} — one call per object, the first under
     * its own id and the rest under `<id>-2`, `<id>-3`, … so each result still
     * pairs with exactly one call. A wire call with no id gives every piece
     * one of its own, `split_<random>_<n>`: a shared empty id would pair each
     * result with every piece, and a stem derived from the arguments would
     * still collide when one turn repeats the same run-together call. The ids
     * are minted once, as the reply is parsed, and the transcript keeps them.
     *
     * @param array<string, mixed> $data the {@see fromArray()} shape, `rawArguments` carrying the wire text
     * @return list<self>
     */
    public static function fromWire(array $data): array
    {
        $objects = self::concatenatedObjects($data['rawArguments'] ?? null);
        if ($objects === null) {
            return [self::fromArray($data)];
        }

        $calls = [];
        $id = is_string($data['id'] ?? null) ? $data['id'] : '';
        $stem = $id === '' ? 'split_' . bin2hex(random_bytes(6)) : null;
        foreach ($objects as $n => $arguments) {
            $calls[] = self::fromArray([
                'id' => $stem !== null ? $stem . '_' . ($n + 1) : ($n === 0 ? $id : $id . '-' . ($n + 1)),
                'name' => $data['name'] ?? '',
                'arguments' => $arguments,
                'rawArguments' => json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: null,
            ]);
        }

        return $calls;
    }

    public static function fromArray(array $data): self
    {
        $error = $data['argumentsError'] ?? null;
        $name = is_string($data['name'] ?? null) ? $data['name'] : '';
        $error = is_string($error) ? $error : self::nameErrorFor($name);

        return new self(
            id: $data['id'] ?? '',
            name: $data['name'] ?? '',
            arguments: $data['arguments'] ?? [],
            argumentsError: $error,
            rawArguments: is_string($raw = $data['rawArguments'] ?? null) ? $raw : null,
        );
    }

    /**
     * `argumentsError` and `rawArguments` are written only when set, so a
     * call without them keeps the exact three-key shape every existing reader
     * was written against.
     */
    public function toArray(): array
    {
        $array = [
            'id' => $this->id,
            'name' => $this->name,
            'arguments' => $this->arguments,
        ];

        if ($this->argumentsError() !== null) {
            $array['argumentsError'] = $this->argumentsError();
        }

        if ($this->rawArguments() !== null) {
            $array['rawArguments'] = $this->rawArguments();
        }

        return $array;
    }

    /**
     * `$raw` when it is a JSON object that decodes to exactly `$arguments`,
     * else null.
     *
     * Object-only because `function.arguments` is an object in the OpenAI
     * schema: a top-level list or scalar is re-encoded as an object by the
     * formatter rather than replayed. Strict `===` also catches key order and
     * int/float/string drift, so the replayed text and the arguments the tool
     * ran with cannot disagree.
     *
     * @param array<mixed> $arguments
     */
    private static function faithfulRaw(?string $raw, array $arguments): ?string
    {
        if ($raw === null || !str_starts_with(ltrim($raw, " \t\n\r"), '{')) {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return $decoded === $arguments ? $raw : null;
    }

    private static function excerpt(string $raw): string
    {
        if (strlen($raw) <= self::ERROR_EXCERPT_LIMIT) {
            return $raw;
        }

        // mb_strcut never splits a UTF-8 sequence, so the excerpt stays valid
        // text however the cut falls.
        return mb_strcut($raw, 0, self::ERROR_EXCERPT_LIMIT, 'UTF-8') . ' [...]';
    }
}
