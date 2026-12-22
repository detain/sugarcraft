<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Protocol\Methods\ServerMethods;
use SugarCraft\Code\Support\HomeDirectory;

/**
 * What one client may read of an answer or an event, taken out where every
 * one of them passes rather than in each method that makes one.
 *
 * A QUESTION IS FOR WHOEVER MAY ANSWER IT. Its arguments, reason and diff hold
 * commands, paths and file contents nobody has agreed to yet, so a client
 * without the `approve` scope is told that a question is open, of which tool,
 * and nothing else (`withheld`). The note given with an answer is left out of
 * its settling for the same reason.
 *
 * A DIRECTORY IS FOR THE OWNER. A viewer token reads conversations, not the
 * server's file system: a project's root becomes `.`, a path below it one
 * relative to it, and the home directory `~`. What a conversation or a file
 * says is passed on as it was written.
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
        'session.get', 'session.subscribe', 'session.export', 'tool.output', 'agents.transcript',
        'bg.output', 'shells.output', 'files.diff', 'files.read', 'media.fetch', 'context.instructionRead',
    ];

    /** What is left of a question whose content is withheld. */
    private const WITHHELD_KEEPS = ['sessionId', 'bgId', 'askId', 'toolCallId', 'tool', 'askedAt', 'expiresAt'];

    private function __construct(
        private readonly bool $readsQuestions,
        private readonly bool $readsDirectories,
    ) {
    }

    public static function of(Client $client): self
    {
        return new self($client->hasScope(Scope::Approve), $client->principal() !== 'viewer');
    }

    /** What a viewer token reads of another directory's host, which answers its gateway as the owner. */
    public static function viewer(): self
    {
        return new self(false, false);
    }

    /** Whether everything is this client's to read, so nothing need be looked at. */
    public function isWhole(): bool
    {
        return $this->readsQuestions && $this->readsDirectories;
    }

    /** $event as this client may read it; the same object when nothing is taken out. */
    public function event(EventEnvelope $event): EventEnvelope
    {
        if ($this->isWhole()) {
            return $event;
        }
        $data = $this->eventData($event->type, $event->data);

        return $data === $event->data ? $event : $event->withOnly($data);
    }

    /**
     * The data of an event of $type as this client may read it.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public function eventData(string $type, array $data): array
    {
        if ($type === SessionEvent::PERMISSION_REQUESTED || $type === EventType::PERMISSION_ASKED) {
            return ($data['kind'] ?? null) === 'trust' ? $this->trust($data) : $this->question($data);
        }
        if ($type === SessionEvent::PERMISSION_RESOLVED && !$this->readsQuestions) {
            unset($data['note']);
        }

        return $data;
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

        $answer = $this->questions($method, (array) $result);
        if (!$this->readsDirectories) {
            $answer = self::withoutDirectories($method, $answer, $root);
        }

        return $isObject ? (object) $answer : $answer;
    }

    /** $refusal as this client may read it: one that names a session's directory says so without it. */
    public function refusal(RpcError $refusal): RpcError
    {
        return $this->readsDirectories || !\array_key_exists('root', $refusal->data)
            ? $refusal
            : RpcError::of($refusal->errorCode, $refusal->getMessage(), $refusal->kind, \array_diff_key($refusal->data, ['root' => true]));
    }

    /**
     * $value with every path below $root, at any depth, made relative to it,
     * and the home directory written `~`.
     */
    public static function relative(?string $root, mixed $value): mixed
    {
        if (\is_string($value)) {
            foreach ([[$root, '.'], [HomeDirectory::resolved(), '~']] as [$directory, $short]) {
                $value = self::shortened($value, $directory, $short);
            }

            return $value;
        }
        if (\is_array($value)) {
            return \array_map(static fn (mixed $item): mixed => self::relative($root, $item), $value);
        }
        if ($value instanceof \stdClass) {
            $copy = new \stdClass();
            foreach (\get_object_vars($value) as $key => $item) {
                $copy->{$key} = self::relative($root, $item);
            }

            return $copy;
        }

        return $value;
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
     * Every open question and trust prompt an answer lists.
     *
     * @param array<array-key, mixed> $answer
     *
     * @return array<array-key, mixed>
     */
    private function questions(string $method, array $answer): array
    {
        if ($method === 'permission.pending' && \is_array($answer['items'] ?? null)) {
            $answer['items'] = \array_map(fn (mixed $row): array => $this->question((array) $row), $answer['items']);
        }
        if (\is_array($answer['pendingAsks'] ?? null)) {
            $answer['pendingAsks'] = \array_map(fn (mixed $row): array => $this->question((array) $row), $answer['pendingAsks']);
        }
        if (\is_array($answer['trusts'] ?? null)) {
            $answer['trusts'] = \array_map(fn (mixed $row): array => $this->trust((array) $row), $answer['trusts']);
        }
        if (\is_array($answer['snapshot'] ?? null) || ($answer['snapshot'] ?? null) instanceof \stdClass) {
            $answer['snapshot'] = $this->questions($method, (array) $answer['snapshot']);
        }
        // `server.hello` resubscribes a client that says what it followed.
        if (\is_array($answer['resumed'] ?? null)) {
            $answer['resumed'] = \array_map(fn (mixed $row): array => $this->questions($method, (array) $row), $answer['resumed']);
        }

        return $answer;
    }

    /**
     * @param array<array-key, mixed> $answer
     *
     * @return array<array-key, mixed>
     */
    private static function withoutDirectories(string $method, array $answer, ?string $root): array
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

            return $answer;
        }

        unset($answer['root']);
        if (!\in_array($method, self::ANSWERS_WITH_CONTENT, true)) {
            $answer = (array) self::relative($root, $answer);
        }
        if (\array_key_exists('cwd', $answer)) {
            $answer['cwd'] = null;
        }
        if (\is_array($answer['items'] ?? null)) {
            $answer['items'] = \array_map(self::withoutItsDirectory(...), $answer['items']);
        }

        return $answer;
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
        if ($this->readsQuestions) {
            return $row;
        }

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

        return $this->readsDirectories ? $row : (array) self::relative(\is_string($root) ? $root : null, $row);
    }
}
