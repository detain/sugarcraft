<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\ModeCeiling;
use SugarCraft\Plugins\Authorization\PolicyWarning;

final class PolicyWarningTest extends TestCase
{
    /**
     * @param list<string> $tools
     * @param list<string> $deny
     * @param array<string, list<string>> $expected
     */
    #[DataProvider('policies')]
    public function testFindsTheToolsWorthAWarning(array $tools, array $deny, array $expected): void
    {
        $policy = new AccessPolicy($tools, $deny, ModeCeiling::Default, ['help'], ApproveLevel::None);

        self::assertSame($expected, PolicyWarning::in($policy, '/home/bot/.candy-code/config.json'));
    }

    /** @return iterable<string, array{list<string>, list<string>, array<string, list<string>>}> */
    public static function policies(): iterable
    {
        yield 'limited to a project' => [['Read(/srv/project/*)', 'Edit(/srv/project/*)', 'WebFetch'], [], []];
        yield 'a shell with a pattern is still one' => [['Bash(git status*)'], [], ['shell' => ['Bash']]];
        yield 'a path that covers the bot' => [['Read(/home/*)'], [], ['read' => ['Read']]];
        yield 'no path' => [['Write'], [], ['write' => ['Write']]];
        yield 'name pattern' => [['S*'], [], ['shell' => ['ShellSend', 'Script'], 'sessions' => ['SendMessage', 'SkillWorkshop']]];
        yield 'denied outright' => [['Bash', 'Read'], ['Ba*', 'Read'], []];
        yield 'denied in part' => [['Bash'], ['Bash(rm*)'], ['shell' => ['Bash']]];
    }
}
