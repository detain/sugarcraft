<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui\Runs;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\Runs\RunOutlook;
use SugarCraft\Code\Tui\Runs\ComposerHint;

final class ComposerHintTest extends TestCase
{
    public function testItSaysWhatAMessageComesToWhenThereIsRoom(): void
    {
        $this->assertSame('message explore… (read at its next step)', ComposerHint::for('explore', RunOutlook::read(true), 80));
        $this->assertSame('message explore…', ComposerHint::for('explore', RunOutlook::read(true), 20));
        $this->assertSame('message all 3 agents…', ComposerHint::for('all 3 agents', null, 80));
        $this->assertNotSame(ComposerHint::for('explore', RunOutlook::read(true), 80), ComposerHint::for('explore', RunOutlook::read(false), 80));
        $this->assertNotSame(ComposerHint::for('explore', RunOutlook::read(true), 80), ComposerHint::for('explore', RunOutlook::continues(), 80));
    }

    /** A refusal is said however little room there is: whoever types has to know. */
    public function testARefusalAlwaysGivesItsReason(): void
    {
        $this->assertSame('no message to explore: it has finished', ComposerHint::for('explore', RunOutlook::refused('it has finished'), 80));
        $this->assertSame('it has finished', ComposerHint::for('explore', RunOutlook::refused('it has finished'), 20), 'the name goes before the reason does');
        $this->assertSame('it has finished', ComposerHint::for('explore', RunOutlook::refused('it has finished'), 5));
    }
}
