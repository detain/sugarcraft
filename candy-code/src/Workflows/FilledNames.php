<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * Every name the engine itself fills a `{{token}}` from, beside the keys of the
 * context and the names of the stages, steps and agents, and what it holds.
 *
 * They stand here in one place for {@see CallerWords}, which has to know of
 * each whether the words of a limited caller can come in by it. A name that is
 * filled without a row here fails `FilledNamesTest`.
 */
final class FilledNames
{
    /** An item of the list or the files the stage works through. */
    public const HOLDS_ITEM = 'item';

    /** What the stage itself said in its rounds before. */
    public const HOLDS_ROUNDS = 'rounds';

    /** What the step before said. */
    public const HOLDS_STEP = 'step';

    /** What the stages said that the agent's `input:` names. */
    public const HOLDS_JOIN = 'join';

    /** What agents of the same stage answered. */
    public const HOLDS_ANSWERS = 'answers';

    /** Words of the workflow's file. */
    public const HOLDS_FILE = 'file';

    /** A number the engine counts. */
    public const HOLDS_NUMBER = 'number';

    /** The run's own: {@see RunTokens::MEMBERS}. */
    public const HOLDS_RUN = 'run';

    /** @var array<string, self::HOLDS_*> */
    public const OF = [
        'item' => self::HOLDS_ITEM,
        'path' => self::HOLDS_ITEM,
        'index' => self::HOLDS_NUMBER,
        'round' => self::HOLDS_NUMBER,
        'previous' => self::HOLDS_ROUNDS,
        'seen' => self::HOLDS_ROUNDS,
        'fresh' => self::HOLDS_ROUNDS,
        'prevResult' => self::HOLDS_STEP,
        'input' => self::HOLDS_JOIN,
        'findings' => self::HOLDS_ANSWERS,
        'reviews' => self::HOLDS_ANSWERS,
        'history' => self::HOLDS_ANSWERS,
        'lastFix' => self::HOLDS_ANSWERS,
        'lens' => self::HOLDS_FILE,
        'budget' => self::HOLDS_NUMBER,
        'run' => self::HOLDS_RUN,
    ];

    private function __construct() {}
}
