<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Middleware\Subsystem;

use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Session;
use SugarCraft\SshServer\StreamHelper;

/**
 * A real SFTP protocol version 3 subsystem handler.
 *
 * Speaks the SSH File Transfer Protocol (draft-ietf-secsh-filexfer-03,
 * the dialect OpenSSH's sftp-server implements) over the session's
 * stdin/stdout. Under sshd's ForceCommand the process' standard streams
 * ARE the SSH session channel, so — exactly like
 * /usr/lib/openssh/sftp-server — this handler reads framed request
 * packets from stdin and writes reply packets to stdout, and nothing
 * else touches the wire.
 *
 * The privilege model is deliberately the same as OpenSSH's: the process
 * already runs as the authenticated user, and file operations are
 * governed by that user's filesystem permissions. There is no path jail
 * here, because there is none in the reference server either; confining
 * a subsystem is an sshd Match block with ChrootDirectory, not a
 * permission-skipping handler.
 *
 * Implemented operations (draft-03 numbers, request/response framing
 * cross-checked against OpenSSH-portable 9.6p1): INIT/VERSION, OPEN,
 * CLOSE, READ, WRITE, LSTAT, STAT, FSTAT, SETSTAT, FSETSTAT, OPENDIR,
 * READDIR, REMOVE, MKDIR, RMDIR, REALPATH, RENAME, READLINK, SYMLINK.
 * Every SSH_FXP_EXTENDED is refused with SSH_FX_OP_UNSUPPORTED: this
 * server advertises no extensions in its VERSION reply, so a
 * well-behaved client never sends one, and refusing is the fail-closed
 * answer for a client that does.
 *
 * Failure postures:
 *  - a length header above the protocol's own cap, a short final frame,
 *    or a path containing an embedded NUL is answered with
 *    SSH_FX_BAD_MESSAGE and the session returns — nothing is allocated
 *    or parsed further;
 *  - unknown request types are answered SSH_FX_OP_UNSUPPORTED and the
 *    loop continues (OpenSSH silently drops them; answering is strictly
 *    louder and the request id is known, so the reply is well-formed);
 *  - {@see Context::done()} is checked between packets, so a cancelled
 *    context tears the subsystem down at a packet boundary rather than
 *    mid-transfer.
 *
 * Message strings inside STATUS replies are protocol wire content,
 * fixed English like the reference server's — they travel to an SFTP
 * client, not to a terminal belonging to whoever set a locale, so they
 * deliberately bypass the Lang catalogue.
 *
 * Mirrors draft-ietf-secsh-filexfer-03 §4-6; behavior checked against
 * OpenSSH sftp-server, which is the v3 interop authority.
 */
final class Sftp implements SubsystemHandler
{
    // Request types (§4).
    public const INIT = 1;
    public const VERSION = 2;
    public const OPEN = 3;
    public const CLOSE = 4;
    public const READ = 5;
    public const WRITE = 6;
    public const LSTAT = 7;
    public const FSTAT = 8;
    public const SETSTAT = 9;
    public const FSETSTAT = 10;
    public const OPENDIR = 11;
    public const READDIR = 12;
    public const REMOVE = 13;
    public const MKDIR = 14;
    public const RMDIR = 15;
    public const REALPATH = 16;
    public const STAT = 17;
    public const RENAME = 18;
    public const READLINK = 19;
    public const SYMLINK = 20;
    public const EXTENDED = 200;

    // Reply types (§6).
    public const STATUS = 101;
    public const HANDLE = 102;
    public const DATA = 103;
    public const NAME = 104;
    public const ATTRS = 105;

    // STATUS codes (§8).
    public const FX_OK = 0;
    public const FX_EOF = 1;
    public const FX_NO_SUCH_FILE = 2;
    public const FX_PERMISSION_DENIED = 3;
    public const FX_FAILURE = 4;
    public const FX_BAD_MESSAGE = 5;
    public const FX_OP_UNSUPPORTED = 8;

    // OPEN pflags (§5).
    public const F_READ = 0x1;
    public const F_WRITE = 0x2;
    public const F_APPEND = 0x4;
    public const F_CREAT = 0x8;
    public const F_TRUNC = 0x10;
    public const F_EXCL = 0x20;

    // ATTRS validity bits (§5).
    public const ATTR_SIZE = 0x1;
    public const ATTR_UIDGID = 0x2;
    public const ATTR_PERMISSIONS = 0x4;
    public const ATTR_TIMES = 0x8;

    /**
     * Ceiling on one packet's length header; a longer header is never
     * allocated. The value is OpenSSH's 256 KB buffer practice — the
     * transport every real client actually speaks — not draft-03 §3,
     * which caps packets at 32768; the permissive ceiling is deliberate.
     */
    public const MAX_PACKET_BYTES = 262_144;

    /** Largest READ payload answered in one reply (§6 read). */
    public const MAX_READ_BYTES = 32_768;

    /** NAME entries per READDIR reply, matching the reference server. */
    public const READDIR_BATCH = 100;

    /** Draft sentinel in SETSTAT/FSETSTAT times meaning "leave unchanged". */
    private const TIME_IGNORED = 0xFFFFFFFF;

