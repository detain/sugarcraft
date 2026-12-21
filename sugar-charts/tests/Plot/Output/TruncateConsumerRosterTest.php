<?php

declare(strict_types=1);

namespace SugarCraft\Charts\Tests\Plot\Output;

use PHPUnit\Framework\TestCase;

/**
 * Census-pin for the `Output\Truncate` docblock (seat sugar-charts-STEP-101).
 *
 * The class advertised itself as the canonical cut for "every renderer that
 * must fit a string into a cell budget" while exactly one renderer — `Bar` —
 * imported it, and the other two label owners (`HeatMapChart`, `Funnel`)
 * still hand-rolled a `sprintf('%-Ns')` byte pad over an `mb_substr`
 * codepoint cut. A prose roster nobody could falsify is what let that stand.
 *
 * So the docblock now names its consumers, and this test re-derives the real
 * `use ... Plot\Output\Truncate` census from `src/` and fails if the two
 * diverge — in either direction: a chart that quietly stops routing through
 * the canonical, or a docblock that claims a name the code never imported.
 */
final class TruncateConsumerRosterTest extends TestCase
{
    /**
     * The classes the Truncate docblock advertises. Keep this and the
     * docblock sentence in step or one of the two legs goes red.
     *
     * @var list<string>
     */
    private const ROSTER = ['Bar', 'Funnel', 'HeatMapChart'];

    private const IMPORT_RE = '/^use\s+SugarCraft\\\\Charts\\\\Plot\\\\Output\\\\Truncate;/m';

    private const BYTE_PAD_RE = '/sprintf\(\s*["\']%-?\d+s/';

    private static function libRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * Every `src/` file that imports the canonical, as short class names.
     *
     * @return list<string> sorted
     */
    private static function census(): array
    {
        $walker = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::libRoot() . '/src', \FilesystemIterator::SKIP_DOTS),
        );

        $found = [];
        foreach ($walker as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            // the canonical is not one of its own consumers
            if (str_ends_with($file->getPathname(), '/Plot/Output/Truncate.php')) {
                continue;
            }
            if (preg_match(self::IMPORT_RE, (string) file_get_contents($file->getPathname())) === 1) {
                $found[] = $file->getBasename('.php');
            }
        }

        sort($found);

        return $found;
    }

    public function testImportCensusMatchesTheAdvertisedRoster(): void
    {
        $expected = self::ROSTER;
        sort($expected);

        $this->assertSame(
            $expected,
            self::census(),
            'the Output\Truncate import census diverged from the roster the docblock advertises'
        );
    }

    public function testDocblockNamesExactlyTheRoster(): void
    {
        $doc = (string) file_get_contents(self::libRoot() . '/src/Plot/Output/Truncate.php');

        foreach (self::ROSTER as $class) {
            $this->assertStringContainsString(
                '`' . $class . '`',
                $doc,
                "the Truncate docblock lost {$class} from its consumer roster"
            );
        }

        // The unprovable blanket claim must not come back: it is what this
        // seat exists to retire.
        $this->assertStringNotContainsString(
            'Every renderer that must fit a string into a cell budget routes here',
            $doc,
            'Truncate must advertise a falsifiable roster, not a universal claim'
        );
    }

    /**
     * A consumer must not smuggle a byte-padded label slot back in beside
     * its canonical cut.
     */
    public function testConsumersCarryNoHandRolledBytePadSlot(): void
    {
        foreach (self::ROSTER as $class) {
            $src = (string) file_get_contents(self::libRoot() . '/src/Plot/Chart/' . $class . '.php');
            $this->assertDoesNotMatchRegularExpression(
                self::BYTE_PAD_RE,
                $src,
                "{$class} went back to a sprintf('%-Ns') byte pad for a label slot"
            );
        }
    }
}
