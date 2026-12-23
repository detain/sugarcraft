<?php

declare(strict_types=1);

namespace SugarCraft\Code\Attachments;

use SugarCraft\Code\Attachment;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Lang;
use SugarCraft\Image\ImageSource;
use SugarCraft\Image\ImageTooLargeException;
use SugarCraft\Image\PngPixels;
use SugarCraft\Image\PngVerifyInterrupted;

/**
 * `@file` mentions in a prompt: finding them, turning them into
 * attachments, and completing a half-typed one.
 *
 * A mention is `@` at the start of the prompt or after whitespace, followed by
 * a path - bare (`@src/Chat.php`) or quoted for a path with spaces
 * (`@"my notes.md"`). Relative paths resolve against the project root, `~/`
 * against the home directory, and an absolute path is taken as written: the
 * user typed it, so it is the user's own choice of what to show the model,
 * the same as pasting the file's text would be.
 *
 * `@diff`, `@diff:<ref>`, `@session:<id>` and `@https://…` are NOT paths:
 * they are keywords {@see ContextMentions} resolves (roadmap 5.8), reserved
 * before any lookup here, so a file named `diff` is reached as `@./diff` (or
 * `@"diff"`).
 *
 * WHAT IS NOT A MENTION STAYS TEXT. An `@name` that names no file ("ask
 * @team") is prose and is sent as typed, silently; one that LOOKS like a path
 * (a `/` or an extension) and resolves to nothing gets a notice, because that
 * is a typo the user would want to hear about before the model answers a
 * question about a file it was never shown. The prompt text itself is never
 * rewritten - the mention stays in it, so the model reads `@src/Chat.php`
 * beside the `<file path="src/Chat.php">` block it refers to.
 *
 * THE FILE IS READ ONCE, HERE, and the snapshot rides on the attachment - see
 * {@see Attachment} for why. That read happens on the Enter that submits the
 * prompt, so it is bounded: at most {@see MAX_MENTIONS} files, text capped at
 * {@see TEXT_MAX_BYTES} (longer files are truncated, and say so), images at
 * {@see IMAGE_MAX_BYTES} (larger ones are refused with a notice, because a
 * half image is not an image), and PDFs at {@see DOCUMENT_MAX_BYTES} (refused
 * the same way - a half PDF is not a PDF either).
 */
final class FileMentions
{
    /** Most mentions one prompt may attach; later ones get a notice. */
    public const MAX_MENTIONS = 20;

    /** Longest text snapshot inlined; a longer file is truncated, visibly. */
    public const TEXT_MAX_BYTES = 256 * 1024;

    /**
     * Largest image attached. 5 MiB is Anthropic's per-image ceiling - the
     * strictest of the wires this app speaks - so an image under it is one
     * every vision provider here accepts.
     */
    public const IMAGE_MAX_BYTES = 5 * 1024 * 1024;

    /**
     * Largest document attached. 20 MiB keeps one PDF under the 32 MiB
     * per-request ceiling the Anthropic document family answers to, with
     * room for the rest of the turn's blocks. Over it the file is REFUSED
     * with a notice, never clipped: a truncated PDF is an unparseable file,
     * the same doctrine as {@see IMAGE_MAX_BYTES}.
     */
    public const DOCUMENT_MAX_BYTES = 20 * 1024 * 1024;

    /**
     * Longest PDF attached, in estimated pages. The document wires this app
     * speaks answer to roughly a hundred pages per file, so a longer PDF is
     * refused with a notice even when it fits {@see DOCUMENT_MAX_BYTES} — the
     * same never-half-a-document doctrine, asked of the page ceiling instead
     * of the byte ceiling. The estimate counts `/Type /Page` objects in the
     * file's plain bytes; a PDF that hides them in compressed object streams
     * passes as unknown-page-count, because the heuristic refuses only on a
     * positive count over the limit, never on silence.
     */
    public const DOCUMENT_MAX_PAGES = 100;

    /** Most directory entries one completion looks at. */
    private const COMPLETION_SCAN_LIMIT = 2000;

    /** The complete PNG signature (ISO 15948 §5.2). */
    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    /**
     * Most PNG verdicts {@see isIntactPng()} remembers. Sized past any real
     * session's image count, because every request re-reads every image in
     * the history: a memo smaller than that set misses on each lookup once
     * the requests cycle through it. An entry is a hash and a small int, so 4096
     * of them cost well under a megabyte.
     */
    private const PNG_VERDICT_MEMO = 4096;

