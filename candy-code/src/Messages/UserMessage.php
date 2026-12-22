<?php

declare(strict_types=1);

namespace SugarCraft\Code\Messages;

use SugarCraft\Code\Attachment;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Attachments\ContextMentions;
use SugarCraft\Code\Attachments\FileMentions;
use SugarCraft\Code\Context\RowOrigin;
use SugarCraft\Code\Lang;

final readonly class UserMessage implements Message
{
    /**
     * @param list<Attachment> $attachments
     * @param RowOrigin|null   $origin who wrote the row; null when nobody said
     *                                 ({@see \SugarCraft\Code\Context\HarnessRow})
     */
    public function __construct(
        private string $content,
        private array $attachments = [],
        private ?RowOrigin $origin = null,
    ) {}

    /** A row the harness itself writes: a nudge, a reminder, an instruction. */
    public static function harness(string $content): self
    {
        return new self($content, [], RowOrigin::Harness);
    }

    /** A row reporting work that finished, or mail that arrived, on its own. */
    public static function notice(string $content): self
    {
        return new self($content, [], RowOrigin::Notice);
    }

    /** Who wrote this row, or null when it carries no record. Never sent to a provider. */
    public function origin(): ?RowOrigin
    {
        return $this->origin;
    }

    /** A copy with $origin recorded. */
    public function withOrigin(?RowOrigin $origin): self
    {
        return new self($this->content, $this->attachments, $origin);
    }

    /** A copy saying $content, with its attachments and origin kept. */
    public function withContent(string $content): self
    {
        return new self($content, $this->attachments, $this->origin);
    }

    public function role(): string
    {
        return 'user';
    }

    public function content(): string
    {
        return $this->content;
    }

    /**
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        return $this->attachments;
    }

    public function withAttachment(Attachment $attachment): self
    {
        return new self($this->content, [...$this->attachments, $attachment], $this->origin);
    }

    public function withFile(string $path): self
    {
        return $this->withAttachment(new Attachment($path, AttachmentType::File));
    }

    public function withImage(string $path): self
    {
        return $this->withAttachment(new Attachment($path, AttachmentType::Image));
    }

    public function withDocument(string $path): self
    {
        return $this->withAttachment(new Attachment($path, AttachmentType::Document));
    }

    /**
     * The text a provider sends for this turn: the prompt, then every FILE
     * attachment inlined as a `<file>` block — or a
     * `<context source="@diff">` block for a keyword mention (roadmap 5.8).
     *
     * Files travel as text on every provider - none of the wire formats this
     * app speaks has a portable "file" part, and an `@src/x.php` mention means
     * "read this", which is what the inlined snapshot lets the model do. A
     * file attachment with no snapshot (built from a bare path, or persisted
     * before snapshots existed) is NAMED rather than dropped, so the model is
     * never told about a file it was silently not shown.
     *
     * Images are not part of this text; a vision-capable encoder sends
     * {@see images()} as their own content parts, and a text-only one uses
     * {@see textOnly()}. Documents (CTX-2) follow the same rule through
     * {@see documents()}: a PDF is bytes on a document-capable wire, never
     * inlined prose.
     */
    public function wireText(): string
    {
        $blocks = [];
        foreach ($this->attachments as $attachment) {
            $path = self::attributeValue($attachment->path);
            if ($attachment->type === AttachmentType::Image) {
                // An image with no captured bytes can ride no wire at all, so
                // it is named here, where EVERY encoder reads. Through Lang,
                // like the mention and Read refusals, so a translated launch
                // gets the notice in its own language on the wire and in the
                // transcript.
                if (self::isDamagedPng($attachment)) {
                    $blocks[] = FileMentions::isUncheckedPng((string) $attachment->data)
                        ? Lang::t('provider.attachment.image_png_too_large', ['path' => $path])
                        : Lang::t('provider.attachment.image_damaged_png', ['path' => $path]);
                } elseif (!self::isSendableImage($attachment)) {
                    $blocks[] = Lang::t('provider.attachment.image_not_captured', ['path' => $path]);
                }

                continue;
            }
            if ($attachment->type === AttachmentType::Document) {
                // A PDF's bytes are their own block on the one wire that reads
                // them ({@see \SugarCraft\Code\Providers\AttachmentEncoding::anthropicBlocks()});
                // never inlined as text, and never silent without bytes.
                if (!self::isSendableDocument($attachment)) {
                    $blocks[] = "[Attached document {$path} could not be included: its bytes were not captured.]";
                }

                continue;
            }
            // A keyword mention (`@diff`, `@session:<id>`, `@https://…`,
            // roadmap 5.8) is context, not a file on disk: it travels as a FILE
            // snapshot so it survives a resume, and is named for what it is.
            if (ContextMentions::isSourceLabel($attachment->path)) {
                $blocks[] = $attachment->data === null
                    ? "[Attached context {$path} could not be included: its contents were not captured.]"
                    : "<context source=\"{$path}\">\n" . rtrim($attachment->data, "\n") . "\n</context>";

                continue;
            }
            $blocks[] = $attachment->data === null
                ? "[Attached file {$path} could not be included: its contents were not captured.]"
                : "<file path=\"{$path}\">\n" . rtrim($attachment->data, "\n") . "\n</file>";
        }

        if ($blocks === []) {
            return $this->content;
        }

        return ($this->content === '' ? '' : $this->content . "\n\n") . implode("\n\n", $blocks);
    }

    /**
     * {@see wireText()} plus one line per image, for an encoder that can only
     * send text. The NEVER-SILENT rule at the last seam: an
     * image reaching a text-only wire is named in the text it does send.
     */
    public function textOnly(): string
    {
        $text = $this->wireText();
        foreach ($this->attachments as $attachment) {
            if (self::isSendableImage($attachment)) {
                $line = '[Image attachment ' . self::attributeValue($attachment->path)
                    . ' was not sent: this request carries text only.]';
                $text = $text === '' ? $line : $text . "\n\n" . $line;
            }
            if (self::isSendableDocument($attachment)) {
                $line = '[Document attachment ' . self::attributeValue($attachment->path)
                    . ' was not sent: this request carries text only.]';
                $text = $text === '' ? $line : $text . "\n\n" . $line;
            }
        }

        return $text;
    }

    /**
     * The image attachments whose bytes were captured, in attach order - what
     * a vision-capable encoder sends as image parts.
     *
     * @return list<Attachment>
     */
    public function images(): array
    {
        return array_values(array_filter(
            $this->attachments,
            self::isSendableImage(...),
        ));
    }

    /**
     * The document attachments whose bytes were captured, in attach order -
     * what a document-capable encoder sends as document parts (CTX-2).
     *
     * @return list<Attachment>
     */
    public function documents(): array
    {
        return array_values(array_filter(
            $this->attachments,
            self::isSendableDocument(...),
        ));
    }

    private static function isSendableImage(Attachment $a): bool
    {
        return $a->type === AttachmentType::Image
            && $a->data !== null
            && $a->data !== ''
            && $a->mimeType !== null
            && !self::isDamagedPng($a);
    }

    /**
     * An image whose bytes begin like a PNG but are not a whole one: a damaged
     * signature, or a corrupt or truncated body. The ingestion gates refuse
     * these ({@see FileMentions::attachableImageMime()}), but a session
     * restored from disk can still carry one attached before they existed,
     * and every encoder sends {@see images()} undecoded - so it is re-checked
     * here, the one place every wire reads, and named instead of reaching a
     * provider as an image/png block that is not a PNG. The check is a full
     * verify, remembered per image, so re-reading a turn's images on every
     * request costs one hash each.
     */
    private static function isDamagedPng(Attachment $a): bool
    {
        if ($a->type !== AttachmentType::Image || $a->data === null || $a->data === '') {
            return false;
        }

        return FileMentions::sniffImage($a->data) === 'image/png'
            && FileMentions::attachableImageMime($a->data) === null;
    }

    private static function isSendableDocument(Attachment $a): bool
    {
        return $a->type === AttachmentType::Document
            && $a->data !== null
            && $a->data !== ''
            && $a->mimeType !== null;
    }

    public function toArray(): array
    {
        $array = ['role' => 'user', 'content' => $this->content];

        // Only surface attachments when present so the common text-only case
        // stays a clean two-key {role, content} payload.
        if ($this->attachments !== []) {
            $array['attachments'] = array_map(
                static fn (Attachment $a): array => ['type' => $a->type->name, 'path' => $a->path],
                $this->attachments,
            );
        }

        return $array;
    }

    /**
     * A path as it is quoted inside the wire text: one line, no `"` to break
     * the `<file path="…">` attribute out of.
     */
    private static function attributeValue(string $path): string
    {
        return str_replace(['"', "\r", "\n"], ["'", ' ', ' '], $path);
    }
}
