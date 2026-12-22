<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Host\BackgroundEvents;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Message;
use SugarCraft\Code\Protocol\Methods\ServerMethods;
use SugarCraft\Code\Server\Ws\Connection;
use SugarCraft\Code\Share\ShareStore;
use SugarCraft\Code\Support\HomeDirectory;

/**
 * What one client may read of an answer or an event, taken out where every
 * one of them passes rather than in each method that makes one.
 *
 * A QUESTION IS FOR WHOEVER MAY ANSWER IT. Its arguments, reason and diff hold
 * commands, paths and file contents nobody has agreed to yet, so a client
 * without the `approve` scope is told that a question is open, of which tool,
 * and nothing else (`withheld`). The call it is about is withheld with it
 * wherever else it stands ({@see WithheldCalls}), and so is the note given
 * with an answer, which is the approver's.
 *
 * A DIRECTORY IS FOR THE OWNER. A viewer token reads the conversations and the
 * project's files, not where on the server they are: a project's root becomes
 * `.`, a path below it one relative to it, the home directory `~`, and any
 * other place its last name. What a conversation or a file says is passed on
 * as it was written.
 *
 * A PINNED VIEWER HAS ITS SESSIONS. A grant pinned to sessions is about those
 * and what they started, in every method and event and whatever scope it has:
 * no other session, no background run or schedule of another session or of the
 * project as a whole is its to read, and nothing beyond its sessions is its to
 * change. {@see Dispatcher} and the gateway hold each named session
 * against it ({@see assertCovers()}), {@see ServerContext::broadcast()} each
 * event ({@see hears()}), and a method that answers for more than one session
 * filters with {@see covers()}. A background run belongs to the session named
 * by its parent tag; one that names none belongs to the project.
 *
 * An event of a type listed in neither {@see AS_WRITTEN} nor {@see PLAIN}
 * reaches such a client empty: whoever adds one says what it holds.
 *
 * An answer is an array where a method of this process made it, and a decoded
 * `\stdClass` where the gateway relays one of another directory's host.
 */
final class ClientSight
{
    /**
     * The methods that answer with what a conversation or a file says, which a
     * viewer reads as it was written, paths included.
     */
    private const ANSWERS_WITH_CONTENT = [
        'session.get', 'session.subscribe', 'session.export', 'tool.output', 'agents.transcript', 'workflow.transcript',
        'bg.output', 'shells.output', 'files.diff', 'files.read', 'media.fetch', 'context.instructionRead',
    ];

    /** The methods whose answer is a text made of transcript rows: the rows are cut before, or by the `withheld` param. */
    public const MADE_OF_ROWS = ['session.export', 'workflow.runs'];

    /** The methods whose answer is about every session unless the `sessions` param says which. */
    private const ACROSS_SESSIONS = ['session.list', 'usage.rollup'];

    /** Methods about the server's directories and nothing else: refused to a viewer whatever its scopes. */
    private const ABOUT_DIRECTORIES = ['fs.listDirs'];

    /** Events that carry what a conversation says. */
    public const AS_WRITTEN = [
        SessionEvent::MESSAGE_CREATED, SessionEvent::TURN_QUEUED, SessionEvent::TURN_DEQUEUED, SessionEvent::TURN_COMPLETED,
        SessionEvent::ASSISTANT_DELTA, SessionEvent::REASONING_DELTA, EventType::ASSISTANT_NARRATION, SessionEvent::ASSISTANT_COMPLETED,
        SessionEvent::TOOL_STARTED, SessionEvent::TOOL_FINISHED, SessionEvent::TOOL_PROGRESS, SessionEvent::TOOL_CLIENT_CALL,
        SessionEvent::SUBAGENT_STARTED, SessionEvent::SUBAGENT_PROGRESS, SessionEvent::SUBAGENT_FINISHED,
        SessionEvent::PROMPT_SUGGESTED,
    ];

    /** Events that carry the server's own words and figures. */
    public const PLAIN = [
        SessionEvent::SESSION_STATUS, SessionEvent::TURN_STARTED, SessionEvent::TURN_STEP, SessionEvent::TURN_STEERED, SessionEvent::TURN_STOPPING,
        SessionEvent::PERMISSION_REQUESTED, SessionEvent::PERMISSION_RESOLVED, SessionEvent::WORKFLOW_PROGRESS, SessionEvent::USAGE_UPDATED,
        SessionEvent::TODO_UPDATED, SessionEvent::SPEND_CAP_BREACHED, SessionEvent::COMPACTION_COMPLETED, SessionEvent::TRANSCRIPT_REWRITTEN,
        SessionEvent::CONTEXT_CHANGED, EventType::SESSION_CREATED, EventType::SESSION_UPDATED, EventType::SESSION_DELETED,
        EventType::PERMISSION_ASKED, EventType::PERMISSION_SETTLED, BackgroundEvents::STARTED, BackgroundEvents::STATUS, BackgroundEvents::COMPLETED,
        EventType::SERVER_TICK, EventType::SERVER_SHUTDOWN, EventType::SERVER_OVERFLOW,
    ];

