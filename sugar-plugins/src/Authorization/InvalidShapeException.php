<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

/**
 * A configuration, policy or answer that does not have the required shape.
 *
 * The message names where the problem is (`profiles.reader.tools[1]`) and what is
 * wrong with it, never the value found there: a configuration holds addresses,
 * paths and sometimes credentials, and this message ends up in a log.
 */
final class InvalidShapeException extends \InvalidArgumentException
{
    public function __construct(public readonly string $path, string $problem)
    {
        parent::__construct($path === '' ? $problem : "{$path} {$problem}");
    }
}
