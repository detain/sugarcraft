<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Tests\Field;

use PHPUnit\Framework\TestCase;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Forms\Field\Select;
use SugarCraft\Forms\FormSuggestionsReadyMsg;
use SugarCraft\Forms\ItemList\ItemList;
use SugarCraft\Forms\Lang;

/**
 * sugar-forms-STEP-19 (sugar-forms-015): an in-flight async Select fetch
 * renders the distinct `list.searching` row — "No matches." mid-flight is a
 * lie, indistinguishable from a genuinely empty result. The pins walk the
 * full lifetime: arm (mid-flight ≠ no_matches frame), settle-empty (still
 * says no matches), settle-with-items (items paint), supersession (the
 * stale arrival must not disarm the row the newer flight still owns).
 *
 * No loop is run: the fetcher returns a never-resolving Deferred promise and
 * the Cmd closure is discarded, so the settle arrives only through the
 * directly-minted FormSuggestionsReadyMsg — order-based by construction.
 */
final class SelectAsyncTest extends TestCase
{
    /**
     * A focused Select typing "z" into the filter with a never-settling
     * fetcher armed: exactly the mid-flight snapshot the finding describes.
     */
    private static function midFlight(): Select
    {
        $fetcher = static fn(string $v): PromiseInterface => (new Deferred())->promise();
        $s = Select::new('k')
            ->withOptions('alpha', 'beta')
            ->withAsyncSuggestions($fetcher, 50);
        [$s, ] = $s->focus();
        [$s, ] = $s->update(new KeyMsg(KeyType::Char, '/'));
        [$s, ] = $s->update(new KeyMsg(KeyType::Char, 'z'));
        return $s;
    }

    private static function pendingSeq(Select $s): int
    {
        $r = new \ReflectionProperty($s, 'pendingAsyncSeq');
        $r->setAccessible(true);
        return $r->getValue($s);
    }

    public function testMidFlightFrameIsDistinctFromNoMatches(): void
    {
        $mid = self::midFlight();
        $frame = $mid->view();

        $this->assertStringContainsString(Lang::t('list.searching'), $frame);
        $this->assertStringNotContainsString(Lang::t('list.no_matches'), $frame, 'mid-flight must not lie with no_matches');

        // The pin spelled as frames: the mid-flight render differs from the
        // same field after its (empty) generation settles.
        [$settled, ] = $mid->update(new FormSuggestionsReadyMsg('k', [], seq: self::pendingSeq($mid)));
        $this->assertNotSame($frame, $settled->view());
    }

    public function testPostSettleEmptyStillSaysNoMatches(): void
    {
        $mid = self::midFlight();
        [$settled, ] = $mid->update(new FormSuggestionsReadyMsg('k', [], seq: self::pendingSeq($mid)));

        $this->assertStringContainsString(Lang::t('list.no_matches'), $settled->view());
        $this->assertStringNotContainsString(Lang::t('list.searching'), $settled->view());
    }

    public function testSettledSuggestionsPaintInsteadOfSearchingRow(): void
    {
        $mid = self::midFlight();
        [$settled, ] = $mid->update(new FormSuggestionsReadyMsg('k', ['zeta'], seq: self::pendingSeq($mid)));

        $frame = $settled->view();
        $this->assertStringContainsString('zeta', $frame);
        $this->assertStringNotContainsString(Lang::t('list.searching'), $frame);
        $this->assertStringNotContainsString(Lang::t('list.no_matches'), $frame);
    }

    public function testStaleArrivalKeepsTheSearchingFrame(): void
    {
        $mid = self::midFlight(); // armed generation 1
        [$mid, ] = $mid->update(new KeyMsg(KeyType::Char, 'u')); // supersede with generation 2
        $this->assertSame(2, self::pendingSeq($mid));

        [$after, ] = $mid->update(new FormSuggestionsReadyMsg('k', [], seq: 1));
        $this->assertStringContainsString(
            Lang::t('list.searching'),
            $after->view(),
            'a superseded arrival must not disarm the row the live generation owns',
        );

        [$settled, ] = $after->update(new FormSuggestionsReadyMsg('k', [], seq: 2));
        $this->assertStringContainsString(Lang::t('list.no_matches'), $settled->view());
    }

    public function testPlainEmptyFilteredListStillSaysNoMatches(): void
    {
        // Regression guard for the untouched branch: a Select with no async
        // wiring filters against its static options and still answers
        // no_matches — the searching row is opt-in through the arm door only.
        $s = Select::new('k')->withOptions('alpha', 'beta');
        [$s, ] = $s->focus();
        [$s, ] = $s->update(new KeyMsg(KeyType::Char, '/'));
        [$s, ] = $s->update(new KeyMsg(KeyType::Char, 'z'));

        $this->assertStringContainsString(Lang::t('list.no_matches'), $s->view());
        $this->assertStringNotContainsString(Lang::t('list.searching'), $s->view());
    }

    public function testSearchingKeyIsInCatalog(): void
    {
        // English-only catalog law: the key ships in lang/en.php only.
        $catalog = require dirname(__DIR__, 2) . '/lang/en.php';
        $this->assertArrayHasKey('list.searching', $catalog);
        $this->assertSame('Searching…', $catalog['list.searching']);
        $this->assertSame('Searching…', Lang::t('list.searching'));
    }

    public function testItemListSearchingFlagIsStandaloneDisplayState(): void
    {
        $empty = ItemList::new([])->withShowStatusBar(false);
        $this->assertStringContainsString(Lang::t('list.no_items'), $empty->view());

        $armed = $empty->withSearching(true);
        $this->assertStringContainsString(Lang::t('list.searching'), $armed->view());
        $this->assertStringNotContainsString(Lang::t('list.no_items'), $armed->view());

        // The flag rides every mutate rebuild (withItems re-ranks mid-flight
        // without dropping the row) and the setter disarms it again.
        $this->assertTrue($armed->withTitle('T')->searching);
        $this->assertFalse($armed->withSearching(false)->searching);
    }
}
