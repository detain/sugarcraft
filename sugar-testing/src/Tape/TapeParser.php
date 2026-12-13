<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Tape;

use SugarCraft\Testing\Lang;

use function React\Promise\reject;

/**
 * Read-side parser for VHS tape files — the twin of TapeRecorder.
 *
 * parse() turns tape text into a lossless list of {@see TapeCommand} rows:
 * every line the recorder emits maps to its kind, and vocabulary the
 * recorder never writes (Shell/Copy/Wait, Type with {{ .Env.X }}
 * substitution, unknown directives) is carried as a verbatim `directive`
 * row. The parser READS: it never executes anything it cannot understand.
 *
 * render() is the exact inverse — parse(save()) then render() reproduces
 * the file bytes — so a parse/render pair is safe for editing pipelines.
 * The quoting/number escapes here mirror TapeRecorder's private emitters
 * byte-for-byte; the round-trip pin in TapeParserTest is the drift guard
 * for that mirror.
 */
final class TapeParser
{
    /** Recorder vocabulary: `Sleep 2` style seconds, decimal digits only. */
    private const SLEEP_PATTERN = '/^(0|[1-9]\d*)(\.\d+)?$/';

    /**
     * @return list<TapeCommand>
     */
    public static function parse(string $tape): array
    {
        $lines = \preg_split('/\r\n|\r|\n/', $tape);
        \assert($lines !== false);
        // A trailing newline yields one final empty element that is NOT an
        // interior blank line; render() re-appends it, so this keeps the
        // round-trip byte-exact.
        if ($lines !== [] && \end($lines) === '') {
            unset($lines[\count($lines) - 1]);
            $lines = \array_values($lines);
        }

        $commands = [];
        foreach ($lines as $line) {
            $commands[] = self::parseLine($line);
        }

        return $commands;
    }

    /**
     * @param list<TapeCommand> $commands
     */
    public static function render(array $commands): string
    {
        $lines = [];
        foreach ($commands as $command) {
            $lines[] = self::renderCommand($command);
        }

        return \implode("\n", $lines) . "\n";
    }

    public static function parseFile(string $path): array
    {
        $tape = @\file_get_contents($path);
        if ($tape === false) {
            throw new \RuntimeException(\sprintf('Tape file could not be read: %s', $path));
        }

        return self::parse($tape);
    }

    private static function parseLine(string $line): TapeCommand
    {
        if ($line === '') {
            return TapeCommand::blank();
        }

        if ($line[0] === '#') {
            $rest = \substr($line, 1);
            if ($rest !== '' && $rest[0] === ' ') {
                return TapeCommand::comment(\substr($rest, 1), spaced: true);
            }

            return TapeCommand::comment($rest, spaced: $rest === '');
        }

        if (\str_starts_with($line, 'Set ')) {
            return self::parseSet($line);
        }

        if (\str_starts_with($line, 'Type ')) {
            $payload = \substr($line, 5);
            if ($payload === '' || $payload[0] !== '"') {
                // Type with a substitution or unexpected shape: preserve it
                // verbatim — CI expands these, the parser must not guess.
                return TapeCommand::directive($line);
            }

            return TapeCommand::type(self::decodeQuoted(\substr($payload, 1), $line));
        }

        if ($line === 'Enter') {
            return TapeCommand::enter();
        }

        if (\str_starts_with($line, 'Sleep ')) {
            $amount = \substr($line, 6);
            if (\preg_match(self::SLEEP_PATTERN, $amount) === 1) {
                return TapeCommand::sleep((float) $amount);
            }
        }

        return TapeCommand::directive($line);
    }

    private static function parseSet(string $line): TapeCommand
    {
        if (\preg_match('/^Set (\S+)(?: (.*))?$/', $line, $matches) !== 1) {
            return TapeCommand::directive($line);
        }

        $value = $matches[2] ?? '';
        if ($value !== '' && $value[0] === '"') {
            return TapeCommand::set($matches[1], self::decodeQuoted(\substr($value, 1), $line), quoted: true);
        }

        return TapeCommand::set($matches[1], $value);
    }

