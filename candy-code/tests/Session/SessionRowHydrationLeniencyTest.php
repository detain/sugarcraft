<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Session;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Session\SessionKind;
use SugarCraft\Code\Session\SessionRow;
use SugarCraft\Code\Session\TitleSource;

/**
 * candy-code-009 regression guard: the picker's row feed must never fail
 * open to an empty list. The anchor-era defect was a whole-list
 * try/catch(throwable) around reading and hydrating every session, so one
 * malformed row hid ALL sessions (rename/delete found nothing until a
 * restart). The live architecture (SQLite + {@see SessionRow::fromArray()})
 * is lenient BY CONSTRUCTION — every column degrades to a default instead
 * of throwing — and this test pins that law at the hydration seam, row by
 * row, so a reintroduced fail-open read (or a strict cast) reddens here.
 */
final class SessionRowHydrationLeniencyTest extends TestCase
{
    /**
     * @return array<string, array{mixed}>
     */
    public static function unknownKindProvider(): array
    {
        return [
            'newer-build spelling' => ['holographic'],
            'wrong type' => [7],
            'null' => [null],
            'empty string' => [''],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unknownKindProvider')]
    public function testUnknownKindDegradesToMainInsteadOfFailingTheList(mixed $stored): void
    {
        self::assertSame(SessionKind::Main, SessionKind::fromStored($stored));
    }

    public function testKnownKindsStillRoundTripThroughFromStored(): void
    {
        self::assertSame(SessionKind::Branch, SessionKind::fromStored('branch'));
        self::assertSame(SessionKind::Subagent, SessionKind::fromStored('subagent'));
        self::assertSame(SessionKind::Background, SessionKind::fromStored('background'));
        self::assertNull(TitleSource::fromStored('not-a-title-source'));
        self::assertNull(TitleSource::fromStored(42));
        self::assertSame(TitleSource::Auto, TitleSource::fromStored('auto'));
    }

    public function testGarbageColumnsHydrateToDefaultsWithoutThrowing(): void
    {
        $row = SessionRow::fromArray([
            'id' => 12345,
            'provider' => null,
            'model' => 9.5,
            'kind' => 7,
            'title_source' => 7,
            'pinned' => 'yes',
            'turns' => 'many',
            'cost_usd' => 'expensive',
            'cost_unpriced' => 'x',
            'created_at' => null,
            'updated_at' => 3,
        ]);

        self::assertSame('12345', $row->id);
        self::assertSame('', $row->provider);
        self::assertSame('9.5', $row->model);
        self::assertSame(SessionKind::Main, $row->kind);
        self::assertNull($row->titleSource);
        // Non-numeric flag strings cast to 0 — degrade to false, never throw.
        self::assertFalse($row->pinned);
        self::assertSame(0, $row->turns);
        self::assertSame(0.0, $row->costUsd);
        self::assertFalse($row->costUnpriced);
        self::assertSame('', $row->createdAt);
        self::assertSame('3', $row->updatedAt);
    }

    public function testAbsentColumnsReadAsTheirDefaults(): void
    {
        $row = SessionRow::fromArray(['id' => 'only-id']);

        self::assertSame('only-id', $row->id);
        self::assertSame(SessionKind::Main, $row->kind);
        self::assertNull($row->name);
        self::assertSame(0, $row->turns);
        self::assertFalse($row->pinned);
        self::assertNull($row->costUsd);
        self::assertFalse($row->costUnpriced);
        self::assertNull($row->bodySnippet);
    }

    /**
     * The finding's end-to-end shape: EnhancedSessionStore::listSessionsFiltered()
     * hydrates with exactly this map, so a poisoned row among the good ones
     * must degrade while every row survives — the list is never empty.
     */
    public function testOnePoisonedRowCannotEmptyTheList(): void
    {
        $rows = \array_map(
            SessionRow::fromArray(...),
            [
                ['id' => 'good', 'kind' => 'main', 'turns' => 3, 'created_at' => '2026-12-15T00:00:00Z'],
                ['nonsense' => true],
                ['id' => 'also-good', 'kind' => 'holographic', 'turns' => 'nan', 'title_source' => 'bogus'],
            ],
        );

        self::assertCount(3, $rows);
        self::assertSame('good', $rows[0]->id);
        self::assertSame(3, $rows[0]->turns);
        self::assertSame('', $rows[1]->id);
        self::assertSame(SessionKind::Main, $rows[1]->kind);
        self::assertSame('also-good', $rows[2]->id);
        self::assertSame(SessionKind::Main, $rows[2]->kind);
        self::assertSame(0, $rows[2]->turns);
    }
}
