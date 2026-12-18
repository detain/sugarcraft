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
}