    /**
     * Decode a quoted tape payload that starts AFTER the opening quote.
     *
     * Mirrors TapeRecorder::escapeVhs()'s channel: \n \r \t, literal \" and
     * \\\\, and \xXX hex bytes. Any other escape is malformed — the recorder
     * could not have written it — and is refused rather than passed through,
     * so forged-looking content never silently round-trips.
     */
    private static function decodeQuoted(string $payload, string $line): string
    {
        $out = '';
        $length = \strlen($payload);
        for ($i = 0; $i < $length; $i++) {
            $char = $payload[$i];

            if ($char === '"') {
                $trailing = \substr($payload, $i + 1);
                if ($trailing !== '') {
                    throw new \RuntimeException(Lang::t('tape.parse_trailing', ['line' => $line]));
                }

                return $out;
            }

            if ($char !== '\\') {
                $out .= $char;
                continue;
            }

            $next = $payload[$i + 1] ?? null;
            if ($next === null) {
                break;
            }

            switch ($next) {
                case 'n':
                    $out .= "\n";
                    $i++;
                    break;
                case 'r':
                    $out .= "\r";
                    $i++;
                    break;
                case 't':
                    $out .= "\t";
                    $i++;
                    break;
                case '"':
                    $out .= '"';
                    $i++;
                    break;
                case '\\':
                    $out .= '\\';
                    $i++;
                    break;
                case 'x':
                    $hex = \substr($payload, $i + 2, 2);
                    if (\preg_match('/^[0-9A-Fa-f]{2}$/', $hex) !== 1) {
                        throw new \RuntimeException(Lang::t('tape.parse_bad_escape', ['line' => $line]));
                    }
                    $out .= \chr((int) \hexdec($hex));
                    $i += 3;
                    break;
                default:
                    throw new \RuntimeException(Lang::t('tape.parse_bad_escape', ['line' => $line]));
            }
        }

        throw new \RuntimeException(Lang::t('tape.parse_unterminated', ['line' => $line]));
    }

    private static function renderCommand(TapeCommand $command): string
    {
        return match ($command->kind()) {
            TapeCommand::KIND_BLANK => '',
            TapeCommand::KIND_ENTER => 'Enter',
            TapeCommand::KIND_COMMENT => '#' . ($command->spaced() ? ' ' : '') . $command->text(),
            TapeCommand::KIND_DIRECTIVE => $command->raw(),
            TapeCommand::KIND_TYPE => 'Type "' . self::encodeQuoted($command->text()) . '"',
            TapeCommand::KIND_SLEEP => 'Sleep ' . self::formatSeconds((float) $command->seconds()),
            TapeCommand::KIND_SET => 'Set ' . $command->name() . ' '
                . ($command->quoted() ? '"' . self::encodeQuoted($command->value()) . '"' : $command->value()),
            default => throw new \LogicException('Unknown tape command kind: ' . $command->kind()),
        };
    }

    /**
     * Byte-for-byte mirror of TapeRecorder's quoted escape (addcslashes of
     * " and \, control bytes as \n/\r/\t/\xXX). {{ / }} substitution
     * markers are refused exactly as the recorder refuses them — tape text
     * is executed by CI, so a template hole must never render.
     */
    private static function encodeQuoted(string $text): string
    {
        if (\preg_match('/\{\{|\}\}/', $text) === 1) {
            throw new \InvalidArgumentException(Lang::t('tape.forbidden_substitution'));
        }

        $escaped = \addcslashes($text, '"\\');
        $out = '';
        $length = \strlen($escaped);
        for ($i = 0; $i < $length; $i++) {
            $byte = $escaped[$i];
            $code = \ord($byte);
            if ($code < 0x20 || $code === 0x7F) {
                $out .= match ($code) {
                    0x0A => '\n',
                    0x0D => '\r',
                    0x09 => '\t',
                    default => \sprintf('\\x%02X', $code),
                };
                continue;
            }
            $out .= $byte;
        }

        return $out;
    }

    /** Mirror of TapeRecorder::formatSeconds (3-decimal floor, zeros trimmed). */
    private static function formatSeconds(float $seconds): string
    {
        $text = \sprintf('%.3F', $seconds);
        $text = \rtrim($text, '0');
        $text = \rtrim($text, '.');
        if ($text === '' || $text === '-') {
            return '0';
        }

        return $text;
    }
}
