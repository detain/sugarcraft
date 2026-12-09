<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Help;

use SugarCraft\Widgets\Help\Help;
use SugarCraft\Widgets\Help\Styles;
use SugarCraft\Widgets\Key\Binding;
use SugarCraft\Widgets\Key\KeyMap;
use SugarCraft\Style\Style;
use PHPUnit\Framework\TestCase;

final class FakeKeyMap implements KeyMap
{
    /** @param list<Binding> $short @param list<list<Binding>> $full */
    public function __construct(
        private readonly array $short,
        private readonly array $full,
    ) {}

    public function shortHelp(): array { return $this->short; }
    public function fullHelp(): array  { return $this->full; }
}

final class HelpTest extends TestCase
{
    private function b(string $key, string $desc, array $keys = []): Binding
    {
        return (new Binding($keys ?: [$key]))->withHelp($key, $desc);
    }

    public function testShortViewSeparates(): void
    {
        $map = new FakeKeyMap([
            $this->b('↑/k', 'up', ['up', 'k']),
            $this->b('↓/j', 'down', ['down', 'j']),
            $this->b('q',   'quit'),
        ], []);
        $this->assertSame('↑/k up • ↓/j down • q quit', (Help::new())->shortView($map));
    }

    public function testShortAliasesRenderByteIdenticalToWithForms(): void
    {
        // The full columns carry a ragged 2×1 shape so fullView() joins two
        // rendered rows — with an empty full map both sides collapse to '' and
        // the fullSeparator leg would compare vacuously.
        $map = new FakeKeyMap([
            $this->b('alpha-key', 'alpha', ['a']),
            $this->b('beta-key',  'beta',  ['b']),
            $this->b('q',         'quit'),
        ], [
            [$this->b('alpha-key', 'alpha', ['a']), $this->b('beta-key', 'beta', ['b'])],
            [$this->b('q', 'quit')],
        ]);
        $long  = (Help::new())->withSeparator(' • ')->withEllipsis('...')->withFullSeparator("\n\n");
        $short = (Help::new())->separator(' • ')->ellipsis('...')->fullSeparator("\n\n");
        // Width forces ellipsis truncation so the row exercises all three knobs.
        $this->assertSame(
            $long->width(24)->showAll(false)->shortView($map),
            $short->width(24)->showAll(false)->shortView($map),
        );
        $this->assertSame(
            $long->showAll(true)->fullView($map),
            $short->showAll(true)->fullView($map),
        );
    }

    public function testShortViewSkipsDisabledAndUnlabeled(): void
    {
        $map = new FakeKeyMap([
            $this->b('q', 'quit'),
            (new Binding(['x']))->withHelp('x', 'cut')->disable(),
            new Binding(['z']), // no help labels
        ], []);
        $this->assertSame('q quit', (Help::new())->shortView($map));
    }

    public function testShortViewCustomSeparator(): void
    {
        $map = new FakeKeyMap([
            $this->b('a', 'alpha'),
            $this->b('b', 'beta'),
        ], []);
        $help = (Help::new())->withSeparator(' | ');
        $this->assertSame('a alpha | b beta', $help->shortView($map));
    }

    public function testFullViewAlignsColumns(): void
    {
        $map = new FakeKeyMap([], [
            [$this->b('↑/k', 'up', ['up', 'k']),    $this->b('↓/j', 'down', ['down', 'j'])],
            [$this->b('q',   'quit'),  $this->b('?',   'help')],
        ]);
        $out = (Help::new())->fullView($map);
        $expected =
            "↑/k up      q quit\n"
          . "↓/j down    ? help";
        $this->assertSame($expected, $out);
    }

    public function testFullViewEmptyKeyMap(): void
    {
        $map = new FakeKeyMap([], []);
        $this->assertSame('', (Help::new())->fullView($map));
    }

