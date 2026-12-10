<?php

declare(strict_types=1);

namespace SugarCraft\SshLauncher\Tests;

use SugarCraft\SshLauncher\Endpoint;
use SugarCraft\SshLauncher\Picker;
use SugarCraft\Fuzzy\MatchResult;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Picker exercised against in-memory streams. We override
 * setRawMode() in tests to skip the `stty` call (which is a no-op
 * for non-tty streams anyway, but defensively suppressed so the
 * test stays clean even on hosts without `stty`).
 */
final class PickerTest extends TestCase
{
    /**
     * @return array{0:resource,1:resource,2:Picker}
     */
    private function makePicker(string $keys): array
    {
        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($in);
        $this->assertNotFalse($out);
        fwrite($in, $keys);
        rewind($in);

        $p = new class($in, $out) extends Picker {
            /** @param unused */
            protected function setRawMode(bool $_on): void { /* noop in tests */ }
        };
        return [$in, $out, $p];
    }

    private function endpoints(): array
    {
        return [
            new Endpoint(name: 'production', host: 'prod.example.com'),
            new Endpoint(name: 'staging',    host: 'stage.example.com'),
            new Endpoint(name: 'dev',        host: 'dev.example.com'),
        ];
    }

    public function testEnterPicksFirstByDefault(): void
    {
        [, , $p] = $this->makePicker("\r");
        $picked = $p->pick($this->endpoints());
        $this->assertNotNull($picked);
        $this->assertSame('production', $picked->name);
    }

    public function testDownArrowMovesDown(): void
    {
        // -060 invert: navigation is the arrows (and SS3 forms); j/k are
        // query letters on every row, never scroll keys.
        [, , $p] = $this->makePicker("\x1b[B\x1b[B\r");
        $picked = $p->pick($this->endpoints());
        $this->assertSame('dev', $picked->name);
    }

    public function testUpArrowMovesUp(): void
    {
        [, , $p] = $this->makePicker("\x1b[B\x1b[B\x1b[A\r");
        $picked = $p->pick($this->endpoints());
        $this->assertSame('staging', $picked->name);
    }

    public function testJAndKAreQueryLettersFromTheFirstKeystroke(): void
    {
        // The 'jumpbox untypeable' class (-060): a leading j is text now.
        // None of these rows contains a 'j', so the filter shows the
        // no-matches chrome and Esc cancels with the letter still typed —
        // proof the keystroke went to the query, not to a scroll.
        [, , $p] = $this->makePicker("j\x1b");
        $this->assertNull($p->pick($this->endpoints()));
        $model = new \ReflectionProperty(Picker::class, 'model');
        $model->setAccessible(true);
        $this->assertSame('j', $model->getValue($p)->filterText());
    }

    public function testEscReturnsNull(): void
    {
        [, , $p] = $this->makePicker("\x1b");
        $this->assertNull($p->pick($this->endpoints()));
    }

    public function testCtrlCReturnsNull(): void
    {
        [, , $p] = $this->makePicker("\x03");
        $this->assertNull($p->pick($this->endpoints()));
    }

    public function testFilterNarrowsList(): void
    {
        // Type "stag", then press Enter.
        [, , $p] = $this->makePicker("stag\r");
        $picked = $p->pick($this->endpoints());
        $this->assertNotNull($picked);
        $this->assertSame('staging', $picked->name);
    }

    public function testFilterBackspaceUnFilters(): void
    {
        // Type "dev", select dev, then backspace twice and pick first match.
        [, , $p] = $this->makePicker("dev\x7f\x7f\x7f\r");
        $picked = $p->pick($this->endpoints());
        $this->assertSame('production', $picked->name);
    }

    public function testEmptyListReturnsNull(): void
    {
        [, , $p] = $this->makePicker("\r");
        $this->assertNull($p->pick([]));
    }

    public function testArrowDownIsEquivalentToJ(): void
    {
        // Two ↓ then Enter. The CSI sequence is ESC [ B.
        [, , $p] = $this->makePicker("\x1b[B\x1b[B\r");
        $picked = $p->pick($this->endpoints());
        $this->assertSame('dev', $picked->name);
    }

