<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\InvalidShapeException;

final class AuthorizerAnswerTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function repeatedKeys(): iterable
    {
        // What a program prints that puts a display name into its answer without encoding it.
        $name = 'x"},"account":{"id":"9","label":"Other';
        yield 'injected' => ['{"version":1,"allowed":true,"account":{"id":"1","label":"' . $name . '"},"grants":["role:staff"]}', 'answer.account'];
        yield 'both answers' => ['{"version":1,"allowed":false,"allowed":true,"account":{"id":"1","label":"Other"},"grants":[]}', 'answer.allowed'];
        yield 'deeper' => ['{"version":1,"allowed":true,"account":{"id":"1","\\u0069d":"2","label":"Other"},"grants":[]}', 'answer.account.id'];
    }

    #[DataProvider('repeatedKeys')]
    public function testARepeatedKeyIsNotAnAnswer(string $json, string $path): void
    {
        try {
            AuthorizerAnswer::fromJson($json);
            self::fail('accepted a repeated key');
        } catch (InvalidShapeException $e) {
            self::assertSame($path, $e->path);
            self::assertStringNotContainsString('Other', $e->getMessage());
        }
    }

    private const YES = '{"version":1,"allowed":true,"account":{"id":"42","label":"Jane"},"grants":["role:support","perm:deploy"]}';

    public function testReadsAYes(): void
    {
        $answer = AuthorizerAnswer::fromJson(" \n" . self::YES . "\n");

        self::assertTrue($answer->allowed);
        self::assertSame('42', $answer->account);
        self::assertSame('Jane', $answer->label);
        self::assertSame(['role:support', 'perm:deploy'], $answer->grants);
        self::assertSame(self::YES . "\n", $answer->toJson());
    }

    public function testReadsANo(): void
    {
        $answer = AuthorizerAnswer::fromJson('{"version":1,"allowed":false}');

        self::assertFalse($answer->allowed);
        self::assertSame([], $answer->grants);
        self::assertSame('{"version":1,"allowed":false}' . "\n", $answer->toJson());
    }

    public function testNoGrantsIsAnAnswer(): void
    {
        self::assertSame([], AuthorizerAnswer::fromJson('{"version":1,"allowed":true,"account":{"id":"42","label":"Jane"},"grants":[]}')->grants);
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        $yes = static fn (string $account, string $grants = '[]'): string => '{"version":1,"allowed":true,"account":' . $account . ',"grants":' . $grants . '}';

        yield 'nothing' => [''];
        yield 'text' => ['yes'];
        yield 'bare true' => ['true'];
        yield 'list' => ['[true]'];
        yield 'empty list' => ['[]'];
        yield 'empty object' => ['{}'];
        yield 'two objects' => [self::YES . self::YES];
        yield 'a warning before it' => ['Warning: something' . "\n" . self::YES];
        yield 'cut off' => [\substr(self::YES, 0, -1)];
        yield 'no version' => ['{"allowed":false}'];
        yield 'other version' => ['{"version":2,"allowed":false}'];
        yield 'version as text' => ['{"version":"1","allowed":false}'];
        yield 'allowed as text' => ['{"version":1,"allowed":"true","account":{"id":"42","label":"Jane"},"grants":[]}'];
        yield 'allowed as number' => ['{"version":1,"allowed":1,"account":{"id":"42","label":"Jane"},"grants":[]}'];
        yield 'allowed missing' => ['{"version":1,"account":{"id":"42","label":"Jane"},"grants":[]}'];
        yield 'no with an account' => ['{"version":1,"allowed":false,"account":{"id":"42","label":"Jane"}}'];
        yield 'yes without an account' => ['{"version":1,"allowed":true,"grants":[]}'];
        yield 'yes without grants' => ['{"version":1,"allowed":true,"account":{"id":"42","label":"Jane"}}'];
        yield 'extra key' => ['{"version":1,"allowed":true,"account":{"id":"42","label":"Jane"},"grants":[],"admin":true}'];
        yield 'account is a string' => [$yes('"42"')];
        yield 'account is null' => [$yes('null')];
        yield 'account id is a number' => [$yes('{"id":42,"label":"Jane"}')];
        yield 'account id is empty' => [$yes('{"id":"","label":"Jane"}')];
        yield 'account id has a line break' => [$yes('{"id":"42\n","label":"Jane"}')];
        yield 'account label is missing' => [$yes('{"id":"42"}')];
        yield 'account label is invisible' => [$yes('{"id":"42","label":"\u200b"}')];
        yield 'account has an extra key' => [$yes('{"id":"42","label":"Jane","role":"admin"}')];
        yield 'grants is a string' => [$yes('{"id":"42","label":"Jane"}', '"role:staff"')];
        yield 'grants is an object' => [$yes('{"id":"42","label":"Jane"}', '{"a":"role:staff"}')];
        yield 'empty grant' => [$yes('{"id":"42","label":"Jane"}', '["role:staff",""]')];
        yield 'number as grant' => [$yes('{"id":"42","label":"Jane"}', '[7]')];
        yield 'grant with a zero-width space' => [$yes('{"id":"42","label":"Jane"}', '["role:staff\u200b"]')];
        yield 'invalid utf-8' => [$yes("{\"id\":\"42\",\"label\":\"\xFF\"}")];
        yield 'too deep' => [\str_repeat('{"a":', 40) . '1' . \str_repeat('}', 40)];
        yield 'too long' => [self::YES . \str_repeat(' ', AuthorizerAnswer::MAX_BYTES)];
    }

    #[DataProvider('malformed')]
    public function testAnythingElseIsAnError(string $json): void
    {
        $this->expectException(InvalidShapeException::class);
        AuthorizerAnswer::fromJson($json);
    }
}
