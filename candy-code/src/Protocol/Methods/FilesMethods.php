<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Host\Commands\Checkpoints;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\SessionProject;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tools\PathJail;
use SugarCraft\Code\Workspace\CheckpointDiff;
use SugarCraft\Code\Workspace\GitRunner;
use SugarCraft\Code\Workspace\WorkspaceCheckpointer;

/**
 * `files.*` (Appendix O §6.3): what changed in the workspace, and a file's
 * text — read-only, jailed to the project root ({@see PathJail}, the jail the
 * tools themselves use), size-capped.
 */
final class FilesMethods
{
    public const MAX_READ_BYTES = 1_048_576;

    public const MAX_DIFF_BYTES = 2_097_152;

    private const GIT_TIMEOUT_SECONDS = 10.0;

    private const REF_PATTERN = '/^[A-Za-z0-9._\/@{}~^-]{1,128}$/';

    /**
     * How far back `files.diff` looks for checkpoint bases — the same scan
     * width the TUI's own diff-review loop uses, so the web selector never
     * sees more bases than the terminal can walk.
     */
    private const CHECKPOINT_SCAN = 1000;

    /**
     * Keeps git to the root it runs in, which may be a directory of a larger
     * repository, as a checkpoint's diff is. Paths stay the repository's own.
     */
    private const INSIDE_ROOT = ['--', '.'];

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('files.diff', Scope::Read, 'The workspace\'s uncommitted changes to tracked files, as a unified diff.', self::diff(...)));
        $registry->add(MethodSpec::new('files.changed', Scope::Read, 'The workspace\'s changed and untracked files.', self::changed(...)));
        $registry->add(MethodSpec::new('files.read', Scope::Read, 'A file under the project root, read-only and size-capped.', self::read(...)));
    }

    /**
     * `files.diff`: the workspace's uncommitted changes as a unified diff,
     * either against HEAD (the plain `git diff` path) or against an earlier
     * checkpoint's captured workspace (`checkpoint: N`, counted the same way
     * `/diff n` counts on the terminal — 1 is the most recent base). Either
     * way the answer reports how many checkpoint bases exist for the session,
     * so a client can offer the choice without a second round-trip. With
     * `turnOnly` it is what the one turn before that base changed, the diff
     * review's per-turn view.
     *
     * @return array<string, mixed>
     */
    private static function diff(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);
        $checkpoint = $params->optionalInt('checkpoint', 1);
        $turnOnly = $params->bool('turnOnly');
        if ($turnOnly && $checkpoint === null) {
            throw RpcError::invalidParams('turnOnly needs a checkpoint', 'turn_without_checkpoint');
        }
        if ($checkpoint !== null) {
            if ($params->has('ref')) {
                throw RpcError::invalidParams('ref and checkpoint are mutually exclusive', 'ref_with_checkpoint');
            }

            return self::diffAgainstCheckpoint($call, $params, $checkpoint, $turnOnly);
        }

        $ref = $params->optionalString('ref', 128) ?? 'HEAD';
        if (\preg_match(self::REF_PATTERN, $ref) !== 1 || \str_starts_with($ref, '-')) {
            throw RpcError::invalidParams('ref is not a git revision');
        }
        $captured = self::git($call)->capture(self::MAX_DIFF_BYTES, 'diff', '--no-color', '--no-ext-diff', $ref, ...self::INSIDE_ROOT);
        self::refuseFailure($captured);

        return [
            'ref' => $ref,
            'diff' => $captured['stdout'],
            'truncated' => $captured['stdoutDropped'] > 0,
            'checkpoints' => self::checkpointBaseCount($call, $params),
            'omittedLines' => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function diffAgainstCheckpoint(CallContext $call, Params $params, int $checkpoint, bool $turnOnly): array
    {
        if (!$params->has('sessionId')) {
            throw RpcError::invalidParams('checkpoint needs a sessionId', 'checkpoint_without_session');
        }
        $store = $call->server->store();
        if ($store === null) {
            throw RpcError::of(ErrorCode::UnsupportedInServer, 'this server has no session store', 'no_store');
        }
        $checkpointer = $store->workspaceCheckpointer(self::root($call));
        $bases = self::checkpointBases($store, SessionMethods::sessionId($params), $checkpointer);
        if ($bases === []) {
            throw RpcError::of(ErrorCode::Conflict, 'this session has no workspace checkpoints', 'no_checkpoints');
        }

        if ($turnOnly && \count($bases) < 2) {
            throw RpcError::of(ErrorCode::Conflict, 'this session has only one workspace checkpoint, so no turn to compare it with', 'no_earlier_checkpoint');
        }

        // Clamped like DiffReviewSource::load(): asking for more bases than
        // exist settles on the oldest one rather than refusing twice.
        $position = \min($checkpoint, \count($bases) - ($turnOnly ? 1 : 0)) - 1;
        $target = $bases[$position];
        $older = $turnOnly ? $bases[$position + 1] : null;
        $diff = $older === null
            ? CheckpointDiff::of($checkpointer, $target['workspace'])
            : CheckpointDiff::between($checkpointer, $older['workspace'], $target['workspace']);
        if (\is_string($diff)) {
            // The reason can name server absolute paths (a gitDir that is
            // gone, a project directory that does not exist), and the machine
            // meaning already rides the `kind` — so nothing but a fixed
            // literal goes on the wire. The cause is not swallowed either
            // (ISS-057): the caller that hides it owes it to the server's
            // log sink, the same line the bg.spawn refusal writes.
            $call->server->logError(new \RuntimeException($diff), 'files.diff checkpoint diff failed');

            throw RpcError::of(ErrorCode::Conflict, 'the checkpoint diff is unavailable', 'checkpoint_diff_failed');
        }

        return [
            'ref' => 'checkpoint:' . ($older === null ? '' : $older['index'] . '..') . $target['index'],
            'diff' => $diff->patch,
            'truncated' => $diff->omittedLines > 0,
            'checkpoints' => \count($bases),
            'omittedLines' => $diff->omittedLines,
        ];
    }

    /**
     * The session's checkpoint positions that actually carry a snapshot of
     * this project, newest first — the same filter the TUI review loop
     * applies, so the RPC and the terminal agree on what a base is.
     *
     * @return list<array{index: int, workspace: array<array-key, mixed>}>
     */
    private static function checkpointBases(EnhancedSessionStore $store, string $sessionId, WorkspaceCheckpointer $checkpointer): array
    {
        $bases = [];
        foreach (Checkpoints::fileCheckpointPositions($store, $sessionId, self::CHECKPOINT_SCAN) as $position) {
            $workspace = $position['workspace'];
            if (\is_array($workspace) && WorkspaceCheckpointer::isCaptured($workspace) && $checkpointer->refusalOf($workspace) === null) {
                $bases[] = ['index' => (int) $position['index'], 'workspace' => $workspace];
            }
        }

        return $bases;
    }

    /**
     * How many bases the HEAD-path answer should report: zero whenever a
     * count is impossible (no session named, no store) — the HEAD diff itself
     * stands regardless, so counting is best-effort, never a refusal.
     */
    private static function checkpointBaseCount(CallContext $call, Params $params): int
    {
        if (!$params->has('sessionId')) {
            return 0;
        }
        $store = $call->server->store();
        if ($store === null) {
            return 0;
        }

        return \count(self::checkpointBases($store, SessionMethods::sessionId($params), $store->workspaceCheckpointer(self::root($call))));
    }

    /** @return array<string, mixed> */
    private static function changed(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);
        $captured = self::git($call)->capture(self::MAX_DIFF_BYTES, 'status', '--porcelain=v1', '-z', '--untracked-files=all', ...self::INSIDE_ROOT);
        self::refuseFailure($captured);
        // Where the root is in its repository: '' at the top, else `sub/dir/`.
        $prefix = \rtrim(self::git($call)->run('rev-parse', '--show-prefix')['stdout'], "\n");

        $items = [];
        $records = \explode("\0", $captured['stdout']);
        for ($i = 0, $n = \count($records); $i < $n; $i++) {
            $record = $records[$i];
            if (\strlen($record) < 4) {
                continue;
            }
            $status = \substr($record, 0, 2);
            $item = ['path' => \substr($record, 3), 'status' => \trim($status) === '' ? $status : \trim($status)];
            if ($prefix !== '' && \str_starts_with($item['path'], $prefix)) {
                $item['rootPath'] = \substr($item['path'], \strlen($prefix));
            }
            if ($status[0] === 'R' || $status[0] === 'C') {
                // -z puts a rename's source in the record after it.
                $item['from'] = $records[++$i] ?? null;
            }
            $items[] = $item;
        }

        return ['items' => $items, 'truncated' => $captured['stdoutDropped'] > 0];
    }

    /** @return array<string, mixed> */
    private static function read(CallContext $call, Params $params): array
    {
        SessionProject::check($call, $params);
        $root = self::root($call);
        $path = $params->string('path', 4096);
        $resolved = PathJail::resolve($root, $path);
        if ($resolved === null || !\is_file($resolved)) {
            throw RpcError::notFound('no readable file at that path under the project root', 'file_not_found');
        }
        $offset = $params->int('offset', 0, 0);
        $limit = $params->int('limit', self::MAX_READ_BYTES, 1, self::MAX_READ_BYTES);
        $size = (int) \filesize($resolved);
        $bytes = @\file_get_contents($resolved, false, null, \min($offset, $size), $limit);
        if ($bytes === false) {
            throw RpcError::of(ErrorCode::Conflict, 'the file could not be read', 'unreadable');
        }
        $binary = \str_contains($bytes, "\0");

        return [
            'path' => $path,
            'size' => $size,
            'offset' => $offset,
            'binary' => $binary,
            'content' => $binary ? '' : \mb_convert_encoding($bytes, 'UTF-8', 'UTF-8'),
            'truncated' => $offset + \strlen($bytes) < $size,
        ];
    }

    private static function git(CallContext $call): GitRunner
    {
        if (!GitRunner::available()) {
            throw RpcError::of(ErrorCode::UnsupportedInServer, 'git is not available here', 'git_unavailable');
        }

        return GitRunner::new(self::root($call))->withInheritedGitEnv()->withTimeout(self::GIT_TIMEOUT_SECONDS);
    }

    /**
     * The project root one read call runs against: the serve --root when the
     * server has one, else the hub's opened workspace. Shared doctrine with
     * `fs.search` ({@see FsMethods::search()}) — every workspace-jailed read
     * answer stays inside exactly this directory.
     *
     * @throws RpcError when this server serves no project root at all
     */
    public static function root(CallContext $call): string
    {
        return $call->server->config()->root
            ?? $call->server->hub()->workspace()->root
            ?? throw RpcError::of(ErrorCode::UnsupportedInServer, 'this server serves no project root', 'no_root');
    }

    /** @param array{stdout: string, stderr: string, exitCode: int, timedOut: bool} $captured */
    private static function refuseFailure(array $captured): void
    {
        if ($captured['timedOut']) {
            throw RpcError::of(ErrorCode::Busy, 'git did not answer in time', 'git_timeout');
        }
        if ($captured['exitCode'] !== 0) {
            throw RpcError::of(ErrorCode::Conflict, 'git could not answer: ' . \trim((string) \strtok($captured['stderr'], "\n")), 'git_failed');
        }
    }
}