    /** {@see pngVerdict()}: no damage found and the image data read whole. */
    private const PNG_INTACT = 0;

    /** {@see pngVerdict()}: a damaged signature or a body the verify refuses. */
    private const PNG_DAMAGED = 1;

    /**
     * {@see pngVerdict()}: no damage found, but over the verify's ceilings
     * with its image data cut short by the budget, so it was never read
     * whole. Refused like a damaged one, but not called damaged.
     */
    private const PNG_UNCHECKED = 2;

    /**
     * PNG verdicts by XXH128 of the bytes and their length. Every encoder
     * re-reads a turn's images on each request
     * ({@see \SugarCraft\Code\Messages\UserMessage::images()}, wireText(),
     * textOnly() and the tool-result wires), and a full verify inflates the
     * image data: about 50 ms for a 2560×1440 screenshot. The memo keeps that
     * to once per image. The key is XXH128, not SHA-256, because it is
     * recomputed on every lookup: measured on PHP 8.3, SHA-256 costs about
     * 23 ms per 5 MiB (230 ms a request for ten 5 MiB screenshots in the
     * history), XXH128 about 0.04 ms. A lookup is a fingerprint, not a
     * security boundary: a forged collision could only send a provider a PNG
     * it refuses.
     *
     * @var array<string, self::PNG_*>
     */
    private static array $pngVerdicts = [];

    /**
     * `@path` or `@"path with spaces"`, at the start or after whitespace. The
     * lookbehind is what keeps `me@example.com` prose.
     */
    private const MENTION_PATTERN = '/(?<![^\s])@(?:"([^"\r\n]+)"|([^\s"]+))/u';

    /** Trailing punctuation a sentence puts after a mention ("see @a.php."). */
    private const TRAILING_PUNCTUATION = '.,;:!?)]}\'';