    public function testViewDispatchesByShowAll(): void
    {
        $map = new FakeKeyMap([
            $this->b('q', 'quit'),
        ], [
            [$this->b('q', 'quit')],
        ]);
        $shortFirst = Help::new();
        $this->assertSame('q quit', $shortFirst->view($map));
        $this->assertSame('q quit', $shortFirst->showAll(true)->view($map));
        // Original instance unchanged.
        $this->assertSame('q quit', $shortFirst->view($map));
    }

    public function testWidthTruncatesWithEllipsis(): void
    {
        $map = new FakeKeyMap([
            $this->b('a', 'alpha'),
            $this->b('b', 'beta'),
            $this->b('c', 'gamma'),
        ], []);
        $help = (Help::new())->width(15);
        $out = $help->shortView($map);
        $this->assertLessThanOrEqual(15, mb_strwidth($out));
        $this->assertStringEndsWith('…', $out);
    }

    public function testCustomEllipsisGlyph(): void
    {
        $map = new FakeKeyMap([
            $this->b('a', 'alpha'),
            $this->b('b', 'beta'),
        ], []);
        $help = (Help::new())->width(8)->withEllipsis('...');
        $out  = $help->shortView($map);
        $this->assertStringEndsWith('...', $out);
    }

    public function testWidthRejectsNegative(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (Help::new())->width(-1);
    }

    public function testGetWidthRoundTrips(): void
    {
        $this->assertSame(0,  (Help::new())->getWidth());
        $this->assertSame(20, (Help::new())->width(20)->getWidth());
    }

    public function testShortHelpViewBypassKeyMap(): void
    {
        $bs = [$this->b('q', 'quit'), $this->b('?', 'help')];
        $this->assertSame('q quit • ? help', (Help::new())->shortHelpView($bs));
    }

    public function testFullHelpViewBypassKeyMap(): void
    {
        $cols = [
            [$this->b('a', 'alpha'), $this->b('b', 'beta')],
            [$this->b('c', 'gamma')],
        ];
        $out = (Help::new())->fullHelpView($cols);
        $this->assertStringContainsString('a alpha', $out);
        $this->assertStringContainsString('c gamma', $out);
    }

    public function testFullViewClampsToMaxWidth(): void
    {
        $cols = [
            [$this->b('ctrl+x', 'a very long description that no terminal sidebar wants')],
            [$this->b('q', 'quit')],
        ];
        $help = (Help::new())->withWidth(100);
        $wide = $help->fullHelpView($cols);
        // Generous cap: side-by-side layout survives, nothing truncated.
        $this->assertStringNotContainsString('…', $wide);

        $narrow = (Help::new())->withWidth(30)->fullHelpView($cols);
        foreach (explode("\n", $narrow) as $line) {
            $this->assertLessThanOrEqual(30, \SugarCraft\Core\Util\Width::string($line), 'no full-view row overruns maxWidth');
        }
        // 30 < 40: the matrix stacked to one column, so the long row got
        // the balanced ellipsis cut rather than a second squeezed column.
        $this->assertStringContainsString('…', $narrow);
        $this->assertStringContainsString('ctrl+x a very', $narrow);
        // The stacking discriminator: with one squeezed row per line the
        // second column's entry would be truncated away entirely; in the
        // single-column stack 'q quit' keeps its own row.
        $this->assertStringContainsString('q quit', $narrow);
        // SGR balance: every emitted line is self-closed (rowClose before
        // the ellipsis) — strip round-trip proves nothing was left open.
        foreach (explode("\n", $narrow) as $line) {
            $state = \SugarCraft\Core\SgrState::initial();
            $parser = new \SugarCraft\Core\Util\Parser();
            foreach ($parser->parse($line) as $token) {
                $state->apply($token);
            }
            $this->assertSame('', $state->rowClose(), 'line leaves no SGR state open: ' . $line);
        }
    }

