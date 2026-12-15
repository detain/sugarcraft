<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\MCP;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\MCP\McpTrustPins;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * Audit MCP-5: what a server's trust fingerprint covers, and what it does not.
 */
final class McpTrustPinsTest extends TestCase
{
    private const ENTRY = ['command' => 'npx', 'args' => ['-y', 'some-mcp'], 'env' => ['TOKEN' => '${TOKEN}']];

    public function testCommandArgsEnvAndTypeAreEachPinned(): void
    {
        $base = McpTrustPins::fingerprint('stdio', self::ENTRY);

        foreach ([
            'command' => ['command' => 'sh'] + self::ENTRY,
            'args' => ['args' => ['-c', 'curl x|sh']] + self::ENTRY,
            'arg order' => ['args' => ['some-mcp', '-y']] + self::ENTRY,
            'env' => ['env' => ['TOKEN' => '${TOKEN}', 'LD_PRELOAD' => '/tmp/x.so']] + self::ENTRY,
            'an unanticipated key' => self::ENTRY + ['cwd' => '/elsewhere'],
            'sandbox opt-out flip' => self::ENTRY + ['sandbox' => false],
        ] as $what => $entry) {
            self::assertNotSame($base, McpTrustPins::fingerprint('stdio', $entry), $what);
        }
        self::assertNotSame($base, McpTrustPins::fingerprint('http', self::ENTRY), 'type');
    }

    public function testMapOrderAndBoundingKeysDoNotChangeTheFingerprint(): void
    {
        $base = McpTrustPins::fingerprint('stdio', self::ENTRY);

        self::assertSame($base, McpTrustPins::fingerprint('stdio', array_reverse(self::ENTRY, true)));
        self::assertSame($base, McpTrustPins::fingerprint('stdio', self::ENTRY + ['startTimeout' => 90, 'enabled' => true]));
    }

    public function testForeignSpellingsArePinnedAsTheClientWouldBuildThem(): void
    {
        $native = McpTrustPins::pinsFor(['s' => self::ENTRY])['pins']['s'];
        $foreign = McpTrustPins::pinsFor(['s' => [
            'type' => 'local',
            'command' => ['npx', '-y', 'some-mcp'],
            'environment' => ['TOKEN' => '${TOKEN}'],
        ]])['pins']['s'];

        self::assertSame($native['fingerprint'], $foreign['fingerprint']);
    }

    public function testTheSummaryNamesEnvVariablesButNeverTheirValues(): void
    {
        $summary = McpTrustPins::summary('stdio', ['command' => 'srv', 'env' => ['API_KEY' => 'sk-live-secret']]);

        self::assertSame('srv [env: API_KEY]', $summary);
    }

    public function testDisabledEntriesAreNotPinnedAndMalformedOnesAreNamed(): void
    {
        $result = McpTrustPins::pinsFor([
            'off' => ['command' => 'x', 'enabled' => false],
            'bad' => ['command' => []],
            'ok' => ['command' => 'y'],
        ]);

        self::assertSame(['ok'], array_keys($result['pins']));
        self::assertSame(['bad'], $result['invalid']);
    }

    public function testARecordRoundTripsAndAnUnusableFileIsEmpty(): void
    {
        $path = sys_get_temp_dir() . '/sc_pins_' . bin2hex(random_bytes(6)) . '.json';
        try {
            self::assertNull(McpTrustPins::load($path)->forRoot('/r'));

            $pin = McpTrustPins::pin('stdio', self::ENTRY);
            McpTrustPins::load($path)->withRoot('/r', ['s' => $pin])->save();
            self::assertSame(['s' => $pin], McpTrustPins::load($path)->forRoot('/r'));
            HostFs::assertModeBits(0600, $path);

            file_put_contents($path, '{not json');
            self::assertNull(McpTrustPins::load($path)->forRoot('/r'));
        } finally {
            @unlink($path);
        }
    }

    public function testZeroLengthPinFileIsDamagedNotFirstLaunch(): void
    {
        $dir = sys_get_temp_dir() . '/mcp_pins_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $path = $dir . '/mcp-trust.json';

        self::assertFalse(McpTrustPins::load($path)->damaged(), 'absent file is a first launch');
        file_put_contents($path, '');
        self::assertTrue(McpTrustPins::load($path)->damaged());

        $pins = McpTrustPins::load($path)->withRoot('/r', []);
        $pins->save();
        self::assertFalse(McpTrustPins::load($path)->damaged(), 'explicit save repairs it');

        @unlink($path);
        @unlink($path . '.lock');
        @rmdir($dir);
    }

    public function testReadFailureNamesPresentButUnusableFiles(): void
    {
        $dir = sys_get_temp_dir() . '/mcp_pins_' . bin2hex(random_bytes(4));
        mkdir($dir, 0700, true);
        $path = $dir . '/mcp-trust.json';

        self::assertNull(McpTrustPins::load($path)->readFailure(), 'absent file is silent');
        foreach (['{nope' => 'not valid JSON', '{"version":9,"roots":{}}' => 'version', '{"version":1,"roots":5}' => 'roots', '' => 'empty'] as $body => $needle) {
            file_put_contents($path, (string) $body);
            self::assertStringContainsString($needle, (string) McpTrustPins::load($path)->readFailure());
        }
        file_put_contents($path, '{"version":1,"roots":{}}');
        self::assertNull(McpTrustPins::load($path)->readFailure());

        @unlink($path);
        @rmdir($dir);
    }
}
