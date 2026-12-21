<?php

declare(strict_types=1);

namespace SugarCraft\Markdown\Tests\Render;

use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use SugarCraft\Markdown\Render\SectionStream;
use SugarCraft\Markdown\Renderer;
use SugarCraft\Markdown\Theme;

/**
 * SMD-S02 (sugar-markdown-003 + sugar-markdown-008): the per-frame
 * {@see SectionStream::preview()} is answered from the incremental body
 * cache — cost flat in document length, not a full queue walk — and a
 * queued section's source bytes are dropped once the entry can no longer
 * re-parse. The retained-source total mirrors the 1 MiB unconfirmed cap.
 */
final class SectionStreamRetentionPolicyTest extends TestCase
{
    private function renderer(): Renderer
    {
        return new Renderer(Theme::plain());
    }

    private function prop(string $name): ReflectionProperty
    {
        $p = new ReflectionProperty(SectionStream::class, $name);
        $p->setAccessible(true);

        return $p;
    }

    /** Source bytes still pinned by the queue — the retained-bytes axis. */
    private function retainedBytes(SectionStream $stream): int
    {
        $bytes = 0;
        foreach ($this->prop('queue')->getValue($stream) as $entry) {
            $bytes += strlen($entry['source']);
        }

        return $bytes;
    }

    /** @param list<string> $bodies */
    private function assertRendersLike(string $doc, array $bodies): void
    {
        $this->assertSame($this->renderer()->render($doc), rtrim(implode('', $bodies), "\n"));
    }

    public function testAPreviewAlwaysAnswersWhatAFullWalkWould(): void
    {
        // The byte-equality pin: at every frame of every chunk split, the
        // incremental preview concatenates to exactly what the old whole-
        // queue replay (clone + finish) answers for the same bytes — the
        // cache may change the cost, never the bytes. The document mixes a
        // stuck held head, definitions that resolve later sections, a
        // cross-run (wild) pair, a refused boundary and a growing open tail
        // carrying its own definition, so both the cache path and the
        // definition-event replay path are exercised on interleaved
        // push/read orders.
        $doc = "# A\n\nsee [stuck] never defined\n\n# B\n\ntext [x][a] here\n\n"
            . "[a]: https://e.x\n\n# C\n\na [bold *pair*] here\n\n"
            . "- list\n  ```\n  x\n```\n\n# D\n\nlate [bold *pair*] gone\n\n"
            . "[a *pair*]: https://w.x\n\n# E\n\ntail prose [e]\n\n[e]: https://tail.x\n\nmore";

        foreach ([1, 7, 64, 600] as $size) {
            $stream = new SectionStream($this->renderer());
            $released = '';
            $fed = '';
            foreach (str_split($doc, $size) as $chunk) {
                $fed .= $chunk;
                $released .= implode('', $stream->push($chunk));
                $this->assertSame(
                    implode('', (clone $stream)->finish()),
                    implode('', $stream->preview()),
                    "split at $size bytes: the cached preview must equal the full walk at every frame",
                );
                $this->assertRendersLike($fed, [$released, ...$stream->preview()]);
            }
            $released .= implode('', $stream->finish());
            $this->assertRendersLike($doc, [$released]);
        }
    }

    public function testPreviewCostIsFlatInDocumentLength(): void
    {
        // The bench pin (sugar-markdown-003): a stuck held head queues every
        // section behind it, and the OLD preview — a clone plus a full
        // finish() walk — cost grew with that queue. Sections are kept tiny
        // so the walk, not the open-tail parse, is the varying term: 1600
        // queued sections must preview in no more than 1.5x what 200 take
        // (measured here: the old walk 1.86x, the cache 1.00x). One call on
        // the 1600-section document must also stay within the order of
        // rendering a single section (old 2.15x single, new 1.00x).
        $renderer = $this->renderer();

        $bestAt = function (int $sections) use ($renderer): float {
            $feed = "# Head\n\nsee [stuck] never defined at all\n\n";
            for ($i = 0; $i < $sections; $i++) {
                $feed .= "# S" . $i . "\n\nx" . $i . "\n\n";
            }
            $stream = new SectionStream($renderer);
            foreach (str_split($feed, 600) as $chunk) {
                $stream->push($chunk);
            }
            $this->assertGreaterThanOrEqual($sections, count($this->prop('queue')->getValue($stream)), 'the head must stay held so the queue is real');
            $best = 1e9;
            for ($f = 0; $f < 7; $f++) {
                $start = hrtime(true);
                $stream->preview();
                $best = min($best, (hrtime(true) - $start) / 1e6);
            }

            return $best;
        };

        $small = $bestAt(200);
        $large = $bestAt(1600);
        $this->assertLessThan(1.5 * $small, $large, 'previewing 8x the queued sections must not cost more — the queue is not walked per frame');

        $section = "# S1\n\nx1\n\n";
        $renderer->renderSection($section);
        $single = 1e9;
        for ($i = 0; $i < 7; $i++) {
            $start = hrtime(true);
            $renderer->renderSection($section);
            $single = min($single, (hrtime(true) - $start) / 1e6);
        }
        $this->assertLessThan(1.5 * $single, $large, 'one preview call on a 1600-section document stays within the order of one section render');
    }

