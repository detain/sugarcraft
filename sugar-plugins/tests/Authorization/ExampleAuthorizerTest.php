<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\AuthorizationConfig;
use SugarCraft\Plugins\Authorization\AuthorizerAnswer;
use SugarCraft\Plugins\Authorization\AuthorizerRequest;
use SugarCraft\Plugins\Authorization\PersonIdentity;
use SugarCraft\Plugins\Authorization\Sql\SqlDirectoryConfig;
use SugarCraft\Plugins\Tests\Support\Scratch;

/** What the guide shows has to work. */
final class ExampleAuthorizerTest extends TestCase
{
    private const DOCS = __DIR__ . '/../../docs/';

    public function testTheConfigurationsInTheGuideAreValid(): void
    {
        \preg_match_all('/```json\n(.*?)```/s', (string) \file_get_contents(self::DOCS . 'AUTHORIZATION.md'), $m);
        $settings = $sql = 0;
        foreach ($m[1] as $json) {
            $data = \json_decode($json, true, 16, \JSON_THROW_ON_ERROR);
            if (isset($data['channels.msteams'])) {
                self::assertTrue(AuthorizationConfig::fromArray($data['channels.msteams']['authorization'])->enabled);
                $settings++;
            } elseif (isset($data['dsn'])) {
                SqlDirectoryConfig::fromJson($json);
                $sql++;
            } elseif (isset($data['userId'])) {
                AuthorizerRequest::fromJson($json);
            } elseif (isset($data['allowed'])) {
                AuthorizerAnswer::fromJson($json);
            }
        }
        self::assertSame([1, 1], [$settings, $sql]);
    }

    public function testThePythonExampleKeepsTheContract(): void
    {
        $python = null;
        foreach (\explode(\PATH_SEPARATOR, (string) \getenv('PATH')) as $dir) {
            $python ??= \is_executable($dir . '/python3') ? $dir . '/python3' : null;
        }
        if ($python === null) {
            self::markTestSkipped('needs python3');
        }
        $dir = Scratch::dir('example');
        try {
            $people = Scratch::put($dir . '/people.json', '{"jane@example.com":{"id":"42","label":"Jane","grants":["role:staff"]}}');
            $ask = static function (string $email) use ($python, $people): AuthorizerAnswer {
                $process = \proc_open([$python, self::DOCS . 'examples/authorizer.py', $people], [['pipe', 'r'], ['pipe', 'w']], $pipes);
                \fwrite($pipes[0], (new AuthorizerRequest(new PersonIdentity('msteams', 't', 'u', $email), null))->toJson());
                \fclose($pipes[0]);
                $answer = (string) \stream_get_contents($pipes[1]);
                self::assertSame(0, \proc_close($process));

                return AuthorizerAnswer::fromJson($answer);
            };

            self::assertSame(['role:staff'], $ask('jane@example.com')->grants);
            self::assertFalse($ask('joe@example.com')->allowed);
        } finally {
            Scratch::remove($dir);
        }
    }
}
