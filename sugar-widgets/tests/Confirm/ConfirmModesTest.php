<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Tests\Confirm;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Widgets\Confirm\Confirm;
use SugarCraft\Widgets\Confirm\ConfirmResolvedMsg;

/**
 * SW-CONFIRM-1: the four opt-in Confirm modes (affirmative set, cancel on
 * other key, no hint, silent resolution), each off by default.
 */
final class ConfirmModesTest extends TestCase
{
    private static function char(string $rune, bool $ctrl = false, bool $alt = false): KeyMsg
    {
        return new KeyMsg(KeyType::Char, $rune, alt: $alt, ctrl: $ctrl);
    }

    private static function resolvedMsg(?\Closure $cmd): ConfirmResolvedMsg
    {
        self::assertNotNull($cmd);
        $msg = $cmd();
        self::assertInstanceOf(ConfirmResolvedMsg::class, $msg);
        return $msg;
    }

    public function testDefaultsLeaveEveryModeOff(): void
    {
        $c = Confirm::new('Delete?');
        self::assertSame(['y'], $c->affirmatives());
        self::assertFalse($c->cancelsOnOtherKey());
        self::assertTrue($c->showsHint());
        self::assertTrue($c->sendsResolvedCmd());
        self::assertNull($c->answer());
    }

    // ---- (1) affirmative set ------------------------------------------------

    /** @return iterable<string, array{list<string>, string}> */
    public static function localeAffirmatives(): iterable
    {
        yield 'de j' => [['y', 'j'], 'j'];
        yield 'de J upper' => [['y', 'j'], 'J'];
        yield 'ru д' => [['y', 'д'], 'д'];
        yield 'ru Д upper' => [['y', 'д'], 'Д'];
        yield 'tr e' => [['y', 'e'], 'e'];
        yield 'ar ن' => [['y', 'ن'], 'ن'];
        yield 'fr o' => [['y', 'o'], 'o'];
        yield 'es s' => [['y', 's'], 's'];
        yield 'cs a' => [['y', 'a'], 'A'];
        yield 'pl t' => [['y', 't'], 't'];
        yield 'set given upper-case' => [['Д'], 'д'];
        yield 'y kept in the set' => [['y', 'j'], 'Y'];
    }

    /** @param list<string> $set */
    #[DataProvider('localeAffirmatives')]
    public function testAnAffirmativeFromTheSetConfirmsCaseInsensitively(array $set, string $rune): void
    {
        $c = Confirm::new('Löschen?')->withAffirmatives($set);
        [$next, $cmd] = $c->update(self::char($rune));
        self::assertTrue($next->isConfirmed());
        self::assertTrue(self::resolvedMsg($cmd)->confirmed);
    }

    public function testTheSetReplacesTheDefaultSoYNoLongerConfirmsWhenLeftOut(): void
    {
        $c = Confirm::new('Löschen?')->withAffirmatives(['j']);
        [$next, $cmd] = $c->update(self::char('y'));
        self::assertSame($c, $next);
        self::assertNull($cmd);
        self::assertTrue($next->isPending());
    }

    public function testTheSetIsSanitizedLowerCasedAndDeduplicated(): void
    {
        $c = Confirm::new('Sure?')->withAffirmatives(['Y', 'y', "J\x1b[31m", '', 'Д']);
        self::assertSame(['y', 'j', 'д'], $c->affirmatives());
    }

    public function testNoStillCancelsAndAnAffirmativeWinsOverIt(): void
    {
        [$no] = Confirm::new('Sure?')->withAffirmatives(['j'])->update(self::char('N'));
        self::assertTrue($no->isCancelled());

        [$yes] = Confirm::new('Sure?')->withAffirmatives(['n'])->update(self::char('n'));
        self::assertTrue($yes->isConfirmed());
    }

    public function testChordsAndReleasesOfAnAffirmativeDoNotConfirm(): void
    {
        $c = Confirm::new('Sure?')->withAffirmatives(['j']);
        foreach ([self::char('j', ctrl: true), self::char('j', alt: true), new KeyReleaseMsg(KeyType::Char, 'j')] as $key) {
            [$next, $cmd] = $c->update($key);
            self::assertSame($c, $next);
            self::assertNull($cmd);
        }
    }

    public function testTypedWordModeIgnoresTheSet(): void
    {
        $c = Confirm::new('Sure?')->withAffirmatives(['j'])->withTypedConfirm('delete');
        [$c, $cmd] = $c->update(self::char('j'));
        self::assertNull($cmd);
        self::assertTrue($c->isPending());
        self::assertSame('j', $c->typed());
    }

    /** @return iterable<string, array{list<mixed>}> */
    public static function badSets(): iterable
    {
        yield 'empty list' => [[]];
        yield 'only empty strings' => [['', "\x1b[31m"]];
    }