    /** Fields that name a place on the server, also inside what is otherwise passed on as written. */
    private const PLACES = ['path', 'imagePath', 'workingDirectory', 'sourcePath', 'transcriptLog', 'workflowJournal', 'cwd'];

    /** Fields that hold a call's own arguments, whose `path` is what the model wrote. */
    private const ARGUMENTS = ['arguments', 'pendingToolArguments', 'args'];

    /** What is left of a question whose content is withheld. */
    private const WITHHELD_KEEPS = ['sessionId', 'bgId', 'askId', 'askToken', 'toolCallId', 'tool', 'askedAt', 'expiresAt'];

    /** @param list<string>|null $sessions the sessions it is pinned to; null is every session */
    private function __construct(
        private readonly bool $readsQuestions,
        private readonly bool $readsDirectories,
        private readonly ?array $sessions = null,
    ) {
    }

    public static function of(Client $client): self
    {
        $viewer = $client->principal() === 'viewer';

        return new self($client->hasScope(Scope::Approve), !$viewer, $viewer ? $client->viewerSessions() : null);
    }

    /**
     * What $connection reads of another directory's host, which answers its
     * gateway as the owner. The same rule as {@see of()}: a connection without
     * a list of scopes is the owner's.
     */
    public static function ofConnection(Connection $connection): self
    {
        $viewer = $connection->principal() === 'viewer';

        return new self(
            \in_array(Scope::Approve->value, $connection->scopes() ?? ($viewer ? [] : [Scope::Approve->value]), true),
            !$viewer,
            $viewer ? $connection->viewerSessions() : null,
        );
    }

    /** What the owner reads: everything. */
    public static function whole(): self
    {
        return new self(true, true);
    }

    /** Whether everything is this client's to read, so nothing need be looked at. */
    public function isWhole(): bool
    {
        return $this->readsQuestions && $this->readsDirectories && !$this->isPinned();
    }

    public function readsQuestions(): bool
    {
        return $this->readsQuestions;
    }

    public function readsDirectories(): bool
    {
        return $this->readsDirectories;
    }

    /** Whether this client is about some sessions only. */
    public function isPinned(): bool
    {
        return $this->sessions !== null;
    }

    /** @return list<string>|null the sessions this client is about; null is every session */
    public function sessions(): ?array
    {
        return $this->sessions;
    }

    /**
     * This client's sight, of $sessions alone when it is given: what a gateway
     * says of its own client, which to the host it asks is the owner. It takes
     * away, so whoever sends it learns no more by it.
     *
     * @param list<string>|null $sessions
     */
    public function within(?array $sessions): self
    {
        return $sessions === null ? $this : new self($this->readsQuestions, $this->readsDirectories, \array_values(\array_filter($sessions, $this->covers(...))));
    }

    /**
     * The params by which the gateway tells another directory's host what of
     * the answer to $method is not for this client, where nothing can be taken
     * from the answer afterwards ({@see within()}, {@see CallContext::rowsToRead()}).
     *
     * @return array{withheld?: true, sessions?: list<string>}
     */
    public function toldToAHost(string $method): array
    {
        $told = !$this->readsQuestions && \in_array($method, self::MADE_OF_ROWS, true) ? ['withheld' => true] : [];

        return $this->sessions !== null && \in_array($method, self::ACROSS_SESSIONS, true) ? $told + ['sessions' => $this->sessions] : $told;
    }

    /** Whether what belongs to $sessionId is this client's; null is what belongs to no session. */
    public function covers(?string $sessionId): bool
    {
        return $this->sessions === null || ($sessionId !== null && \in_array($sessionId, $this->sessions, true));
    }

    /** @throws RpcError when what belongs to $sessionId (null: to the project) is not this client's */
    public function assertCovers(?string $sessionId): void
    {
        if (!$this->covers($sessionId)) {
            throw RpcError::of(ErrorCode::Forbidden, Lang::t('cli.serve.tokens.session_denied'), 'viewer_session_denied');
        }
    }

