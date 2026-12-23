<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\LaunchToolFilter;

final class LaunchToolFilterTest extends TestCase
{
    /** @param array<string, mixed> $config */
    #[TestWith([[], true, true])]
    #[TestWith([['allowedTools' => ['Read']], true, false])]
    #[TestWith([['disabledTools' => ['Read']], false, true])]
    #[TestWith([['allowedTools' => ['Read', 'Bash'], 'disabledTools' => ['Bash']], true, false])]
    #[TestWith([['disabledTools' => ['*']], false, false])]
    #[TestWith([['allowedTools' => 'Read', 'disabledTools' => 'Bash'], true, true])]
    #[TestWith([['allowedTools' => [7]], false, false])]
    #[TestWith([['disabledTools' => [7]], true, true])]
    public function testAToolIsOfferedWhenTheListsLetItThrough(array $config, bool $read, bool $bash): void
    {
        $filter = LaunchToolFilter::of($config);

        self::assertSame([$read, $bash], [$filter->offers('Read'), $filter->offers('Bash')]);
    }
}