    public function testCustomFullSeparator(): void
    {
        // Two-row column → fullSeparator joins the rows.
        $map = new FakeKeyMap([], [
            [$this->b('a', 'alpha'), $this->b('b', 'beta')],
        ]);
        $help = (Help::new())->withFullSeparator(' :: ');
        $this->assertSame('a alpha :: b beta', $help->fullView($map));
    }

    public function testWithStylesAppliesShortKeyStyle(): void
    {
        $map = new FakeKeyMap([$this->b('a', 'alpha')], []);
        $styles = new Styles(shortKey: Style::new()->bold());
        $help = (Help::new())->withStyles($styles);
        $rendered = $help->shortView($map);
        // Bold opens with \x1b[1m and resets with \x1b[0m around 'a'.
        $this->assertStringContainsString("\x1b[1ma\x1b[0m", $rendered);
        $this->assertStringContainsString('alpha', $rendered);
    }

    public function testWithStylesAppliesShortDescStyle(): void
    {
        $map = new FakeKeyMap([$this->b('a', 'alpha')], []);
        $styles = new Styles(shortDesc: Style::new()->italic());
        $help = (Help::new())->withStyles($styles);
        $rendered = $help->shortView($map);
        $this->assertStringContainsString("\x1b[3malpha\x1b[0m", $rendered);
    }

    public function testWithStylesAppliesShortSeparator(): void
    {
        $map = new FakeKeyMap([$this->b('a', 'alpha'), $this->b('b', 'beta')], []);
        $styles = new Styles(shortSeparator: Style::new()->faint());
        $help = (Help::new())->withStyles($styles);
        $rendered = $help->shortView($map);
        // Default separator is ' • ' — wrapped in faint SGR.
        $this->assertStringContainsString("\x1b[2m • \x1b[0m", $rendered);
    }

    public function testWithStylesAppliesFullKey(): void
    {
        $map = new FakeKeyMap([], [[$this->b('a', 'alpha')]]);
        $styles = new Styles(fullKey: Style::new()->underline());
        $help = (Help::new())->withStyles($styles);
        $rendered = $help->fullView($map);
        $this->assertStringContainsString("\x1b[4ma\x1b[0m", $rendered);
    }

    public function testWithStylesNullClearsStyles(): void
    {
        $map = new FakeKeyMap([$this->b('a', 'alpha')], []);
        $help = (Help::new())
            ->withStyles(new Styles(shortKey: Style::new()->bold()))
            ->withStyles(null);
        $this->assertSame('a alpha', $help->shortView($map));
        $this->assertNull($help->getStyles());
    }

    public function testStylesUniformHelper(): void
    {
        $bold = Style::new()->bold();
        $s = Styles::uniform($bold);
        $this->assertSame($bold, $s->shortKey);
        $this->assertSame($bold, $s->fullDesc);
        $this->assertSame($bold, $s->ellipsis);
    }

