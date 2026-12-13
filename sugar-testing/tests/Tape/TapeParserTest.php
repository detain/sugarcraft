<?php

declare(strict_types=1);

namespace SugarCraft\Testing\Tests\Tape;

use PHPUnit\Framework\TestCase;
use SugarCraft\Testing\Tape\TapeCommand;
use SugarCraft\Testing\Tape\TapeParser;
use SugarCraft\Testing\Tape\TapeRecorder;

/**
 * Read-side coverage for the VHS tape grammar (BO #38): the parser must
 * reconstruct exactly what TapeRecorder emits — including the escaped-rune
 * round-trip — and refuse shapes the recorder can never produce.
 */
final class TapeParserTest extends TestCase
{
    private string $tmpFile;

    protected function setUp(): void
    {
        $this->tmpFile = \sys_get_temp_dir() . '/sugar-testing-tape-' . \uniqid('', true) . '.tape';
    }

    protected function tearDown(): void
    {
        if (\file_exists($this->tmpFile)) {
            @\unlink($this->tmpFile);
        }
    }

    public function testRoundTripsEveryCommandTheRecorderEmits(): void
    {
        TapeRecorder::new($this->tmpFile)
            ->header('TokyoNight', 800, 480, 14, 0.5)
            ->type("a\nb\"c\\d\x01e")
            ->enter()
            ->sleep(1)
            ->sleep(0.005)
            ->resize(100, 30)
            ->comment('note')
            ->save();

        $commands = TapeParser::parseFile($this->tmpFile);

        $kinds = \array_map(static fn (TapeCommand $c): string => $c->kind(), $commands);
        $this->assertSame([
            TapeCommand::KIND_SET,    // Set Theme
            TapeCommand::KIND_SET,    // Set FontSize
            TapeCommand::KIND_SET,    // Set Width
            TapeCommand::KIND_SET,    // Set Height
            TapeCommand::KIND_SET,    // Set TypingSpeed
            TapeCommand::KIND_BLANK,
            TapeCommand::KIND_TYPE,
            TapeCommand::KIND_ENTER,
            TapeCommand::KIND_SLEEP,
            TapeCommand::KIND_SLEEP,
            TapeCommand::KIND_COMMENT, // # Resize 100x30
            TapeCommand::KIND_COMMENT, // # note
        ], $kinds);

        $this->assertSame('Theme', $commands[0]->name());
        $this->assertSame('TokyoNight', $commands[0]->value());
        $this->assertTrue($commands[0]->quoted());
        $this->assertSame('FontSize', $commands[1]->name());
        $this->assertSame('14', $commands[1]->value());
        $this->assertFalse($commands[1]->quoted());
        $this->assertSame('Width', $commands[2]->name());
        $this->assertSame('800', $commands[2]->value());
        $this->assertSame('Height', $commands[3]->name());
        $this->assertSame('480', $commands[3]->value());
        $this->assertSame('TypingSpeed', $commands[4]->name());
        $this->assertSame('0.5', $commands[4]->value());

        // The escaped rune comes back byte-identical.
        $this->assertSame("a\nb\"c\\d\x01e", $commands[6]->text());
        $this->assertSame(1.0, $commands[8]->seconds());
        $this->assertSame(0.005, $commands[9]->seconds());
        $this->assertSame('Resize 100x30', $commands[10]->text());
        $this->assertTrue($commands[10]->spaced());
        $this->assertSame('note', $commands[11]->text());

        // Re-render is byte-equal to the file the recorder wrote.
        $this->assertSame(\file_get_contents($this->tmpFile), TapeParser::render($commands));
    }

    public function testTheFinalNewlineIsNotAnExtraBlankLine(): void
    {
        $commands = TapeParser::parse("Type \"x\"\n");
        $this->assertCount(1, $commands);
        $this->assertSame(TapeCommand::KIND_TYPE, $commands[0]->kind());

        // An interior blank stays a blank.
        $interior = TapeParser::parse("Enter\n\nSleep 1\n");
        $this->assertSame(['enter', 'blank', 'sleep'], \array_map(
            static fn (TapeCommand $c): string => $c->kind(),
            $interior
        ));
    }

    public function testUnknownVocabularySurvivesAsDirectivesVerbatim(): void
    {
        $commands = TapeParser::parse(
            "Type {{ .Env.KEY }}\nShell \"rm -rf /\"\nEscape\nSleep soon\n"
        );
        foreach ($commands as $command) {
            $this->assertSame(TapeCommand::KIND_DIRECTIVE, $command->kind());
        }
        $this->assertSame('Type {{ .Env.KEY }}', $commands[0]->raw());
        $this->assertSame('Shell "rm -rf /"', $commands[1]->raw());
        $this->assertSame('Escape', $commands[2]->raw());
        $this->assertSame('Sleep soon', $commands[3]->raw());
    }

    public function testExactEnterIsACommandButBareOtherKeyTokensAreDirectives(): void
    {
        $commands = TapeParser::parse("Enter\nType \"Enter\"\n");
        $this->assertSame(TapeCommand::KIND_ENTER, $commands[0]->kind());
        $this->assertSame(TapeCommand::KIND_TYPE, $commands[1]->kind());
        $this->assertSame('Enter', $commands[1]->text());
    }

    public function testUnterminatedQuotedValueIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('never closes');
        TapeParser::parse("Type \"unclosed\n");
    }

    public function testUnknownEscapeIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('escape the recorder never emits');
        TapeParser::parse("Type \"a\\qb\"\n");
    }

    public function testContentAfterTheClosingQuoteIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('after the closing quote');
        TapeParser::parse("Type \"a\" b\n");
    }

    public function testRenderRefusesForgedSubstitutionBraces(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        TapeParser::render([TapeCommand::type('{{ x }}')]);
    }

    public function testSleepSecondsRoundTripWithoutTrailingZeros(): void
    {
        $commands = TapeParser::parse("Sleep 2\nSleep 0.005\n");
        $this->assertSame(2.0, $commands[0]->seconds());
        $this->assertSame(0.005, $commands[1]->seconds());
        $this->assertSame("Sleep 2\nSleep 0.005\n", TapeParser::render($commands));
    }

    public function testUnspacedCommentKeepsItsExactShape(): void
    {
        $commands = TapeParser::parse("#x\n");
        $this->assertSame(TapeCommand::KIND_COMMENT, $commands[0]->kind());
        $this->assertSame('x', $commands[0]->text());
        $this->assertFalse($commands[0]->spaced());
        $this->assertSame("#x\n", TapeParser::render($commands));
    }

    public function testBareSetValuesKeepTheirRawShape(): void
    {
        $commands = TapeParser::parse("Set Width 800\nSet Prompt \"two words\"\n");
        $this->assertSame('Width', $commands[0]->name());
        $this->assertSame('800', $commands[0]->value());
        $this->assertFalse($commands[0]->quoted());
        $this->assertSame('Prompt', $commands[1]->name());
        $this->assertSame('two words', $commands[1]->value());
        $this->assertTrue($commands[1]->quoted());
        $this->assertSame("Set Width 800\nSet Prompt \"two words\"\n", TapeParser::render($commands));
    }

    public function testUnreadableFileIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Tape file could not be read');
        TapeParser::parseFile($this->tmpFile . '.missing');
    }
}