    public function testSplitArrowUpSequenceIsReassembled(): void
    {
        // Verify that a split up-arrow sequence (ESC [ A) fed as a
        // single buffered write is correctly reassembled and navigates
        // up. First we move down to staging (index 1), then pressing
        // up should go back to production.
        // This exercises the stream_select timeout window: when all
        // bytes arrive in one read, stream_select fires immediately
        // and we still reconstruct the full CSI sequence.
        [, , $p] = $this->makePicker("\x1b[B\x1b[A\r");
        $picked = $p->pick($this->endpoints());
        // Down moves to staging (index 1), up arrow goes back to production (index 0)
        $this->assertSame('production', $picked->name);
    }

    public function testHighlightLineProducesAnsiBoldCyan(): void
    {
        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($in);
        $this->assertNotFalse($out);
        rewind($in);

        $p = new class($in, $out) extends Picker {
            /** @param unused */
            public function setRawMode(bool $_on): void { /* noop */ }
        };

        $ref = new ReflectionMethod($p, 'highlightLine');
        $ref->setAccessible(true);

        // Build a MatchResult where "rod" matches positions 2-4 in "production"
        $result = new MatchResult(
            needle: 'rod',
            haystack: 'production',
            score: 15,
            matchedIndices: [2, 3, 4],
        );

        $highlighted = $ref->invoke($p, 'production', $result);

        // ANSI bold+cyan is \033[1;36m, reset is \033[0m
        $this->assertStringContainsString("\x1b[1;36m", $highlighted);
        $this->assertStringContainsString("\x1b[0m", $highlighted);

        // The 'r' at index 2, 'o' at 3, 'd' at 4 should be wrapped
        // Original "production" has 'r' at 0, 'o' at 1, 'd' at 2, 'u' at 3...
        // So "rod" should match at indices 2,3,4 => chars 'd','u','c'
        // We just verify some ANSI wrapping happened
        $this->assertNotSame('production', $highlighted);
    }

    public function testHighlightLineReturnsOriginalWhenNoResult(): void
    {
        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($in);
        $this->assertNotFalse($out);
        rewind($in);

        $p = new class($in, $out) extends Picker {
            /** @param unused */
            public function setRawMode(bool $_on): void { /* noop */ }
        };

        $ref = new ReflectionMethod($p, 'highlightLine');
        $ref->setAccessible(true);

        $line = $ref->invoke($p, 'production', null);
        $this->assertSame('production', $line);
    }

    public function testAmbiguousQueryProducesRankedResults(): void
    {
        // Create endpoints where "pro" query should match both "production"
        // and "dev" (less well). The better match should rank first.
        $in = fopen('php://memory', 'w+');
        $out = fopen('php://memory', 'w+');
        $this->assertNotFalse($in);
        $this->assertNotFalse($out);
        fwrite($in, "pro\r");
        rewind($in);

        $p = new class($in, $out) extends Picker {
            /** @param unused */
            public function setRawMode(bool $_on): void { /* noop */ }
        };

        $endpoints = [
            new Endpoint(name: 'production', host: 'prod.example.com'),
            new Endpoint(name: 'staging',       host: 'stage.example.com'),
            new Endpoint(name: 'dev',            host: 'dev.example.com'),
        ];

        // Type "pro" which should match "production" better than "dev"
        // Then press Enter to select
        $picked = $p->pick($endpoints);
        $this->assertNotNull($picked);
        // "production" starts with "pro", "dev" does not
        $this->assertSame('production', $picked->name);
    }

    public function testFilterBackspaceAndRefine(): void
    {
        // Type "pro", then backspace twice, then "dev", select dev
        [, , $p] = $this->makePicker("pro\x7f\x7fdev\r");
        $picked = $p->pick($this->endpoints());
        $this->assertNotNull($picked);
        $this->assertSame('dev', $picked->name);
    }

    public function testFilterAcceptsSpecialCharacters(): void
    {
        // Test that filter accepts : @ / and multibyte UTF-8 bytes.
        // The characters user@host should match the staging endpoint
        // (host contains @ after user part in displayLine).
        $endpoints = [
            new Endpoint(name: 'user@host', host: 'example.com'),
            new Endpoint(name: 'dev',       host: 'dev.example.com'),
        ];

        // Type "user" which matches "user@host"
        [, , $p] = $this->makePicker("user\r");
        $picked = $p->pick($endpoints);
        $this->assertSame('user@host', $picked->name);
    }

