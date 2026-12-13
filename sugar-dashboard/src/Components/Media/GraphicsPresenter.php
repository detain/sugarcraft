<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Components\Media;

use InvalidArgumentException;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Dashboard\Module\ImagePlacement;

/**
 * Terminal graphics protocol envelope for real image payloads.
 *
 * The ladder is deliberately short: kitty first (chunked transfer plus
 * addressed placement), then iTerm2 (one inline escape, no placement
 * address), then nothing — an empty return tells the caller to keep the
 * placeholder art Components/Media/Image already draws. Payloads are
 * recognised by magic bytes rather than by file name, because the reader
 * callable could hand back anything.
 */
final class GraphicsPresenter
{
    public const KITTY = 'kitty';
    public const ITERM2 = 'iterm2';
    public const NONE = 'none';

    /**
     * Raw bytes per kitty data chunk; a multiple of three keeps every base64
     * frame aligned and non-empty, so 3072 raw bytes ride as 4096 characters.
     */
    public const CHUNK_RAW_BYTES = 3072;

    private const CHUNK_BASE64_CHARS = 4096;

    private const PROTOCOLS = [self::KITTY, self::ITERM2, self::NONE];

    public function __construct(private readonly string $protocol = self::NONE)
    {
        if (! in_array($protocol, self::PROTOCOLS, true)) {
            throw new InvalidArgumentException(
                "Unknown graphics protocol '{$protocol}'; expected one of: " . implode(', ', self::PROTOCOLS) . '.'
            );
        }
    }

    public function protocol(): string
    {
        return $this->protocol;
    }

    public function withProtocol(string $protocol): self
    {
        return new self($protocol);
    }

    /**
     * Recognise the four payload formats the protocols carry, by magic bytes.
     */
    public static function sniffMime(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return 'image/png';
        }

        if (str_starts_with($bytes, 'GIF8')) {
            return 'image/gif';
        }

        if (str_starts_with($bytes, "\xff\xd8\xff")) {
            return 'image/jpeg';
        }

        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /**
     * Wrap one payload in the active protocol's envelope.
     *
     * Placement coordinates apply to kitty only; iTerm2's inline image has
     * no addressable slot, so x/y are documented dead there rather than
     * faked. Zero sizes mean "let the terminal decide" and are omitted from
     * the escape.
     */
    public function render(
        string $bytes,
        int $imageId = 1,
        int $cellsX = 0,
        int $cellsY = 0,
        int $cellsW = 0,
        int $cellsH = 0,
    ): string {
        if ($this->protocol === self::NONE) {
            return '';
        }

        if (self::sniffMime($bytes) === null) {
            return '';
        }

        return $this->protocol === self::KITTY
            ? $this->renderKitty($bytes, $imageId, $cellsX, $cellsY, $cellsW, $cellsH)
            : $this->renderIterm2($bytes, $cellsW, $cellsH);
    }

    /**
     * Present a module's placements in order, reading each payload through
     * the given callable. Ids are positional (first placement is 1) so a
     * repaint can address the same slots without carrying state.
     *
     * @param list<ImagePlacement> $placements
     */
    public function renderPlacements(array $placements, callable $readFile): string
    {
        if ($this->protocol === self::NONE) {
            return '';
        }

        $sequence = '';
        foreach (array_values($placements) as $index => $placement) {
            $sequence .= $this->render(
                $readFile($placement->path),
                $index + 1,
                $placement->x,
                $placement->y,
                $placement->width,
                $placement->height,
            );
        }

        return $sequence;
    }

    private function renderKitty(string $bytes, int $imageId, int $cellsX, int $cellsY, int $cellsW, int $cellsH): string
    {
        $sequence = Ansi::kittyGraphicsBegin(['a' => 't', 'f' => 100, 'i' => $imageId]);

        $payloads = str_split(base64_encode($bytes), self::CHUNK_BASE64_CHARS);
        $last = count($payloads) - 1;
        foreach ($payloads as $position => $payload) {
            $sequence .= Ansi::kittyGraphicsChunk($payload, $position < $last);
        }
        $sequence .= Ansi::kittyGraphicsEnd();

        $placement = ['a' => 'p', 'i' => $imageId];
        if ($cellsX > 0) {
            $placement['x'] = $cellsX;
        }
        if ($cellsY > 0) {
            $placement['y'] = $cellsY;
        }
        if ($cellsW > 0) {
            $placement['c'] = $cellsW;
        }
        if ($cellsH > 0) {
            $placement['r'] = $cellsH;
        }

        return $sequence . Ansi::kittyGraphicsControl($placement);
    }

    private function renderIterm2(string $bytes, int $cellsW, int $cellsH): string
    {
        $opts = [];
        if ($cellsW > 0) {
            $opts['width'] = $cellsW;
        }
        if ($cellsH > 0) {
            $opts['height'] = $cellsH;
        }

        return Ansi::iterm2InlineImage(base64_encode($bytes), $opts);
    }
}
