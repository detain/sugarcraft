<?php

declare(strict_types=1);

namespace SugarCraft\Code\Permissions;

use SugarCraft\Async\CancellationSource;

/**
 * The turns and workflow runs whose user refused a call with "Reject & stop"
 * (`x` in the terminal). What they ask from then on is refused without being
 * shown: the user has said that they are to end.
 *
 * The other soft stop, after the step under way, still shows its questions:
 * that step is to come to its end.
 *
 * Known on both sides of a fork. The process that has the user marks the turn;
 * the child hears it with the refusal ({@see heard()}), so that the agent that
 * asked ends there and a workflow run inside the turn starts nothing more.
 */
final class StopAtRefusal
{
    /** What an agent is told whose question was not put to the user any more. */
    public const REFUSED_UNSEEN = 'the user refused an earlier call and asked for the work to stop, so nothing more is allowed; end your turn';

    /**
     * Keyed by the token that cancels the turn, so the mark ends with it.
     * False while closing stages run, which ask again.
     *
     * @var \WeakMap<CancellationSource, bool>|null
     */
    private static ?\WeakMap $refused = null;

    /** In a turn's child: the token that stands for the turn there. */
    private static ?CancellationSource $turn = null;

    private static int $heard = 0;

    /**
     * The user refuses the open question of $turn, which is to end with that:
     * said before the answer is given, by whoever asks $turn to stop as well.
     */
    public static function begin(CancellationSource $turn): void
    {
        self::$refused ??= new \WeakMap();
        self::$refused[$turn] = true;
    }

    public static function holds(?CancellationSource $turn): bool
    {
        return $turn !== null && (self::$refused[$turn] ?? false);
    }

    /** The closing stages of a stopped run start: they are not what the user refused, and ask again. */
    public static function lift(?CancellationSource $turn): void
    {
        if (self::holds($turn)) {
            self::$refused[$turn] = false;
        }
    }

    /** Whether closing stages of $turn ask although it was stopped. */
    public static function isLifted(?CancellationSource $turn): bool
    {
        return $turn !== null && (self::$refused[$turn] ?? null) === false;
    }

    /** The closing stages are over, and with them what may still ask. */
    public static function resume(?CancellationSource $turn): void
    {
        if (self::isLifted($turn)) {
            self::$refused[$turn] = true;
        }
    }

    /** This process is a turn's child from here on; it cannot be cancelled through the token, only asked to stop. */
    public static function enterTurn(): void
    {
        self::$turn = CancellationSource::new();
    }

    public static function turn(): ?CancellationSource
    {
        return self::$turn;
    }

    /** In a child: its question was refused, seen or not, and what asked is to end. */
    public static function heard(): void
    {
        self::$heard++;
        if (self::$turn !== null) {
            self::begin(self::$turn);
            self::$turn->cancelSoft();
        }
    }

    /** How often this process was told so; an agent that sees it grow while it works is the one that is meant. */
    public static function timesHeard(): int
    {
        return self::$heard;
    }
}
