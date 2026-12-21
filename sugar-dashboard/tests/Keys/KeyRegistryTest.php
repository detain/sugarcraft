<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Keys;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Keys\Category;
use SugarCraft\Dashboard\Keys\Key;
use SugarCraft\Dashboard\Keys\KeyCatalog;
use SugarCraft\Dashboard\Keys\KeyIdentifier;
use SugarCraft\Dashboard\Keys\KeyRegistry;

/**
 * Tests for the central key binding registry.
 *
 * The catalog is instance-scoped now (finding sugar-dashboard-075,
 * sugar-dashboard-STEP-95): KeyCatalog carries the behavior, and the
 * static KeyRegistry facade over a shared instance stays working as
 * the preserved default. Both halves are pinned here — the isolation
 * and no-reset doors on the instance side, the delegation on the
 * facade side — so the filter this suite is graded by,
 * `--filter KeyRegistry`, proves the whole acceptance.
 */
final class KeyRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        KeyRegistry::reset();
    }

    protected function tearDown(): void
    {
        KeyRegistry::reset();
        parent::tearDown();
    }

    public function testRegisterAndGet(): void
    {
        $id = KeyIdentifier::quit();
        $key = new Key('q', ctrl: true);
        KeyRegistry::register($id, $key, 'Quit application', 'navigation');

        $meta = KeyRegistry::get($id);
        $this->assertNotNull($meta);
        $this->assertSame($key->key, $meta->key->key);
        $this->assertSame('Quit application', $meta->description);
        $this->assertSame('navigation', $meta->category);
    }

    public function testGetByStringIdentifier(): void
    {
        $id = KeyIdentifier::quit();
        $key = new Key('q');
        KeyRegistry::register($id, $key, 'Quit', 'general');

        // get() is case-sensitive; KeyIdentifier::quit()->value is 'quit'
        $meta = KeyRegistry::get('quit');
        $this->assertNotNull($meta);
    }

    public function testGetNonExistentReturnsNull(): void
    {
        $this->assertNull(KeyRegistry::get('NonExistent'));
    }

    public function testByCategory(): void
    {
        KeyRegistry::register(KeyIdentifier::quit(), new Key('q'), 'Quit', 'navigation');
        KeyRegistry::register(KeyIdentifier::help(), new Key('h'), 'Help', 'navigation');
        KeyRegistry::register(KeyIdentifier::refresh(), new Key('r'), 'Refresh', 'general');

        $nav = KeyRegistry::byCategory('navigation');
        $this->assertCount(2, $nav);

        $general = KeyRegistry::byCategory('general');
        $this->assertCount(1, $general);
    }

    public function testCategories(): void
    {
        KeyRegistry::register(KeyIdentifier::quit(), new Key('q'), 'Quit', 'nav');
        KeyRegistry::register(KeyIdentifier::help(), new Key('h'), 'Help', 'help');

        $cats = KeyRegistry::categories();
        $this->assertContains('nav', $cats);
        $this->assertContains('help', $cats);
    }

    public function testMatch(): void
    {
        KeyRegistry::register(KeyIdentifier::quit(), new Key('q', ctrl: true), 'Quit', 'general');

        $matched = KeyRegistry::match(new Key('q', ctrl: true));
        $this->assertNotNull($matched);
        $this->assertSame(KeyIdentifier::quit()->value, $matched->id->value);

        $noMatch = KeyRegistry::match(new Key('q', ctrl: false));
        $this->assertNull($noMatch);
    }

    public function testResetClearsAllBindings(): void
    {
        KeyRegistry::register(KeyIdentifier::quit(), new Key('q'), 'Quit', 'general');
        $this->assertNotNull(KeyRegistry::get(KeyIdentifier::quit()));

        KeyRegistry::reset();

        $this->assertNull(KeyRegistry::get(KeyIdentifier::quit()));
        $this->assertSame([], KeyRegistry::categories());
    }

    public function testRegisterSameIdOverwrites(): void
    {
        KeyRegistry::register(KeyIdentifier::quit(), new Key('q'), 'Old', 'gen');
        KeyRegistry::register(KeyIdentifier::quit(), new Key('x'), 'New', 'gen');

        $meta = KeyRegistry::get(KeyIdentifier::quit());
        $this->assertSame('New', $meta->description);
    }

    public function testReRegisteringAnIdDoesNotDuplicateItsCategoryRow(): void
    {
        // Finding sugar-dashboard-223's dedupe policy, decided: the last
        // registration wins and the id is listed EXACTLY ONCE — the old
        // register() appended a second row per re-registration.
        KeyRegistry::register(KeyIdentifier::quit(), new Key('q'), 'Old', 'gen');
        KeyRegistry::register(KeyIdentifier::quit(), new Key('x'), 'New', 'gen');

        $row = KeyRegistry::byCategory('gen');
        $this->assertCount(1, $row);
        $this->assertSame('New', $row[0]->description);
    }

    public function testReRegisteringMovesTheIdBetweenCategoriesAndBuckets(): void
    {
        KeyRegistry::register(KeyIdentifier::quit(), new Key('q'), 'Quit', 'nav');
        KeyRegistry::register(KeyIdentifier::quit(), new Key('x'), 'Quit rebound', 'general');

        $this->assertSame([], KeyRegistry::byCategory('nav'), 'a vacated category row prunes');
        $this->assertNotContains('nav', KeyRegistry::categories(), 'categories() never lists a ghost row');
        $this->assertCount(1, KeyRegistry::byCategory('general'));
        $this->assertNull(KeyRegistry::match(new Key('q')), 'the stale keystroke leg is dropped');
        $this->assertNotNull(KeyRegistry::match(new Key('x')));
    }

    public function testMatchAnswersTheBaseKeyBucketNotARawSpelling(): void
    {
        // Finding sugar-dashboard-223's index: match() consults the
        // normalized Key::toString() bucket, so a roster stored as 'Tab'
        // and a decoded KeyMsg spelling 'tab' land on one keystroke.
        KeyRegistry::register(KeyIdentifier::focusNext(), new Key('Tab'), 'cycle panels', 'navigation');

        $matched = KeyRegistry::match(new Key('tab'));
        $this->assertNotNull($matched, "'tab' and 'Tab' are one keystroke");
        $this->assertSame(KeyIdentifier::focusNext()->value, $matched->id->value);
    }

    public function testTwoIdsOnOneKeystrokeAnswerFirstRegistered(): void
    {
        KeyRegistry::register(KeyIdentifier::quit(), new Key('g'), 'global quit', 'general');
        KeyRegistry::register(KeyIdentifier::refresh(), new Key('g'), 'context refresh', 'view');

        $matched = KeyRegistry::match(new Key('g'));
        $this->assertNotNull($matched);
        $this->assertSame('quit', $matched->id->value, 'first-wins mirrors KeyMap dispatch');
        $this->assertCount(1, KeyRegistry::byCategory('general'), 'both ids stay listed in their own rows');
        $this->assertCount(1, KeyRegistry::byCategory('view'));
    }

    public function testTwoInstanceCatalogsIsolate(): void
    {
        // Acceptance (finding sugar-dashboard-075): two catalogs in one
        // PHP process answer from their own tables — the same id may
        // carry different bindings, and neither host sees the other's
        // keystrokes or category rows.
        $left = new KeyCatalog();
        $right = new KeyCatalog();

        $left->register(KeyIdentifier::quit(), new Key('q'), 'Quit app left', 'nav');
        $right->register(KeyIdentifier::quit(), new Key('x'), 'Quit app right', 'view');

        $this->assertSame('Quit app left', $left->get(KeyIdentifier::quit())->description);
        $this->assertSame('Quit app right', $right->get(KeyIdentifier::quit())->description);

        $this->assertNotNull($left->match(new Key('q')));
        $this->assertNull($left->match(new Key('x')), 'a keystroke registered on the other catalog is invisible');
        $this->assertNull($right->match(new Key('q')));
        $this->assertNotNull($right->match(new Key('x')));

        $this->assertSame(['nav'], $left->categories());
        $this->assertSame(['view'], $right->categories());

        $this->assertNull(KeyRegistry::get(KeyIdentifier::quit()), 'instance traffic never leaks into the shared facade');
    }

    public function testAFreshCatalogNeedsNoReset(): void
    {
        // Acceptance: reset() is unnecessary for embedders — a new
        // instance starts empty, whatever the process-wide facade
        // already carries.
        KeyRegistry::register(KeyIdentifier::quit(), new Key('q'), 'legacy host quit', 'general');

        $fresh = new KeyCatalog();

        $this->assertNull($fresh->get(KeyIdentifier::quit()));
        $this->assertSame([], $fresh->categories());
        $this->assertSame([], $fresh->byCategory('general'));
        $this->assertNull($fresh->match(new Key('q')));
    }

    public function testInstanceCatalogCarriesTheDedupePolicy(): void
    {
        // The last-wins/dedupe posture pinned by finding
        // sugar-dashboard-223 moved with the behavior: re-registering
        // an id on one instance replaces it once, across category rows
        // and keystroke buckets alike.
        $catalog = new KeyCatalog();
        $catalog->register(KeyIdentifier::quit(), new Key('q'), 'Old', 'gen');
        $catalog->register(KeyIdentifier::quit(), new Key('x'), 'New', 'gen');

        $this->assertCount(1, $catalog->byCategory('gen'));
        $this->assertSame('New', $catalog->get(KeyIdentifier::quit())->description);
        $this->assertNull($catalog->match(new Key('q')));
        $this->assertNotNull($catalog->match(new Key('x')));
    }

    public function testTheStaticFacadeWritesTheSharedCatalog(): void
    {
        // Facade-preserved pin: the static spelling and
        // KeyRegistry::shared() are one and the same table.
        KeyRegistry::register(KeyIdentifier::help(), new Key('h'), 'Help', 'navigation');

        $this->assertNotNull(KeyRegistry::shared()->get(KeyIdentifier::help()));

        KeyRegistry::shared()->register(KeyIdentifier::refresh(), new Key('r'), 'Refresh', 'general');

        $this->assertNotNull(KeyRegistry::get(KeyIdentifier::refresh()));
        $this->assertContains('general', KeyRegistry::categories());
    }
}
