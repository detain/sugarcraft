<?php

declare(strict_types=1);

namespace SugarCraft\Mouse\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Mouse\MouseAction;
use SugarCraft\Mouse\PrimitiveAction;

/**
 * Façade-law smoke test for the dated alias: sugar-mouse-009 renamed the
 * primitive action enum to {@see PrimitiveAction} and left
 * {@see MouseAction} as a deprecated class_alias. Per the project's façade
 * law this file pins ONLY the alias resolution — the behavior itself is
 * covered by the PrimitiveAction-facing suites (MouseEventTest et al.),
 * and copying them under the old name would re-test identical code.
 */
final class MouseActionAliasTest extends TestCase
{
    public function testAliasResolvesToTheRenamedEnum(): void
    {
        // The alias is the same type, not a look-alike: an enum case
        // reached through the old name IS the canonical case.
        self::assertSame(PrimitiveAction::Press, MouseAction::Press);
        self::assertSame(PrimitiveAction::Release, MouseAction::Release);
        self::assertSame(PrimitiveAction::Drag, MouseAction::Drag);
        self::assertSame(PrimitiveAction::Scroll, MouseAction::Scroll);
        self::assertSame(PrimitiveAction::class, get_class(MouseAction::Press));
    }

    public function testAliasCarriesTheX10ButtonConstants(): void
    {
        // Consumers that spelled MouseAction::BUTTON_* keep their numbers:
        // class_alias shares the constant table, so a struck constant or a
        // renumbered one reddens here.
        self::assertSame(PrimitiveAction::BUTTON_LEFT, MouseAction::BUTTON_LEFT);
        self::assertSame(PrimitiveAction::BUTTON_MIDDLE, MouseAction::BUTTON_MIDDLE);
        self::assertSame(PrimitiveAction::BUTTON_RIGHT, MouseAction::BUTTON_RIGHT);
        self::assertSame(PrimitiveAction::BUTTON_WHEEL_UP, MouseAction::BUTTON_WHEEL_UP);
        self::assertSame(PrimitiveAction::BUTTON_WHEEL_DOWN, MouseAction::BUTTON_WHEEL_DOWN);
    }
}