    /**
     * Whether $event, sent to every client of the server, is this client's to
     * hear: one about no session is everybody's.
     *
     * @param \Closure(string): ?string $parentOf the session that started a background run, by the run's id
     */
    public function hears(EventEnvelope $event, \Closure $parentOf): bool
    {
        if (!$this->isPinned()) {
            return true;
        }
        $data = $event->data;
        // The question of a background run names the run where a session's names the session.
        if (\is_string($data['bgId'] ?? null)) {
            return $this->covers($parentOf($data['bgId']));
        }
        $sessionId = match ($event->type) {
            EventType::SESSION_CREATED, EventType::SESSION_UPDATED, EventType::SESSION_DELETED => $data['id'] ?? '',
            default => $data['sessionId'] ?? null,
        };

        return $sessionId === null || $this->covers(\is_string($sessionId) ? $sessionId : null);
    }

    /** Two clients of the same key read the same, so what is made for one serves the other. */
    public function key(): string
    {
        return ($this->readsQuestions ? 'q' : '-') . ($this->readsDirectories ? 'd' : '-') . ($this->sessions === null ? '' : \implode(',', $this->sessions));
    }

    /** @throws RpcError when $method is about nothing this client may read */
    public function assertMayCall(string $method): void
    {
        if (!$this->readsDirectories && \in_array($method, self::ABOUT_DIRECTORIES, true)) {
            throw RpcError::of(ErrorCode::Forbidden, 'the directories of the server are the owner\'s to read', 'owner_only');
        }
    }

    /**
     * $event as this client may read it; the same object when nothing is taken out.
     *
     * @param string|null $root the project the event is about
     */
    public function event(EventEnvelope $event, ?string $root = null): EventEnvelope
    {
        if ($this->isWhole()) {
            return $event;
        }
        $data = $this->eventData($event->type, $event->data, $root);

        return $data === $event->data ? $event : $event->withOnly($data);
    }

    /**
     * The data of an event of $type as this client may read it.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function eventData(string $type, array $data, ?string $root = null): array
    {
        if ($this->isWhole()) {
            return $data;
        }
        $asWritten = \in_array($type, self::AS_WRITTEN, true);
        if (!$asWritten && !\in_array($type, self::PLAIN, true)) {
            return [];
        }
        if (!$this->readsQuestions) {
            $data = $this->eventWithoutCalls($type, $data);
        }
        if ($this->readsDirectories) {
            return $data;
        }
        if (\array_key_exists('cwd', $data)) {
            $data['cwd'] = null;
        }
        if (($data['kind'] ?? null) === 'trust') {
            return $this->trust($data);
        }

        return (array) ($asWritten ? self::placesIn($root, $data) : self::withoutPlaces($root, $data));
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function eventWithoutCalls(string $type, array $data): array
    {
        switch ($type) {
            case SessionEvent::PERMISSION_REQUESTED:
            case EventType::PERMISSION_ASKED:
                return ($data['kind'] ?? null) === 'trust' ? $data : $this->question($data);
            case SessionEvent::PERMISSION_RESOLVED:
            case EventType::PERMISSION_SETTLED:
                unset($data['note'], $data['pattern']);

                return $data;
            case SessionEvent::TOOL_STARTED:
                return WithheldCalls::started($data);
            case SessionEvent::TOOL_FINISHED:
                return WithheldCalls::finished($data);
            case SessionEvent::SUBAGENT_STARTED:
            case SessionEvent::SUBAGENT_PROGRESS:
            case SessionEvent::SUBAGENT_FINISHED:
                return (array) WithheldCalls::beat($data);
            default:
                return $data;
        }
    }

    /**
     * $rows of a transcript as this client may read them, for a method of
     * {@see MADE_OF_ROWS}.
     *
     * @param list<Message> $rows
     *
     * @return list<Message>
     */
    public function messages(array $rows): array
    {
        return $this->readsQuestions ? $rows : WithheldCalls::messages($rows);
    }

    /**
     * The answer to $method as this client may read it.
     *
     * @param string|null $root the project the answer is about
     */
    public function answer(string $method, mixed $result, ?string $root): mixed
    {
        if ($this->isWhole()) {
            return $result;
        }
        $isObject = $result instanceof \stdClass;
        if (!$isObject && !\is_array($result)) {
            return $result;
        }

        $answer = (array) $result;
        if (!$this->readsQuestions) {
            $answer = $this->withoutCalls($method, $answer);
        }
        if (!$this->readsDirectories) {
            $answer = $this->withoutDirectories($method, $answer, $root);
        }

        return $isObject ? (object) $answer : $answer;
    }

