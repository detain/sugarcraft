<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\Subcommands;
use SugarCraft\Code\Host\Commands\WorkflowCommand;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Workflows\RunContextValue;

final class RunContextValueTest extends TestCase
{
    public function testSplitPlainPair(): void
    {
        self::assertSame(['name', 'value', false], RunContextValue::split('name=value'));
    }

    public function testSplitJsonOperator(): void
    {
        self::assertSame(['tags', '["a","b"]', true], RunContextValue::split('tags:=["a","b"]'));
    }

    public function testSplitWithoutEqualsIsNull(): void
    {
        self::assertNull(RunContextValue::split('novalue'));
        self::assertNull(RunContextValue::split(''));
    }

    public function testSplitOnlyTheFirstEquals(): void
    {
        self::assertSame(['url', 'a=b=c', false], RunContextValue::split('url=a=b=c'));
    }

    public function testEmptyValueAndEmptyKey(): void
    {
        self::assertSame(['k', '', false], RunContextValue::split('k='));
        self::assertSame(['', 'v', false], RunContextValue::split('=v'));
    }

    public function testColonInsideValueIsNotTheJsonOperator(): void
    {
        self::assertSame(['k', '=:=x', false], RunContextValue::split('k==:=x'));
        self::assertSame(['time', '12:30', false], RunContextValue::split('time=12:30'));
    }

    public function testOperatorConstant(): void
    {
        self::assertSame(':=', RunContextValue::JSON_OPERATOR);
    }

    public function testDecodeJsonValues(): void
    {
        self::assertSame(['a', 'b'], RunContextValue::decode('k', '["a","b"]'));
        self::assertSame(['x' => 1], RunContextValue::decode('k', '{"x":1}'));
        self::assertSame(3, RunContextValue::decode('k', '3'));
        self::assertTrue(RunContextValue::decode('k', 'true'));
        self::assertNull(RunContextValue::decode('k', 'null'));
    }

    public function testDecodeRejectsMalformedJsonNamingTheKey(): void
    {
        try {
            RunContextValue::decode('files', '[oops');
            self::fail('expected InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('`files:=`', $e->getMessage());
            self::assertStringContainsString('[oops', $e->getMessage());
            self::assertInstanceOf(\JsonException::class, $e->getPrevious());
        }
    }

    public function testAnAtSignReadsTheJsonFromAFileOfTheProject(): void
    {
        $root = sys_get_temp_dir() . '/cc_ctx_value_' . bin2hex(random_bytes(4));
        mkdir($root . '/project/docs', 0o700, true);
        try {
            file_put_contents($root . '/project/docs/rows.json', '[{"id": "a"}, {"id": "b"}]');
            file_put_contents($root . '/project/docs/text.json', 'rows: a');
            file_put_contents($root . '/outside.json', '[1]');

            self::assertSame([['id' => 'a'], ['id' => 'b']], RunContextValue::decode('rows', '@docs/rows.json', $root . '/project'));

            mkdir($root . '/project/.candy-code');
            file_put_contents($root . '/project/.candy-code/x.json', '[1]');
            symlink($root . '/project/.candy-code/x.json', $root . '/project/docs/link.json');
            file_put_contents($root . '/project/docs/server.key', '[1]');
            file_put_contents($root . '/project/docs/big.json', '["' . str_repeat('a', RunContextValue::MAX_FILE_BYTES - 4) . '"]');
            self::assertIsArray(RunContextValue::decode('rows', '@./docs/big.json', $root . '/project'), 'as large as a file may be');
            file_put_contents($root . '/project/docs/big.json', '["' . str_repeat('a', RunContextValue::MAX_FILE_BYTES - 3) . '"]');

            foreach ([
                '@.candy-code/x.json' => 'names a hidden or secret file',
                '@docs/../.candy-code/x.json' => 'names a hidden or secret file',
                '@docs/link.json' => 'names a hidden or secret file',
                '@docs/server.key' => 'names a hidden or secret file',
                '@docs/big.json' => 'names a file of more than 1 MiB',
                '@docs/none.json' => 'names a file that does not exist: ',
                '@docs' => 'names a file that does not exist: ',
                '@../outside.json' => 'names a file outside the project (',
                '@' . $root . '/outside.json' => 'names a file outside the project (',
                '@docs/text.json' => 'names a file that does not hold JSON (Syntax error): ',
                '@' => 'needs a file name after the @ (e.g. rows:=@docs/rows.json)',
            ] as $value => $why) {
                try {
                    RunContextValue::decode('rows', $value, $root . '/project');
                    self::fail("{$value} was accepted");
                } catch (\InvalidArgumentException $e) {
                    self::assertStringStartsWith("`rows:={$value}` {$why}", $e->getMessage());
                }
            }

            $gate = new PermissionGate(PermissionMode::BypassPermissions, [new PermissionRule('Read(docs/rows.json)', PermissionAction::Deny)]);
            foreach ([
                WorkflowCommand::parseRunArguments('plan rows:=@docs/rows.json', $root . '/project', $gate)[2],
                (new \ReflectionMethod(Subcommands::class, 'parseParamPairs'))->invoke(null, 'rows:=@docs/rows.json', $root . '/project', $gate)[1],
            ] as $problems) {
                self::assertStringContainsString('names a file that a rule of this session denies to Read', $problems[0] ?? '');
            }
        } finally {
            unlink($root . '/project/docs/link.json');
            unlink($root . '/project/docs/server.key');
            unlink($root . '/project/docs/big.json');
            unlink($root . '/project/.candy-code/x.json');
            rmdir($root . '/project/.candy-code');
            unlink($root . '/project/docs/rows.json');
            unlink($root . '/project/docs/text.json');
            unlink($root . '/outside.json');
            rmdir($root . '/project/docs');
            rmdir($root . '/project');
            rmdir($root);
        }
    }
}