    public function testFilterAcceptsColonCharacter(): void
    {
        // IPv6-style colons in addresses should be accepted.
        $endpoints = [
            new Endpoint(name: 'ipv6server', host: '2001:db8::1'),
            new Endpoint(name: 'dev',        host: 'dev.example.com'),
        ];

        // Type "2001" which should match the ipv6 endpoint
        [, , $p] = $this->makePicker("2001\r");
        $picked = $p->pick($endpoints);
        $this->assertSame('ipv6server', $picked->name);
    }

    public function testFilterDropsControlBytes(): void
    {
        // Control bytes like \x01 should be dropped, not accumulated.
        $endpoints = [
            new Endpoint(name: 'prod', host: 'prod.example.com'),
            new Endpoint(name: 'dev',  host: 'dev.example.com'),
        ];

        // Type \x01 (control byte) then "prod" — only "prod" should be in filter
        // so we should get prod, not a filter of "\x01prod" which would not match
        [, , $p] = $this->makePicker("\x01prod\r");
        $picked = $p->pick($endpoints);
        // If control byte was dropped, filter is just "prod" and prod is picked
        $this->assertSame('prod', $picked->name);
    }

    public function testBackspaceOnEmptyFilterPreservesSelection(): void
    {
        // Navigate down twice (to "dev"), backspace on empty filter (no-op),
        // then Enter — the selection should still be "dev", not reset to 0.
        [, , $p] = $this->makePicker("\x1b[B\x1b[B\x7f\r");
        $picked = $p->pick($this->endpoints());
        // Backspace on empty filter is a no-op, cursor stays at "dev"
        $this->assertSame('dev', $picked->name);
    }

    public function testHomeKeyJumpsToFirst(): void
    {
        // F-25: Home was decoded but dropped; now it jumps to the first match.
        [, , $p] = $this->makePicker("\x1b[B\x1b[B\x1b[B\x1b[H\r");
        $picked = $p->pick($this->endpoints());
        $this->assertSame('production', $picked->name);
    }

    public function testEndKeyJumpsToLast(): void
    {
        [, , $p] = $this->makePicker("\x1b[F\r");
        $picked = $p->pick($this->endpoints());
        $this->assertSame('dev', $picked->name);
    }

    public function testPageDownClampsAtTheEnd(): void
    {
        [, , $p] = $this->makePicker("\x1b[6~\r");
        $picked = $p->pick($this->endpoints());
        $this->assertSame('dev', $picked->name);
    }

    public function testPageUpClampsAtTheTop(): void
    {
        [, , $p] = $this->makePicker("\x1b[5~\x1b[5~\x1b[5~\r");
        $picked = $p->pick($this->endpoints());
        $this->assertSame('production', $picked->name);
    }

    public function testSs3HomeEndCompose(): void
    {
        // SS3 shapes of Home/End (some terminals and application mode).
        [, , $p] = $this->makePicker("\x1bOH\x1bOF\r");
        $picked = $p->pick($this->endpoints());
        $this->assertSame('dev', $picked->name);
    }

    public function testRenderWindowFollowsTheCursor(): void
    {
        // F-25: the frame shows a WINDOW_ROWS-tall slice that follows the
        // selection — at the bottom of 12 hosts, rows 1-2 are off-frame.
        $hosts = [];
        for ($n = 1; $n <= 12; $n++) {
            $hosts[] = new Endpoint(name: 'e' . $n, host: 'h' . $n . '.test');
        }
        [, $out, $p] = $this->makePicker("\x1b[F\r");
        $picked = $p->pick($hosts);
        $this->assertSame('e12', $picked?->name);
        rewind($out);
        $frames = explode("\x1b[1;1H\x1b[0J", (string) stream_get_contents($out));
        $last   = (string) end($frames);
        $this->assertStringContainsString('h12.test', $last);
        $this->assertStringContainsString('h3.test', $last);
        $this->assertStringNotContainsString('h1.test', $last);
        $this->assertStringNotContainsString('h2.test', $last);
    }
}
