<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

/**
 * Thrown inside a {@see ForkedWork} child when the parent asks it to stop, so
 * the work unwinds through its own `finally` blocks instead of dying in place. Not a RuntimeException: the capture path reads
 * one thrown before its command started as "the command could not start".
 */
final class ForkedWorkStopped extends \Exception
{
}
