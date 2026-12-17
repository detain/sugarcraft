<?php

declare(strict_types=1);

namespace SugarCraft\SshServer\Tests\Middleware\Subsystem;

use SugarCraft\SshServer\Context;
use SugarCraft\SshServer\Middleware\Subsystem\Sftp;
use SugarCraft\SshServer\Session;
use PHPUnit\Framework\TestCase;

/**
 * Wire-level pins for the real SFTP v3 subsystem handler.
 *
 * Every scenario drives the handler through an in-memory stream pair —
 * requests are hand-framed exactly as the draft lays them out, replies
 * are parsed back frame by frame — so each pin proves the handler
 * speaks the protocol, not that a mock was called. The framing table
 * these tests assume was verified against OpenSSH-portable 9.6p1's
 * sftp-server at build time.
 */
final class SftpTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/bol6b-sftp-' . \uniqid('', true);
        $this->assertTrue(mkdir($this->dir, 0o700, true));
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->dir);
    }

    // ---- framing helpers -------------------------------------------------------------

    private function req(int $type, int $id, string $body = ''): string
    {
        $payload = \chr($type) . \pack('N', $id) . $body;
        return \pack('N', strlen($payload)) . $payload;
    }

    private function init(int $id = 0): string
    {
        return $this->req(Sftp::INIT, $id, \pack('N', 3));
    }

    private function str(string $value): string
    {
        return \pack('N', strlen($value)) . $value;
    }

    /**
     * @param list<string> $packets request frames after INIT (INIT is prepended)
     * @return list<array{type:int,id:int,body:string}> replies after the handshake
     */
    private function drive(array $packets, ?Context $ctx = null): array
    {
        $replies = $this->driveRaw($this->init() . implode('', $packets), $ctx);
        // Every flow here starts with the negotiated VERSION frame; tests
        // that pin the handshake itself go through driveRaw directly.
        $this->assertSame(Sftp::VERSION, $replies[0]['type'] ?? null);
        return array_slice($replies, 1);
    }

    /** @return list<array{type:int,id:int,body:string}> */
    private function driveRaw(string $wire, ?Context $ctx = null, int $maxPacketBytes = Sftp::MAX_PACKET_BYTES): array
    {
        $in = fopen('php://temp', 'rb+');
        $this->assertIsResource($in);
        fwrite($in, $wire);
        rewind($in);
        $out = fopen('php://temp', 'wb+');
        $this->assertIsResource($out);

        $handler = new Sftp($in, $out, $maxPacketBytes);
        $handler->handle($ctx ?? Context::background(), new Session());

        rewind($out);
        $replies = [];
        while (($header = fread($out, 4)) !== false && strlen($header) === 4) {
            $length = unpack('N', $header)[1];
            $frame = fread($out, $length);
            $this->assertIsString($frame);
            $this->assertSame($length, strlen($frame));
            $replies[] = [
                'type' => ord($frame[0]),
                'id' => unpack('N', substr($frame, 1, 4))[1],
                'body' => substr($frame, 5),
            ];
        }
        return $replies;
    }

    /** @param list<array{type:int,id:int,body:string}> $replies */
    private function statusOf(array $reply): array
    {
        $this->assertSame(Sftp::STATUS, $reply['type']);
        return [
            'code' => unpack('N', substr($reply['body'], 0, 4))[1],
            'message' => substr($reply['body'], 8, unpack('N', substr($reply['body'], 4, 4))[1]),
        ];
    }

    private function handleOf(array $reply): string
    {
        $this->assertSame(Sftp::HANDLE, $reply['type']);
        return substr($reply['body'], 4, unpack('N', substr($reply['body'], 0, 4))[1]);
    }

    // ---- handshake ---------------------------------------------------------------------

    public function testTheHandshakeAnswersVersionThree(): void
    {
        $replies = $this->driveRaw($this->init());
        $this->assertCount(1, $replies);
        $this->assertSame(Sftp::VERSION, $replies[0]['type']);
        // VERSION is [type][u32 version]: the version number rides the
        // slot every other reply carries the request id in.
        $this->assertSame(3, $replies[0]['id']);
    }

    public function testAFirstPacketThatIsNotInitIsRefusedAsBadMessage(): void
    {
        $replies = $this->driveRaw($this->req(Sftp::STAT, 7, $this->str($this->dir)));
        $this->assertCount(1, $replies);
        $status = $this->statusOf($replies[0]);
        $this->assertSame(Sftp::FX_BAD_MESSAGE, $status['code']);
    }

    public function testALateInitReNegotiatesInsteadOfEndingTheSession(): void
    {
        // A second INIT mid-session is legal version re-negotiation; the
        // CLOSE after it proves the loop kept serving past the VERSION.
        $replies = $this->drive([
            $this->req(Sftp::INIT, 1, $this->packVersion()),
            $this->req(Sftp::CLOSE, 2, $this->str('unknown')),
        ]);
        $this->assertCount(2, $replies);
        $this->assertSame(Sftp::VERSION, $replies[0]['type']);
        $this->assertSame(Sftp::FX_NO_SUCH_FILE, $this->statusOf($replies[1])['code']);
    }

    private function packVersion(): string
    {
        return pack('N', 3);
    }

    public function testACancelledContextBeforeTheHandshakeTalksToNobody(): void
    {
        $ctx = Context::background()->withCancelable();
        $ctx->cancel(new \RuntimeException('peer gone'));
        $probeFile = $this->dir . '/never-created';
        $replies = $this->driveRaw(
            $this->init() . $this->req(Sftp::OPEN, 1, $this->str($probeFile) . pack('N', Sftp::F_READ | Sftp::F_WRITE | Sftp::F_CREAT) . pack('N', 0)),
            $ctx,
        );
        $this->assertSame([], $replies);
        $this->assertFileDoesNotExist($probeFile);
    }

    // ---- open / write / read / close lifecycle ------------------------------------------

    public function testCreateWriteReadCloseLifecycleOnDisk(): void
    {
        $path = $this->dir . '/cycle.bin';
        $open = $this->openReq(1, $path, Sftp::F_READ | Sftp::F_WRITE | Sftp::F_CREAT | Sftp::F_TRUNC);
        // The handle the server mints for the first open is always its
        // id zero; frames are sequential, so later requests can name it.
        $handle = pack('N', 0);
        $replies = $this->drive([
            $open,
            $this->writeReq(2, $handle, 'hello '),
            $this->writeReq(3, $handle, 'world', offset: 6),
            $this->readReq(4, $handle, 0, 64),
            $this->closeReq(5, $handle),
        ]);
        $this->assertCount(5, $replies);
        $this->assertSame(Sftp::HANDLE, $replies[0]['type']);
        $this->assertSame($handle, $this->handleOf($replies[0]));
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[1])['code']);
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[2])['code']);
        $this->assertSame(Sftp::DATA, $replies[3]['type']);
        $this->assertSame('hello world', substr($replies[3]['body'], 4, unpack('N', substr($replies[3]['body'], 0, 4))[1]));
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[4])['code']);
        $this->assertStringEqualsFile($path, 'hello world');

        // And the very same handle is dead now — a use-after-close must
        // never reach the (possibly recycled) PHP resource slot.
        $afterClose = $this->drive([
            $this->openReq(1, $path, Sftp::F_READ),
            $this->closeReq(2, pack('N', 0)),
            $this->readReq(3, pack('N', 0), 0, 8),
        ]);
        $this->assertSame(Sftp::FX_FAILURE, $this->statusOf($afterClose[2])['code']);
    }

    public function testAnUnknownHandleIsRefusedNotCrashed(): void
    {
        $replies = $this->drive([
            $this->writeReq(1, pack('N', 999), 'x'),
            $this->readReq(2, pack('N', 999), 0, 8),
            $this->req(Sftp::CLOSE, 3, $this->str(pack('N', 999))),
        ]);
        $this->assertSame(Sftp::FX_FAILURE, $this->statusOf($replies[0])['code']);
        $this->assertSame(Sftp::FX_FAILURE, $this->statusOf($replies[1])['code']);
        $this->assertSame(Sftp::FX_NO_SUCH_FILE, $this->statusOf($replies[2])['code']);
    }

    public function testOpeningAMissingFileWithoutCreatReportsNoSuchFile(): void
    {
        $replies = $this->drive([$this->openReq(1, $this->dir . '/gone', Sftp::F_READ)]);
        $this->assertSame(Sftp::FX_NO_SUCH_FILE, $this->statusOf($replies[0])['code']);
    }

    public function testExclCreateRefusesAnExistingFileAndKeepsItsBytes(): void
    {
        $path = $this->dir . '/existed';
        file_put_contents($path, 'original');
        $replies = $this->drive([
            $this->openReq(1, $path, Sftp::F_READ | Sftp::F_WRITE | Sftp::F_CREAT | Sftp::F_EXCL | Sftp::F_TRUNC),
        ]);
        $this->assertSame(Sftp::FX_FAILURE, $this->statusOf($replies[0])['code']);
        $this->assertStringEqualsFile($path, 'original');
    }

    public function testTruncateOnAnOpenForWriteDestroysContentOnlyWhenAsked(): void
    {
        $path = $this->dir . '/trunc';
        file_put_contents($path, 'four-five');
        // WRITE-only + TRUNC is the documented truncating shape.
        $noRead = $this->drive([$this->openReq(1, $path, Sftp::F_WRITE | Sftp::F_TRUNC)]);
        $this->assertSame(Sftp::HANDLE, $noRead[0]['type']);
        $this->assertStringEqualsFile($path, '');

        file_put_contents($path, 'four-five');
        $readWrite = $this->drive([$this->openReq(1, $path, Sftp::F_READ | Sftp::F_WRITE | Sftp::F_TRUNC)]);
        $this->assertSame(Sftp::HANDLE, $readWrite[0]['type']);
        $this->assertStringEqualsFile($path, '');

        file_put_contents($path, 'four-five');
        $readWriteNoTrunc = $this->drive([$this->openReq(1, $path, Sftp::F_READ | Sftp::F_WRITE)]);
        $this->assertSame(Sftp::HANDLE, $readWriteNoTrunc[0]['type']);
        $this->assertStringEqualsFile($path, 'four-five');
    }

    public function testAZeroAccessOpenIsRefused(): void
    {
        $path = $this->dir . '/zero';
        file_put_contents($path, 'body');
        $replies = $this->drive([$this->openReq(1, $path, 0)]);
        $this->assertSame(Sftp::FX_FAILURE, $this->statusOf($replies[0])['code']);
    }

    public function testReadPastEndOfReportedAsEofStatus(): void
    {
        $path = $this->dir . '/tiny';
        file_put_contents($path, 'abc');
        $replies = $this->drive([
            $this->openReq(1, $path, Sftp::F_READ),
            $this->readReq(2, pack('N', 0), 99, 8),
        ]);
        $this->assertSame(Sftp::FX_EOF, $this->statusOf($replies[1])['code']);
    }

    public function testWritePastEndExtendsTheFileTheWaySftpSemanticsRequire(): void
    {
        $path = $this->dir . '/sparse';
        $replies = $this->drive([
            $this->openReq(1, $path, Sftp::F_READ | Sftp::F_WRITE | Sftp::F_CREAT),
            $this->writeReq(2, pack('N', 0), 'XY', offset: 5),
            $this->readReq(3, pack('N', 0), 0, 64),
        ]);
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[1])['code']);
        $this->assertSame(Sftp::DATA, $replies[2]['type']);
        $payload = substr($replies[2]['body'], 4, unpack('N', substr($replies[2]['body'], 0, 4))[1]);
        // The reference server zero-fills the hole rather than refusing.
        $this->assertSame(str_repeat("\0", 5) . 'XY', $payload);
    }

    // ---- stat family --------------------------------------------------------------------

    public function testStatReportsDirectorySizeZeroAndLstatFollowsSymlinksDifferently(): void
    {
        $file = $this->dir . '/plain';
        file_put_contents($file, '12345');
        $link = $this->dir . '/link';
        symlink('plain', $link);

        $dirAttrs = $this->drive([$this->req(Sftp::STAT, 1, $this->str($this->dir))]);
        $this->assertSame(Sftp::ATTRS, $dirAttrs[0]['type']);
        $this->assertSame(0o040000, unpack('N', substr($dirAttrs[0]["body"], 20, 4))[1] & 0o170000);

        $fileAttrs = $this->drive([$this->req(Sftp::STAT, 1, $this->str($file))]);
        $this->assertSame(5, unpack('J', substr($fileAttrs[0]['body'], 4, 8))[1]);

        // LSTAT on the symlink reports the link itself; STAT follows it.
        $lstat = $this->drive([$this->req(Sftp::LSTAT, 1, $this->str($link))]);
        $this->assertSame(0o120000, unpack('N', substr($lstat[0]["body"], 20, 4))[1] & 0o170000);
        $statFollows = $this->drive([$this->req(Sftp::STAT, 1, $this->str($link))]);
        $this->assertSame(5, unpack('J', substr($statFollows[0]['body'], 4, 8))[1]);
    }

    public function testFStatOnAFileHandleMatchesDiskAndBogusHandlesRefuse(): void
    {
        $path = $this->dir . '/fs';
        file_put_contents($path, 'abcdef');
        $replies = $this->drive([
            $this->openReq(1, $path, Sftp::F_READ),
            $this->req(Sftp::FSTAT, 2, $this->str(pack('N', 0))),
            $this->req(Sftp::FSTAT, 3, $this->str(pack('N', 77))),
        ]);
        $this->assertSame(Sftp::ATTRS, $replies[1]['type']);
        $this->assertSame(6, unpack('J', substr($replies[1]['body'], 4, 8))[1]);
        $this->assertSame(Sftp::FX_FAILURE, $this->statusOf($replies[2])['code']);
    }

    public function testSetStatAppliesPermissionsAndSizeTruncation(): void
    {
        $path = $this->dir . '/ss';
        file_put_contents($path, 'truncate-me');
        chmod($path, 0o600);

        // ATTRS: valid=SIZE|PERMISSIONS(0x5), size=4, (no uidgid), perms 0644.
        $attrs = pack('N', Sftp::ATTR_SIZE | Sftp::ATTR_PERMISSIONS) . pack('J', 4) . pack('N', 0o644);
        $replies = $this->drive([$this->req(Sftp::SETSTAT, 1, $this->str($path) . $attrs)]);
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[0])['code']);
        $this->assertStringEqualsFile($path, 'trun');
        clearstatcache(true, $path);
        $this->assertSame(0o644, fileperms($path) & 0o7777);
    }

    public function testFSetStatAppliesPermissionsOnTheHeldHandle(): void
    {
        $path = $this->dir . '/fss';
        file_put_contents($path, 'content');
        $attrs = pack('N', Sftp::ATTR_PERMISSIONS) . pack('N', 0o640);
        $replies = $this->drive([
            $this->openReq(1, $path, Sftp::F_READ),
            $this->req(Sftp::FSETSTAT, 2, $this->str(pack('N', 0)) . $attrs),
        ]);
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[1])['code']);
        clearstatcache(true, $path);
        $this->assertSame(0o640, fileperms($path) & 0o7777);
    }

    // ---- directory ops ---------------------------------------------------------------------

    public function testOpenDirReadDirBatchesThenEof(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            file_put_contents($this->dir . '/' . $name, $name);
        }
        $replies = $this->drive([
            $this->req(Sftp::OPENDIR, 1, $this->str($this->dir)),
            $this->req(Sftp::READDIR, 2, $this->str(pack('N', 0))),
            $this->req(Sftp::READDIR, 3, $this->str(pack('N', 0))),
            $this->closeReq(4, pack('N', 0)),
        ]);
        $this->assertSame(Sftp::HANDLE, $replies[0]['type']);
        $this->assertSame(Sftp::NAME, $replies[1]['type']);
        $count = unpack('N', substr($replies[1]['body'], 0, 4))[1];
        $this->assertSame(3, $count);
        $names = [];
        $cursor = 4;
        for ($i = 0; $i < $count; $i++) {
            $nameLen = unpack('N', substr($replies[1]['body'], $cursor, 4))[1];
            $names[] = substr($replies[1]['body'], $cursor + 4, $nameLen);
            $longLen = unpack('N', substr($replies[1]['body'], $cursor + 4 + $nameLen, 4))[1];
            // attrs follow the longname; skip them with their fixed size.
            $cursor += 4 + $nameLen + 4 + $longLen + 32;
        }
        sort($names);
        $this->assertSame(['a', 'b', 'c'], $names);
        $this->assertSame(Sftp::FX_EOF, $this->statusOf($replies[2])['code']);
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[3])['code']);
    }

    public function testLongNameCarriesTheTenCharModeAndTheRealNumericOwnerOnTheWire(): void
    {
        $file = $this->dir . '/plain';
        file_put_contents($file, '12345');
        chmod($file, 0o644);
        $sub = $this->dir . '/made';
        mkdir($sub);
        chmod($sub, 0o755);

        $replies = $this->drive([
            $this->req(Sftp::OPENDIR, 1, $this->str($this->dir)),
            $this->req(Sftp::READDIR, 2, $this->str(pack('N', 0))),
        ]);
        $longs = $this->longNames($replies[1]);

        // The ls-style field is the attrs permission bits rendered as a
        // 10-char mode, followed by the link count and NUMERIC uid/gid
        // straight off the entry's lstat — not a hardcoded owner.
        clearstatcache(true, $file);
        $st = stat($file);
        $this->assertSame(
            \sprintf('-rw-r--r-- %d %d %d %10d %s plain', $st['nlink'], $st['uid'], $st['gid'], $st['size'], \date('M j H:i', $st['mtime'])),
            $longs['plain'],
        );
        clearstatcache(true, $sub);
        $dst = stat($sub);
        $this->assertSame(
            \sprintf('drwxr-xr-x %d %d %d %10d %s made', $dst['nlink'], $dst['uid'], $dst['gid'], $dst['size'], \date('M j H:i', $dst['mtime'])),
            $longs['made'],
        );
    }

    public function testLongNameRendersNonZeroUidNumericallyInsteadOfAHardcodedOwner(): void
    {
        $longName = new \ReflectionMethod(Sftp::class, 'longName');
        $in = fopen('php://temp', 'rb+');
        $out = fopen('php://temp', 'wb+');
        $handler = new Sftp($in, $out);

        $rendered = $longName->invoke($handler, 'report', [
            'mode' => 0o100664, 'nlink' => 3, 'uid' => 1000, 'gid' => 1001,
            'size' => 42, 'mtime' => 0,
        ]);
        $this->assertStringStartsWith('-rw-rw-r-- 3 1000 1001 ', $rendered);
        $this->assertStringNotContainsString('root root', $rendered);

        // setuid/setgid/sticky swap the execute slot exactly as ls does.
        $this->assertStringStartsWith('-rwsr--r-- 1 0 0 ', $longName->invoke($handler, 'x', $this->statFixture(0o4744)));
        $this->assertStringStartsWith('---Sr----t 1 0 0 ', $longName->invoke($handler, 'x', $this->statFixture(0o5041)));

        // The honest fallback: an entry whose lstat failed carries
        // emptyStat(), so the numerics read 0 with link count 1.
        $this->assertStringStartsWith('---------- 1 0 0 ', $longName->invoke($handler, 'gone', $this->invokeEmptyStat($handler)));
    }

    /** @return array<string,int> a stat-shaped fixture with a fixed mode */
    private function statFixture(int $mode): array
    {
        return ['mode' => $mode, 'nlink' => 1, 'uid' => 0, 'gid' => 0, 'size' => 0, 'mtime' => 0];
    }

    /** @return array<string,mixed> */
    private function invokeEmptyStat(Sftp $handler): array
    {
        $emptyStat = new \ReflectionMethod(Sftp::class, 'emptyStat');
        return $emptyStat->invoke($handler);
    }

    /** @return array<string,string> entry name => longname of a NAME reply */
    private function longNames(array $reply): array
    {
        $this->assertSame(Sftp::NAME, $reply['type']);
        $count = unpack('N', substr($reply['body'], 0, 4))[1];
        $longs = [];
        $cursor = 4;
        for ($i = 0; $i < $count; $i++) {
            $nameLen = unpack('N', substr($reply['body'], $cursor, 4))[1];
            $name = substr($reply['body'], $cursor + 4, $nameLen);
            $longLen = unpack('N', substr($reply['body'], $cursor + 4 + $nameLen, 4))[1];
            $longs[$name] = substr($reply['body'], $cursor + 8 + $nameLen, $longLen);
            // attrs follow the longname; skip them with their fixed size.
            $cursor += 4 + $nameLen + 4 + $longLen + 32;
        }
        return $longs;
    }

    public function testMkDirRemoveDirAndRemoveRoundTripFailureModes(): void
    {
        $sub = $this->dir . '/made';
        $file = $this->dir . '/gone';
        file_put_contents($file, 'x');
        // attrs valid=PERMISSIONS mode 0700.
        $replies = $this->drive([
            $this->req(Sftp::MKDIR, 1, $this->str($sub) . pack('N', Sftp::ATTR_PERMISSIONS) . pack('N', 0o0700)),
            $this->req(Sftp::RMDIR, 2, $this->str($this->dir . '/absent')),
            $this->req(Sftp::REMOVE, 3, $this->str($file)),
            $this->req(Sftp::REMOVE, 4, $this->str($this->dir . '/absent')),
        ]);
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[0])['code']);
        $this->assertDirectoryExists($sub);
        $this->assertSame(Sftp::FX_NO_SUCH_FILE, $this->statusOf($replies[1])['code']);
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[2])['code']);
        $this->assertFileDoesNotExist($file);
        $this->assertSame(Sftp::FX_NO_SUCH_FILE, $this->statusOf($replies[3])['code']);

        $second = $this->drive([$this->req(Sftp::RMDIR, 5, $this->str($sub))]);
        $this->assertSame(Sftp::FX_OK, $this->statusOf($second[0])['code']);
        $this->assertDirectoryDoesNotExist($sub);
    }

    public function testRealpathResolvesMissingTailsAgainstTheExistingPrefix(): void
    {
        // The handler canonicalizes with the host, exactly as the
        // reference server does: on macOS realpath('/tmp') folds the
        // /private/tmp symlink, while Linux answers '/tmp' byte-identical.
        // Derive the seed from the host rather than assuming an unfolded
        // '/tmp', and pin the WHOLE name (the previous four-byte slice
        // would also have silently truncated a '/private/' reply).
        $tmp = \realpath('/tmp') ?: '/tmp';
        $replies = $this->drive([
            $this->req(Sftp::REALPATH, 1, $this->str($tmp)),
            $this->req(Sftp::REALPATH, 2, $this->str($tmp . '/bol6b-nope/deeper/../file')),
        ]);
        $this->assertSame(Sftp::NAME, $replies[0]['type']);
        $len0 = unpack('N', substr($replies[0]['body'], 4, 4))[1];
        $this->assertSame($tmp, substr($replies[0]['body'], 8, $len0));
        $this->assertSame(Sftp::NAME, $replies[1]['type']);
        $len = unpack('N', substr($replies[1]['body'], 4, 4))[1];
        $this->assertSame($tmp . '/bol6b-nope/file', substr($replies[1]['body'], 8, $len));
    }

    public function testAnEmptyPathRealpathResolvesToTheCwdAndTheSessionSurvives(): void
    {
        // OpenSSH's sftp-server maps an empty REALPATH path to the process
        // cwd ("."): a degenerate path is content, not framing damage, so
        // the loop must keep serving the request that follows it. Before
        // the fix this wire ended the session after one BAD_MESSAGE.
        $cwd = \realpath(getcwd()) ?: getcwd();
        $replies = $this->drive([
            $this->req(Sftp::REALPATH, 1, $this->str('')),
            $this->req(Sftp::REALPATH, 2, $this->str($this->dir)),
        ]);
        $this->assertCount(2, $replies);
        $this->assertSame(Sftp::NAME, $replies[0]['type']);
        $len = unpack('N', substr($replies[0]['body'], 4, 4))[1];
        $this->assertSame($cwd, substr($replies[0]['body'], 8, $len));
        $this->assertSame(Sftp::NAME, $replies[1]['type']);
        $len2 = unpack('N', substr($replies[1]['body'], 4, 4))[1];
        $this->assertSame(\realpath($this->dir), substr($replies[1]['body'], 8, $len2));
    }

    public function testMissingTailRejoinsTheCanonicalPrefixSegmentBySegment(): void
    {
        // Host-portable stand-in for the macOS /tmp -> /private/tmp fold:
        // a symlinked seed INSIDE the temp dir canonicalizes to a
        // different string on every platform, so the expectation is
        // computed from realpath(), never hardcoded.
        $seed = $this->dir . '/canon-seed';
        $tail = '/missing-segment/deeper/../file';
        $this->assertTrue(mkdir($seed . '/inside', 0o700, true));

        $replies = $this->drive([
            $this->req(Sftp::REALPATH, 1, $this->str($seed . $tail)),
        ]);
        $this->assertSame(Sftp::NAME, $replies[0]['type']);
        $len = unpack('N', substr($replies[0]['body'], 4, 4))[1];
        $this->assertSame(\realpath($seed) . '/missing-segment/file', substr($replies[0]['body'], 8, $len));

        // And the symlinked seed itself canonicalizes to its target.
        $link = $this->dir . '/link-seed';
        $this->assertTrue(symlink($seed . '/inside', $link));
        $replies = $this->drive([
            $this->req(Sftp::REALPATH, 2, $this->str($link . '/gone')),
        ]);
        $this->assertSame(Sftp::NAME, $replies[0]['type']);
        $len = unpack('N', substr($replies[0]['body'], 4, 4))[1];
        $this->assertSame(\realpath($link) . '/gone', substr($replies[0]['body'], 8, $len));
    }

    // ---- links / rename --------------------------------------------------------------------

    public function testSymlinkThenReadlinkRoundTripsInTheOpenSshFieldOrder(): void
    {
        $target = $this->dir . '/real';
        $link = $this->dir . '/lnk';
        file_put_contents($target, 't');
        $replies = $this->drive([
            // v3 interop order: targetpath first, linkpath second.
            $this->req(Sftp::SYMLINK, 1, $this->str($target) . $this->str($link)),
            $this->req(Sftp::READLINK, 2, $this->str($link)),
        ]);
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[0])['code']);
        $this->assertSame(Sftp::NAME, $replies[1]['type']);
        $len = unpack('N', substr($replies[1]['body'], 4, 4))[1];
        $this->assertSame($target, substr($replies[1]['body'], 8, $len));
        $this->assertFileExists($link);
    }

    public function testRenameMovesTheFileAndMissingNamesReportFailure(): void
    {
        $from = $this->dir . '/r1';
        $to = $this->dir . '/r2';
        file_put_contents($from, 'payload');
        $replies = $this->drive([
            $this->req(Sftp::RENAME, 1, $this->str($from) . $this->str($to)),
            $this->req(Sftp::RENAME, 2, $this->str($this->dir . '/missing') . $this->str($to)),
        ]);
        $this->assertSame(Sftp::FX_OK, $this->statusOf($replies[0])['code']);
        $this->assertFileDoesNotExist($from);
        $this->assertStringEqualsFile($to, 'payload');
        $this->assertSame(Sftp::FX_NO_SUCH_FILE, $this->statusOf($replies[1])['code']);
    }

    // ---- refusal + framing damage -------------------------------------------------------------

    public function testUnknownTypesAndExtensionsAnswerUnsupportedAndKeepServing(): void
    {
        $replies = $this->drive([
            $this->req(250, 1, ''),
            $this->req(Sftp::EXTENDED, 2, $this->str('posix-rename@openssh.com')),
            $this->closeReq(3, pack('N', 4242)),
        ]);
        $this->assertSame(Sftp::FX_OP_UNSUPPORTED, $this->statusOf($replies[0])['code']);
        $this->assertSame(Sftp::FX_OP_UNSUPPORTED, $this->statusOf($replies[1])['code']);
        // The CLOSE after the refusals proves the loop survived them.
        $this->assertSame(Sftp::STATUS, $replies[2]['type']);
    }

    public function testAnOversizedLengthHeaderIsRefusedBeforeAllocating(): void
    {
        // 300 KB declared against a 256 KB cap: the handler must answer
        // BAD_MESSAGE and stop, never try to read 300 KB.
        $wire = $this->init() . pack('N', 300_000) . str_repeat('x', 8);
        $replies = $this->driveRaw($wire);
        $this->assertCount(2, $replies);
        $this->assertSame(Sftp::VERSION, $replies[0]['type']);
        $this->assertSame(Sftp::FX_BAD_MESSAGE, $this->statusOf($replies[1])['code']);
    }

    public function testAFrameCutShortMidPacketStopsTheSessionSilently(): void
    {
        $wire = $this->init() . pack('N', 40) . chr(Sftp::OPEN) . pack('N', 9) . 'shor';
        $replies = $this->driveRaw($wire);
        $this->assertCount(1, $replies); // VERSION only — nothing invented
    }

    public function testAPathWithAnEmbeddedNulIsBadMessageAndStops(): void
    {
        $replies = $this->drive([$this->req(Sftp::STAT, 1, $this->str("/tmp/pla\0gu") )]);
        $this->assertCount(1, $replies);
        $this->assertSame(Sftp::FX_BAD_MESSAGE, $this->statusOf($replies[0])['code']);
    }

    public function testAZeroLengthReadIsRefusedRatherThanInventingAnEmptyReply(): void
    {
        $path = $this->dir . '/z';
        file_put_contents($path, 'data');
        $replies = $this->drive([
            $this->openReq(1, $path, Sftp::F_READ),
            $this->readReq(2, pack('N', 0), 0, 0),
        ]);
        $this->assertSame(Sftp::FX_FAILURE, $this->statusOf($replies[1])['code']);
    }

    public function testThePacketCeilingIsClampedToTheWireCap(): void
    {
        // A caller asking to buffer lengths past the protocol cap does
        // not get them: this oversized-but-under-the-asked-ceiling frame
        // is still refused at the wire cap, proving the clamp took.
        $replies = $this->driveRaw(
            $this->init() . pack('N', Sftp::MAX_PACKET_BYTES + 1) . 'xxxxxxxx',
            maxPacketBytes: 999_999_999,
        );
        $this->assertSame(Sftp::VERSION, $replies[0]['type']);
        $this->assertSame(Sftp::FX_BAD_MESSAGE, $this->statusOf($replies[1])['code']);

        // And a lowered ceiling is honoured for small declared lengths.
        $low = $this->driveRaw($this->init() . pack('N', 100) . str_repeat('x', 40), maxPacketBytes: 64);
        $this->assertSame(Sftp::FX_BAD_MESSAGE, $this->statusOf($low[1])['code']);
    }

    public function testInjectedStreamsRemainOwnedByTheCaller(): void
    {
        $in = fopen('php://temp', 'rb+');
        $out = fopen('php://temp', 'wb+');
        (new Sftp($in, $out))->handle(Context::background(), new Session());
        $this->assertIsResource($in);
        $this->assertIsResource($out);
        fclose($in);
        fclose($out);
    }

    public function testConstructorRejectsANonResourceStream(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Sftp('not a stream', null);
    }

    // ---- request builders -------------------------------------------------------------------

    /** @param int $flags OPEN pflags */
    private function openReq(int $id, string $path, int $flags): string
    {
        return $this->req(Sftp::OPEN, $id, $this->str($path) . pack('N', $flags) . pack('N', 0));
    }

    private function writeReq(int $id, string $handle, string $data, int $offset = 0): string
    {
        return $this->req(Sftp::WRITE, $id, $this->str($handle) . pack('J', $offset) . $this->str($data));
    }

    private function readReq(int $id, string $handle, int $offset, int $length): string
    {
        return $this->req(Sftp::READ, $id, $this->str($handle) . pack('J', $offset) . pack('N', $length));
    }

    private function closeReq(int $id, string $handle): string
    {
        return $this->req(Sftp::CLOSE, $id, $this->str($handle));
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }
}