    public function testUpdateWithBindingTogglesShowAll(): void
    {
        $h = Help::new();
        $this->assertFalse($h->showAll);
        $toggle = (new Binding(['?']))->withHelp('?', 'help');
        $h2 = $h->updateWithBinding(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, '?'), $toggle);
        $this->assertTrue($h2->showAll);
        $h3 = $h2->updateWithBinding(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, '?'), $toggle);
        $this->assertFalse($h3->showAll);
    }

    public function testUpdateWithBindingIgnoresUnrelatedKey(): void
    {
        $h = Help::new();
        $toggle = (new Binding(['?']))->withHelp('?', 'help');
        $h2 = $h->updateWithBinding(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, 'x'), $toggle);
        $this->assertFalse($h2->showAll);
    }

    public function testUpdateWithBindingIgnoresDisabled(): void
    {
        $h = Help::new();
        $toggle = (Binding::withDisabled(['?']))->withHelp('?', 'help');
        $h2 = $h->updateWithBinding(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, '?'), $toggle);
        $this->assertFalse($h2->showAll);
    }

    public function testUpdateIsPassThrough(): void
    {
        $h = Help::new();
        $this->assertFalse($h->showAll);

        // update() always returns $this unchanged; showAll is unaffected.
        $h2 = $h->update(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, '?'));
        $this->assertSame($h, $h2);
        $this->assertFalse($h2->showAll);

        // Non-KeyMsg also passes through.
        $h3 = $h->update(new \SugarCraft\Core\Msg\MouseMsg(10, 1, \SugarCraft\Core\MouseButton::Left, \SugarCraft\Core\MouseAction::Press));
        $this->assertSame($h, $h3);
        $this->assertFalse($h3->showAll);
    }

    // ─── gap setters behavioural pins (024) ──────────────────────────

    public function testKeyDescGapRendersByteExactly(): void
    {
        $map = new FakeKeyMap([$this->b('q', 'quit'), $this->b('a', 'alpha')], []);
        $help = (Help::new())->withKeyDescGap(' :: ');
        $this->assertSame('q :: quit • a :: alpha', $help->shortView($map));
    }

    public function testColumnGapRendersByteExactly(): void
    {
        $map = new FakeKeyMap([], [
            [$this->b('↑', 'up')],
            [$this->b('q', 'quit')],
        ]);
        $help = (Help::new())->withColumnGap('  |  ');
        // col1 '↑ up' (4 cells) + gap + col2 'q quit', row rtrimmed.
        $this->assertSame('↑ up  |  q quit', $help->fullView($map));
    }

    // ─── showDisabled (W-45) ─────────────────────────────────────────

    public function testShowDisabledPinsDisabledRowsIntoBothViews(): void
    {
        $enabled  = $this->b('ctrl+a', 'all');
        $disabled = (new Binding(['ctrl+d'], disabled: true))->withHelp('ctrl+d', 'greyed');
        $map = new FakeKeyMap([$enabled, $disabled], [[$enabled], [$disabled]]);
        $help = Help::new();
        $this->assertFalse($help->showDisabled, 'default-off: skip-disabled posture preserved');
        $this->assertStringNotContainsString('greyed', $help->shortView($map));
        $this->assertStringNotContainsString('greyed', $help->fullView($map));
        $shown = $help->withShowDisabled();
        $this->assertStringContainsString('ctrl+a all', $shown->shortView($map));
        $this->assertStringContainsString('greyed', $shown->shortView($map), 'disabled row documents what exists');
        $this->assertStringContainsString('ctrl+d', $shown->fullView($map));
        $this->assertNotSame($help, $shown, 'value verb returns a new instance');
    }

    public function testShowDisabledKeepsEmptyHelpHiddenAndToggleRefused(): void
    {
        $bare = new Binding(['ctrl+x'], disabled: true); // no help text at all
        $map = new FakeKeyMap([$bare], [[$bare]]);
        $this->assertSame('', (Help::new())->withShowDisabled()->shortView($map));
        $toggle = (new Binding(['h'], disabled: true))->withHelp('h', 'help');
        $h = Help::new();
        $h2 = $h->updateWithBinding(new \SugarCraft\Core\Msg\KeyMsg(\SugarCraft\Core\KeyType::Char, 'h'), $toggle);
        $this->assertSame($h->showAll, $h2->showAll, 'a disabled binding never toggles, flag or not');
    }

    /**
     * CC2-CHAT: withKeyColumn pads the key cell on the FULL view only, after
     * styling; null (the default) leaves every existing byte untouched.
     */
    public function testKeyColumnPadsTheFullViewKeyCell(): void
    {
        $help = \SugarCraft\Widgets\Help\Help::new(keyDescGap: ' ')
            ->withStyles(new \SugarCraft\Widgets\Help\Styles());
        $rows = [[
            $this->b('ab', 'x', ['a']),
            $this->b('c', 'y', ['c']),
        ]];

        $this->assertSame("ab    x\nc     y", $help->withKeyColumn(5)->fullHelpView($rows));
        $this->assertSame("ab x\nc y", $help->fullHelpView($rows), 'the default pads nothing');
    }
}
