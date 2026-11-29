<?php

declare(strict_types=1);

namespace SugarCraft\Cli;

/**
 * Which parse rule a {@see UsageError} broke. Callers that localize their
 * CLI switch on this and {@see UsageError::params()} instead of the
 * English {@see UsageError::message()}. Under
 * {@see ParseOptions::withTypedErrors()} every kind's params also carry
 * `name` (the option's long name, or null when the error is about no
 * declared option) and `spelling` (the option as argv typed it, or null
 * when argv did not type it).
 *
 * Original work: no charmbracelet upstream parses argv.
 */
enum UsageErrorKind
{
    /**
     * `--name` or `-x` is not declared on the command (params: option,
     * suggestion; under {@see ParseOptions::withRawUnknownTokens()} also
     * token, the whole argv token as typed, `=value` included).
     */
    case UnknownOption;

    /** A positional where only a subcommand may stand (params: command, given, suggestion). */
    case UnknownCommand;

    /**
     * A value option at the end of argv or followed by another option
     * (params: option; under {@see ParseOptions::withTypedErrors()} also
     * next, the option-shaped token that stood in the value's place, or null
     * at the end of argv).
     */
    case MissingValue;

    /** An empty argv value on an option declared {@see Option::withNonEmpty()} (params: option). */
    case EmptyValue;

    /**
     * `--flag=value` on a flag, or `-f=value` under
     * {@see ParseOptions::withShortFlagValuesUnexpected()} (params: option,
     * value).
     */
    case UnexpectedValue;

    /** A value that does not convert to the option's type (params: option, value, expected, env). */
    case InvalidValue;

    /** A value outside the option's choices (params: option, value, choices, suggestion, env). */
    case InvalidChoice;

    /** A required option given neither on argv nor in its env variable (params: option, env). */
    case MissingOption;

    /** An option given without one it requires (params: option, requires, env). */
    case MissingRequirement;

    /** Two options of one conflict set given together (params: option, other, env, otherEnv). */
    case ConflictingOptions;

    /** Fewer positionals than the command's minimum (params: command, min, given). */
    case TooFewArguments;

    /** More positionals than the command's maximum (params: command, max, given). */
    case TooManyArguments;
}
