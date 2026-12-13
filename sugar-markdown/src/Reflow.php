<?php

declare(strict_types=1);

namespace SugarCraft\Markdown;

use League\CommonMark\Node\Block\Document;

/**
 * Wrap-width reflow without re-parse: parse once, render at many widths.
 *
 * The Renderer already runs the two-piece pipeline — `parseSection()` turns
 * markdown text into a Document tree, and `renderParsedSection()` walks that
 * tree and emits styled output, reading the wrap width AT RENDER TIME. Reflow
 * holds that seam as a supported surface: the tree is parsed exactly once and
 * every `renderAt()` call re-renders the SAME tree through a
 * `withWordWrap()`-cloned renderer, so reflowing a terminal resize (or a
 * side-by-side preview at several widths) costs one document walk per paint,
 * never a re-tokenisation.
 *
 * A Reflow instance is immutable: the held Document and base Renderer are
 * fixed at construction; widths are arguments, not state. Repeated renders at
 * the same width are byte-identical.
 *
 * Like {@see Renderer::parseSection()}, the held tree is league/commonmark's
 * `Document` and may change shape when that dependency changes.
 */
final class Reflow
{
    private function __construct(
        private readonly Renderer $renderer,
        private readonly Document $document,
    ) {
    }

    /**
     * Parse the markdown once, through the given renderer's configuration
     * (defaults to the same ANSI renderer {@see Renderer::ansi()} provides).
     */
    public static function parse(string $markdown, ?Renderer $renderer = null): self
    {
        $r = $renderer ?? Renderer::ansi();

        return new self($r, $r->parseSection($markdown));
    }

    /**
     * The base renderer this reflow renders through, as configured at parse.
     */
    public function renderer(): Renderer
    {
        return $this->renderer;
    }

    /**
     * The parsed tree — the SAME instance on every call, which is the whole
     * point: reflow never re-parses.
     */
    public function document(): Document
    {
        return $this->document;
    }

    /**
     * Render at the base renderer's configured width.
     */
    public function render(): string
    {
        return $this->renderer->renderParsedSection($this->document);
    }

    /**
     * Render the held tree at a different wrap width without re-parsing.
     *
     * Null disables wrapping (long lines pass through); zero or a negative
     * count throws, mirroring {@see Renderer::withWordWrap()}.
     */
    public function renderAt(?int $columns): string
    {
        return $this->renderer
            ->withWordWrap($columns)
            ->renderParsedSection($this->document);
    }
}
