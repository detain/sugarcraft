<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\Docs;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Plugins\Authorization\AuthorizationConfig;
use SugarCraft\Plugins\Authorization\AuthorizationGate;
use SugarCraft\Plugins\Authorization\Place;
use SugarCraft\Plugins\Authorization\Principal;

/** People copy the example of the setup guide, so it has to work and give the rights the guide shows. */
final class AccessGuideTest extends TestCase
{
    private const DOCS = __DIR__ . '/../../docs/';

    private const SRC = __DIR__ . '/../../src/';

    public function testTheSettingsGiveJaneWhatTheCheckerShows(): void
    {
        $guide = (string) \file_get_contents(self::DOCS . 'ACCESS.md');
        self::assertSame(1, \preg_match('/```json\n(.*?)```/s', $guide, $json));
        $settings = \json_decode($json[1], true, flags: \JSON_THROW_ON_ERROR)['channels.msteams'];
        self::assertSame('directory', $settings['access']['dmPolicy']);
        self::assertFalse($settings['authorization']['enabled'], 'the guide tries it out before it is switched on');
        $config = AuthorizationConfig::fromArray(['enabled' => true] + $settings['authorization']);

        self::assertSame(1, \preg_match('/^Grants: (.+)$/m', $guide, $grants));
        $jane = new Principal('msteams', 'u-jane', '17', 'Jane Doe');
        $access = AuthorizationGate::accessFor($config->profiles, $jane, \explode(', ', $grants[1]));
        foreach (['In a direct message' => Place::Dm, 'In a room' => Place::Room] as $title => $place) {
            $policy = $access->in($place)->policy;
            self::assertNotNull($policy);
            self::assertStringContainsString(\implode("\n", [
                "{$title}:",
                '  Profiles: reader, support',
                '  tools: ' . \implode(', ', $policy->tools),
                '  deny: ' . \implode(', ', $policy->deny),
                '  modeCeiling: ' . $policy->modeCeiling->value,
                '  commands: ' . \implode(', ', $policy->commands),
                '  approve: ' . $policy->approve->value,
            ]) . "\n", $guide);
        }
    }

    /** The section is one flat key; settings in a tree of `channels` and `msteams` are read by nobody. */
    public function testEveryExampleOfSettingsIsWhereTheBotReadsIt(): void
    {
        $examples = 0;
        foreach (['ACCESS.md', 'SECURITY.md', 'SPEC.md', '../README.md'] as $page) {
            \preg_match_all('/```json\n(.*?)```/s', (string) \file_get_contents(self::DOCS . $page), $blocks);
            foreach ($blocks[1] as $json) {
                $settings = \json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
                self::assertArrayNotHasKey('channels', $settings, $page);
                $examples += (int) isset($settings['channels.msteams']);
            }
        }
        self::assertGreaterThanOrEqual(3, $examples);
    }

    /** What an operator is told to look for in the log has to be what is written there. */
    #[DataProvider('events')]
    public function testTheGuideNamesLogEventsThatExist(string $event, string $file): void
    {
        self::assertStringContainsString("`{$event}`", (string) \file_get_contents(self::DOCS . 'ACCESS.md'));
        self::assertMatchesRegularExpression("/'(channels\\.msteams\\.)?{$event}'/", (string) \file_get_contents(self::SRC . $file));
    }

    /** @return iterable<array{string, string}> */
    public static function events(): iterable
    {
        yield ['msteams_access_refused', 'Access/AccessDoor.php'];
        yield ['msteams_access_unavailable', 'Access/AccessDoor.php'];
        yield ['msteams_channel_refused', 'MsTeams/MsTeamsAccount.php'];
        yield ['msteams_conversation_type_missing', 'MsTeams/MsTeamsAccount.php'];
        yield ['service_url_refused', 'MsTeamsChannel.php'];
        yield ['msteams_group_not_enabled', 'MsTeams/MsTeamsAccount.php'];
        yield ['msteams_rest_error', 'MsTeams/Rest.php'];
        yield ['approvers_not_used', 'MsTeamsChannel.php'];
        yield ['dm_policy_directory_without_access_control', 'MsTeamsChannel.php'];
    }

    public function testTheGuideAndTheReadmeLeadToEachOther(): void
    {
        foreach (['ACCESS.md' => ['SECURITY.md'], 'SECURITY.md' => ['ACCESS.md'], '../README.md' => ['docs/ACCESS.md', 'docs/SECURITY.md']] as $page => $links) {
            foreach ($links as $link) {
                self::assertStringContainsString("]({$link})", (string) \file_get_contents(self::DOCS . $page));
            }
        }
    }
}