    /** $refusal as this client may read it. */
    public function refusal(RpcError $refusal, ?string $root = null): RpcError
    {
        if ($this->isWhole()) {
            return $refusal;
        }
        $data = $refusal->data;
        if (!$this->readsQuestions && \is_array($data['resolved'] ?? null)) {
            unset($data['resolved']['note'], $data['resolved']['pattern']);
        }
        if ($this->readsDirectories) {
            return RpcError::of($refusal->errorCode, $refusal->getMessage(), $refusal->kind, $data);
        }
        unset($data['root']);

        return RpcError::of($refusal->errorCode, (string) self::withoutPlaces($root, $refusal->getMessage()), $refusal->kind, (array) self::withoutPlaces($root, $data));
    }

    /**
     * $value with every path below $root, at any depth, made relative to it,
     * and the home directory written `~`.
     */
    public static function relative(?string $root, mixed $value): mixed
    {
        return self::mapped($value, static function (string $text) use ($root): string {
            foreach ([[$root, '.'], [HomeDirectory::resolved(), '~']] as [$directory, $short]) {
                $text = self::shortened($text, $directory, $short);
            }

            return $text;
        });
    }

    /** {@see relative()}, and of any other absolute path the last name: `/opt/shared/app.json` is `…/app.json`. */
    private static function withoutPlaces(?string $root, mixed $value): mixed
    {
        return self::mapped(self::relative($root, $value), static fn (string $text): string => (string) \preg_replace(
            '~(?<![\w:/\\\\.\~\x80-\xff-])(?:/|[A-Za-z]:[\\\\/])(?:[^\s/\\\\:\'"`,;|()<>]+[/\\\\])+([^\s/\\\\:\'"`,;|()<>]*)~',
            '…/$1',
            $text,
        ));
    }

    /** $value with only its fields that name a place ({@see PLACES}) made so, at any depth outside a call's arguments. */
    private static function placesIn(?string $root, mixed $value): mixed
    {
        if (!\is_array($value) && !$value instanceof \stdClass) {
            return $value;
        }
        $changed = [];
        foreach ((array) $value as $key => $item) {
            // Where a project lies is said by nothing but its root.
            if ($key === 'root' && \is_string($item)) {
                continue;
            }
            $changed[$key] = match (true) {
                \in_array($key, self::ARGUMENTS, true) => $item,
                \is_string($item) && \in_array($key, self::PLACES, true) => self::withoutPlaces($root, $item),
                default => self::placesIn($root, $item),
            };
        }

        return $value instanceof \stdClass ? (object) $changed : $changed;
    }

    /** @param \Closure(string): string $change of every string in $value */
    private static function mapped(mixed $value, \Closure $change): mixed
    {
        if (\is_string($value)) {
            return $change($value);
        }
        if (!\is_array($value) && !$value instanceof \stdClass) {
            return $value;
        }
        $changed = \array_map(static fn (mixed $item): mixed => self::mapped($item, $change), (array) $value);

        return $value instanceof \stdClass ? (object) $changed : $changed;
    }

    /** $text with $directory written $short, and only where the whole name of it stands. */
    private static function shortened(string $text, ?string $directory, string $short): string
    {
        $directory = \rtrim((string) $directory, '/');
        if ($directory === '' || !\str_contains($text, $directory)) {
            return $text;
        }
        $name = \preg_quote($directory, '~');
        // `/srv/app` is not in `/srv/app-old`, nor in `/mnt/srv/app`.
        $before = '(?<![\w.\x80-\xff-])';
        if ($short === '.') {
            $text = (string) \preg_replace('~' . $before . $name . '/(?=[^\s/])~', '', $text);
        }

        return (string) \preg_replace('~' . $before . $name . '(?![\w\x80-\xff-]|\.[\w\x80-\xff])~', $short, $text);
    }