    /** @var resource */
    private mixed $stdin;
    /** @var resource */
    private mixed $stdout;
    private bool $ownsStdin;
    private bool $ownsStdout;
    private readonly int $maxPacketBytes;

    /** @var array<int, array<string, mixed>> */
    private array $handles = [];

    private int $nextHandle = 0;

    /**
     * @param resource|null $stdin          session channel input; null = php://stdin
     * @param resource|null $stdout         session channel output; null = php://stdout
     * @param int           $maxPacketBytes packet-length ceiling (clamped to the wire cap)
     */
    public function __construct(
        mixed $stdin = null,
        mixed $stdout = null,
        int $maxPacketBytes = self::MAX_PACKET_BYTES,
    ) {
        // The ceiling cannot be widened past the protocol's own limit:
        // a caller asking for more is asking to buffer attacker-controlled
        // lengths, so the value is clamped, not honoured.
        $this->maxPacketBytes = max(1, min($maxPacketBytes, self::MAX_PACKET_BYTES));
        $this->stdin = StreamHelper::openOrValidate($stdin, 'php://stdin', 'r');
        $this->ownsStdin = $stdin === null;
        $this->stdout = StreamHelper::openOrValidate($stdout, 'php://stdout');
        $this->ownsStdout = $stdout === null;
    }

    public function handle(Context $ctx, Session $session): void
    {
        $this->handles = [];
        $this->nextHandle = 0;

        // A context that is already dead means the caller has stopped
        // caring about this channel: talk to nobody, not even a VERSION.
        if ($ctx->done()) {
            $this->release();
            return;
        }

        if (!$this->handshake()) {
            $this->release();
            return;
        }

        while (!$ctx->done()) {
            $packet = $this->readPacket();
            if ($packet === null) {
                break;
            }
            [$type, $requestId, $payload] = $packet;
            if (!$this->dispatch($type, $requestId, $payload)) {
                break;
            }
        }

        $this->release();
    }

    // ---- handshake -----------------------------------------------------------------

    /**
     * Read the client's INIT and answer with VERSION.
     *
     * Blocking here is the sshd model: data arrives or the channel
     * closes — no timers are armed and none stay pending.
     */
    private function handshake(): bool
    {
        $packet = $this->readPacket();
        if ($packet === null) {
            return false;
        }
        [$type, , $payload] = $packet;
        if ($type !== self::INIT || strlen($payload) < 4) {
            $this->writeBadMessage('Protocol version mismatch');
            return false;
        }
        $this->writeVersion(3);
        return true;
    }

    // ---- dispatch --------------------------------------------------------------------

    /**
     * Route one request; return false only when framing is damaged
     * beyond recovery. Per-file failures are STATUS replies with the
     * loop continuing, as the draft requires of a real server.
     */
    private function dispatch(int $type, int $requestId, string $payload): bool
    {
        return match ($type) {
            self::INIT => $this->reNegotiate($payload),
            self::OPEN => $this->openRequest($requestId, $payload),
            self::CLOSE => $this->closeRequest($requestId, $payload),
            self::READ => $this->readRequest($requestId, $payload),
            self::WRITE => $this->writeRequest($requestId, $payload),
            self::LSTAT => $this->statRequest($requestId, $payload, false),
            self::STAT => $this->statRequest($requestId, $payload, true),
            self::FSTAT => $this->fstatRequest($requestId, $payload),
            self::SETSTAT => $this->setstatRequest($requestId, $payload),
            self::FSETSTAT => $this->fsetstatRequest($requestId, $payload),
            self::OPENDIR => $this->opendirRequest($requestId, $payload),
            self::READDIR => $this->readdirRequest($requestId, $payload),
            self::REMOVE => $this->removeRequest($requestId, $payload),
            self::MKDIR => $this->mkdirRequest($requestId, $payload),
            self::RMDIR => $this->rmdirRequest($requestId, $payload),
            self::REALPATH => $this->realpathRequest($requestId, $payload),
            self::RENAME => $this->renameRequest($requestId, $payload),
            self::READLINK => $this->readlinkRequest($requestId, $payload),
            self::SYMLINK => $this->symlinkRequest($requestId, $payload),
            self::EXTENDED => $this->unsupported($requestId, 'Extension unsupported'),
            default => $this->unsupported($requestId, 'Request type unsupported'),
        };
    }

    private function reNegotiate(string $payload): bool
    {
        if (strlen($payload) < 4) {
            $this->writeBadMessage('Malformed INIT');
            return false;
        }
        $this->writeVersion(3);
        return true;
    }

    /** A refusal the client can recover from: answer and keep serving. */
    private function unsupported(int $requestId, string $message): bool
    {
        $this->writeStatus($requestId, self::FX_OP_UNSUPPORTED, $message);
        return true;
    }

    // ---- open / close ------------------------------------------------------------------

