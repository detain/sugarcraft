<?php

declare(strict_types=1);

namespace SugarCraft\Dashboard\Tests\Components\Feedback;

use PHPUnit\Framework\TestCase;
use SugarCraft\Dashboard\Components\Feedback\Alert;
use SugarCraft\Dashboard\Components\Feedback\InlineAlert;

/**
 * Façade-law smoke test for the dated alias: sugar-dashboard-040 renamed
 * the inline feedback alert to {@see InlineAlert} and left {@see Alert} as
 * a deprecated class_alias, so the word "Alert" no longer carries three
 * concepts in this package. Per the project's façade law this file pins
 * ONLY the alias resolution — the surface itself is covered by
 * InlineAlertTest, and copying it under the old name would re-test
 * identical code.
 */
final class AlertAliasTest extends TestCase
{
    public function testAliasResolvesToTheRenamedClass(): void
    {
        // The alias is the same class entry, not a look-alike: an alert
        // built through the old name IS an InlineAlert, and get_class
        // reports the canonical name whoever constructed it.
        $alert = Alert::new('via the old name');

        self::assertInstanceOf(InlineAlert::class, $alert);
        self::assertSame(InlineAlert::class, get_class($alert));
    }

    public function testAliasCarriesTheSeverityConstants(): void
    {
        // Consumers that spelled Alert::Info/::Success/::Warning/::Error
        // keep their values: class_alias shares the constant table, so a
        // respelling on one side reddens here instead of silently forking
        // the severity vocabulary STEP-53 unified.
        self::assertSame(InlineAlert::Info, Alert::Info);
        self::assertSame(InlineAlert::Success, Alert::Success);
        self::assertSame(InlineAlert::Warning, Alert::Warning);
        self::assertSame(InlineAlert::Error, Alert::Error);
    }

    public function testPresetsAndWithersReachThroughTheAlias(): void
    {
        // The preset factories and the immutable withers are the same
        // methods, so a stale consumer's chain keeps working and still
        // hands back the canonical type at every step.
        $alert = Alert::error('disk full')->withTitle('Storage');

        self::assertSame(InlineAlert::class, get_class($alert));
        self::assertSame(InlineAlert::Error, $alert->level()->value);
        self::assertSame(InlineAlert::class, get_class($alert->withMessage('edited')));
    }

    public function testOldNameStillAutoloads(): void
    {
        // The shim file must stay loadable by string too: a host that
        // type-names the old symbol in config or a DI container resolves
        // it to the renamed class rather than dying "class not found".
        $old = 'SugarCraft\Dashboard\Components\Feedback\Alert';

        self::assertTrue(class_exists($old));
        // Reflection reports the class entry behind the alias, which is the
        // renamed type — the proof the two names are one class, not a
        // subclass or a copy.
        self::assertSame(InlineAlert::class, (new \ReflectionClass($old))->getName());
    }
}
