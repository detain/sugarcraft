<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\Util\Color;
use SugarCraft\Dashboard\Components\Card\Badge;
use SugarCraft\Dashboard\Components\Card\BoxDrawing;
use SugarCraft\Dashboard\Components\Card\CTA;
use SugarCraft\Dashboard\Components\Card\Footer;
use SugarCraft\Dashboard\Components\Card\Kbd;
use SugarCraft\Dashboard\Components\Modal\Modal;
use SugarCraft\Dashboard\Components\Nav\Navbar;
use SugarCraft\Dashboard\Layout\Sidebar;

/**
 * Color-wither vocabulary canon (S52 / D17, finding sugar-dashboard-135).
 *
 * The background knob of a component answered to two names across this
 * package: fifteen seats spelled it `withBackgroundColor()`, eight spelled
 * it `withBgColor()`. A chain written against one family broke against the
 * other, which is exactly the trap the border family had already closed —
 * every border-color seat in src/ speaks `withBorderColor()`. This step
 * canonises the background side: `withBackgroundColor()` is the single
 * family member, and `withBgColor()` stays as a dated deprecated shim so a
 * stale consumer's chain still paints.
 *
 * These pins hold four things that a later hand could undo:
 * 1. LIVENESS — the canonical wither reaches the rendered bytes (this
 *    package has a history of color withers that were literal no-ops;
 *    finding sugar-dashboard-034).
 * 2. EQUIVALENCE — the deprecated leg and the canonical leg paint the same
 *    bytes, so BC is real delegation, not a look-alike.
 * 3. NOTICE — the deprecated leg carries the dated docblock naming this
 *    step and finding, and the canonical leg does not.
 * 4. CLOSURE — the census over src/ finds `withBgColor()` declared exactly
 *    in the roster below and nowhere else, and every one of those files
 *    also declares the canonical name. A ninth foreign seat, or a shim
 *    grown back into a second implementation, reddens here.
 */
final class ColorWitherVocabularyTest extends TestCase
{
    private const STEP_ID = 'sugar-dashboard-STEP-52';

    private const FINDING_ID = 'sugar-dashboard-135';

    /** The one color every leg of every seat is painted with. */
    private const COLOR = '#123456';

    /**
     * The eight seats that used to answer to a `withBgColor()` second name,
     * each with a fixture reaching a rendered surface.
     *
     * @return array<string, array{0: string, 1: class-string, 2: callable(): object}>
     */
    public static function seats(): array
    {
        return [
            'Modal' => ['Modal', Modal::class, static fn (): object => Modal::new('content')],
            'Badge' => ['Badge', Badge::class, static fn (): object => Badge::new('Label')],
            'Footer' => ['Footer', Footer::class, static fn (): object => Footer::new('Hello World')],
            'Kbd' => ['Kbd', Kbd::class, static fn (): object => Kbd::single('A')],
            'BoxDrawing' => ['BoxDrawing', BoxDrawing::class, static fn (): object => BoxDrawing::new('Title')],
            'CTA' => ['CTA', CTA::class, static fn (): object => CTA::new('Get Started')],
            'Navbar' => ['Navbar', Navbar::class, static fn (): object => Navbar::new()],
            'Sidebar' => ['Sidebar', Sidebar::class, static fn (): object => Sidebar::new()],
        ];
    }

    #[DataProvider('seats')]
    public function testCanonicalWitherReachesTheBytes(string $label, string $fqcn, callable $fixture): void
    {
        $this->assertTrue(
            method_exists($fqcn, 'withBackgroundColor'),
            "{$label} lost the canonical withBackgroundColor() member of the color family",
        );

        $plain = $fixture()->render();
        $painted = self::paint($fixture(), 'withBackgroundColor');

        $this->assertNotSame('', $painted, "{$label} rendered empty — the pins below would compare vacuums");
        $this->assertNotSame(
            $plain,
            $painted,
            "{$label}::withBackgroundColor() is a no-op: the color never reaches the paint",
        );
    }

    #[DataProvider('seats')]
    public function testDeprecatedLegPaintsTheSameBytes(string $label, string $fqcn, callable $fixture): void
    {
        $this->assertTrue(method_exists($fqcn, 'withBgColor'), "{$label} dropped the BC leg inside its window");

        self::assertSame(
            self::paint($fixture(), 'withBackgroundColor'),
            self::paint($fixture(), 'withBgColor'),
            "{$label}::withBgColor() no longer paints what withBackgroundColor() paints",
        );
    }

    #[DataProvider('seats')]
    public function testDeprecatedLegCarriesTheDatedBcNotice(string $label, string $fqcn): void
    {
        $doc = (string) (new \ReflectionMethod($fqcn, 'withBgColor'))->getDocComment();

        foreach (['@deprecated', self::STEP_ID, self::FINDING_ID, 'withBackgroundColor'] as $needle) {
            $this->assertStringContainsString(
                $needle,
                $doc,
                "{$label}::withBgColor() BC notice no longer names {$needle}",
            );
        }

        // The canon must not be deprecated itself, or the family has no
        // destination for callers the notice sends away.
        $canonicalDoc = (string) (new \ReflectionMethod($fqcn, 'withBackgroundColor'))->getDocComment();
        $this->assertStringNotContainsString(
            '@deprecated',
            $canonicalDoc,
            "{$label}::withBackgroundColor() must be the surviving name, not a second deprecated leg",
        );
    }

    #[DataProvider('seats')]
    public function testDeprecatedLegIsPureDelegation(string $label, string $fqcn): void
    {
        $method = new \ReflectionMethod($fqcn, 'withBgColor');
        $file = (string) $method->getFileName();
        $lines = file($file);
        $body = implode('', array_slice(
            (array) $lines,
            (int) $method->getStartLine(),
            (int) $method->getEndLine() - (int) $method->getStartLine(),
        ));

        $this->assertStringContainsString(
            '$this->withBackgroundColor(',
            $body,
            "{$label}::withBgColor() must delegate, not re-implement",
        );
        $this->assertDoesNotMatchRegularExpression(
            '/new (self|static)\(/',
            $body,
            "{$label}::withBgColor() grew a second implementation — the double-name fork this step closed",
        );
    }

    public function testTheSrcCensusFindsTheForeignSpellingNowhereButTheRoster(): void
    {
        $roster = [];
        foreach (self::seats() as [$label, $fqcn]) {
            $file = (new \ReflectionClass($fqcn))->getFileName();
            $this->assertNotFalse($file, "{$label} does not resolve to a source file");
            $roster[realpath($file)] = $label;
        }

        $declared = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS),
        );
        /** @var \SplFileInfo $entry */
        foreach ($iterator as $entry) {
            if ($entry->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($entry->getPathname());
            if (preg_match_all('/function withBgColor\(/', $source) === 0) {
                continue;
            }
            $declared[realpath($entry->getPathname())] = $entry->getFilename();
            $this->assertMatchesRegularExpression(
                '/function withBackgroundColor\(/',
                $source,
                $entry->getFilename() . ' declares the alias without the canonical name beside it',
            );
        }

        $this->assertSame(
            array_keys($roster),
            array_keys($declared),
            'a withBgColor() seat outside the deprecated roster is back — the canon is one family',
        );
    }

    /**
     * Paint one fixture through one spelling of the background wither and
     * return the raw bytes, so the two legs are compared on identical input.
     */
    private static function paint(object $component, string $wither): string
    {
        return (string) $component->{$wither}(Color::hex(self::COLOR))->render();
    }
}