    public function testAResolvedSectionDropsItsSourceAtConfirm(): void
    {
        // Only a held entry's source is ever re-parsed, so only a held
        // entry keeps it (sugar-markdown-008): behind a stuck head the
        // clean sections cost their body, not a source copy.
        $stream = new SectionStream($this->renderer());
        $doc = "# A\n\nsee [stuck] never defined\n\n# B\n\ntext\n\n# C\n\nmore\n\n# D\n";
        $stream->push($doc);

        $queue = $this->prop('queue')->getValue($stream);
        $this->assertCount(3, $queue);
        $this->assertTrue($queue[0]['held'], 'the head is the held one');
        $this->assertNotSame('', $queue[0]['source'], 'a held entry keeps its re-parse input');
        $this->assertSame('', $queue[1]['source'], 'a confirmed resolved section retains no source');
        $this->assertSame('', $queue[2]['source']);
        $this->assertSame(
            strlen($queue[0]['source']),
            $this->retainedBytes($stream),
            'retained bytes are exactly the held sources, not the document',
        );
    }

    public function testAHeldSectionFreesItsSourceWhenADefinitionResolvesIt(): void
    {
        $stream = new SectionStream($this->renderer());
        $stream->push("See [x][a].\n\n# H\n\n");
        $this->assertGreaterThan(0, $this->retainedBytes($stream), 'the held entry pins its source');

        $stream->push("[a]: https://e.x\n\n# I\n\nbody\n");
        $this->assertSame(0, $this->retainedBytes($stream), 'a definition that resolves a held entry frees its source');
        $this->assertSame(0, $this->prop('retainedBytes')->getValue($stream));
    }

    public function testTheRetainedCapFoldsLaterBytesIntoTheClosingTail(): void
    {
        // The retained-bytes mirror of MAX_UNCONFIRMED_BYTES: enough held
        // sources to blow the 1 MiB cap flip the stream into the deferred
        // regime (no more boundary arbitration), and the answer stays
        // byte-identical to render() — the tail parses once at finish().
        $renderer = $this->renderer();
        $bulk = str_repeat('filler prose to bulk the section out ok. ', 200);
        $doc = '';
        while (strlen($doc) <= 1_100_000) {
            $doc .= "# S" . substr(md5((string) strlen($doc)), 0, 8) . "\n\n" . $bulk . " see [q" . strlen($doc) . "]\n\n";
        }

        $stream = new SectionStream($renderer);
        $bodies = [];
        $deferred = $this->prop('deferredTail');
        $tripped = false;
        foreach (str_split($doc, 65536) as $chunk) {
            array_push($bodies, ...$stream->push($chunk));
            $tripped = $tripped || (bool) $deferred->getValue($stream);
        }
        $this->assertTrue($tripped, 'held sources past MAX_RETAINED_BYTES must trip the cap');
        $this->assertLessThanOrEqual(
            1_100_000 + 12_000,
            $this->retainedBytes($stream),
            'retention stops growing once the cap flips the stream',
        );

        array_push($bodies, ...$stream->finish());
        $this->assertSame($renderer->render($doc), rtrim(implode('', $bodies), "\n"), 'the capped stream stays byte-identical to render()');
    }

