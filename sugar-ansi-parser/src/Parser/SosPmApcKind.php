<?php

declare(strict_types=1);

namespace SugarCraft\AnsiParser\Parser;

/**
 * The kind of a completed SOS, PM or APC string, as carried by
 * {@see Handler::sosPmApcDispatch()}.
 *
 * Lib-original (finding sugar-ansi-parser-029) — charmbracelet/x/ansi passes
 * the kind as a bare magic string while shipping backed enums for its state
 * and action vocabularies; this enum closes the same gap for the third
 * vocabulary. The case values are EXACTLY the historical lowercase strings,
 * so {@see DebugHandler} row types and every `filter()` key keep spelling
 * them the way fixtures already do. The parser mints the enum at its three
 * origin sites; a direct caller may pass either spelling and
 * {@see self::wire()} folds both halves to the row key.
 */
enum SosPmApcKind: string
{
    case Sos = 'sos';
    case Pm = 'pm';
    case Apc = 'apc';

    /**
     * Fold either accepted spelling of a kind to the lowercase wire string
     * that keys the debug rows. One normalisation per consumer rather than
     * one per call site: the union parameter is the BC door, this is the
     * single place its two halves meet.
     */
    public static function wire(string|self $kind): string
    {
        return $kind instanceof self ? $kind->value : $kind;
    }
}
