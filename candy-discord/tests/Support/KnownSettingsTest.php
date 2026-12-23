<?php

declare(strict_types=1);

namespace CandyCode\Bundles\Discord\Tests\Support;

use CandyCode\Bundles\Discord\DiscordChannel;
use CandyCode\Bundles\Discord\Support\KnownSettings;
use PHPUnit\Framework\TestCase;

/** The list of known keys against what the bundle documents and builds: neither may miss one. */
final class KnownSettingsTest extends TestCase
{
    public function testTheDocumentedDefaultTreeNamesNothingUnknown(): void
    {
        $readme = (string) \file_get_contents(\dirname(__DIR__, 2) . '/README.md');
        self::assertSame(1, \preg_match('/The full default tree.*?```json\n(.*?)```/s', $readme, $tree));

        self::assertSame([], KnownSettings::unknownIn(\json_decode($tree[1], true, 32, \JSON_THROW_ON_ERROR)));
    }

    public function testEveryDocumentedSettingIsKnown(): void
    {
        $readme = (string) \file_get_contents(\dirname(__DIR__, 2) . '/README.md');
        \preg_match_all('/`([a-z][A-Za-z]*\.[a-z][A-Za-z]*)`/', \implode("\n", \preg_grep('/^\| `[a-z]+\./', \explode("\n", $readme)) ?: []), $names);
        $documented = \array_values(\array_unique(\array_filter($names[1], static fn (string $name): bool => !\str_starts_with($name, 'channels.'))));
        self::assertContains('approvals.open', $documented);
        self::assertContains('queue.maxPending', $documented);

        foreach ($documented as $name) {
            [$section, $key] = \explode('.', $name);
            self::assertSame([], KnownSettings::unknownIn([$section => [$key => 'value']]), $name);
        }
    }

    /** An account's row overrides what the face is built from, except who approves. */
    public function testEverythingAFaceIsBuiltFromButTheApproversMayBeSetPerAccount(): void
    {
        $face = (new \ReflectionMethod(DiscordChannel::class, 'faceConfig'))->invoke(new DiscordChannel(), [], 'default');

        self::assertNotSame([], $face);
        self::assertSame(
            ['accounts.*.approvals.approvers', 'accounts.*.approvalRoster'],
            KnownSettings::unknownIn(['accounts' => ['work' => $face]]),
        );
        self::assertSame(['accounts.*.slash'], KnownSettings::unknownIn(['accounts' => ['work' => ['slash' => ['deploy' => false]]]]));
    }

    /** Read per account, it would admit a person to pairing whom no answer to a tool ask is accepted from. */
    public function testAnAccountCannotChangeWhoApproves(): void
    {
        $build = new \ReflectionMethod(DiscordChannel::class, 'faceConfig');
        $rows = ['work' => ['approvalRoster' => ['guest'], 'approvals' => ['approvers' => ['guest'], 'ttlMinutes' => 5]]];
        foreach ([['jane'], []] as $approvers) {
            foreach ([['accounts' => $rows], ['access' => ['accounts' => $rows]]] as $settings) {
                $face = $build->invoke(new DiscordChannel(), ['approvals' => ['approvers' => $approvers]] + $settings, 'work');

                self::assertSame($approvers, $face['approvalRoster']);
                self::assertSame($approvers, $face['approvals']['approvers']);
                self::assertSame(5, $face['approvals']['ttlMinutes'], 'the rest of the row still counts');
            }
        }
    }
}