    private function openRequest(int $requestId, string $payload): bool
    {
        $path = $this->path($payload, 0, $cursor);
        if ($path === null) {
            return $this->badMessage($requestId, 'Malformed OPEN');
        }
        $flags = $this->u32($payload, $cursor);
        if ($flags === null) {
            return $this->badMessage($requestId, 'Malformed OPEN');
        }
        $attrsCursor = $cursor + 4;

        $read = (bool) ($flags & self::F_READ);
        $write = (bool) ($flags & self::F_WRITE);
        $append = (bool) ($flags & self::F_APPEND);
        $creat = (bool) ($flags & self::F_CREAT);
        $trunc = (bool) ($flags & self::F_TRUNC);
        $excl = (bool) ($flags & self::F_EXCL);

        // Creation mode, when the client sent an attrs block with
        // permissions; null means "leave it to the umask" exactly as
        // the reference server does for plain creates.
        $createPermissions = null;
        if ($creat) {
            $attrs = $this->decodeAttrs($payload, $attrsCursor);
            if ($attrs === null && strlen($payload) > $attrsCursor) {
                return $this->badMessage($requestId, 'Malformed OPEN attrs');
            }
            if ($attrs !== null && ($attrs['valid'] & self::ATTR_PERMISSIONS) !== 0) {
                $createPermissions = ((int) $attrs['permissions']) & 0o7777;
            }
        }

        $exists = file_exists($path);
        if ($excl && $creat && $exists) {
            $this->writeStatus($requestId, self::FX_FAILURE, 'File already exists');
            return true;
        }
        if (!$exists && !$creat) {
            $this->writeStatus($requestId, self::FX_NO_SUCH_FILE, 'No such file');
            return true;
        }
        if (!$read && !$write && !$append) {
            // The draft leaves a zero-access open undefined; refusing is
            // the fail-closed reading — nobody can observe the file.
            $this->writeStatus($requestId, self::FX_FAILURE, 'OPEN requested no access');
            return true;
        }

        // Mode ladder: 'x' creation never follows a symlink (the race
        // fopen('w') has on a planted link), 'w' shapes only where the
        // caller actually asked for truncation, and r+b keeps reads on a
        // write-capable open from silently destroying content.
        if (!$exists) {
            // Only reachable with CREAT set (the no-such-file check above
            // refused everything else); 'xb+' never follows a planted
            // symlink, which is the hole fopen('w') leaves.
            $mode = 'xb+';
        } elseif ($append) {
            $mode = $read ? 'ab+' : 'ab';
        } elseif ($trunc && ($write || $append)) {
            $mode = $read ? 'wb+' : 'wb';
        } elseif ($write) {
            $mode = 'r+b';
        } else {
            $mode = 'rb';
        }

        $stream = $this->fopenQuietly($path, $mode);
        if ($stream === false) {
            $this->writeStatus($requestId, $this->errnoStatus(), $this->errnoMessage());
            return true;
        }
        if ($createPermissions !== null && !$exists) {
            // The fresh inode is chmodded on the handle we hold, under the
            // identity check StreamHelper::chmodOpenedFile documents.
            StreamHelper::chmodOpenedFile($stream, $path, $createPermissions);
        }
        $id = $this->mintHandle(['kind' => 'file', 'resource' => $stream, 'path' => $path]);
        $this->writeHandle($requestId, $id);
        return true;
    }

    private function closeRequest(int $requestId, string $payload): bool
    {
        $handle = $this->string($payload, 0);
        if ($handle === null) {
            return $this->badMessage($requestId, 'Malformed CLOSE');
        }
        $id = $this->handleId($handle);
        if ($id === null || !isset($this->handles[$id])) {
            $this->writeStatus($requestId, self::FX_NO_SUCH_FILE, 'No such handle');
            return true;
        }
        $this->dropHandle($id);
        $this->writeStatus($requestId, self::FX_OK, 'Completed');
        return true;
    }

    // ---- read / write -------------------------------------------------------------------

    private function readRequest(int $requestId, string $payload): bool
    {
        $handle = $this->string($payload, 0);
        if ($handle === null) {
            return $this->badMessage($requestId, 'Malformed READ');
        }
        $cursor = 4 + strlen($handle);
        $offset = $this->u64($payload, $cursor);
        $length = $this->u32($payload, $cursor + 8);
        if ($offset === null || $length === null) {
            return $this->badMessage($requestId, 'Malformed READ');
        }
        $entry = $this->fileHandle($handle);
        if ($entry === null) {
            $this->writeStatus($requestId, self::FX_FAILURE, 'Bad handle for READ');
            return true;
        }
        if ($length === 0) {
            // A zero-length read has no defined answer a client could
            // want; refusing beats inventing an empty DATA frame.
            $this->writeStatus($requestId, self::FX_FAILURE, 'READ length must be positive');
            return true;
        }
        $stream = $entry['resource'];
        if (@fseek($stream, $offset) === -1) {
            $this->writeStatus($requestId, self::FX_FAILURE, 'Seek failed');
            return true;
        }
        $data = @fread($stream, min($length, self::MAX_READ_BYTES));
        if ($data === false || $data === '') {
            $this->writeStatus($requestId, self::FX_EOF, 'End of file');
            return true;
        }
        $this->writeData($requestId, $data);
        return true;
    }

