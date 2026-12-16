<?php

declare(strict_types=1);

namespace SugarCraft\Mail\Tests;

use SugarCraft\Mail\Attachment;
use PHPUnit\Framework\TestCase;

final class AttachmentTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = \sys_get_temp_dir() . '/candy-mail-test-' . \uniqid();
        \mkdir($this->tmpDir, 0o700, true);
    }

    protected function tearDown(): void
    {
        $files = \glob("{$this->tmpDir}/*") ?: [];
        foreach ($files as $f) { \unlink($f); }
        \rmdir($this->tmpDir);
    }

    public function testFromContent(): void
    {
        $att = Attachment::fromContent('hello world', 'hello.txt', 'text/plain');

        $this->assertSame('hello.txt', $att->filename);
        $this->assertSame('text/plain', $att->mimeType);
        $this->assertSame('base64', $att->encoding);
        $this->assertSame('hello world', $att->getContent());
        $this->assertNull($att->cid);
    }

    public function testFromPath(): void
    {
        $path = $this->tmpDir . '/test.txt';
        \file_put_contents($path, 'file content');

        $att = Attachment::fromPath($path);

        $this->assertSame('test.txt', $att->filename);
        $this->assertSame('file content', $att->getContent());
        $this->assertNull($att->cid);
    }

    public function testFromPathWithCustomFilename(): void
    {
        $path = $this->tmpDir . '/test.txt';
        \file_put_contents($path, 'content');

        $att = Attachment::fromPath($path, 'renamed.txt');

        $this->assertSame('renamed.txt', $att->filename);
    }

    public function testMimeTypeDetection(): void
    {
        $path = $this->tmpDir . '/image.png';
        \file_put_contents($path, "\x89PNG\r\n\x1a\n");

        $att = Attachment::fromPath($path);
        $this->assertSame('image/png', $att->mimeType);
    }

    public function testInlineAttachment(): void
    {
        $path = $this->tmpDir . '/img.png';
        \file_put_contents($path, "\x89PNG");

        $att = Attachment::inline($path, 'img-cid-001', 'logo.png');

        $this->assertSame('img-cid-001', $att->cid);
        $this->assertSame('logo.png', $att->filename);
    }

    public function testWithCid(): void
    {
        $att = Attachment::fromContent('data', 'doc.pdf', 'application/pdf')
            ->withCid('my-cid');

        $this->assertSame('my-cid', $att->cid);
    }

    public function testInlineAttachmentOverridesCidOnFromContent(): void
    {
        $att = Attachment::fromContent('img', 'pic.png', 'image/png');
        $this->assertNull($att->cid);
    }

    /**
     * candy-mail-STEP-23: the ESC byte has no place on a header line — it
     * opens ANSI/escape sequences in consumers that echo the name verbatim.
     * The Attachment gate now shares Email's header-control class, so the
     * value refuses at construction instead of riding the wire.
     */
    public function testFilenameCarryingEscIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The attachment filename header contains forbidden control characters (printable text only)');

        Attachment::fromContent('payload', "es\x1Bcape.txt");
    }

    /**
     * candy-mail-STEP-23: NUL is in the refused C0 + DEL class — an
     * embedded-NUL name truncates differently in every consumer that touches
     * C strings, which is exactly the ambiguity the header gate refuses to
     * carry.
     */
    public function testFilenameCarryingNulIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The attachment filename header contains forbidden control characters (printable text only)');

        Attachment::fromContent('payload', "nul\x00.txt");
    }

    /**
     * Backslash is printable ASCII with no header-grammar meaning: it stays
     * LEGAL BY DESIGN (Windows-style paths keep working). SmtpTransport's
     * RFC 2231 parameter encoder escapes it at wire time and the HTTP
     * transports percent-encode it, so nothing unsafely reaches a parser.
     * This keep-leg stops a future reader from double-guarding the name.
     */
    public function testFilenameCarryingBackslashStaysAccepted(): void
    {
        $att = Attachment::fromContent('payload', 'C:\\dir\\report.txt');

        $this->assertSame('C:\\dir\\report.txt', $att->filename);
    }
}
