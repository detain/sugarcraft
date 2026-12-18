<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Permissions\PolicyGrantKeys;

/**
 * Pins the small grammar of the directory answer: what arms the second press,
 * what commits it, and which strength each answer records. The chain that
 * drives these letters lives in {@see PolicyGrantModalTest}; this file owns
 * the helpers in isolation so a wording change cannot silently bend them.
 */
final class PolicyGrantKeysTest extends TestCase
{
    public function testOnlyTheArmedMarkerCommitsTheDirectoryAnswer(): void
    {
        self::assertSame('armed', PolicyGrantKeys::ARMED);
        self::assertFalse(PolicyGrantKeys::commits(null), 'a first press must not commit');
        self::assertTrue(PolicyGrantKeys::commits(PolicyGrantKeys::arm()), 'the armed marker commits');
        self::assertFalse(PolicyGrantKeys::commits('file'), 'an answer strength is not an armed marker');
        self::assertFalse(PolicyGrantKeys::commits(''), 'the empty string is not an armed marker');
    }

    public function testTheTwoAnswersCarryDifferentStrengths(): void
    {
        self::assertSame('file', PolicyGrantKeys::scopeFor(false), 'the plain always answers one file');
        self::assertSame('dir', PolicyGrantKeys::scopeFor(true), 'the committed press answers the directory');
    }

    public function testAPressAnswersOnlyWhatTheQuestionCanName(): void
    {
        $both = ['files' => ['/p/.candy-code/agents/a.md'], 'dirs' => ['/p/.candy-code/agents']];
        $globOnly = ['files' => [], 'dirs' => ['/p/.candy-code/agents']];
        $fileOnly = ['files' => ['/p/.mcp.json'], 'dirs' => []];

        self::assertSame('file', PolicyGrantKeys::press('a', null, $both));
        self::assertNull(PolicyGrantKeys::press('a', null, $globOnly), 'no `a` on a glob-only question: one key must never grant a directory');
        self::assertNull(PolicyGrantKeys::press('a', PolicyGrantKeys::ARMED, $globOnly), 'not even with the directory armed');
        self::assertSame(PolicyGrantKeys::ARMED, PolicyGrantKeys::press('d', null, $globOnly), 'the first `d` arms');
        self::assertSame('dir', PolicyGrantKeys::press('d', PolicyGrantKeys::ARMED, $globOnly), 'the second commits');
        self::assertNull(PolicyGrantKeys::press('d', null, $fileOnly), 'no root, no directory answer');
        self::assertNull(PolicyGrantKeys::press('y', null, $both));
    }
}