    /**
     * Every mention in $text, resolved and read.
     *
     * $judge answers the notice for a path that may not be read, or null; it
     * is given the path and the mention as a notice quotes it, and asked before
     * anything about the file is told, so that a refusal does not say whether
     * the file exists.
     *
     * @param (\Closure(string, string): ?string)|null $judge
     *
     * @return array{attachments: list<Attachment>, notices: list<string>}
     */
    public static function resolve(string $text, string $root, ?\Closure $judge = null): array
    {
        $attachments = [];
        $notices = [];
        $seen = [];

        if (preg_match_all(self::MENTION_PATTERN, $text, $matches, PREG_SET_ORDER) === false) {
            return ['attachments' => [], 'notices' => []];
        }

        foreach ($matches as $match) {
            $quoted = ($match[1] ?? '') !== '';
            $written = $quoted ? $match[1] : $match[2];

            // `@diff`, `@session:<id>` and `@https://…` are keywords, reserved
            // BEFORE any path lookup — {@see ContextMentions} resolves them. A
            // file that really is named `diff` is `@./diff`. A QUOTED mention is
            // always a path: `@"diff"` is the file.
            if (!$quoted && ContextMentions::isReserved($written)) {
                continue;
            }

            $path = self::locate($written, $root, $quoted);

            if ($judge !== null && ($path !== null || self::looksLikeAPath($written))) {
                // As written too, for a rule that names the short form; `~` means nothing to a rule.
                $mention = '@' . self::shown($path['written'] ?? $written);
                $refused = $judge($path['absolute'] ?? $written, $mention)
                    ?? ($path === null || str_starts_with($path['written'], '~') ? null : $judge($path['written'], $mention));
                if ($refused !== null) {
                    $notices[] = $refused;

                    continue;
                }
            }

            if ($path === null) {
                if (self::looksLikeAPath($written)) {
                    $notices[] = sprintf('@%s matched no file, so it was sent as plain text.', self::shown($written));
                }

                continue;
            }

            $display = $path['written'];
            if (is_dir($path['absolute'])) {
                $notices[] = sprintf('@%s is a directory and was not attached; mention the files in it instead.', self::shown($display));

                continue;
            }

            $key = realpath($path['absolute']) ?: $path['absolute'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if (count($attachments) >= self::MAX_MENTIONS) {
                $notices[] = sprintf(
                    '@%s was not attached: one prompt attaches at most %d files.',
                    self::shown($display),
                    self::MAX_MENTIONS,
                );

                continue;
            }

            [$attachment, $notice] = self::read($path['absolute'], $display);
            if ($attachment !== null) {
                $attachments[] = $attachment;
            }
            if ($notice !== null) {
                $notices[] = $notice;
            }
        }

        return ['attachments' => $attachments, 'notices' => $notices];
    }

    /**
     * The `@` token the caret sits at the end of, or null when it is not in
     * one. `start` is the byte offset of the `@`; `partial` is what follows it
     * (bare form only - a quoted mention is not completed).
     *
     * @return array{start: int, partial: string}|null
     */
    public static function tokenAt(string $buffer, int $caret): ?array
    {
        $caret = max(0, min($caret, strlen($buffer)));
        $before = substr($buffer, 0, $caret);
        if (preg_match('/(?<![^\s])@([^\s"]*)$/u', $before, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        // The rest of the token must end at the caret: completing in the
        // middle of `@src/Ch|at.php` would splice the completion into it.
        if ($caret < strlen($buffer) && !ctype_space($buffer[$caret])) {
            return null;
        }

        return ['start' => $m[0][1], 'partial' => $m[1][0]];
    }

    /**
     * Complete a half-typed mention path the way a shell completes: a unique
     * match comes back whole (a directory with its trailing `/`), several come
     * back as their longest common prefix. Null when nothing matches or the
     * matches add nothing to what is typed. `unique` says the path is one
     * whole FILE, so the caller may close the mention with a space.
     *
     * @return array{path: string, unique: bool}|null
     */
    public static function complete(string $partial, string $root): ?array
    {
        $slash = strrpos($partial, '/');
        $dirPart = $slash === false ? '' : substr($partial, 0, $slash + 1);
        $prefix = $slash === false ? $partial : substr($partial, $slash + 1);

        $dir = self::absolute($dirPart === '' ? '.' : $dirPart, $root);
        if ($dir === null || !is_dir($dir)) {
            return null;
        }

        $handle = @opendir($dir);
        if ($handle === false) {
            return null;
        }

        $names = [];
        $scanned = 0;
        while (($entry = readdir($handle)) !== false && $scanned++ < self::COMPLETION_SCAN_LIMIT) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            // Hidden entries only when the user has started typing the dot.
            if ($entry[0] === '.' && !str_starts_with($prefix, '.')) {
                continue;
            }
            if (str_starts_with($entry, $prefix)) {
                $names[] = $entry;
            }
        }
        closedir($handle);

        if ($names === []) {
            return null;
        }

        sort($names, SORT_STRING);
        if (count($names) === 1) {
            $only = $names[0];
            $isDir = is_dir(rtrim($dir, '/') . '/' . $only);
            $path = $dirPart . $only . ($isDir ? '/' : '');

            return $path === $partial && $isDir ? null : ['path' => $path, 'unique' => !$isDir];
        }

        $common = $names[0];
        foreach ($names as $name) {
            $length = 0;
            $max = min(strlen($common), strlen($name));
            while ($length < $max && $common[$length] === $name[$length]) {
                $length++;
            }
            $common = substr($common, 0, $length);
        }

        return strlen($common) > strlen($prefix) ? ['path' => $dirPart . $common, 'unique' => false] : null;
    }

    /**
     * The media type of image bytes, by magic number - PNG, JPEG, GIF and
     * WebP, the four every vision wire here accepts - or null.
     *
     * Delegates to sugar-image's sniffer so an `@file` mention, a session.send
     * image and a mask all label the same bytes the same way. A private copy of
     * the PNG rule drifted: it demanded the complete PNG signature where
     * ImageSource keeps the label for a damaged tail.
     */
    public static function sniffImage(string $bytes): ?string
    {
        return ImageSource::sniffMime($bytes);
    }

    /**
     * The image media type an attachment may carry, or null. {@see sniffImage()}
     * keeps sugar-image's label for a PNG whose signature tail is damaged,
     * because the ImageSource paths decode the stream and refuse it there. A
     * mention, a session.send image, a Read result and an MCP image part carry
     * their bytes to a vision wire undecoded, so a damaged PNG is not an
     * attachable image: each of those refuses it instead of sending the
     * provider an image/png block whose bytes are not a PNG.
     *
     * $bytes must be the WHOLE file. A PNG is checked end to end by
     * {@see PngPixels::verify()}: the signature, every chunk CRC, the chunk
     * order, IEND, and the image data inflated to exactly the size its header
     * declares. So a PNG with a whole signature and a corrupt or truncated
     * body is refused like one with a damaged signature. The verify is
     * bounded (streamed inflate, a CPU budget) and builds no pixels. A PNG
     * whose header is over the verify's byte ceiling (a 5000×5000 screenshot
     * inflates past 64 MiB) but within its pixel ceiling still gets its
     * chunk CRCs, chunk order, IEND and all of its image data checked, so a
     * truncated or corrupt one is refused; one that passes all of that stays
     * attachable, because over the ceiling is not damage. Past the pixel,
     * scanline or frame ceiling the image data is inflated only up to the
     * budget, and a PNG whose data runs past it is refused: its tail was
     * never checked. Such a PNG is not damaged, so the refusal notices tell
     * it apart ({@see isUncheckedPng()}). JPEG, GIF and WebP are labelled by
     * their magic number only.
     */
    public static function attachableImageMime(string $bytes): ?string
    {
        $mime = self::sniffImage($bytes);
        if ($mime === 'image/png' && !self::isIntactPng($bytes)) {
            return null;
        }

        return $mime;
    }

    /**
     * Whether $bytes are a PNG with no damage found ({@see PngPixels::verify()}),
     * remembered by a content fingerprint ({@see $pngVerdicts}). One over the verify's
     * ceilings counts as intact only once the verify's walk found no defect
     * ({@see ImageTooLargeException} is thrown after it) and inflated all of
     * its image data: over the budget is not damage, but a body the budget
     * cut short was never read to its end, so a truncated or corrupt tail
     * could hide there and the file is refused like a damaged one.
     */
    private static function isIntactPng(string $bytes): bool
    {
        return self::pngVerdict($bytes) === self::PNG_INTACT;
    }

    /**
     * Whether $bytes are a PNG that {@see attachableImageMime()} refuses only
     * because it is over the verify's ceilings and its image data was cut
     * short unread, not because any damage was found. An 8000×8000 solid
     * PNG of 187 KB lands here: a refusal notice for it must say it is too
     * large to check, not that it is damaged.
     */
    public static function isUncheckedPng(string $bytes): bool
    {
        return self::sniffImage($bytes) === 'image/png' && self::pngVerdict($bytes) === self::PNG_UNCHECKED;
    }

    /**
     * The verify's verdict on $bytes ({@see PngPixels::verify()}), remembered
     * by a content fingerprint ({@see $pngVerdicts}).
     *
     * @return self::PNG_INTACT|self::PNG_DAMAGED|self::PNG_UNCHECKED
     */
    private static function pngVerdict(string $bytes): int
    {
        if (!str_starts_with($bytes, self::PNG_SIGNATURE)) {
            return self::PNG_DAMAGED;
        }

        $key = hash('xxh128', $bytes) . ':' . \strlen($bytes);
        if (isset(self::$pngVerdicts[$key])) {
            // Moved to the end on a hit, so eviction takes the least recently
            // used verdict, never one the current request keeps reading.
            $verdict = self::$pngVerdicts[$key];
            unset(self::$pngVerdicts[$key]);

            return self::$pngVerdicts[$key] = $verdict;
        }

        try {
            PngPixels::verify($bytes);
            $verdict = self::PNG_INTACT;
        } catch (ImageTooLargeException $e) {
            $verdict = $e->bodyChecked ? self::PNG_INTACT : self::PNG_UNCHECKED;
        } catch (\InvalidArgumentException) {
            $verdict = self::PNG_DAMAGED;
        }

        if (\count(self::$pngVerdicts) >= self::PNG_VERDICT_MEMO) {
            unset(self::$pngVerdicts[array_key_first(self::$pngVerdicts)]);
        }

        return self::$pngVerdicts[$key] = $verdict;
    }

    /**
     * Whether a PNG file over {@see IMAGE_MAX_BYTES} is damaged, so its
     * refusal says so instead of naming its size: a corrupt or truncated body
     * gets the damaged-PNG notice at any size (owner, 2026-12-08), as a
     * damaged signature does. $head is what was already read from $handle.
     * The file is verified from a stream ({@see PngPixels::verifyStream()}),
     * one slice at a time, so its size costs read time but never memory. One
     * over the verify's ceilings is not damage; a stream that cannot seek is
     * not read and counts as not damaged. An interrupt is not a verdict
     * either: a {@see PngVerifyInterrupted} that stopped the walk rethrows so
     * the attach aborts, instead of answering a user's Ctrl+C with a
     * damaged-PNG notice.
     *
     * @param resource $handle a stream over the whole file; left at an unspecified position
     */
    public static function isDamagedOversizePng($handle, string $head): bool
    {
        if (self::sniffImage($head) !== 'image/png' || !stream_get_meta_data($handle)['seekable']) {
            return false;
        }

        try {
            PngPixels::verifyStream($handle);
        } catch (ImageTooLargeException) {
            return false;
        } catch (PngVerifyInterrupted $interrupted) {
            throw $interrupted;
        } catch (\InvalidArgumentException) {
            return true;
        }

        return false;
    }

    /**
     * The media type of document bytes, by magic number - PDF, the one
     * document type a wire here carries as its own block (CTX-2) - or null.
     */
    public static function sniffDocument(string $bytes): ?string
    {
        return str_starts_with($bytes, '%PDF-') ? 'application/pdf' : null;
    }

    /**
     * How many page objects a PDF's plain bytes name: `/Type /Page` in its
     * spellings (the name-separator law lets the space vary; `/Type /Pages`
     * tree nodes and other `/Page…` names do not count). A lower bound by
     * construction — pages declared only inside compressed object streams are
     * invisible here — so {@see DOCUMENT_MAX_PAGES} refuses only on what this
     * positively sees.
     */
    private static function estimatePdfPages(string $bytes): int
    {
        return preg_match_all('/\/Type\s*\/Page(?![a-zA-Z0-9])/', $bytes) ?: 0;
    }

    /**
     * Read one resolved file into an attachment, or explain why not.
     *
     * @return array{0: ?Attachment, 1: ?string}
     */
    private static function read(string $absolute, string $display): array
    {
        $size = @filesize($absolute);
        $handle = @fopen($absolute, 'rb');
        if ($size === false || $handle === false) {
            return [null, sprintf('@%s could not be read, so it was not attached.', self::shown($display))];
        }

        try {
            $head = (string) fread($handle, 16);
            $mime = self::sniffImage($head);
            // A PNG lead with a damaged signature is refused here, before the
            // size check: it is no image at any size.
            $damagedPng = $mime === 'image/png' && !str_starts_with($head, self::PNG_SIGNATURE);

            if ($mime !== null && !$damagedPng) {
                if ($size > self::IMAGE_MAX_BYTES) {
                    // An over-cap PNG with a damaged body is refused as
                    // damaged, not as too large, at any size.
                    if (self::isDamagedOversizePng($handle, $head)) {
                        return [null, self::damagedPngNotice($display)];
                    }

                    return [null, sprintf(
                        '@%s was not attached: the image is %s, over the %s limit.',
                        self::shown($display),
                        self::bytes($size),
                        self::bytes(self::IMAGE_MAX_BYTES),
                    )];
                }
                $bytes = $head . (string) stream_get_contents($handle);
                // The whole file is in hand now, so the PNG body is checked too:
                // a corrupt or truncated one gets the damaged-signature notice.
                $mime = self::attachableImageMime($bytes);
                if ($mime === null) {
                    return [null, self::isUncheckedPng($bytes)
                        ? Lang::t('chat.attach.png_too_large', ['path' => self::shown($display)])
                        : self::damagedPngNotice($display)];
                }

                return [new Attachment($display, AttachmentType::Image, $bytes, $mime), null];
            }

            // Before the NUL refusal: PDFs are full of NUL bytes and are
            // anything but text.
            $mime = self::sniffDocument($head);
            if ($mime !== null) {
                if ($size > self::DOCUMENT_MAX_BYTES) {
                    return [null, sprintf(
                        '@%s was not attached: the document is %s, over the %s limit.',
                        self::shown($display),
                        self::bytes($size),
                        self::bytes(self::DOCUMENT_MAX_BYTES),
                    )];
                }
                $bytes = $head . (string) stream_get_contents($handle);
                $pages = self::estimatePdfPages($bytes);
                if ($pages > self::DOCUMENT_MAX_PAGES) {
                    // A mention refusal promised as a lang key (C-CTX-6.b,
                    // docs/MEDIA.md): routed through Lang so a translated launch
                    // can localize it; the byte-identical English rides lang/en.php.
                    return [null, Lang::t('chat.attach.pdf_pages', [
                        'path' => self::shown($display),
                        'pages' => $pages,
                        'limit' => self::DOCUMENT_MAX_PAGES,
                    ])];
                }

                return [new Attachment($display, AttachmentType::Document, $bytes, $mime), null];
            }

            // A damaged PNG prefix is image bytes, not text, NUL bytes or not:
            // refuse it rather than attach it as a File with its \x89 lead
            // replaced. Checked on the four lead bytes as well as through
            // sniffImage(), whose PNG label needs a head of 8 bytes or more:
            // a 4- to 7-byte file opening with \x89PNG is a damaged PNG too.
            $damagedPng = $damagedPng || str_starts_with($head, "\x89PNG");
            $text = $damagedPng ? '' : $head . (string) stream_get_contents($handle, self::TEXT_MAX_BYTES - strlen($head));
        } finally {
            fclose($handle);
        }

        if ($damagedPng) {
            return [null, self::damagedPngNotice($display)];
        }
        if (str_contains($text, "\0")) {
            return [null, sprintf(
                '@%s was not attached: it is neither text nor a PNG, JPEG, GIF or WebP image, nor a PDF document.',
                self::shown($display),
            )];
        }

        $notice = null;
        if ($size > self::TEXT_MAX_BYTES) {
            // Cut on a character boundary, never inside a UTF-8 sequence.
            $text = mb_strcut($text, 0, self::TEXT_MAX_BYTES, 'UTF-8');
            $text .= sprintf("\n[… truncated: the file is %s; the first %s are included]", self::bytes($size), self::bytes(self::TEXT_MAX_BYTES));
            $notice = sprintf(
                '@%s is %s; only its first %s were attached.',
                self::shown($display),
                self::bytes($size),
                self::bytes(self::TEXT_MAX_BYTES),
            );
        }

        // Invalid UTF-8 would make every JSON wire refuse the whole request.
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }

        return [new Attachment($display, AttachmentType::File, $text), $notice];
    }

    /**
     * The notice for a file that begins like a PNG but is not a whole one: a
     * damaged signature, or a body {@see PngPixels::verify()} refuses.
     */
    private static function damagedPngNotice(string $display): string
    {
        return Lang::t('chat.attach.damaged_png', ['path' => self::shown($display)]);
    }

    /**
     * Find the file a written mention names, trying it with sentence
     * punctuation trimmed off the end when the whole token names nothing.
     *
     * @return array{absolute: string, written: string}|null
     */
    private static function locate(string $written, string $root, bool $quoted): ?array
    {
        $candidates = [$written];
        if (!$quoted) {
            $trimmed = rtrim($written, self::TRAILING_PUNCTUATION);
            if ($trimmed !== $written && $trimmed !== '') {
                $candidates[] = $trimmed;
            }
        }

        foreach ($candidates as $candidate) {
            $absolute = self::absolute($candidate, $root);
            if ($absolute !== null && file_exists($absolute)) {
                return ['absolute' => $absolute, 'written' => $candidate];
            }
        }

        return null;
    }

    private static function absolute(string $path, string $root): ?string
    {
        if ($path === '') {
            return null;
        }
        if ($path === '~' || str_starts_with($path, '~/')
            || (\DIRECTORY_SEPARATOR === '\\' && str_starts_with($path, '~\\'))) {
            // HOME is unset under PowerShell; USERPROFILE is the Windows home.
            $home = (string) (\SugarCraft\Code\Support\HomeDirectory::resolved() ?? '');
            if ($home === '') {
                return null;
            }

            return rtrim($home, '/\\') . substr($path, 1);
        }
        if (str_starts_with($path, '/')
            || (\DIRECTORY_SEPARATOR === '\\' && \SugarCraft\Core\Util\WindowsPath::isAbsolute($path))) {
            return $path;
        }
        if ($root === '') {
            return null;
        }

        return rtrim($root, '/') . '/' . $path;
    }

    private static function looksLikeAPath(string $written): bool
    {
        $trimmed = rtrim($written, self::TRAILING_PUNCTUATION);

        return str_contains($trimmed, '/') || preg_match('/\.[A-Za-z0-9]{1,8}$/', $trimmed) === 1;
    }

    /** A user-typed path as a notice quotes it: one line, bounded. */
    private static function shown(string $path): string
    {
        $flat = (string) preg_replace('/[\p{C}]+/u', ' ', $path);
        if ($flat === '' && $path !== '') {
            $flat = (string) preg_replace('/[[:cntrl:]]+/', ' ', $path);
        }

        return mb_strlen($flat) > 120 ? mb_substr($flat, 0, 119) . '…' : $flat;
    }

    private static function bytes(int $bytes): string
    {
        return match (true) {
            $bytes >= 1024 * 1024 => rtrim(rtrim(number_format($bytes / (1024 * 1024), 1), '0'), '.') . ' MiB',
            $bytes >= 1024 => rtrim(rtrim(number_format($bytes / 1024, 1), '0'), '.') . ' KiB',
            default => $bytes . ' B',
        };
    }
}
