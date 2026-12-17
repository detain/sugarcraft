<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Layout;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Layout\FocusManager;
use SugarCraft\Dashboard\State\Persistence;
use SugarCraft\Focus\FocusRing;

/**
 * Characterization net for {@see FocusManager}.
 *
 * Written BEFORE recomposing FocusManager onto an internal sugar-focus
 * {@see FocusRing}: these tests pin the pre-existing wrap-around traversal and
 * persistence behavior so the recompose can be proven byte-for-byte identical.
 * The single structural test ({@see testTraversalIsBackedByFocusRing}) is the
 * load-bearing "the dedup is real" assertion — it fails if the delegation to
 * FocusRing is reverted, while every behavioral test stays green either way.
 */
final class FocusManagerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/sugar-dashboard-focusmanager-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        // The old shape globbed `/*`, which is blind to dotfiles — and the
        // atomic writer leaves a contentless `.<basename>.lock` sidecar beside
        // every persisted file (sugar-core AtomicJsonFile: the lock is
        // deliberately never unlinked, because unlinking a lock races a writer
        // blocked on the old inode). The sidecar survived the dotfile-blind
        // sweep, the @-silenced rmdir then failed on the non-empty dir, and one
        // littered sandbox per persisting test method accumulated in /tmp on
        // every run (finding 089). scandir sees dotfiles; this is the sibling
        // removeStateSandbox idiom (StackedGridTest, BoxerTest). The final
        // assertion is the residue-zero pin: neuter the dotfile sweep and every
        // persisting test below reddens here.
        if (is_dir($this->tmpDir)) {
            foreach ((array) scandir($this->tmpDir) as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    @unlink($this->tmpDir . '/' . $entry);
                }
            }
            @rmdir($this->tmpDir);
        }
        $this->assertDirectoryDoesNotExist(
            $this->tmpDir,
            'test-sandbox teardown must leave zero /tmp residue (finding 089)',
        );
    }

    /**
     * Run $call under the house capture pattern (canonical sugar-overlay
     * VeilTest deprecation pin — PHPUnit 10.5 has no expectWarning()) and
     * return [$result, $messages], so a refusal under test does not trip
     * failOnWarning while its notice stays assertable. Other severities fall
     * through to PHPUnit's own handler untouched.
     *
     * @param \Closure(): mixed $call
     * @return array{mixed, list<string>}
     */
    private function announce(\Closure $call): array
    {
        $raised = [];
        set_error_handler(static function (int $severity, string $message) use (&$raised): bool {
            if ($severity === \E_USER_WARNING) {
                $raised[] = $message;

                return true;
            }

            return false;
        });

        try {
            $result = $call();
        } finally {
            restore_error_handler();
        }

        return [$result, $raised];
    }

    /** A manager whose traversal set is [root, a, b, c] in registration order. */
    private function withPanels(): FocusManager
    {
        return (new FocusManager('root'))
            ->register('a')
            ->register('b')
            ->register('c');
    }

    // ═══════════════════════════════════════════════════════════════
    // Initial state
    // ═══════════════════════════════════════════════════════════════

    public function testInitialFocusedIdIsNull(): void
    {
        $fm = new FocusManager('root');
        $this->assertNull($fm->focusedId());
    }

    public function testInitialRootIsNotFocusedDespiteBeingRegistered(): void
    {
        // Constructor seeds focusMap[root]=true but leaves focusedId null, so
        // isFocused() — which requires focusedId to match — is false at start.
        $fm = new FocusManager('root');
        $this->assertFalse($fm->isFocused('root'));
    }

    // ═══════════════════════════════════════════════════════════════
    // focus() / blur() / isFocused() / getFocusedId()
    // ═══════════════════════════════════════════════════════════════

    public function testFocusSetsFocusedIdAndIsFocused(): void
    {
        $fm = (new FocusManager('root'))->focus('root');
        $this->assertSame('root', $fm->focusedId());
        $this->assertTrue($fm->isFocused('root'));
    }

    public function testFocusReturnsNewInstanceLeavingOriginalUntouched(): void
    {
        $original = new FocusManager('root');
        $focused = $original->focus('root');
        $this->assertNotSame($original, $focused);
        $this->assertNull($original->focusedId());
    }

    public function testFocusCoercesIntId(): void
    {
        $fm = (new FocusManager('root'))->register(42)->focus(42);
        $this->assertSame('42', $fm->focusedId());
        $this->assertTrue($fm->isFocused('42'));
    }

    public function testIntIdRoundTripsThroughBlurAndIsFocused(): void
    {
        // Finding 073: focus()/register() accepted string|int while blur() and
        // isFocused() were string-only, so under strict_types the int half of
        // the vocabulary could be focused INTO but never OUT of — blur(7) died
        // at the door with a TypeError before reaching its own cast. The whole
        // pair must round-trip on int ids, and the string spelling must see the
        // same slot (ids are normalised at the door, not per method).
        $fm = (new FocusManager('root'))->register(7)->focus(7);
        $this->assertSame('7', $fm->focusedId());
        $this->assertTrue($fm->isFocused(7));
        $this->assertTrue($fm->isFocused('7'));

        $blurred = $fm->blur(7);
        $this->assertNull($blurred->focusedId());
        $this->assertFalse($blurred->isFocused(7));

        // The string spelling blurs the int-registered slot just as well.
        $viaString = $fm->blur('7');
        $this->assertNull($viaString->focusedId());
    }

    public function testBlurClearsFocusWhenBlurringTheFocusedId(): void
    {
        // register('a') was missing from this fixture: 'a' could never be
        // focused through the finding-127 registration door, so the old pair
        // of silent no-ops passed vacuously (focusedId was already null).
        // With the refusal now announcing itself (finding 219) the vacuity is
        // unhidden — register first so this tests its name: blurring THE
        // focused id.
        $fm = (new FocusManager('root'))->register('a')->focus('a')->blur('a');
        $this->assertNull($fm->focusedId());
        $this->assertFalse($fm->isFocused('a'));
    }

    public function testBlurOfAnotherIdLeavesFocusIntact(): void
    {
        $fm = (new FocusManager('root'))->register('a')->focus('a')->blur('root');
        $this->assertSame('a', $fm->focusedId());
        $this->assertTrue($fm->isFocused('a'));
    }

    public function testIsFocusedRequiresBothFocusedIdAndMapTrue(): void
    {
        // Focusing 'a' then 'b' leaves 'a' in the map as true but no longer the
        // focused id: isFocused('a') must be false.
        $fm = (new FocusManager('root'))->register('a')->register('b')->focus('a')->focus('b');
        $this->assertTrue($fm->isFocused('b'));
        $this->assertFalse($fm->isFocused('a'));
    }

    // ═══════════════════════════════════════════════════════════════
    // register() / unregister()
    // ═══════════════════════════════════════════════════════════════

    public function testRegisterExistingIdIsANoOpReturningSameInstance(): void
    {
        $fm = (new FocusManager('root'))->register('a');
        $this->assertSame($fm, $fm->register('a'));
    }

    public function testRegisterDoesNotChangeFocusedId(): void
    {
        $fm = (new FocusManager('root'))->focus('root')->register('a');
        $this->assertSame('root', $fm->focusedId());
    }

    public function testUnregisterFocusedIdClearsFocus(): void
    {
        $fm = (new FocusManager('root'))->register('a')->focus('a')->unregister('a');
        $this->assertNull($fm->focusedId());
    }

    public function testUnregisterNonFocusedIdLeavesFocusIntact(): void
    {
        $fm = (new FocusManager('root'))->register('a')->focus('root')->unregister('a');
        $this->assertSame('root', $fm->focusedId());
    }

    // ═══════════════════════════════════════════════════════════════
    // focusNext() wrap-around (traversal set [root, a, b, c])
    // ═══════════════════════════════════════════════════════════════

    public function testFocusNextFromNullFocusesFirstRegistered(): void
    {
        $fm = $this->withPanels()->focusNext();
        $this->assertSame('root', $fm->focusedId());
    }

    public function testFocusNextAdvancesThroughRegistrationOrder(): void
    {
        $fm = $this->withPanels()->focus('root');
        $fm = $fm->focusNext();
        $this->assertSame('a', $fm->focusedId());
        $fm = $fm->focusNext();
        $this->assertSame('b', $fm->focusedId());
        $fm = $fm->focusNext();
        $this->assertSame('c', $fm->focusedId());
    }

    public function testFocusNextWrapsPastTheEnd(): void
    {
        $fm = $this->withPanels()->focus('c')->focusNext();
        $this->assertSame('root', $fm->focusedId());
    }

    public function testFocusNextOnSingleElementStaysOnIt(): void
    {
        $fm = (new FocusManager('root'))->focus('root')->focusNext();
        $this->assertSame('root', $fm->focusedId());
    }

    public function testFocusNextFromNullOnSingleElementFocusesIt(): void
    {
        $fm = (new FocusManager('root'))->focusNext();
        $this->assertSame('root', $fm->focusedId());
    }

    // ═══════════════════════════════════════════════════════════════
    // focusPrevious() wrap-around
    // ═══════════════════════════════════════════════════════════════

    public function testFocusPreviousFromNullFocusesLastRegistered(): void
    {
        $fm = $this->withPanels()->focusPrevious();
        $this->assertSame('c', $fm->focusedId());
    }

    public function testFocusPreviousStepsBackwards(): void
    {
        $fm = $this->withPanels()->focus('b');
        $fm = $fm->focusPrevious();
        $this->assertSame('a', $fm->focusedId());
        $fm = $fm->focusPrevious();
        $this->assertSame('root', $fm->focusedId());
    }

    public function testFocusPreviousWrapsPastTheStart(): void
    {
        $fm = $this->withPanels()->focus('root')->focusPrevious();
        $this->assertSame('c', $fm->focusedId());
    }

    public function testFocusPreviousOnSingleElementStaysOnIt(): void
    {
        $fm = (new FocusManager('root'))->focus('root')->focusPrevious();
        $this->assertSame('root', $fm->focusedId());
    }

    // ═══════════════════════════════════════════════════════════════
    // Traversal with an empty set (root unregistered)
    // ═══════════════════════════════════════════════════════════════

    public function testFocusNextOnEmptySetIsANoOp(): void
    {
        $fm = (new FocusManager('root'))->unregister('root');
        $next = $fm->focusNext();
        $this->assertNull($next->focusedId());
    }

    public function testFocusPreviousOnEmptySetIsANoOp(): void
    {
        $fm = (new FocusManager('root'))->unregister('root');
        $prev = $fm->focusPrevious();
        $this->assertNull($prev->focusedId());
    }

    // ═══════════════════════════════════════════════════════════════
    // Registration is the only door to the traversal set (finding 127)
    // — DISCLOSED contract flip: this file once pinned that focus()/
    // blur() on unregistered ids EXTENDED the set; that WAS the bug.
    // ═══════════════════════════════════════════════════════════════

    public function testFocusOnUnregisteredIdIsRefused(): void
    {
        $fm = (new FocusManager('root'))->register('a');
        [$after, $raised] = $this->announce(fn (): FocusManager => $fm->focus('x'));
        $this->assertSame($fm, $after, 'focus() must not move state for an unregistered id');
        $this->assertNull($after->focusedId(), 'a refused focus leaves the slot empty, never names a phantom');
        // Finding 219: the refusal is no longer silent — it names the id and
        // the door that was missed.
        $this->assertCount(1, $raised, 'the focus refusal announces itself on the live path');
        $this->assertStringContainsString("'x' is not a registered panel", $raised[0]);
        $this->assertStringContainsString("register('x')", $raised[0], 'the notice names the door that was missed');
        // The traversal set never learned about 'x': Tab walks root -> a -> root.
        $walk = $after->focusNext()->focusNext()->focusNext();
        $this->assertSame('root', $walk->focusedId());
    }

    public function testNegativeNumericFocusCannotMintAPhantomSlot(): void
    {
        $fm = (new FocusManager('root'))->register('a');
        [$same, $raised] = $this->announce(fn (): FocusManager => $fm->focus(-1));
        $this->assertSame($fm, $same, 'focus(-1) must be refused, not stored as the id "-1"');
        $this->assertNull($fm->focusedId());
        $this->assertCount(1, $raised, 'the refused int id announces itself too');
        $this->assertStringContainsString("'-1'", $raised[0], 'the notice carries the normalised spelling');
        // And the ring never grew: only root and 'a' exist.
        $probe = $fm->focusNext()->focusNext()->focusNext();
        $this->assertSame('root', $probe->focusedId());
    }

    public function testBlurOnUnregisteredIdIsANoOp(): void
    {
        $fm = (new FocusManager('root'))->register('a');
        [$same, $raised] = $this->announce(fn (): FocusManager => $fm->blur('y'));
        $this->assertSame($fm, $same, 'blur must never seed a ghost tab-stop');
        $this->assertCount(1, $raised, 'the blur refusal announces itself on the live path (finding 219)');
        $this->assertStringContainsString("'y' is not a registered panel", $raised[0]);
        // The set the old shape grew via blur stays closed: two members means
        // the third Tab lands back on root; a ghost 'y' would land on 'y'.
        $walk = $fm->focusNext()->focusNext()->focusNext();
        $this->assertSame('root', $walk->focusedId());
        $this->assertFalse($walk->isFocused('y'), 'blur must not register anything');
    }

    public function testRegisteredFocusBlurPathsAnnounceNothing(): void
    {
        // The notice is for refusals only: the live registered path — focus,
        // blur, and the traversal wrappers that re-enter focus() with
        // ring-owned ids — must stay silent, or every Tab keypress would
        // scream.
        $fm = $this->withPanels();
        [$focused, $raised] = $this->announce(fn (): FocusManager => $fm->focus('a'));
        $this->assertSame([], $raised, 'a registered focus() stays silent');
        $this->assertSame('a', $focused->focusedId());
        [, $raised] = $this->announce(fn (): FocusManager => $focused->blur('a'));
        $this->assertSame([], $raised, 'a registered blur() stays silent');
        [, $raised] = $this->announce(fn (): FocusManager => $fm->focusNext()->focusPrevious());
        $this->assertSame([], $raised, 'traversal re-enters focus() through registered ids only');
    }

    // ═══════════════════════════════════════════════════════════════
    // Fail-soft restore (finding 127): corrupt state is skipped or
    // repaired with a reason, never a TypeError through init.
    // ═══════════════════════════════════════════════════════════════

    public function testRestoreSkipsCorruptMapEntriesAndReportsReasons(): void
    {
        $persistence = new Persistence();
        $path = $this->tmpDir . '/focus-corrupt.json';
        $persistence->save($path, [
            'focusedId' => 'ghost',
            'focusMap' => ['a' => true, 'b' => 'yes', 'c' => 1],
        ]);

        $restored = (new FocusManager('root'))->restoreState($persistence, $path);

        $notice = $restored->restoreNotice();
        $this->assertNotNull($notice);
        $this->assertStringStartsWith('restore repaired:', $notice);
        $this->assertStringContainsString("entry 'b' is not a bool", $notice);
        $this->assertStringContainsString("entry 'c' is not a bool", $notice);
        $this->assertStringContainsString('focusedId is not a registered panel', $notice);
        $this->assertNull($restored->focusedId(), 'the ghost focusedId must be dropped, not trusted');
        $this->assertFalse($restored->isFocused('a'), 'restored registration is not focus; the double gate holds');
        // Survivors traverse; victims are gone: the set is exactly ['a'].
        $this->assertSame('a', $restored->focusNext()->focusedId());
    }

    public function testRestoreOfUnsupportedVersionSkipsWithHonestNoticeInsteadOfThrowing(): void
    {
        $persistence = new Persistence();
        $path = $this->tmpDir . '/focus-future.json';
        file_put_contents(
            $path,
            (string) json_encode(['version' => 2, 'data' => ['focusedId' => 'a', 'focusMap' => ['a' => true]]])
        );

        $fm = new FocusManager('root');
        $restored = $fm->restoreState($persistence, $path);

        $this->assertSame('restore skipped: Unsupported persistence version: 2', $restored->restoreNotice());
        $this->assertNull($restored->focusedId(), 'the untouched manager keeps its constructor state');
        $this->assertSame('root', $restored->focusNext()->focusedId(), 'root-only ring survives');
    }

    public function testRestoreWithNonArrayFocusMapSkipsCleanly(): void
    {
        $persistence = new Persistence();
        $path = $this->tmpDir . '/focus-shapeless.json';
        $persistence->save($path, ['focusedId' => 'a', 'focusMap' => 'not-an-object']);

        $restored = (new FocusManager('root'))->restoreState($persistence, $path);

        $this->assertStringStartsWith('restore skipped: focusMap is not an object', (string) $restored->restoreNotice());
        $this->assertNull($restored->focusedId());
        $this->assertSame('root', $restored->focusNext()->focusedId());
    }

    // ═══════════════════════════════════════════════════════════════
    // Persistence round-trip
    // ═══════════════════════════════════════════════════════════════

    public function testPersistAndRestoreRoundTrip(): void
    {
        $persistence = new Persistence();
        $path = $this->tmpDir . '/focus.json';

        $saved = $this->withPanels()->focus('b');
        $saved->persistState($persistence, $path);

        $restored = (new FocusManager('root'))->restoreState($persistence, $path);

        $this->assertSame('b', $restored->focusedId());
        $this->assertTrue($restored->isFocused('b'));
    }

    public function testRestorePreservesTraversalOrder(): void
    {
        $persistence = new Persistence();
        $path = $this->tmpDir . '/focus-order.json';

        $this->withPanels()->focus('root')->persistState($persistence, $path);

        $restored = (new FocusManager('root'))->restoreState($persistence, $path);

        $restored = $restored->focusNext();
        $this->assertSame('a', $restored->focusedId());
        $restored = $restored->focusNext();
        $this->assertSame('b', $restored->focusedId());
    }

    public function testRestoreWithNoPersistedStateReturnsSelf(): void
    {
        $persistence = new Persistence();
        $fm = new FocusManager('root');
        $restored = $fm->restoreState($persistence, $this->tmpDir . '/does-not-exist.json');
        $this->assertSame($fm, $restored);
    }

    // ═══════════════════════════════════════════════════════════════
    // Structural: the dedup is real (load-bearing)
    // ═══════════════════════════════════════════════════════════════

    public function testTraversalIsBackedByFocusRing(): void
    {
        // This is the load-bearing "dedup is real" assertion: FocusManager holds
        // an internal sugar-focus FocusRing that owns the ordered traversal set.
        // Reverting the recompose (hand-rolled modulo wrap) drops this property
        // and fails here, while every behavioral test above stays green.
        $fm = $this->withPanels();

        $ringProp = null;
        $ref = new \ReflectionObject($fm);
        foreach ($ref->getProperties() as $prop) {
            $prop->setAccessible(true);
            $value = $prop->getValue($fm);
            if ($value instanceof FocusRing) {
                $ringProp = $value;
                break;
            }
        }

        $this->assertInstanceOf(
            FocusRing::class,
            $ringProp,
            'FocusManager must delegate traversal to an internal SugarCraft\\Focus\\FocusRing',
        );
        // The ring mirrors the registration order that drives traversal.
        $this->assertSame(['root', 'a', 'b', 'c'], $ringProp->ids());
    }
}
