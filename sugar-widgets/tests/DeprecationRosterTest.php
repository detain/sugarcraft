<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Census of the deprecated-but-live pile in sugar-widgets/src.
 *
 * Dated 2026-12-21 (sugar-widgets-030, plan step SW-W11). Every
 * `@deprecated` annotation in src/ marks a member the 2.0 purge sweep must
 * remove; the roster below IS that sweep list, each row naming the canonical
 * spelling callers move to. This is the fail-closed guard the finding asked
 * for, bidirectional after the class_alias census precedent in
 * {@see AliasesTest::testProviderIsExactlyTheAliasSitesInSrc()}:
 *
 *  - deprecate a member without rostering it → src/ has a site the roster
 *    lacks → RED;
 *  - the 2.0 sweep removes a member without dropping its roster row (or
 *    drops a row whose member is still live) → RED.
 *
 * The shim files (the two TickMsg renames and `Key\Help`) carry their
 * annotation at file level, so they enter the census as `::class_alias`
 * rows; AliasesTest stays the authority on what each alias resolves to.
 *
 * Era note: the finding's headline count ("13-method pile", Help 8 +
 * Binding 5) missed Help::update(), Paginator::setTotalPages() and
 * OptionRow::render(), already annotated at audit time. This roster is the
 * true 20-site census at its tip, and SW-W10's two Timer members are in it as
 * the seat requires; SW-W08's `Key\Help` -> `Key\HelpRow` shim
 * (sugar-widgets-026) joins it as the 21st site.
 */
final class DeprecationRosterTest extends TestCase
{
    /** Purge release for every rostered member. */
    public const PURGE_VERSION = '2.0';

    /**
     * The roster: `src/<Namespace Path>::<member>` (member `class_alias` for
     * a file-level shim) => the canonical spelling to move to.
     *
     * @return array<string, string>
     */
    public static function roster(): array
    {
        return [
            // src/Help/Help.php — the W-08 verb zoo + the get/set aliases.
            'Help\Help::getStyles'            => 'the promoted readonly styles property',
            'Help\Help::showAll'              => 'withShowAll()',
            'Help\Help::width'                => 'withWidth()',
            'Help\Help::getWidth'             => 'the promoted readonly maxWidth property',
            'Help\Help::styles'               => 'withStyles()',
            'Help\Help::separator'            => 'withSeparator()',
            'Help\Help::ellipsis'             => 'withEllipsis()',
            'Help\Help::fullSeparator'        => 'withFullSeparator()',
            'Help\Help::update'               => 'updateWithBinding()',
            // src/Key/Binding.php — the old factory + the set-prefixed aliases.
            'Key\Binding::__construct'        => 'Binding::new()',
            'Key\Binding::withDisabled'       => 'Binding::new($keys, $help, disabled: true)',
            'Key\Binding::setKeys'            => 'withKeys()',
            'Key\Binding::setHelp'            => 'withHelp()',
            'Key\Binding::setEnabled'         => 'withEnabled()',
            // src/Timer/Timer.php — SW-W10 (sugar-widgets-029).
            'Timer\Timer::interval'           => 'the promoted readonly interval property',
            'Timer\Timer::timeout'            => 'remaining()',
            // One-offs elsewhere in src/ the audit-era count left out.
            'Paginator\Paginator::setTotalPages' => 'withTotalPages()',
            'Menu\OptionRow::render'          => 'renderRow()',
            // src/{Stopwatch,Timer}/TickMsg.php — W-11 (sugar-widgets-013).
            'Stopwatch\TickMsg::class_alias'  => 'StopwatchTick',
            'Timer\TickMsg::class_alias'      => 'TimerTick',
            // src/Key/Help.php — W-08 (sugar-widgets-026).
            'Key\Help::class_alias'           => 'HelpRow',
        ];
    }