    private function writeRequest(int $requestId, string $payload): bool
    {
        $handle = $this->string($payload, 0);
        if ($handle === null) {
            return $this->badMessage($requestId, 'Malformed WRITE');
        }
        $cursor = 4 + strlen($handle);
        $offset = $this->u64($payload, $cursor);
        $data = $this->string($payload, $cursor + 8);
        if ($offset === null || $data === null) {
            return $this->badMessage($requestId, 'Malformed WRITE');
        }
        $entry = $this->fileHandle($handle);
        if ($entry === null) {
            $this->writeStatus($requestId, self::FX_FAILURE, 'Bad handle for WRITE');
            return true;
        }
        $stream = $entry['resource'];
        if (@fseek($stream, $offset) === -1) {
            $this->writeStatus($requestId, self::FX_FAILURE, 'Seek failed');
            return true;
        }
        $written = @fwrite($stream, $data);
        if ($written === false || $written !== strlen($data)) {
            $this->writeStatus($requestId, self::FX_FAILURE, 'Write failed');
            return true;
        }
        $this->writeStatus($requestId, self::FX_OK, 'Completed');
        return true;
    }

    // ---- stat family ---------------------------------------------------------------------

    /** @param bool $follow true for STAT, false for LSTAT (draft-03 names differ) */
    private function statRequest(int $requestId, string $payload, bool $follow): bool
    {
        $path = $this->path($payload, 0);
        if ($path === null) {
            return $this->badMessage($requestId, $follow ? 'Malformed STAT' : 'Malformed LSTAT');
        }
        clearstatcache(true, $path);
        $stat = $follow ? @stat($path) : @lstat($path);
        if ($stat === false) {
            $this->writeStatus($requestId, $this->errnoStatus(), $this->errnoMessage());
            return true;
        }
        $this->writeAttrs($requestId, $this->encodeAttrs($stat));
        return true;
    }

    private function fstatRequest(int $requestId, string $payload): bool
    {
        $handle = $this->string($payload, 0);
        if ($handle === null) {
            return $this->badMessage($requestId, 'Malformed FSTAT');
        }
        $entry = $this->fileHandle($handle);
        if ($entry === null) {
            $this->writeStatus($requestId, self::FX_FAILURE, 'Bad handle for FSTAT');
            return true;
        }
        $stat = @fstat($entry['resource']);
        if ($stat === false) {
            $this->writeStatus($requestId, self::FX_FAILURE, 'fstat failed');
            return true;
        }
        $this->writeAttrs($requestId, $this->encodeAttrs($stat));
        return true;
    }

    private function setstatRequest(int $requestId, string $payload): bool
    {
        $path = $this->path($payload, 0, $cursor);
        if ($path === null) {
            return $this->badMessage($requestId, 'Malformed SETSTAT');
        }
        $attrs = $this->decodeAttrs($payload, $cursor);
        if ($attrs === null) {
            return $this->badMessage($requestId, 'Malformed SETSTAT attrs');
        }
        $code = $this->applyAttrs($path, $attrs);
        $this->writeStatus($requestId, $code, $code === self::FX_OK ? 'Completed' : 'SETSTAT failed');
        return true;
    }

    private function fsetstatRequest(int $requestId, string $payload): bool
    {
        $handle = $this->string($payload, 0);
        if ($handle === null) {
            return $this->badMessage($requestId, 'Malformed FSETSTAT');
        }
        $entry = $this->fileHandle($handle);
        if ($entry === null) {
            $this->writeStatus($requestId, self::FX_FAILURE, 'Bad handle for FSETSTAT');
            return true;
        }
        $attrs = $this->decodeAttrs($payload, 4 + strlen($handle));
        if ($attrs === null) {
            return $this->badMessage($requestId, 'Malformed FSETSTAT attrs');
        }
        if (($attrs['valid'] & self::ATTR_SIZE) !== 0 && isset($attrs['size'])) {
            if (@ftruncate($entry['resource'], (int) $attrs['size']) === false) {
                $this->writeStatus($requestId, self::FX_FAILURE, 'ftruncate failed');
                return true;
            }
        }
        if (($attrs['valid'] & self::ATTR_PERMISSIONS) !== 0 && isset($attrs['permissions'])) {
            // PHP exposes no fchmod; the path the handle was opened under
            // takes the mode, the documented approximation the same
            // gap forces on times above.
            if (@chmod((string) ($entry['path'] ?? ''), ((int) $attrs['permissions']) & 0o7777) === false) {
                $this->writeStatus($requestId, $this->errnoStatus(), 'chmod failed');
                return true;
            }
        }
        if (($attrs['valid'] & self::ATTR_TIMES) !== 0 && isset($entry['path'])) {
            // PHP has no fd-based utimensat; touching the recorded path is
            // the documented approximation the reference servers make too.
            $this->applyTimes($entry['path'], $attrs['times'] ?? [0, 0]);
        }
        $this->writeStatus($requestId, self::FX_OK, 'Completed');
        return true;
    }

    /** @param array<string,mixed> $attrs */
    private function applyAttrs(string $path, array $attrs): int
    {
        if (($attrs['valid'] & self::ATTR_SIZE) !== 0 && isset($attrs['size'])) {
            $stream = $this->fopenQuietly($path, 'r+b');
            if ($stream === false) {
                return $this->errnoStatus();
            }
            if (@ftruncate($stream, (int) $attrs['size']) === false) {
                fclose($stream);
                return self::FX_FAILURE;
            }
            fclose($stream);
        }
        if (($attrs['valid'] & self::ATTR_PERMISSIONS) !== 0 && isset($attrs['permissions'])) {
            if (@chmod($path, ((int) $attrs['permissions']) & 0o7777) === false) {
                return $this->errnoStatus();
            }
        }
        if (($attrs['valid'] & self::ATTR_TIMES) !== 0) {
            $this->applyTimes($path, $attrs['times'] ?? [0, 0]);
        }
        return self::FX_OK;
    }

