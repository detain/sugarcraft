<?php

declare(strict_types=1);

namespace SugarCraft\Overlay;

/**
 * How a {@see Veil} scrim dims the backdrop it sits on.
 *
 * The scrim is the only color this library emits on its own, and every way
 * of spelling it is a bet about the terminal it lands on — which is why the
 * bet is a named choice here rather than a hardcoded assumption
 * (sugar-overlay-021, sugar-overlay-022).
 *
 *  - {@see self::Foreground} is the shipped default and the historical
 *    behavior: the default foreground (assumed light) blended toward black
 *    as a truecolor `38;2;v;v;v` pen with `v = round(255 × (1 − opacity/100))`.
 *    It is the only mode that reads the opacity percentage as a ramp, and it
 *    has two limits: it brightens dark text on a light-paper terminal, and it
 *    leaves an explicit `48;…` background at full brightness, so a striped
 *    backdrop degrades unevenly.
 *  - {@see self::Blend} keeps that pen and additionally composites each
 *    explicit background pen toward the terminal default with the SAME
 *    arithmetic per channel, so stripes recede with the prose. It is the one
 *    mode that rewrites the backdrop's own bytes.
 *  - {@see self::Reverse} never computes a channel value: it wraps the line in
 *    `47;7` (background white, reverse video) and closes with `27;49`, letting
 *    the terminal swap the two pens it already holds. That reads as a recession
 *    on a light paper and on a dark one, at the cost of a single fixed
 *    strength — the opacity only decides whether the scrim is armed at all.
 *  - {@see self::None} is the passthrough: the backdrop ships byte for byte,
 *    which is what a pre-dimmed canvas wants. A `NO_COLOR` host does not need
 *    it: {@see Veil::withColorProfile()} writes no scrim without color.
 *
 * No mode compounds: dims stack by "the pen closest to the text wins", so the
 * first dim to touch a cell governs and a later scrim can never darken it
 * further (sugar-overlay-044).
 *
 * This lib's own work — the antecedent (rmhubbert/bubbletea-overlay) ships no
 * backdrop dim at all, so there is nothing to mirror case-for-case.
 */
enum DimMode
{
    /** Truecolor gray foreground pen blended toward black — the shipped default, byte for byte. */
    case Foreground;

    /** The {@see self::Foreground} pen PLUS explicit `48;…` backgrounds composited toward the default. */
    case Blend;

    /** Palette-relative fg/bg swap (`47;7` … `27;49`) — no color math, one fixed strength. */
    case Reverse;

    /** No scrim at all: the backdrop ships as it arrived. */
    case None;
}