    /**
     * Fail-closed census (sugar-widgets-030): the roster keys must EXACTLY
     * match every `@deprecated` site in src/ — a new annotation without a
     * row, or a row whose annotation was swept, fails here at test time
     * rather than in review.
     */
    public function testRosterIsExactlyTheDeprecatedSitesInSrc(): void
    {
        $actual = \array_keys(self::scanSrc());
        $expected = \array_keys(self::roster());
        \sort($actual);
        \sort($expected);

        $this->assertSame(
            $expected,
            $actual,
            'the DeprecationRosterTest roster must be exhaustive over the @deprecated sites in src/ '
                . '(both directions): a new @deprecated needs a roster row naming its replacement, '
                . 'and the ' . self::PURGE_VERSION . ' purge must delete the row with the member '
                . '(sugar-widgets-030).',
        );
    }

    /**
     * Roster → tree: every row must still be live and still annotated, with
     * the failure naming the row. A row whose member vanished without the
     * sweep editing the roster, or whose @deprecated was quietly dropped,
     * fails here rather than silently shrinking the census.
     */
    public function testEveryRosteredMemberIsLiveAndStillAnnotated(): void
    {
        foreach (self::roster() as $key => $replacement) {
            [$rel, $member] = \explode('::', $key);
            if ($member === 'class_alias') {
                $src = (string) \file_get_contents(\dirname(__DIR__) . '/src/' . \str_replace('\\', '/', $rel) . '.php');
                $this->assertStringContainsString(
                    'class_alias(',
                    $src,
                    "{$key}: the shim call is gone — drop this roster row in the same sweep (its replacement is {$replacement}).",
                );
                $this->assertStringContainsString(
                    '@deprecated',
                    $src,
                    "{$key}: the file-level shim lost its @deprecated annotation.",
                );

                continue;
            }

            $fqn = 'SugarCraft\\Widgets\\' . $rel;
            $this->assertTrue(
                \class_exists($fqn),
                "{$key}: class {$fqn} no longer exists — drop this roster row in the same sweep (its replacement is {$replacement}).",
            );
            $this->assertTrue(
                \method_exists($fqn, $member),
                "{$key}: the member is gone — drop this roster row in the same sweep (its replacement is {$replacement}).",
            );
            $doc = (string) (new \ReflectionMethod($fqn, $member))->getDocComment();
            $this->assertStringContainsString(
                '@deprecated',
                $doc,
                "{$key}: the annotation was removed while the member stayed — if that was deliberate, move the roster row with it.",
            );
        }
    }

    /**
     * Tree → roster: scan src/ for `@deprecated` tags and key each one by
     * `<Namespace Path>::<member>`. The member is taken from the first code
     * line (non-comment) after the tag — a `function` declaration, or the
     * `class_alias()` call of a file-level shim. A tag the scanner cannot
     * attribute surfaces as an `<unattributed>` key and cannot pass silently.
     *
     * @return array<string, true>
     */
    private static function scanSrc(): array
    {
        $srcRoot = \dirname(__DIR__) . '/src';
        $found = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcRoot));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $rel = \str_replace('/', '\\', (string) \substr((string) $file->getRealPath(), \strlen($srcRoot) + 1, -4));
            $lines = \file((string) $file->getPathname());
            foreach ($lines as $i => $line) {
                if (\strpos((string) $line, '@deprecated') === false) {
                    continue;
                }
                $key = $rel . '::<unattributed>';
                foreach (\array_slice($lines, $i + 1) as $after) {
                    $t = \trim((string) $after);
                    if ($t === '' || $t[0] === '*' || \strpos($t, '//') === 0 || \strpos($t, '/*') === 0) {
                        continue;
                    }
                    if (\preg_match('/\bfunction\s+([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $t, $m) === 1) {
                        $key = $rel . '::' . $m[1];
                    } elseif (\strpos($t, 'class_alias(') !== false) {
                        $key = $rel . '::class_alias';
                    }
                    break;
                }
                $found[$key] = true;
            }
        }

        return $found;
    }
}
