<?php

declare(strict_types=1);

namespace SugarCraft\Code\Context;

/**
 * Who a row speaks for, recorded where the row is made. For user-role rows,
 * and for the one assistant row the harness writes and reads back
 * ({@see Carried}); two system rows carry one as well ({@see Underway},
 * {@see Cut}).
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
     * background run, shell or MCP call, another agent's or session's message,
     * a goal the judge found unmet.
     */
    case Notice = 'notice';

    /**
     * The harness's copy of the user's messages, which a compaction puts on an
     * assistant row ({@see Compaction\UserPrompts::carryRow()}). The next
     * compaction takes what such a row says for the user's own words, so it is
     * known by this record alone: anyone can write its text.
     */
    case Carried = 'carried';

    /**
     * On the system row that says a `!` command runs: its output is still to
     * come, so a saved transcript that ends with it was cut off
     * ({@see \SugarCraft\Code\Host\CutShort}).
     */
    case Underway = 'underway';

    /** On the system row that says what stood above it was cut off. */
    case Cut = 'cut';
}