    /** @param array{int,int} $times */
    private function applyTimes(string $path, array $times): void
    {
        [$atime, $mtime] = $times;
        if ($mtime === self::TIME_IGNORED && $atime === self::TIME_IGNORED) {
            return;
        }
        $newMtime = $mtime === self::TIME_IGNORED ? (int) (@filemtime($path) ?: time()) : $mtime;
        $newAtime = $atime === self::TIME_IGNORED ? $newMtime : $atime;
        @touch($path, $newMtime, $newAtime);
    }

    // ---- directory ops ---------------------------------------------------------------------

    private function opendirRequest(int $requestId, string $payload): bool
    {
        $path = $this->path($payload, 0);
        if ($path === null) {
            return $this->badMessage($requestId, 'Malformed OPENDIR');
        }
        $dir = @opendir($path);
        if ($dir === false) {
            $this->writeStatus($requestId, $this->errnoStatus(), $this->errnoMessage());
            return true;
        }
        // Snapshotted eagerly: PHP's readdir handles cannot be polled lazily
        // between SFTP requests, and the reference server answers each
        // READDIR from the directory's own cursor — same observable order.
        $entries = [];
        while (($name = readdir($dir)) !== false) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $info = @lstat(rtrim($path, '/') . '/' . $name);
            $entries[] = ['name' => $name, 'stat' => $info === false ? null : $info];
        }
        closedir($dir);
        $id = $this->mintHandle(['kind' => 'dir', 'path' => $path, 'entries' => $entries, 'position' => 0]);
        $this->writeHandle($requestId, $id);
        return true;
    }

    private function readdirRequest(int $requestId, string $payload): bool
    {
        $handle = $this->string($payload, 0);
        if ($handle === null) {
            return $this->badMessage($requestId, 'Malformed READDIR');
        }
        $id = $this->handleId($handle);
        $entry = $id === null ? null : ($this->handles[$id] ?? null);
        if ($entry === null || $entry['kind'] !== 'dir') {
            $this->writeStatus($requestId, self::FX_FAILURE, 'Bad handle for READDIR');
            return true;
        }
        $entries = $entry['entries'];
        $position = $entry['position'];
        if ($position >= count($entries)) {
            $this->writeStatus($requestId, self::FX_EOF, 'End of directory');
            return true;
        }
        $batch = array_slice($entries, $position, self::READDIR_BATCH);
        $this->handles[$id]['position'] = $position + count($batch);
        $body = pack('N', count($batch));
        foreach ($batch as $item) {
            $stat = $item['stat'] ?? $this->emptyStat();
            $body .= $this->packedString($item['name'])
                . $this->packedString($this->longName($item['name'], $stat))
                . $this->encodeAttrs($stat);
        }
        $this->writeName($requestId, $body);
        return true;
    }

    private function removeRequest(int $requestId, string $payload): bool
    {
        $path = $this->path($payload, 0);
        if ($path === null) {
            return $this->badMessage($requestId, 'Malformed REMOVE');
        }
        if (@unlink($path) === false) {
            $this->writeStatus($requestId, $this->errnoStatus(), $this->errnoMessage());
            return true;
        }
        $this->writeStatus($requestId, self::FX_OK, 'Completed');
        return true;
    }

    private function mkdirRequest(int $requestId, string $payload): bool
    {
        $path = $this->path($payload, 0, $cursor);
        if ($path === null) {
            return $this->badMessage($requestId, 'Malformed MKDIR');
        }
        $permissions = 0o777;
        if (strlen($payload) > $cursor) {
            $attrs = $this->decodeAttrs($payload, $cursor);
            if ($attrs === null) {
                return $this->badMessage($requestId, 'Malformed MKDIR attrs');
            }
            if (($attrs['valid'] & self::ATTR_PERMISSIONS) !== 0 && isset($attrs['permissions'])) {
                $permissions = ((int) $attrs['permissions']) & 0o7777;
            }
        }
        // PHP applies the process umask itself; the requested bits reach
        // the mode the same way the reference server's mkdir(2) does.
        if (@mkdir($path, $permissions, false) === false) {
            $this->writeStatus($requestId, $this->errnoStatus(), $this->errnoMessage());
            return true;
        }
        $this->writeStatus($requestId, self::FX_OK, 'Completed');
        return true;
    }

    private function rmdirRequest(int $requestId, string $payload): bool
    {
        $path = $this->path($payload, 0);
        if ($path === null) {
            return $this->badMessage($requestId, 'Malformed RMDIR');
        }
        if (@rmdir($path) === false) {
            $this->writeStatus($requestId, $this->errnoStatus(), $this->errnoMessage());
            return true;
        }
        $this->writeStatus($requestId, self::FX_OK, 'Completed');
        return true;
    }

    private function realpathRequest(int $requestId, string $payload): bool
    {
        $path = $this->path($payload, 0);
        if ($path === null) {
            return $this->badMessage($requestId, 'Malformed REALPATH');
        }
        $resolved = $this->resolvePath($path);
        $stat = @stat($resolved) ?: $this->emptyStat();
        $this->writeName($requestId, pack('N', 1)
            . $this->packedString($resolved)
            . $this->packedString($resolved)
            . $this->encodeAttrs($stat));
        return true;
    }

    private function renameRequest(int $requestId, string $payload): bool
    {
        $from = $this->path($payload, 0, $cursor);
        $to = $from === null ? null : $this->path($payload, $cursor, $after);
        if ($from === null || $to === null) {
            return $this->badMessage($requestId, 'Malformed RENAME');
        }
        if (@rename($from, $to) === false) {
            $this->writeStatus($requestId, $this->errnoStatus(), $this->errnoMessage());
            return true;
        }
        $this->writeStatus($requestId, self::FX_OK, 'Completed');
        return true;
    }

    private function readlinkRequest(int $requestId, string $payload): bool
    {
        $path = $this->path($payload, 0);
        if ($path === null) {
            return $this->badMessage($requestId, 'Malformed READLINK');
        }
        $target = @readlink($path);
        if ($target === false) {
            $this->writeStatus($requestId, $this->errnoStatus(), $this->errnoMessage());
            return true;
        }
        $stat = @lstat($path) ?: $this->emptyStat();
        $this->writeName($requestId, pack('N', 1)
            . $this->packedString($target)
            . $this->packedString($path)
            . $this->encodeAttrs($stat));
        return true;
    }

    private function symlinkRequest(int $requestId, string $payload): bool
    {
        // OpenSSH-compatible v3 order: targetpath first, linkpath second.
        // The draft-03 prose is reversed, but the reference server reads
        // (oldpath, newpath) and every real client follows it; matching
        // the interop truth over the document is the house rule here.
        $target = $this->path($payload, 0, $cursor);
        $link = $target === null ? null : $this->path($payload, $cursor, $after);
        if ($target === null || $link === null) {
            return $this->badMessage($requestId, 'Malformed SYMLINK');
        }
        if (@symlink($target, $link) === false) {
            $this->writeStatus($requestId, $this->errnoStatus(), $this->errnoMessage());
            return true;
        }
        $this->writeStatus($requestId, self::FX_OK, 'Completed');
        return true;
    }

    // ---- framing ----------------------------------------------------------------------

    /**
     * @return array{int,int,string}|null
     */
    private function readPacket(): ?array
    {
        $header = $this->readExactly(4);
        if ($header === null || strlen($header) < 4) {
            return null;
        }
        $length = unpack('N', $header)[1];
        if ($length > $this->maxPacketBytes) {
            $this->writeBadMessage('Packet too long');
            return null;
        }
        if ($length < 5) {
            $this->writeBadMessage('Packet too short');
            return null;
        }
        $frame = $this->readExactly($length);
        if ($frame === null || strlen($frame) < $length) {
            return null;
        }
        return [ord($frame[0]), unpack('N', substr($frame, 1, 4))[1], substr($frame, 5)];
    }

    /**
     * Read $count bytes. Returns null on a clean channel close and a
     * short buffer (never more than $count) when the stream dies
     * mid-frame — callers treat short as stop.
     */
    private function readExactly(int $count): ?string
    {
        $buffer = '';
        while (strlen($buffer) < $count) {
            $chunk = fread($this->stdin, $count - strlen($buffer));
            if ($chunk === false) {
                return $buffer === '' ? null : $buffer;
            }
            if ($chunk === '') {
                if (feof($this->stdin)) {
                    return $buffer === '' ? null : $buffer;
                }
                continue;
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /** @return string|null decoded wire string, or null on malformed framing */
    private function string(string $payload, int $cursor): ?string
    {
        if (strlen($payload) < $cursor + 4) {
            return null;
        }
        $length = unpack('N', substr($payload, $cursor, 4))[1];
        if ($length > strlen($payload) - $cursor - 4) {
            return null;
        }
        return substr($payload, $cursor + 4, $length);
    }

    /** @param int $end cursor position after the path on success */
    private function path(string $payload, int $cursor, ?int &$end = null): ?string
    {
        $end = null;
        $value = $this->string($payload, $cursor);
        if ($value === null) {
            return null;
        }
        if ($value === '') {
            // A well-framed empty path is degenerate content, not framing
            // damage: OpenSSH's sftp-server resolves it against the process
            // cwd as ".", and the request answers with a recoverable status
            // if the operation itself fails. Session-kill stays reserved
            // for streams that cannot be resynced.
            $end = $cursor + 4;
            return '.';
        }
        // A NUL inside a path would truncate every PHP filesystem
        // and desync what was checked from what was opened.
        if (str_contains($value, "\0")) {
            return null;
        }
        $end = $cursor + 4 + strlen($value);
        return $value;
    }

    private function u32(string $payload, int $cursor): ?int
    {
        if (strlen($payload) < $cursor + 4) {
            return null;
        }
        return unpack('N', substr($payload, $cursor, 4))[1];
    }

    private function u64(string $payload, int $cursor): ?int
    {
        if (strlen($payload) < $cursor + 8) {
            return null;
        }
        return unpack('J', substr($payload, $cursor, 8))[1];
    }

    private function packedString(string $value): string
    {
        return pack('N', strlen($value)) . $value;
    }

    private function mintHandle(array $entry): int
    {
        $id = $this->nextHandle++;
        $this->handles[$id] = $entry;
        return $id;
    }

    /** @return int|null the integer id a wire handle maps to, if minted here */
    private function handleId(string $bytes): ?int
    {
        // Handles are the 4-byte big-endian form of their integer id;
        // anything else was never minted by this server.
        if (strlen($bytes) !== 4) {
            return null;
        }
        return unpack('N', $bytes)[1];
    }

    /** @return array<string,mixed>|null the file entry a wire handle names */
    private function fileHandle(string $bytes): ?array
    {
        $id = $this->handleId($bytes);
        if ($id === null) {
            return null;
        }
        $entry = $this->handles[$id] ?? null;
        return $entry !== null && $entry['kind'] === 'file' ? $entry : null;
    }

    private function dropHandle(int $id): void
    {
        $entry = $this->handles[$id] ?? null;
        if ($entry !== null && ($entry['kind'] ?? '') === 'file' && isset($entry['resource'])) {
            fclose($entry['resource']);
        }
        unset($this->handles[$id]);
    }

    private function release(): void
    {
        foreach ($this->handles as $entry) {
            if (($entry['kind'] ?? '') === 'file' && isset($entry['resource'])) {
                fclose($entry['resource']);
            }
        }
        $this->handles = [];
        if ($this->ownsStdin) {
            fclose($this->stdin);
        }
        if ($this->ownsStdout) {
            fclose($this->stdout);
        }
    }

    /**
     * Resolve '.', '..', and relative forms without touching the
     * filesystem for a non-existent tail — the reference server's
     * longest-existing-prefix realpath behavior.
     */
    private function resolvePath(string $path): string
    {
        if ($path[0] !== '/') {
            $path = rtrim(getcwd() ?: '/', '/') . '/' . $path;
        }
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($segments);
                continue;
            }
            $segments[] = $segment;
        }
        $built = '/' . implode('/', $segments);
        $real = realpath($built);
        if ($real !== false) {
            return $real;
        }
        $missing = [];
        $current = $built;
        while ($current !== '/' && realpath($current) === false) {
            $missing[] = basename($current);
            $current = dirname($current);
        }
        $anchor = realpath($current);
        if ($anchor === false) {
            return $built;
        }
        return $anchor . ($missing === [] ? '' : '/' . implode('/', array_reverse($missing)));
    }

    /**
     * ls(1)-style longname for a directory entry, per draft-03: a 10-char
     * mode string, link count, numeric uid and gid, size, date and name.
     *
     * The numbers come from the entry's own stat (lstat on the READDIR
     * snapshot); when lstat failed the entry carries emptyStat(), so every
     * numeric field honestly reads 0 with a link count of 1 rather than a
     * fabricated owner name.
     *
     * @param array<string,mixed> $stat
     */
    private function longName(string $name, array $stat): string
    {
        $mode = (int) ($stat['mode'] ?? 0);
        $type = match ($mode & 0o170000) {
            0o040000 => 'd',
            0o120000 => 'l',
            0o020000 => 'c',
            0o060000 => 'b',
            0o010000 => 'p',
            0o140000 => 's',
            default => '-',
        };
        // Three rwx triples; setuid/setgid/sticky replace the matching
        // execute slot the way ls renders them (s/S, s/S, t/T).
        $rwx = '';
        $slots = [[$mode >> 6, ($mode & 0o4000) !== 0], [$mode >> 3, ($mode & 0o2000) !== 0], [$mode, ($mode & 0o1000) !== 0]];
        foreach ($slots as $slot => [$bits, $special]) {
            $rwx .= ($bits & 4) !== 0 ? 'r' : '-';
            $rwx .= ($bits & 2) !== 0 ? 'w' : '-';
            $exec = ($bits & 1) !== 0;
            if ($special) {
                $rwx .= $slot === 2 ? ($exec ? 't' : 'T') : ($exec ? 's' : 'S');
            } else {
                $rwx .= $exec ? 'x' : '-';
            }
        }
        $size = (int) ($stat['size'] ?? 0);
        $date = \date('M j H:i', (int) ($stat['mtime'] ?? 0));
        return \sprintf(
            '%s%s %d %d %d %10d %s %s',
            $type,
            $rwx,
            (int) ($stat['nlink'] ?? 1),
            (int) ($stat['uid'] ?? 0),
            (int) ($stat['gid'] ?? 0),
            $size,
            $date,
            $name,
        );
    }

    /** @return array<string,int> */
    private function emptyStat(): array
    {
        return ['mode' => 0, 'uid' => 0, 'gid' => 0, 'size' => 0, 'atime' => 0, 'mtime' => 0];
    }

    // ---- attrs -----------------------------------------------------------------------

    /** @param array<string,mixed> $stat */
    private function encodeAttrs(array $stat): string
    {
        $mode = (int) ($stat['mode'] ?? 0);
        return pack('N', self::ATTR_SIZE | self::ATTR_UIDGID | self::ATTR_PERMISSIONS | self::ATTR_TIMES)
            . pack('J', (int) ($stat['size'] ?? 0))
            . pack('N', (int) ($stat['uid'] ?? 0))
            . pack('N', (int) ($stat['gid'] ?? 0))
            // SFTP mode words carry the file-type bits with the permissions.
            . pack('N', ($mode & 0o170000) | ($mode & 0o7777))
            . pack('N', (int) ($stat['atime'] ?? 0))
            . pack('N', (int) ($stat['mtime'] ?? 0));
    }

    /** @return array{valid:int, size?:int, permissions?:int, times?:array{int,int}}|null */
    private function decodeAttrs(string $payload, int $cursor): ?array
    {
        $valid = $this->u32($payload, $cursor);
        if ($valid === null) {
            return null;
        }
        $offset = $cursor + 4;
        $attrs = ['valid' => $valid & 0xF];
        if (($valid & self::ATTR_SIZE) !== 0) {
            $size = $this->u64($payload, $offset);
            if ($size === null) {
                return null;
            }
            $attrs['size'] = $size;
            $offset += 8;
        }
        if (($valid & self::ATTR_UIDGID) !== 0) {
            // A PHP process may not chown; the bits are parsed, then dropped.
            $uid = $this->u32($payload, $offset);
            $gid = $this->u32($payload, $offset + 4);
            if ($uid === null || $gid === null) {
                return null;
            }
            $offset += 8;
        }
        if (($valid & self::ATTR_PERMISSIONS) !== 0) {
            $permissions = $this->u32($payload, $offset);
            if ($permissions === null) {
                return null;
            }
            $attrs['permissions'] = $permissions;
            $offset += 4;
        }
        if (($valid & self::ATTR_TIMES) !== 0) {
            $atime = $this->u32($payload, $offset);
            $mtime = $this->u32($payload, $offset + 4);
            if ($atime === null || $mtime === null) {
                return null;
            }
            $attrs['times'] = [$atime, $mtime];
        }
        return $attrs;
    }

    // ---- errno helpers -----------------------------------------------------------------

    private function errnoStatus(): int
    {
        $message = (error_get_last()['message'] ?? '');
        if (str_contains($message, 'No such file') || str_contains($message, 'does not exist')) {
            return self::FX_NO_SUCH_FILE;
        }
        if (str_contains($message, 'Permission denied')) {
            return self::FX_PERMISSION_DENIED;
        }
        return self::FX_FAILURE;
    }

    private function errnoMessage(): string
    {
        $message = (error_get_last()['message'] ?? '');
        // Keep the reference server's brevity: strip PHP's frame noise.
        $clean = trim((string) preg_replace('/\s*\(.*\)|\s+in\s+.*/s', '', $message));
        return $clean === '' ? 'Failure' : $clean;
    }

    private function fopenQuietly(string $path, string $mode): mixed
    {
        $previous = set_error_handler(static fn (): bool => true);
        try {
            return fopen($path, $mode);
        } finally {
            restore_error_handler();
        }
    }

    // ---- reply writers ---------------------------------------------------------------

    private function writeVersion(int $version): void
    {
        // VERSION is the one reply without a request id: [type][version].
        $this->writeFrame(\chr(self::VERSION) . pack('N', $version));
    }

    private function writeStatus(int $requestId, int $code, string $message): void
    {
        $this->writeFrame(
            \chr(self::STATUS) . pack('N', $requestId) . pack('N', $code)
            . $this->packedString($message) . $this->packedString(''),
        );
    }

    private function writeHandle(int $requestId, int $handleId): void
    {
        $this->writeFrame(\chr(self::HANDLE) . pack('N', $requestId) . $this->packedString(pack('N', $handleId)));
    }

    private function writeData(int $requestId, string $data): void
    {
        $this->writeFrame(\chr(self::DATA) . pack('N', $requestId) . $this->packedString($data));
    }

    private function writeAttrs(int $requestId, string $attrsBody): void
    {
        $this->writeFrame(\chr(self::ATTRS) . pack('N', $requestId) . $attrsBody);
    }

    private function writeName(int $requestId, string $nameBody): void
    {
        $this->writeFrame(\chr(self::NAME) . pack('N', $requestId) . $nameBody);
    }

    /** The id-less STATUS reserved for framing damage before an id exists. */
    private function writeBadMessage(string $message): void
    {
        $this->writeFrame(
            \chr(self::STATUS) . pack('N', 0) . pack('N', self::FX_BAD_MESSAGE)
            . $this->packedString($message) . $this->packedString(''),
        );
    }

    /** Framing damage: answer, then stop — the stream cannot be resynced. */
    private function badMessage(int $requestId, string $message): bool
    {
        $this->writeStatus($requestId, self::FX_BAD_MESSAGE, $message);
        return false;
    }

    private function writeFrame(string $payload): void
    {
        $written = @fwrite($this->stdout, pack('N', strlen($payload)) . $payload);
        if ($written === false) {
            // The channel died; there is no one left to tell.
            return;
        }
        fflush($this->stdout);
    }
}
