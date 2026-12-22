<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context;

/**
 * Who a user-role row speaks for, recorded where the row is made.
 *
 * A user-role row is how the harness puts text in front of the model too: the
 * turn state, a finished background run, a nudge. Without a record, every
 * reader that wants "what the user asked" has to guess from the text, and each
 * guessed differently. Read it through {@see HarnessRow}, which also answers
 * for rows saved before it was recorded.
 */
enum RowOrigin: string
{
    /**
     * Whoever the conversation answers to: the person typing, or, for a
     * sub-agent, the agent that delegated its task.
     */
    case Person = 'person';

    /** The harness itself: turn state, reminders, nudges, summaries, command output. */
    case Harness = 'harness';

    /**
     * The harness reporting something that finished or arrived on its own: a
     * background run, shell or MCP call, another agent's or session's message.
     */
    case Notice = 'notice';
}
