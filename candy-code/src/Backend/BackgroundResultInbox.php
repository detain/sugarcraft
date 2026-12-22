<?php

declare(strict_types=1);

namespace SugarCraft\Code\Backend;

use SugarCraft\Code\Agents\Live\AgentInbox;
use SugarCraft\Code\Messages\UserMessage;

/**
 * Settled background results handed to the session's RUNNING turn: the
 * {@see TurnInbox} the main turn child drains at each step boundary, beside
 * {@see EngineBackend::mainMailbox()} and {@see McpBackgroundInbox}.
 *
 * WHY. Chat's background poll learns that a `/bg` session or a background
 * `Task` settled. With no turn running it starts one with the result, as
 * before. While a turn runs, the result used to wait for that turn to
 * settle, and a turn waiting on a long step kept the agent from acting on
 * every background lane that finished meanwhile. Now the poll
 * {@see post()}s the result here, and the turn reads it at its next step.
 *
 * EXACTLY ONCE. Chat still holds the result on its prompt queue, like a
 * steer ({@see \SugarCraft\Code\Chat\QueuedPrompt::$backgroundResultId}).
 * Each result is one file, and whoever unlinks it owns it: the turn child in
 * {@see drain()}, or the settle in {@see withdraw()}. `unlink()` succeeds for
 * exactly one caller, so no lock is needed. When the settle wins, the turn
 * never read the result (it arrived during the final step, or the turn could
 * not drain), and the queue sends it as the next turn. When the child won,
 * the settled transcript carries the row ({@see content()}) and the queue
 * drops the entry. A child that took the file but whose transcript never
 * came back (a hard cancel) leaves no row, so the queue sends it again:
 * the conversation the next turn sees never had it.
 *
 * SIGNED. The directory is the user's, so any process the user runs can
 * write into it, including a command a prompt injection talked the agent
 * into. A file here is read as a user-role row, so each one carries an HMAC
 * under the launch key ({@see AgentInbox::launchKey()}): minted in the TUI
 * before any turn forks, inherited by the turn child in memory, and never
 * written anywhere. A file that fails the check is consumed and dropped.
 *
 * WHERE: `~/.candy-code/background-results/<session>/<id>.json`, the
 * directory `0700` and the files `0600`, beside the agent mailboxes.
 */
final class BackgroundResultInbox implements TurnInbox
{
    /**
     * The lead of a delivered row. It tells the model why results appear in
     * the middle of its own turn, and the settle recognizes a delivered row
     * by these exact bytes ({@see content()}). One row can carry several
     * results: Chat joins the ones that settle before the same boundary.
     */
    public const PREFIX = "[Background work finished while this turn was running; the results follow.]\n";

    public const DIR_NAME = 'background-results';

    private const SUFFIX = '.json';

    private const ID_PATTERN = '/^[0-9]{20}-[0-9a-f]{12}$/';

    private function __construct(
        private readonly string $directory,
        #[\SensitiveParameter]
        private readonly string $key,
    ) {
    }

    /** The inbox kept in $directory, signing and verifying with $key. */
    public static function new(string $directory, #[\SensitiveParameter] string $key): self
    {
        return new self(rtrim($directory, '/'), $key);
    }

    /**
     * Session $sessionId's inbox below $root (default {@see defaultRoot()}),
     * signed with $key (default {@see AgentInbox::launchKey()}). Null when
     * there is no owned home to keep it under.
     */
    public static function forSession(string $sessionId, #[\SensitiveParameter] ?string $key = null, ?string $root = null): ?self
    {
        $root ??= self::defaultRoot();
        if ($root === null) {
            return null;
        }
        $segment = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $sessionId);
        if ($segment === '' || $segment === '.' || $segment === '..') {
            $segment = '_';
        }

        return self::new(rtrim($root, '/') . '/' . $segment, $key ?? AgentInbox::launchKey());
    }

    /**
     * `~/.candy-code/background-results`, under the same owned home as the
     * agent mailboxes ({@see AgentInbox::defaultRoot()}), so a test run's
     * pinned sandbox holds it too. Null when there is no owned home.
     */
    public static function defaultRoot(): ?string
    {
        $mailboxes = AgentInbox::defaultRoot();

        return $mailboxes === null ? null : \dirname($mailboxes) . '/' . self::DIR_NAME;
    }

    /** The row a result of $text is delivered as. */
    public static function content(string $text): string
    {
        return self::PREFIX . $text;
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /**
     * Leave $text for the running turn and answer its id. The file appears
     * whole (written aside, then renamed), so a drain never reads half of it.
     *
     * @throws \RuntimeException when the inbox cannot be written
     */
    public function post(string $text): string
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o700, true) && !is_dir($this->directory)) {
            throw new \RuntimeException("cannot create the background result inbox {$this->directory}");
        }
        $id = str_pad((string) hrtime(true), 20, '0', STR_PAD_LEFT) . '-' . bin2hex(random_bytes(6));
        $payload = json_encode(['id' => $id, 'text' => $text, 'hmac' => $this->sign($id, $text)], JSON_THROW_ON_ERROR);
        $aside = $this->directory . '/.' . $id . '.tmp';
        $umask = umask(0o077);
        try {
            $written = @file_put_contents($aside, $payload);
        } finally {
            umask($umask);
        }
        if ($written !== \strlen($payload) || !@rename($aside, $this->path($id))) {
            @unlink($aside);
            throw new \RuntimeException("cannot write to the background result inbox {$this->directory}");
        }

        return $id;
    }

    /** Whether result $id is still waiting: no turn has taken it and no settle has withdrawn it. */
    public function holds(string $id): bool
    {
        if (preg_match(self::ID_PATTERN, $id) !== 1) {
            return false;
        }
        clearstatcache(true, $this->path($id));

        return is_file($this->path($id));
    }

    /**
     * Take result $id back, untouched by any turn. True when it was still
     * waiting and is now this caller's to deliver; false when a turn already
     * took it, or it was never here.
     */
    public function withdraw(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1 && @unlink($this->path($id));
    }

    /**
     * Never: a finished background run is information, like a sub-agent's
     * reply, so it waits for the step boundary and cuts nothing short.
     */
    public function interrupting(): bool
    {
        return false;
    }

    /**
     * Every waiting result, oldest first, as the rows to append. A file is
     * delivered only when this call's unlink of it succeeds, so a result the
     * settle withdrew at the same moment is never delivered twice.
     */
    public function drain(int $step): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }
        $files = glob($this->directory . '/*' . self::SUFFIX) ?: [];
        sort($files, SORT_STRING);

        $rows = [];
        foreach ($files as $file) {
            $raw = @file_get_contents($file);
            if ($raw === false || !@unlink($file)) {
                continue;
            }
            $text = $this->verified(basename($file, self::SUFFIX), $raw);
            if ($text !== null) {
                $rows[] = UserMessage::notice(self::content($text));
            }
        }

        return $rows;
    }

    /** The text of a result file named $id holding $raw, or null when it is malformed or its signature fails. */
    private function verified(string $id, string $raw): ?string
    {
        $data = json_decode($raw, true);
        if (!\is_array($data) || ($data['id'] ?? null) !== $id || !\is_string($data['text'] ?? null) || !\is_string($data['hmac'] ?? null)) {
            return null;
        }

        return hash_equals($this->sign($id, $data['text']), $data['hmac']) ? $data['text'] : null;
    }

    private function sign(string $id, string $text): string
    {
        return hash_hmac('sha256', $id . "\n" . $text, $this->key);
    }

    private function path(string $id): string
    {
        return $this->directory . '/' . $id . self::SUFFIX;
    }
}
