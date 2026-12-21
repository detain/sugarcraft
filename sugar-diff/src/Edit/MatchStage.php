<?php

declare(strict_types=1);

namespace SugarCraft\Diff\Edit;

/**
 * One stage of {@see EditMatcher}'s chain: a way of finding where an Edit's
 * `old_string` sits in a file when the bytes do not match as given.
 *
 * A stage reports EVERY place it would match, never a pick: uniqueness is the
 * chain's rule, applied the same way to every stage, so a forgiving stage can
 * never choose one of several candidates and edit a place the model did not
 * name. Each candidate carries the replacement already adjusted to the file
 * (re-indented, line endings matched) where the stage knows how, or is left out
 * when the stage cannot place `new_string` consistently.
 *
 * That rule is also the composition contract, and it is what makes a stage
 * wireable: {@see EditMatcher::withStages()} opens the chain to implementations
 * this library does not ship, and the matcher takes no foreign stage's word for
 * anything. Its candidates are re-checked for duplicate spans, more than one of
 * them is refused as any built-in stage's would be, and a single one is still
 * measured against `old_string` for proportionality. A `find()` narrowed to the
 * one place the stage prefers therefore breaks nothing in the type and
 * everything in the promise — the chain cannot tell it from a stage that found
 * only one place to match, and applies it.
 *
 * `name()` is what the Edit result reports and what a refusal sentence is built
 * from; a name the matcher does not ship reads as `loosely` there, so a foreign
 * stage should name its own leniency in terms a model can act on.
 */
interface MatchStage
{
    /** The stage's name, as the Edit result reports it. */
    public function name(): string;

    /**
     * @return list<MatchCandidate>
     */
    public function find(string $content, string $old, string $new): array;
}
