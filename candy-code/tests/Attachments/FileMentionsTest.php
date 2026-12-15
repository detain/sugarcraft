<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Attachments;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Attachments\FileMentions;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\HostProc;
use SugarCraft\Code\Tests\Support\TinyPng;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\PngVerifyInterrupted;

/**
 * Audit 15b-15: what an `@` in a prompt attaches, what it leaves as prose,
 * and what it tells the user about the difference.
 */
final class FileMentionsTest extends TestCase
{
    use HomeSandboxTrait;

    private const GIF_BYTES = 'GIF89a' . "\x01\x00\x01\x00";

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sc_mentions_' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src/deep', 0777, true);
        file_put_contents($this->root . '/src/Chat.php', "<?php\n// chat\n");
        file_put_contents($this->root . '/src/Chatter.php', "<?php\n");
        file_put_contents($this->root . '/notes with space.md', '# notes');
        file_put_contents($this->root . '/anim.gif', self::GIF_BYTES);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir((string) $file) : unlink((string) $file);
        }
        rmdir($this->root);
    }

    public function testABareAQuotedAndAnImageMentionAreAttachedWithTheirSnapshots(): void
    {
        $r = FileMentions::resolve('explain @src/Chat.php, @"notes with space.md" and @anim.gif', $this->root);

        $this->assertSame([], $r['notices']);
        $this->assertCount(3, $r['attachments']);
        [$chat, $notes, $gif] = $r['attachments'];
        $this->assertSame('src/Chat.php', $chat->path, 'the trailing comma is sentence punctuation');
        $this->assertSame(AttachmentType::File, $chat->type);
        $this->assertSame("<?php\n// chat\n", $chat->data);
        $this->assertSame('notes with space.md', $notes->path);
        $this->assertSame(AttachmentType::Image, $gif->type);
        $this->assertSame('image/gif', $gif->mimeType);
        $this->assertSame(self::GIF_BYTES, $gif->data);
    }

    public function testProseStaysProse(): void
    {
        $r = FileMentions::resolve('ask @team, or mail me@example.com', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertSame([], $r['notices'], 'an @name that is not path-shaped is just a word');
    }

    public function testAPathShapedMentionThatMatchesNothingIsReported(): void
    {
        $r = FileMentions::resolve('see @src/Chta.php', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertSame(['@src/Chta.php matched no file, so it was sent as plain text.'], $r['notices']);
    }

    public function testADirectoryAndADuplicateAreNotAttached(): void
    {
        $r = FileMentions::resolve('@src and @src/Chat.php and @./src/Chat.php', $this->root);

        $this->assertCount(1, $r['attachments'], 'the second spelling of the same file is not a second copy');
        $this->assertStringContainsString('@src is a directory', $r['notices'][0]);
    }

    public function testAbsoluteAndHomePathsResolve(): void
    {
        $this->useHomeSandbox($this->root);
        try {
            $r = FileMentions::resolve("@{$this->root}/anim.gif @~/src/Chat.php", '/nonexistent-root');
        } finally {
            $this->restoreHomeSandbox();
        }

        $this->assertCount(2, $r['attachments']);
        $this->assertSame('~/src/Chat.php', $r['attachments'][1]->path, 'shown as the user wrote it');
    }

    public function testABinaryFileIsRefusedAndALongOneTruncatedVisibly(): void
    {
        file_put_contents($this->root . '/blob.bin', "\x00\x01\x02");
        file_put_contents($this->root . '/big.txt', str_repeat('a', FileMentions::TEXT_MAX_BYTES + 10));

        $r = FileMentions::resolve('@blob.bin @big.txt', $this->root);

        $this->assertCount(1, $r['attachments']);
        $this->assertStringContainsString('@blob.bin was not attached: it is neither text nor', $r['notices'][0]);
        $this->assertStringContainsString('nor a PDF document.', $r['notices'][0], 'CTX-2 widened what the refusal says it is not');
        $this->assertStringContainsString('@big.txt is 256 KiB; only its first 256 KiB were attached.', $r['notices'][1]);
        $this->assertStringEndsWith('the first 256 KiB are included]', (string) $r['attachments'][0]->data);
    }

    public function testAPdfIsAttachedAsADocumentWithItsBytesWhole(): void
    {
        // Built from bytes, not copied fixtures: the NULs are the point -
        // before CTX-2 this file died at the NUL refusal as "neither text
        // nor image".
        $pdf = '%PDF-1.7' . "\n" . "\x00\x01\x02obj" . "\n" . 'trailer' . "\n%%EOF\n";
        file_put_contents($this->root . '/spec.pdf', $pdf);

        $r = FileMentions::resolve('@spec.pdf', $this->root);

        $this->assertSame([], $r['notices']);
        $this->assertCount(1, $r['attachments']);
        $this->assertSame(AttachmentType::Document, $r['attachments'][0]->type);
        $this->assertSame('application/pdf', $r['attachments'][0]->mimeType);
        $this->assertSame($pdf, $r['attachments'][0]->data, 'whole bytes, no truncation marker');
    }

    public function testAnOversizedPdfIsRefusedNotHalved(): void
    {
        $fh = fopen($this->root . '/huge.pdf', 'wb');
        fwrite($fh, '%PDF-1.7');
        ftruncate($fh, FileMentions::DOCUMENT_MAX_BYTES + 1);
        fclose($fh);

        $r = FileMentions::resolve('@huge.pdf', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertStringContainsString('the document is 20 MiB, over the 20 MiB limit', $r['notices'][0]);
    }

    public function testAPdfWhoseEstimatedPagesPassTheCeilingIsRefused(): void
    {
        file_put_contents(
            $this->root . '/manual.pdf',
            '%PDF-1.7' . str_repeat("\n1 0 obj\n<< /Type /Page /Parent 2 0 R >>\nendobj", FileMentions::DOCUMENT_MAX_PAGES + 1),
        );

        $r = FileMentions::resolve('@manual.pdf', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertSame(
            '@manual.pdf was not attached: the document is estimated at 101 pages, over the 100 page limit.',
            $r['notices'][0],
        );
    }

    public function testAPdfAtThePageCeilingIsStillAttached(): void
    {
        file_put_contents(
            $this->root . '/at-limit.pdf',
            '%PDF-1.7' . str_repeat("\n1 0 obj\n<< /Type /Page /Parent 2 0 R >>\nendobj", FileMentions::DOCUMENT_MAX_PAGES),
        );

        $r = FileMentions::resolve('@at-limit.pdf', $this->root);

        $this->assertSame([], $r['notices']);
        $this->assertCount(1, $r['attachments'], 'the limit refuses over it, never at it');
    }

    public function testAPdfHidingItsPagesFromTheEstimatePasses(): void
    {
        // Object streams compressed: no countable /Type /Page in the plain
        // bytes, and a /Pages tree node is not a page. The estimate is a
        // positive-count law: it refuses what it can see being too long, and
        // never refuses on silence it cannot check.
        file_put_contents(
            $this->root . '/packed.pdf',
            '%PDF-1.7' . str_repeat("\n<< /Type /Pages /PageLabels 1 0 R /Kids [2 0 R] >>", 200) . "\nstream junk",
        );

        $r = FileMentions::resolve('@packed.pdf', $this->root);

        $this->assertSame([], $r['notices']);
        $this->assertCount(1, $r['attachments']);
    }

    public function testAnOversizedImageIsRefusedNotHalved(): void
    {
        file_put_contents($this->root . '/huge.png', TinyPng::ofSize(FileMentions::IMAGE_MAX_BYTES + 1));

        $r = FileMentions::resolve('@huge.png', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertStringContainsString('over the 5 MiB limit', $r['notices'][0]);
    }

    /**
     * Over the cap, a damaged body is still called damaged, not too large: the
     * owner's rule refuses a corrupt or truncated PNG body like a damaged
     * signature at any size, so a 25 MiB one is called damaged too, while an
     * intact one that size keeps the size notice.
     */
    public function testAnOversizedPngWithADamagedBodyGetsTheDamagedNotice(): void
    {
        $torn = TinyPng::ofSize(FileMentions::IMAGE_MAX_BYTES + 1);
        $crcEnd = strlen($torn) - 13; // last CRC byte of the padding chunk, before IEND
        $torn[$crcEnd] = chr(ord($torn[$crcEnd]) ^ 0x01);
        file_put_contents($this->root . '/torn.png', $torn);
        file_put_contents($this->root . '/cut.png', substr(TinyPng::ofSize(FileMentions::IMAGE_MAX_BYTES + 13), 0, -12));

        foreach (['torn.png', 'cut.png'] as $name) {
            $r = FileMentions::resolve('@' . $name, $this->root);

            $this->assertSame([], $r['attachments'], $name);
            $this->assertSame(["@{$name} was not attached: it begins like a PNG image, but its signature or image data is damaged."], $r['notices'], $name);
        }

        $vast = TinyPng::ofSize(25 * 1024 * 1024 + 13);
        file_put_contents($this->root . '/vast.png', $vast);
        file_put_contents($this->root . '/vast-cut.png', substr($vast, 0, -12));
        unset($vast);

        $r = FileMentions::resolve('@vast-cut.png', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertSame(['@vast-cut.png was not attached: it begins like a PNG image, but its signature or image data is damaged.'], $r['notices'], 'a damaged body is damaged at any size');

        $r = FileMentions::resolve('@vast.png', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertStringContainsString('over the 5 MiB limit', $r['notices'][0], 'an intact PNG that size is merely too large');
    }

    public function testOnePromptAttachesAtMostTheCap(): void
    {
        $words = [];
        for ($i = 0; $i < FileMentions::MAX_MENTIONS + 1; $i++) {
            file_put_contents($this->root . "/f{$i}.txt", (string) $i);
            $words[] = "@f{$i}.txt";
        }

        $r = FileMentions::resolve(implode(' ', $words), $this->root);

        $this->assertCount(FileMentions::MAX_MENTIONS, $r['attachments']);
        $this->assertSame(['@f20.txt was not attached: one prompt attaches at most 20 files.'], $r['notices']);
    }

    public function testTheTokenUnderTheCaret(): void
    {
        $this->assertSame(['start' => 5, 'partial' => 'src/C'], FileMentions::tokenAt('read @src/C', 11));
        $this->assertSame(['start' => 0, 'partial' => ''], FileMentions::tokenAt('@', 1));
        $this->assertNull(FileMentions::tokenAt('mail@x', 6), 'not at a word start');
        $this->assertNull(FileMentions::tokenAt('read @src/Chat.php', 9), 'the caret must END the token');
        $this->assertNull(FileMentions::tokenAt('read @src x', 11));
    }

    public function testCompletionBehavesLikeAShell(): void
    {
        $this->assertSame(['path' => 'src/', 'unique' => false], FileMentions::complete('sr', $this->root));
        $this->assertSame(['path' => 'src/Chat', 'unique' => false], FileMentions::complete('src/C', $this->root));
        $this->assertSame(['path' => 'src/Chatter.php', 'unique' => true], FileMentions::complete('src/Chatt', $this->root));
        $this->assertNull(FileMentions::complete('src/Chat', $this->root), 'the common prefix adds nothing');
        $this->assertNull(FileMentions::complete('nope', $this->root));
        $this->assertNull(FileMentions::complete('missing/dir/x', $this->root));
    }

    /**
     * A PNG whose signature tail is damaged keeps the label sugar-image gives it, so
     * an `@file` mention and a session.send image never disagree about the same bytes.
     */
    public function testADamagedPngSignatureSniffsLikeSugarImage(): void
    {
        $damaged = "\x89PNG\x00\x00\x00\x00rest";

        $this->assertSame(ImageSource::sniffMime($damaged), FileMentions::sniffImage($damaged));
        $this->assertSame('image/png', FileMentions::sniffImage($damaged));
    }

    /**
     * The damaged-tail label is for the decode paths. A mention attaches its bytes
     * undecoded, so a `\x89PNG` prefix without the full signature must not reach
     * the vision wire as an image: it gets the damaged-PNG refusal instead.
     */
    public function testADamagedPngPrefixIsRefusedNotAttachedAsAnImage(): void
    {
        file_put_contents($this->root . '/dump.bin', "\x89PNG\x00\x00\x00\x00rest");

        $r = FileMentions::resolve('@dump.bin', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertCount(1, $r['notices']);
        $this->assertSame('@dump.bin was not attached: it begins like a PNG image, but its signature or image data is damaged.', $r['notices'][0]);
    }

    /**
     * The refusal must not hinge on NUL bytes: a damaged PNG prefix followed by
     * printable bytes would otherwise pass the text path and attach as a File.
     */
    public function testANulFreeDamagedPngPrefixIsRefusedNotAttachedAsText(): void
    {
        file_put_contents($this->root . '/dump.bin', "\x89PNG\r\n\x1aX" . 'printable text, no NUL bytes');

        $r = FileMentions::resolve('@dump.bin', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertCount(1, $r['notices']);
        $this->assertSame('@dump.bin was not attached: it begins like a PNG image, but its signature or image data is damaged.', $r['notices'][0]);
    }

    /**
     * sniffImage() labels a PNG only from eight bytes on, so a shorter file
     * opening with `\x89PNG` must still get the damaged-PNG refusal rather than
     * pass the text path as a mangled File.
     */
    public function testAShortDamagedPngPrefixIsRefusedNotAttachedAsText(): void
    {
        file_put_contents($this->root . '/dump.bin', "\x89PNG\r\n");

        $r = FileMentions::resolve('@dump.bin', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertCount(1, $r['notices']);
        $this->assertSame('@dump.bin was not attached: it begins like a PNG image, but its signature or image data is damaged.', $r['notices'][0]);
    }

    public function testAWholePngStillAttachesAsAnImage(): void
    {
        file_put_contents($this->root . '/ok.png', TinyPng::bytes());

        $r = FileMentions::resolve('@ok.png', $this->root);

        $this->assertCount(1, $r['attachments']);
        $this->assertSame(AttachmentType::Image, $r['attachments'][0]->type);
        $this->assertSame('image/png', $r['attachments'][0]->mimeType);
        $this->assertSame(TinyPng::bytes(), $r['attachments'][0]->data);
        $this->assertSame([], $r['notices']);
    }

    /**
     * A whole signature is not enough: the mention reads the whole file and
     * checks the PNG end to end, so a corrupt or truncated body gets the same
     * refusal as a damaged signature and never reaches a vision wire.
     */
    public function testAPngWithAWholeSignatureAndACorruptBodyIsRefused(): void
    {
        file_put_contents($this->root . '/torn.png', TinyPng::corruptBody());
        $badCrc = TinyPng::bytes();
        $badCrc[45] = "\x00";
        file_put_contents($this->root . '/crc.png', $badCrc);
        file_put_contents($this->root . '/cut.png', substr(TinyPng::bytes(), 0, -12));

        foreach (['torn.png', 'crc.png', 'cut.png'] as $name) {
            $r = FileMentions::resolve('@' . $name, $this->root);

            $this->assertSame([], $r['attachments'], $name);
            $this->assertSame(["@{$name} was not attached: it begins like a PNG image, but its signature or image data is damaged."], $r['notices'], $name);
        }
    }

    /**
     * Over the verify's byte ceiling is not damage. A valid 5000×5000
     * solid-color PNG is about 80 KB on disk but inflates to 75 MB, past the
     * 64 MiB ceiling; it is checked to the end within the pixel ceiling and
     * attached, never refused with the damaged-PNG notice.
     */
    public function testAValidPngOverTheVerifyBudgetIsAttachedNotCalledDamaged(): void
    {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        $this->assertNotFalse($deflate);
        $row = "\x00" . str_repeat("\x40\x80\xc0", 5000);
        $idat = '';
        for ($y = 0; $y < 5000; $y++) {
            $idat .= deflate_add($deflate, $row, $y === 4999 ? ZLIB_FINISH : ZLIB_NO_FLUSH);
        }
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 5000, 5000, 8, 2, 0, 0, 0)) . $chunk('IDAT', $idat) . $chunk('IEND', '');
        file_put_contents($this->root . '/solid.png', $png);

        $r = FileMentions::resolve('@solid.png', $this->root);

        $this->assertSame([], $r['notices'], 'too large to check is not damaged');
        $this->assertCount(1, $r['attachments']);
        $this->assertSame('image/png', $r['attachments'][0]->mimeType);
        $this->assertSame('image/png', FileMentions::attachableImageMime($png));
    }

    /**
     * Within the pixel ceiling the body is checked to the end, past the
     * 64 MiB byte ceiling: a 5000×5000 RGB PNG whose chunk CRCs are all valid
     * but whose zlib stream ends after 90% of the rows is refused with the
     * damaged-PNG notice. Before, the check stopped at 64 MiB, reported the
     * file as too large, and it was attached as intact.
     */
    public function testACorruptPngPastTheByteCeilingIsRefusedAsDamaged(): void
    {
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        $this->assertNotFalse($deflate);
        $row = "\x00" . str_repeat("\x40\x80\xc0", 5000);
        $idat = '';
        for ($y = 0; $y < 4500; $y++) {
            $idat .= deflate_add($deflate, $row, $y === 4499 ? ZLIB_FINISH : ZLIB_NO_FLUSH);
        }
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 5000, 5000, 8, 2, 0, 0, 0)) . $chunk('IDAT', $idat) . $chunk('IEND', '');
        file_put_contents($this->root . '/short.png', $png);

        $r = FileMentions::resolve('@short.png', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertCount(1, $r['notices']);
        $this->assertNull(FileMentions::attachableImageMime($png));
    }

    /**
     * Past the 50 Mpx pixel ceiling the body is inflated only to the 64 MiB
     * budget, so an 8000×7000 RGB PNG (168 MB inflated) whose zlib stream is
     * cut in half, with valid CRCs and an IEND, was never read to its end.
     * It used to count as intact and was attached; it is refused now. A 1-bit
     * 8000×7000 PNG inflates to 7 MB, inside the budget, so it is read whole
     * and stays attachable.
     */
    public function testAPngPastThePixelCeilingWhoseBodyTheBudgetCutShortIsRefused(): void
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        $this->assertNotFalse($deflate);
        $row = "\x00" . str_repeat("\x10\x20\x30", 8000);
        $idat = '';
        for ($y = 0; $y < 3500; $y++) {
            $idat .= deflate_add($deflate, $row, $y === 3499 ? ZLIB_SYNC_FLUSH : ZLIB_NO_FLUSH);
        }
        $cut = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 8000, 7000, 8, 2, 0, 0, 0)) . $chunk('IDAT', $idat) . $chunk('IEND', '');
        file_put_contents($this->root . '/cut.png', $cut);

        $r = FileMentions::resolve('@cut.png', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertSame(['@cut.png was not attached: it is a PNG image too large to check in full, so its image data could not be verified.'], $r['notices']);
        $this->assertNull(FileMentions::attachableImageMime($cut));
        $this->assertTrue(FileMentions::isUncheckedPng($cut));

        $bits = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 8000, 7000, 1, 0, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress(str_repeat("\x00" . str_repeat("\x00", 1000), 7000))) . $chunk('IEND', '');
        $this->assertSame('image/png', FileMentions::attachableImageMime($bits), 'read whole, over the ceiling is not damage');
    }

    /**
     * A valid PNG past the 50 Mpx pixel ceiling is refused, because the
     * budget cut its body short, but it is not damaged, so the notice must
     * not say so. An 8000×8000 solid-color PNG is about 187 KB, well under
     * the attachment cap; it used to get the damaged-PNG notice.
     */
    public function testAValidPngPastThePixelCeilingIsRefusedAsTooLargeNotDamaged(): void
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE);
        $this->assertNotFalse($deflate);
        $row = "\x00" . str_repeat("\x40\x80\xc0", 8000);
        $idat = '';
        for ($y = 0; $y < 8000; $y++) {
            $idat .= deflate_add($deflate, $row, $y === 7999 ? ZLIB_FINISH : ZLIB_NO_FLUSH);
        }
        $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 8000, 8000, 8, 2, 0, 0, 0)) . $chunk('IDAT', $idat) . $chunk('IEND', '');
        $this->assertLessThan(FileMentions::IMAGE_MAX_BYTES, strlen($png));
        file_put_contents($this->root . '/huge.png', $png);

        $r = FileMentions::resolve('@huge.png', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertSame(['@huge.png was not attached: it is a PNG image too large to check in full, so its image data could not be verified.'], $r['notices']);
        $this->assertTrue(FileMentions::isUncheckedPng($png));
        $this->assertFalse(FileMentions::isUncheckedPng(TinyPng::corruptBody()), 'a damaged PNG is not merely unchecked');
        $this->assertFalse(FileMentions::isUncheckedPng(TinyPng::bytes()));
    }

    /**
     * Over the ceilings is no pass for a broken body: a 4096×4096 RGBA header
     * (67 MB inflated, past the 64 MiB ceiling) whose download was cut off is
     * refused with the damaged-PNG notice, as a small one is. The chunk walk
     * runs whatever the declared size.
     */
    public function testATruncatedPngOverTheVerifyBudgetIsRefusedAsDamaged(): void
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $idat = $chunk('IDAT', (string) gzcompress("\x00" . str_repeat("\x00", 4096 * 4)));
        $badCrc = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 4096, 4096, 8, 6, 0, 0, 0)) . substr($idat, 0, -4) . "\x00\x00\x00\x00";
        file_put_contents($this->root . '/shot.png', $badCrc);

        $r = FileMentions::resolve('@shot.png', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertCount(1, $r['notices']);
        $this->assertNull(FileMentions::attachableImageMime($badCrc));
        $this->assertNull(FileMentions::attachableImageMime(substr($badCrc, 0, 33) . $idat), 'no IEND');
    }

    /**
     * The damaged-PNG door walks the file from the front, so a stream that
     * cannot seek is not read and must count as not damaged: an unverified
     * upload is not evidence of corruption. A socket pair is the one core
     * stream shape that is genuinely non-seekable without a child process.
     */
    public function testANonSeekableStreamIsNotCountedDamaged(): void
    {
        $pair = stream_socket_pair(HostProc::SOCKET_PAIR_DOMAIN, STREAM_SOCK_STREAM, 0);
        $this->assertIsArray($pair);
        $this->assertFalse(stream_get_meta_data($pair[0])['seekable']);

        $this->assertFalse(FileMentions::isDamagedOversizePng($pair[0], "\x89PNG\r\n\x1a\n"), 'unread is not damage');

        fclose($pair[0]);
        fclose($pair[1]);
    }

    /**
     * The sugar-image interrupt class is NOT damage. PngVerifyInterrupted
     * extends \InvalidArgumentException by design (a legacy consumer that only
     * knows the base class still refuses the file instead of forwarding a
     * half-checked PNG), but this leg reads the distinction: a Ctrl+C that
     * stopped the walk means "no answer", and answering it with the
     * damaged-PNG notice gaslights the user about their own file. The attach
     * must abort — the exception propagating through resolve() — instead.
     * A throwing SIGINT handler stands in for the user's abort: the walk
     * dispatches the process's own handler unconditionally on every slice
     * consult, so no real terminal is involved (probe: forensics
     * SWEEP-1212-EXTRA/PNG-CONSUMER/probe.php).
     */
    public function testAnInterruptedVerifyOfAnOversizePngAbortsTheAttachInsteadOfVerdictingDamage(): void
    {
        if (!extension_loaded('pcntl') || !extension_loaded('posix')) {
            $this->markTestSkipped('pcntl/posix required');
        }

        $chunk = static fn (string $type, string $data): string =>
            pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $rows = '';
        for ($y = 0; $y < 1280; $y++) {
            $rows .= "\x00" . random_bytes(5120);
        }
        $idat = gzcompress($rows, 1);
        $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 1280, 1280, 8, 6, 0, 0, 0));
        foreach (str_split($idat, 65536) as $slice) {
            $png .= $chunk('IDAT', $slice);
        }
        $png .= $chunk('IEND', '');
        $this->assertGreaterThan(FileMentions::IMAGE_MAX_BYTES, strlen($png), 'vacuity: the test file must clear the attach cap');
        file_put_contents($this->root . '/big.png', $png);

        $previous = pcntl_signal_get_handler(SIGINT);
        // Delivery must ride the pump, not the interpreter: this suite's
        // bootstrap pins the shared loop, and StreamSelectLoop's constructor
        // turns pcntl async delivery ON process-wide (recorded in tests/
        // bootstrap.php itself). Under async delivery the handler could fire
        // outside the consumer's catch entirely — a laundering implementation
        // could then sneak a green here on timing luck. Force dispatch-only
        // for the duration and hand the process its own mode back.
        $wasAsync = pcntl_async_signals(false);
        $dispatched = 0;
        $abortOutcome = null;
        $handler = static function () use (&$dispatched): void {
            $dispatched++;
            throw new PngVerifyInterrupted('test: the user pressed Ctrl+C mid-walk');
        };
        try {
            pcntl_signal(SIGINT, $handler);

            posix_kill(posix_getpid(), SIGINT);
            try {
                $r = FileMentions::resolve('@big.png', $this->root);
                // If the walk did abort INSIDE the consumer, the pre-fix
                // shape is visible here: a damaged notice, not an abort.
                $abortOutcome = ['attachments' => count($r['attachments']), 'notices' => $r['notices']];
            } catch (PngVerifyInterrupted $interrupted) {
                $abortOutcome = 'aborted';
                $this->assertSame(1, $dispatched, 'the handler must have fired on the walk dispatch, exactly once');
                $this->assertSame($handler, pcntl_signal_get_handler(SIGINT), 'the walk must not replace the process SIGINT handler');
            }
        } finally {
            pcntl_signal(SIGINT, $previous);
            pcntl_async_signals($wasAsync);
        }

        $this->assertSame('aborted', $abortOutcome, 'an interrupted verify must abort the attach, not answer with a verdict');
        $this->assertSame($previous, pcntl_signal_get_handler(SIGINT), 'the walk must hand the process its own SIGINT disposition back untouched');
    }

    /**
     * The pair of the pin above: with no signal in flight, a PNG over the
     * attach cap whose body IS damaged keeps taking the damaged-PNG notice —
     * the owner's 2026-12-08 rule stays byte-untouched by the abort channel.
     */
    public function testGenuineDamageOverTheAttachCapStillAnswersWithTheDamagedNotice(): void
    {
        $chunk = static fn (string $type, string $data): string =>
            pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $idat = $chunk('IDAT', (string) gzcompress("\x00" . str_repeat("\x00", 4096 * 4)));
        $badCrc = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 4096, 4096, 8, 6, 0, 0, 0))
            . substr($idat, 0, -4) . "\x00\x00\x00\x00";
        file_put_contents($this->root . '/shot.png', $badCrc);

        $r = FileMentions::resolve('@shot.png', $this->root);

        $this->assertSame([], $r['attachments']);
        $this->assertCount(1, $r['notices']);
        $this->assertStringNotContainsString('over the', $r['notices'][0], 'damage names damage, not size');
        $this->assertStringContainsString('damaged', strtolower($r['notices'][0]));
    }

    /**
     * A damaged stream verdict at the leg itself, with no signal armed and no
     * attach cap cleared by size: the narrow catch must not swallow the base
     * class. Genuine damage still returns true (the damaged notice path, as
     * pinned above end to end); the abort channel is the ONLY new outcome.
     */
    public function testTheDamagedStreamVerdictSurvivesWithNoInterruptArmed(): void
    {
        $chunk = static fn (string $type, string $data): string =>
            pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $idat = $chunk('IDAT', (string) gzcompress("\x00" . str_repeat("\x00", 4096 * 4)));
        $badCrc = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', 4096, 4096, 8, 6, 0, 0, 0))
            . substr($idat, 0, -4) . "\x00\x00\x00\x00";
        $stream = fopen('php://memory', 'w+b');
        $this->assertIsResource($stream);
        fwrite($stream, $badCrc);
        fseek($stream, 0);

        try {
            $this->assertTrue(
                FileMentions::isDamagedOversizePng($stream, "\x89PNG\r\n\x1a\n"),
                'a defect found without any signal in flight is still damage',
            );
        } finally {
            fclose($stream);
        }
    }

    /**
     * Every request re-reads every image in the history, so the verdict memo
     * must hold a long session's images: cycling 70 distinct screenshots
     * keeps every verdict, where a 64-entry FIFO missed on every lookup and
     * re-ran each full verify per request.
     */
    public function testThePngVerdictMemoHoldsALongSessionsImages(): void
    {
        $memo = new \ReflectionProperty(FileMentions::class, 'pngVerdicts');
        $memo->setValue(null, []);
        $images = [];
        for ($i = 0; $i < 70; $i++) {
            $images[] = TinyPng::tagged("shot-{$i}");
        }

        foreach ([1, 2] as $request) {
            foreach ($images as $png) {
                $this->assertSame('image/png', FileMentions::attachableImageMime($png));
            }
        }

        $verdicts = $memo->getValue();
        $this->assertCount(70, $verdicts);
        foreach ($images as $png) {
            $this->assertArrayHasKey(hash('xxh128', $png) . ':' . strlen($png), $verdicts);
        }
        $memo->setValue(null, []);
    }

    /**
     * Every encoder call re-reads every image in the history, so a memo hit
     * must cost far less than the verify it saves. A SHA-256 key cost about
     * 23 ms per 5 MiB on each lookup: ten 5 MiB screenshots took about 230 ms
     * a call. The XXH128 fingerprint takes well under a millisecond for the
     * same ten, so the bound here leaves wide room for a loaded runner.
     */
    public function testAPngVerdictMemoHitOnLargeImagesIsCheap(): void
    {
        $memo = new \ReflectionProperty(FileMentions::class, 'pngVerdicts');
        $memo->setValue(null, []);
        $png = TinyPng::ofSize(5 * 1024 * 1024);
        $this->assertSame('image/png', FileMentions::attachableImageMime($png));

        $started = hrtime(true);
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame('image/png', FileMentions::attachableImageMime($png));
        }
        $elapsedMs = (hrtime(true) - $started) / 1e6;

        $this->assertLessThan(100.0, $elapsedMs, 'ten memo hits on a 5 MiB PNG');
        $memo->setValue(null, []);
    }

    public function testAttachableImageMimeChecksTheWholePng(): void
    {
        $this->assertSame('image/png', FileMentions::attachableImageMime(TinyPng::bytes()));
        $this->assertNull(FileMentions::attachableImageMime(TinyPng::corruptBody()));
        $this->assertNull(FileMentions::attachableImageMime(substr(TinyPng::bytes(), 0, 16)), 'a head is not a whole PNG');
        $this->assertNull(FileMentions::attachableImageMime("\x89PNG\x00\x00\x00\x00rest"));
        $this->assertSame('image/jpeg', FileMentions::attachableImageMime("\xFF\xD8\xFF\xE0"), 'only PNG is decoded');
    }

    public function testImagesAreSniffedByContentNotName(): void
    {
        $this->assertSame('image/png', FileMentions::sniffImage("\x89PNG\r\n\x1a\nrest"));
        $this->assertSame('image/jpeg', FileMentions::sniffImage("\xFF\xD8\xFF\xE0"));
        $this->assertSame('image/webp', FileMentions::sniffImage('RIFF' . "\x00\x00\x00\x00" . 'WEBPVP8 '));
        $this->assertNull(FileMentions::sniffImage('not an image'));

        file_put_contents($this->root . '/fake.png', 'plain text pretending');
        $r = FileMentions::resolve('@fake.png', $this->root);
        $this->assertSame(AttachmentType::File, $r['attachments'][0]->type, 'a .png that is text is attached as text');
    }
}
