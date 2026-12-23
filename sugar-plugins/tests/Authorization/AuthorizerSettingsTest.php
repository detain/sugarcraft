<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use SugarCraft\Plugins\Authorization\AuthorizerInterface;
use SugarCraft\Plugins\Authorization\AuthorizerSettings;
use SugarCraft\Plugins\Authorization\CommandAuthorizer;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Authorization\PrivateFileException;
use SugarCraft\Plugins\Tests\Support\Scratch;

/** What building an authorizer finds out before the bot serves anybody. */
final class AuthorizerSettingsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Uses POSIX modes and paths.');
        }
        $this->dir = Scratch::dir('settings');
    }

    protected function tearDown(): void
    {
        Scratch::remove($this->dir);
    }

    private static function build(string ...$argv): AuthorizerInterface
    {
        return AuthorizerSettings::fromArray(['type' => 'command', 'argv' => $argv], 'authorizer')->build(new StreamSelectLoop());
    }

    private function assertRefused(string $path, string ...$argv): void
    {
        try {
            self::build(...$argv);
            self::fail('built an authorizer that cannot work');
        } catch (InvalidShapeException $e) {
            self::assertSame($path, $e->path);
            self::assertStringNotContainsString($this->dir, $e->getMessage());
        }
    }

    public function testAProgramThatCannotRunIsRefusedAtOnce(): void
    {
        $file = Scratch::put($this->dir . '/lookup', "#!/bin/sh\n");

        $this->assertRefused('authorizer.argv[0]', $this->dir . '/missing');
        try {
            self::build($this->dir . '/missing');
            self::fail('started without its program');
        } catch (InvalidShapeException $e) {
            self::assertSame(1, \preg_match('/see "([^"]+)" in sugar-plugins\/(\S+\.md)/', $e->getMessage(), $named));
            self::assertStringContainsString("\n## {$named[1]}\n", (string) \file_get_contents(\dirname(__DIR__, 2) . '/' . $named[2]));
        }
        $this->assertRefused('authorizer.argv[0]', $this->dir);
        $this->assertRefused('authorizer.argv[0]', $file);
        \chmod($file, 0700);
        self::assertInstanceOf(CommandAuthorizer::class, self::build($file, '--config=/nowhere'), 'the arguments are its own');
    }

    public function testTheConfigurationOfOurOwnProgramIsCheckedToo(): void
    {
        // As in a checkout, and as Composer installs it: a launcher in vendor/bin.
        $own = \dirname(__DIR__, 2) . '/bin/authorizer-sql';
        \mkdir($this->dir . '/vendor/bin', 0755, true);
        \mkdir($this->dir . '/vendor/sugarcraft');
        \symlink(\dirname(__DIR__, 2), $this->dir . '/vendor/sugarcraft/sugar-plugins');
        $launcher = Scratch::put($this->dir . '/vendor/bin/authorizer-sql', "#!/usr/bin/env php\n");
        \chmod($launcher, 0755);
        $config = Scratch::put($this->dir . '/directory.json', '{}');

        foreach ([$own, $launcher] as $program) {
            $this->assertRefused('authorizer.argv', $program);
            $this->assertRefused('authorizer.argv', $program, '--config', $config);
            foreach ([$this->dir . '/missing.json', $config] as $unusable) {
                try {
                    self::build($program, "--config={$unusable}");
                    self::fail('accepted a file that authorizer-sql refuses');
                } catch (PrivateFileException $e) {
                    self::assertStringNotContainsString($this->dir, $e->getMessage());
                }
            }
            \chmod($config, 0600);
            self::assertInstanceOf(CommandAuthorizer::class, self::build($program, "--config={$config}"));
            \chmod($config, 0644);
        }
    }

    public function testSomebodyElsesProgramOfThatNameIsLeftAlone(): void
    {
        $program = Scratch::put($this->dir . '/authorizer-sql', "#!/bin/sh\n");
        \chmod($program, 0700);

        self::assertInstanceOf(CommandAuthorizer::class, self::build($program));
    }

    public function testTheLongestLookupIncludesTheWaitForATurn(): void
    {
        $settings = AuthorizerSettings::fromArray(['type' => 'command', 'argv' => ['/bin/true'], 'timeoutSeconds' => 5], 'authorizer');
        $turns = CommandAuthorizer::MAX_WAITING / CommandAuthorizer::MAX_RUNNING + 1;

        self::assertGreaterThan(5.0 * $turns, $settings->longestSeconds);
    }
}