    /** @param list<mixed> $set */
    #[DataProvider('badSets')]
    public function testWithAffirmativesRejectsAnEmptyOrInvalidSet(array $set): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('the affirmative key set must hold at least one non-empty key');
        Confirm::new('Sure?')->withAffirmatives($set);
    }

    public function testANonStringKeyIsReportedAsATypeErrorNotAnEmptySet(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('affirmative keys must be strings, got int');
        Confirm::new('Sure?')->withAffirmatives(['y', 1]);
    }

    /** @return iterable<string, array{string}> */
    public static function multiCharacterKeys(): iterable
    {
        yield 'ascii word' => ['ja'];
        yield 'cyrillic word' => ['да'];
        yield 'escape left two letters' => ["j\x1b[31ma"];
    }

    /** A single key press can never equal a multi-character entry, so it would silently never confirm. */
    #[DataProvider('multiCharacterKeys')]
    public function testAMultiCharacterKeyIsRejected(string $key): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is longer than one character');
        Confirm::new('Sure?')->withAffirmatives(['y', $key]);
    }

    /** @return iterable<string, array{string}> */
    public static function whitespaceKeys(): iterable
    {
        yield 'space' => [' '];
        yield 'line feed' => ["\n"];
        yield 'carriage return' => ["\r"];
        yield 'tab' => ["\t"];
        yield 'crlf' => ["\r\n"];
    }

    /**
     * Space, Enter and Tab arrive as their own KeyType, never as a Char rune,
     * so a whitespace entry would be stored as ' ' and silently never confirm.
     */
    #[DataProvider('whitespaceKeys')]
    public function testAWhitespaceKeyIsRejected(string $key): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('affirmative keys must not be whitespace');
        Confirm::new('Sure?')->withAffirmatives(['y', $key]);
    }

    public function testASingleCharacterThatLowerCasesToTwoCodePointsIsAccepted(): void
    {
        $c = Confirm::new('Sure?')->withAffirmatives(['İ']);
        [$next] = $c->update(self::char('İ'));
        self::assertTrue($next->isConfirmed());
    }

    public function testWithAffirmativesIsImmutableAndRearmsAnAnsweredPrompt(): void
    {
        $c = Confirm::new('Sure?');
        $d = $c->withAffirmatives(['j']);
        self::assertNotSame($c, $d);
        self::assertSame(['y'], $c->affirmatives());

        [$yes] = $c->update(self::char('y'));
        $rearmed = $yes->withAffirmatives(['j']);
        self::assertTrue($yes->isConfirmed(), 'the original keeps its answer');
        self::assertTrue($rearmed->isPending());
    }

    // ---- (2) cancel on other key -------------------------------------------

    /** @return iterable<string, array{KeyMsg}> */
    public static function otherKeys(): iterable
    {
        yield 'enter' => [new KeyMsg(KeyType::Enter)];
        yield 'space' => [new KeyMsg(KeyType::Space)];
        yield 'other rune' => [new KeyMsg(KeyType::Char, 'x')];
        yield 'ctrl+y' => [new KeyMsg(KeyType::Char, 'y', ctrl: true)];
        yield 'alt+y' => [new KeyMsg(KeyType::Char, 'y', alt: true)];
        yield 'tab' => [new KeyMsg(KeyType::Tab)];
        yield 'arrow' => [new KeyMsg(KeyType::Left)];
    }

    #[DataProvider('otherKeys')]
    public function testAnyNonAffirmativeKeyCancels(KeyMsg $key): void
    {
        $c = Confirm::new('Delete?')->withCancelOnOtherKey();
        self::assertTrue($c->cancelsOnOtherKey());
        [$next, $cmd] = $c->update($key);
        self::assertTrue($next->isCancelled());
        self::assertFalse(self::resolvedMsg($cmd)->confirmed);
    }

    #[DataProvider('otherKeys')]
    public function testTheSameKeysStayPendingByDefault(KeyMsg $key): void
    {
        $c = Confirm::new('Delete?');
        [$next, $cmd] = $c->update($key);
        self::assertSame($c, $next);
        self::assertNull($cmd);
    }

    public function testAffirmativesStillConfirmInCancelMode(): void
    {
        $c = Confirm::new('Löschen?')->withAffirmatives(['y', 'j'])->withCancelOnOtherKey();
        [$yes, $cmd] = $c->update(self::char('J'));
        self::assertTrue($yes->isConfirmed());
        self::assertTrue(self::resolvedMsg($cmd)->confirmed);
    }

    public function testReleasesAndNonKeyMessagesAreStillIgnoredInCancelMode(): void
    {
        $c = Confirm::new('Delete?')->withCancelOnOtherKey();
        foreach ([new KeyReleaseMsg(KeyType::Char, 'x'), new WindowSizeMsg(80, 24)] as $msg) {
            [$next, $cmd] = $c->update($msg);
            self::assertSame($c, $next);
            self::assertNull($cmd);
        }
    }

    public function testCancelModeDoesNotAffectTypedWordMode(): void
    {
        $c = Confirm::new('Sure?')->withCancelOnOtherKey()->withTypedConfirm('delete');
        [$c, $cmd] = $c->update(self::char('x'));
        self::assertNull($cmd);
        self::assertTrue($c->isPending());
        [$c, $cmd] = $c->update(self::char('d', ctrl: true));
        self::assertNull($cmd);
        self::assertTrue($c->isPending());
    }

    public function testWithCancelOnOtherKeyFalseRestoresTheDefaultAndIsImmutable(): void
    {
        $on = Confirm::new('Sure?')->withCancelOnOtherKey();
        $off = $on->withCancelOnOtherKey(false);
        self::assertNotSame($on, $off);
        self::assertTrue($on->cancelsOnOtherKey());
        self::assertFalse($off->cancelsOnOtherKey());
        [$next, $cmd] = $off->update(new KeyMsg(KeyType::Enter));
        self::assertSame($off, $next);
        self::assertNull($cmd);

        [$no] = $on->update(new KeyMsg(KeyType::Enter));
        self::assertTrue($no->withCancelOnOtherKey(false)->isPending(), 'an answered prompt re-arms');
    }

    // ---- (3) no hint --------------------------------------------------------

    public function testWithoutTheHintViewPrintsThePromptAlone(): void
    {
        $c = Confirm::new('Löschen? (j/n)')->withHint(false);
        self::assertFalse($c->showsHint());
        self::assertSame('Löschen? (j/n)', $c->view());
        self::assertSame('Löschen? (j/n)', (string) $c);
    }

    public function testWithHintTrueRestoresTheSuffixAndIsImmutable(): void
    {
        $off = Confirm::new('Delete?')->withHint(false);
        $on = $off->withHint();
        self::assertNotSame($off, $on);
        self::assertSame('Delete?', $off->view());
        self::assertSame('Delete? [y/n]', $on->view());
    }

    public function testTheHintFlagDoesNotChangeTheTypedView(): void
    {
        $c = Confirm::new('Type delete')->withTypedConfirm('delete');
        self::assertSame($c->view(), $c->withHint(false)->view());
    }

    public function testWithHintOnAPendingPromptKeepsTheTypedText(): void
    {
        $c = Confirm::new('Sure?')->withTypedConfirm('delete');
        [$c] = $c->update(self::char('d'));
        self::assertSame('d', $c->withHint(false)->typed());
    }

    // ---- (4) silent resolution ---------------------------------------------

    public function testSilentResolutionReturnsANullCmdAndTheAnswerOnTheModel(): void
    {
        $c = Confirm::new('Delete?')->withResolvedCmd(false);
        self::assertFalse($c->sendsResolvedCmd());

        [$yes, $cmd] = $c->update(self::char('y'));
        self::assertNull($cmd);
        self::assertTrue($yes->answer());
        self::assertTrue($yes->isConfirmed());

        [$no, $cmd] = $c->update(new KeyMsg(KeyType::Escape));
        self::assertNull($cmd);
        self::assertFalse($no->answer());
        self::assertTrue($no->isCancelled());
    }

    public function testSilentResolutionCoversTypedWordAndCancelModes(): void
    {
        $typed = Confirm::new('Sure?')->withTypedConfirm('ok')->withResolvedCmd(false);
        [$typed] = $typed->update(self::char('o'));
        [$typed] = $typed->update(self::char('k'));
        [$done, $cmd] = $typed->update(new KeyMsg(KeyType::Enter));
        self::assertNull($cmd);
        self::assertTrue($done->answer());

        $gate = Confirm::new('Sure?')->withCancelOnOtherKey()->withResolvedCmd(false);
        [$cancelled, $cmd] = $gate->update(new KeyMsg(KeyType::Enter));
        self::assertNull($cmd);
        self::assertFalse($cancelled->answer());
    }

    public function testAnswerIsNullWhilePendingAndTheCmdComesBackWithTrue(): void
    {
        $silent = Confirm::new('Delete?')->withResolvedCmd(false);
        [$still] = $silent->update(self::char('x'));
        self::assertNull($still->answer());

        $loud = $silent->withResolvedCmd();
        self::assertNotSame($silent, $loud);
        self::assertTrue($loud->sendsResolvedCmd());
        [$yes, $cmd] = $loud->update(self::char('y'));
        self::assertTrue($yes->answer());
        self::assertTrue(self::resolvedMsg($cmd)->confirmed);
    }

    // ---- all four together: the candy-files single-key gate --------------

    public function testAllFourModesTogetherMatchALocalizedSingleKeyGate(): void
    {
        $gate = Confirm::new('3 Dateien löschen? (j/n)')
            ->withAffirmatives(['y', 'j'])
            ->withCancelOnOtherKey()
            ->withHint(false)
            ->withResolvedCmd(false);
        self::assertSame('3 Dateien löschen? (j/n)', $gate->view());

        [$yes, $cmd] = $gate->update(self::char('J'));
        self::assertNull($cmd);
        self::assertTrue($yes->answer());

        [$no, $cmd] = $gate->update(self::char('y', ctrl: true));
        self::assertNull($cmd);
        self::assertFalse($no->answer());
    }
}
