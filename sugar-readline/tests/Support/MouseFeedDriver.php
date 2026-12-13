<?php

declare(strict_types=1);

namespace SugarCraft\Readline\Tests\Support;

use SugarCraft\Input\Event;
use SugarCraft\Input\InputDriver;

/**
 * Queue-fed input double for pump-routing tests: yields pre-built events
 * in order and null once drained. Like every injected driver it reports
 * null for both EOF and live-empty reads, so a test sequence must reach
 * submit/abort on its own before the queue runs out (the same law
 * RepaintDriver states for the socket harness).
 */
final class MouseFeedDriver implements InputDriver
{
    /** @var list<Event> */
    private array $pending;

    /**
     * @param list<Event> $events
     */
    public function __construct(array $events)
    {
        $this->pending = $events;
    }

    public function read(): Event|null
    {
        return array_shift($this->pending);
    }
}
