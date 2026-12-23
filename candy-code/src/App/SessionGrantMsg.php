<?php

declare(strict_types=1);

namespace SugarCraft\Code\App;

use SugarCraft\Core\Msg;
use SugarCraft\Code\Backend\PendingAsk;

/**
 * An `always` the user gave, in the tab in front, to a question of a
 * background run that the conversation of another tab started: it is that
 * conversation's to remember. {@see App::update()} takes it to the tab that
 * holds the conversation, and it is dropped when none does any more (the run
 * has the answer either way).
 */
final readonly class SessionGrantMsg implements Msg
{
    /**
     * @param ?string $scope  the scope the user wrote, null for the one offered
     * @param string  $notice the row that says what was allowed
     */
    public function __construct(
        public string $sessionId,
        public PendingAsk $ask,
        public ?string $scope,
        public string $notice,
    ) {
    }
}