    /**
     * $answer without what its open questions hold, and the calls nobody has
     * agreed to.
     *
     * @param array<array-key, mixed> $answer
     *
     * @return array<array-key, mixed>
     */
    private function withoutCalls(string $method, array $answer): array
    {
        $items = \is_array($answer['items'] ?? null) ? $answer['items'] : [];
        switch ($method) {
            case 'permission.pending':
                $answer['items'] = \array_map(fn (mixed $row): array => $this->question((array) $row), $items);
                break;
            case 'agents.subtree':
                $answer['items'] = \array_map(WithheldCalls::beat(...), $items);
                break;
            case 'agents.transcript':
            case 'workflow.transcript':
                $answer['items'] = WithheldCalls::log($items);
                break;
            case 'context.sources':
                $breakdown = (array) ($answer['breakdown'] ?? []);
                if (\is_array($breakdown['largest'] ?? null)) {
                    $answer['breakdown'] = ['largest' => \array_map(WithheldCalls::sizeOfRow(...), $breakdown['largest'])] + $breakdown;
                }
                break;
            case 'session.list':
                // What the words of a search stand between, in any row of the session.
                $answer['items'] = \array_map(static fn (mixed $row): array => ['snippet' => null] + (array) $row, $items);
                break;
            case 'tool.output':
                $answer = WithheldCalls::output($answer);
                break;
        }
        foreach (['pendingAsks' => fn (mixed $row): array => $this->question((array) $row), 'messages' => WithheldCalls::row(...), 'subagents' => WithheldCalls::beat(...)] as $list => $withheld) {
            if (\is_array($answer[$list] ?? null)) {
                $answer[$list] = \array_map($withheld, $answer[$list]);
            }
        }
        if (\is_array($answer['snapshot'] ?? null) || ($answer['snapshot'] ?? null) instanceof \stdClass) {
            $answer['snapshot'] = $this->withoutCalls('', (array) $answer['snapshot']);
        }
        // `server.hello` resubscribes a client that says what it followed.
        if (\is_array($answer['resumed'] ?? null)) {
            $answer['resumed'] = \array_map(fn (mixed $row): array => $this->withoutCalls('', (array) $row), $answer['resumed']);
        }

        return $answer;
    }

    /**
     * @param array<array-key, mixed> $answer
     *
     * @return array<array-key, mixed>
     */
    private function withoutDirectories(string $method, array $answer, ?string $root): array
    {
        if ($method === ServerMethods::HELLO) {
            foreach (['server', 'features'] as $part) {
                if (!\is_array($answer[$part] ?? null)) {
                    continue;
                }
                if (\array_key_exists('root', $answer[$part])) {
                    $answer[$part]['root'] = null;
                }
                if (isset($answer[$part]['dirBrowse']['root'])) {
                    $answer[$part]['dirBrowse']['root'] = null;
                }
            }

            return (array) self::placesIn($root, $answer);
        }

        if (\is_array($answer['trusts'] ?? null)) {
            $answer['trusts'] = \array_map(fn (mixed $row): array => $this->trust((array) $row), $answer['trusts']);
        }
        unset($answer['root']);
        if (\array_key_exists('cwd', $answer)) {
            $answer['cwd'] = null;
        }
        if (\is_array($answer['items'] ?? null)) {
            $answer['items'] = \array_map(self::withoutItsDirectory(...), $answer['items']);
        }

        $shown = (array) (\in_array($method, self::ANSWERS_WITH_CONTENT, true)
            ? self::placesIn($root, $answer)
            : self::withoutPlaces($root, $answer));

        return $method === 'session.shares' ? self::withLinks($shown, $answer) : $shown;
    }

    /**
     * $shown with the page of each share as $answer names it: `/s/<token>` is
     * an address of this server, not a file on it, and useless when cut.
     *
     * @param array<array-key, mixed> $shown
     * @param array<array-key, mixed> $answer
     *
     * @return array<array-key, mixed>
     */
    private static function withLinks(array $shown, array $answer): array
    {
        foreach (\is_array($answer['items'] ?? null) ? $answer['items'] : [] as $i => $row) {
            $path = ((array) $row)['path'] ?? null;
            if (!\is_string($path) || \preg_match('~\A/' . ShareStore::URL_PREFIX . '/\w+\z~', $path) !== 1) {
                continue;
            }
            $shown['items'][$i] = $row instanceof \stdClass
                ? (object) (['path' => $path] + (array) $shown['items'][$i])
                : ['path' => $path] + $shown['items'][$i];
        }

        return $shown;
    }

    /** A listed session or prompt without the directory it runs in. */
    private static function withoutItsDirectory(mixed $row): mixed
    {
        $item = $row instanceof \stdClass ? (array) $row : $row;
        if (!\is_array($item) || \array_is_list($item)) {
            return $row;
        }
        if (\array_key_exists('cwd', $item)) {
            $item['cwd'] = null;
        }
        unset($item['root']);

        return $row instanceof \stdClass ? (object) $item : $item;
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return array<array-key, mixed>
     */
    private function question(array $row): array
    {
        return \array_intersect_key($row, \array_flip(self::WITHHELD_KEEPS)) + ['arguments' => new \stdClass(), 'options' => [], 'withheld' => true];
    }

    /**
     * A trust prompt names the project's directory in its reason too.
     *
     * @param array<array-key, mixed> $row
     *
     * @return array<array-key, mixed>
     */
    private function trust(array $row): array
    {
        $root = $row['root'] ?? null;

        return (array) self::withoutPlaces(\is_string($root) ? $root : null, $row);
    }
}