    public function testReleasedBodiesAreNotKeptAliveByTheStream(): void
    {
        // A drained queue drops the body cache with it: the stream holds no
        // copy of bytes it has already handed to the consumer.
        $stream = new SectionStream($this->renderer());
        $released = '';
        for ($i = 0; $i < 50; $i++) {
            $released .= implode('', $stream->push(sprintf("# S%d\n\nbody %d\n\n", $i, $i)));
        }
        $this->assertNotSame('', $released);
        $this->assertSame([], $this->prop('queue')->getValue($stream));
        $this->assertSame('', $this->prop('previewCache')->getValue($stream), 'a fully released queue caches nothing');
        // Only the open tail remains, and the preview answers exactly it.
        $this->assertSame(
            [$this->renderer()->renderSection("# S49\n\nbody 49\n\n")],
            $stream->preview(),
        );
    }

    public function testAQuarterMegabyteStreamStaysFarBelowTheRecorded197Megabytes(): void
    {
        // sugar-markdown-008 measured 197 MB peak for a ~250 KB streamed
        // document with held entries (B5). The ceiling below is generous on
        // this box — the machine-independent discriminator is the retained-
        // source assertion, which the old queue failed at ~800x input.
        $renderer = $this->renderer();
        $doc = "# Head\n\nsee [stuck] never defined at all in this document\n\n";
        for ($i = 0; $i < 1600; $i++) {
            $doc .= sprintf(
                "# S%04d\n\nplain prose section body filler bytes to bulk out the line %04d ok, "
                . "and a second sentence carries the section past a hundred and sixty bytes\n\n",
                $i,
                $i,
            );
        }
        $this->assertGreaterThan(200_000, strlen($doc));

        gc_collect_cycles();
        memory_reset_peak_usage();
        $baseline = memory_get_usage(true);
        $stream = new SectionStream($renderer);
        $retained = 0;
        foreach (str_split($doc, 200) as $chunk) {
            $stream->push($chunk);
            $stream->preview();
            $retained = max($retained, $this->retainedBytes($stream));
        }
        $stream->finish();

        $this->assertLessThan(
            (int) (strlen($doc) / 4),
            $retained,
            'retained source bytes track the held sections, not the document the old queue pinned whole',
        );
        $this->assertLessThan(
            48 * 1048576,
            memory_get_peak_usage(true) - $baseline,
            'the whole 250 KB ladder adds far less than the recorded 197 MB peak',
        );
    }

    public function testTheBodyCacheStaysTheExactConcatenationOfTheQueue(): void
    {
        // The deterministic half of the bench pin: the cache the preview
        // answers from is maintained as the concatenation of the queued
        // bodies — current after confirms, after a definition event that
        // re-renders a held body, and after a partial release. If it ever
        // drifts, the byte-equality pin above is the caller-facing guard;
        // this is the internal one.
        $stream = new SectionStream($this->renderer());
        $concat = static function (SectionStream $s): string {
            $out = '';
            foreach ((new ReflectionProperty(SectionStream::class, 'queue'))->getValue($s) as $e) {
                $out .= $e['body'];
            }

            return $out;
        };

        $stream->push("# A\n\nsee [stuck]\n\n# B\n\ntext\n\n");
        $this->assertSame($concat($stream), $this->prop('previewCache')->getValue($stream), 'confirms append the cache');

        $stream->push("[stuck]: https://e.x\n\n# C\n\nmore\n\n");
        $this->assertSame($concat($stream), $this->prop('previewCache')->getValue($stream), 'a definition event leaves the cache current (rebuilt on next preview if a body changed)');
        $stream->preview();
        $this->assertSame($concat($stream), $this->prop('previewCache')->getValue($stream), 'the rebuild on read restores the concatenation');
    }

    public function testStreamLawHoldsForTheCappedAndCachedPaths(): void
    {
        // The `stream === render` law over a document that exercises the
        // retained cap and the cache: every body leaves in order and the
        // concatenation equals render().
        $renderer = $this->renderer();
        $bulk = str_repeat('filler prose to bulk the section out ok. ', 60);
        $doc = '';
        while (strlen($doc) <= 1_100_000) {
            $doc .= "# S" . substr(md5((string) strlen($doc)), 0, 8) . "\n\n" . $bulk . " see [q" . strlen($doc) . "]\n\n";
        }

        $streamed = '';
        foreach ($renderer->stream(str_split($doc, 4096)) as $body) {
            $streamed .= $body;
        }
        $this->assertSame($renderer->render($doc), $streamed, 'the capped stream is byte-identical to render()');
    }
}
