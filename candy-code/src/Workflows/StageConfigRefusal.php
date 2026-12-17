<?php

declare(strict_types=1);

namespace SugarCraft\Code\Workflows;

/**
 * A stage refused for a reason its DECLARATION alone decides — a tool the
 * session's registry does not hold, a tool the permission mode denies, a
 * malformed tool pattern. It repeats identically on every attempt, so a map
 * stage that meets one stops admitting items instead of failing each of them
 * the same way, and the run pre-flight reports it before anything starts.
 *
 * A \RuntimeException, so every existing catch that turns a stage throw into
 * the stage's failure keeps doing so unchanged.
 */
final class StageConfigRefusal extends \RuntimeException
{
}
