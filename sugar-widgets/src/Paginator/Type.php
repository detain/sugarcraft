<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Paginator;

/**
 * How the {@see Paginator} renders itself:
 *
 * - {@see Dots}   — bullets where the active page is filled (●) and the
 *                   rest are hollow (○). Best for small page counts.
 * - {@see Arabic} — `1/4`, `2/4`, etc. Compact and unbounded.
 *
 * Two of two, not two of four: a 2026-12-21 era recheck against a full clone
 * of charmbracelet/bubbles (tip e209d47ae15d0c36428dbcff20cd39c95d018267,
 * 2026-12-01; all history 2020→tip plus every remote branch) found the
 * upstream `Type` family to be exactly {Arabic, Dots} since the package's
 * first commit. The hedge that upstream "grew" a wider `Type1024`/
 * `TypeMixed` family is unfounded on disk — neither symbol appears in any
 * commit or branch. This enum is full parity; no divergence ruling owed
 * (sugar-widgets-031).
 */
enum Type: string
{
    case Dots   = 'dots';
    case Arabic = 'arabic';
}
