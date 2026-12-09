<?php

declare(strict_types=1);

namespace SugarCraft\McpClient\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\McpClient\StdioMcpServer;

/**
 * P3-7 S6 MUST-FOLD (a): the additive spawn-default factory.
 *
 * StdioMcpServer::new() curates the child environment to a usable PATH (plus
 * HOME when the parent has one) with the caller's overlay merged last, while
 * the PUBLIC constructor keeps its historical full-inheritance shape — byte
 * for byte — because every existing caller depends on it. The pins below
 * discriminate both directions: a factory that leaked the parent environment
 * reddens the sentinel arm; a constructor whose default changed reddens the
 * historical-shape arm; a planner/curated caller that got second-guessed by
 * the factory reddens the passthrough arms.
 */
final class StdioMcpServerSpawnEnvTest extends TestCase
{
    public function testTheConstructorDefaultKeepsTheHistoricalFullInheritanceShape(): void
    {
        // env: [] + no removals and no curation means "inherit everything":
        // buildEnv() answers null (the full-inheritance sentinel), exactly as
        // it did before the factory existed.
        $server = new StdioMcpServer(name: 'legacy', command: '/bin/true');
        $this->assertNull($this->spawnEnvOf($server));
    }

    public function testTheFactoryCuratesToPathHomePlusOverlayAndNeverLeaksSecrets(): void
    {
        $secret = 'CRUSH_S6_LEAK_' . strtoupper(bin2hex(random_bytes(6)));
        putenv($secret . '=do-not-spawn-me');
        $this->assertSame('do-not-spawn-me', getenv($secret), 'the fixture must be live in the parent');
        try {
            $server = StdioMcpServer::new(
                name: 'curated',
                command: '/bin/true',
                env: ['S6_OVERLAY' => 'kept-last'],
            );
            $env = $this->spawnEnvOf($server);
        } finally {
            putenv($secret);
        }

        $this->assertIsArray($env);
        $this->assertArrayNotHasKey($secret, $env, 'the ambient secret must not reach the child');

        $expected = ['PATH' => (string) getenv('PATH')];
        $home = getenv('HOME');
        if ($home !== false && $home !== '') {
            $expected['HOME'] = $home;
        }
        $expected['S6_OVERLAY'] = 'kept-last';
        $this->assertSame($expected, $env);
    }

    public function testTheCallerOverlayWinsOverTheCuratedBase(): void
    {
        $server = StdioMcpServer::new(
            name: 'override',
            command: '/bin/true',
            env: ['PATH' => '/s6/custom/bin'],
        );
        $env = $this->spawnEnvOf($server);
        $this->assertSame('/s6/custom/bin', $env['PATH'] ?? null);
    }

    public function testAFactoryWithoutAUsableParentPathIsRefusedLoudly(): void
    {
        $savedPath = getenv('PATH');
        putenv('PATH=');
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('containment requires a usable PATH from the parent');
            StdioMcpServer::new(name: 'pathless', command: '/bin/true');
        } finally {
            if ($savedPath !== false) {
                putenv('PATH=' . $savedPath);
            }
        }
    }

    public function testACallerSuppliedFullCurationPassesThroughUntouched(): void
    {
        // curatedEnv is exclusive — it arrives as the child environment verbatim.
        $server = StdioMcpServer::new(
            name: 'handed',
            command: '/bin/true',
            curatedEnv: ['PATH' => '/handed/only'],
        );
        $this->assertSame(['PATH' => '/handed/only'], $this->spawnEnvOf($server));

        // Pairing curation with an overlay is the shape the constructor door
        // refuses; the factory must not launder past it.
        $this->expectException(\InvalidArgumentException::class);
        StdioMcpServer::new(
            name: 'laundered',
            command: '/bin/true',
            env: ['S6_OVERLAY' => 'kept-last'],
            curatedEnv: ['PATH' => '/handed/only'],
        );
    }

    public function testAPlanningCallerKeepsItsOwnEnvironmentOwnership(): void
    {
        // With a spawn planner the caller owns the whole spec; the factory
        // passes through untouched — the historical merge shape (ambient +
        // overlay) proves no curation was second-guessed onto it.
        $secret = 'CRUSH_S6_PLANNER_' . strtoupper(bin2hex(random_bytes(6)));
        putenv($secret . '=mine-to-handle');
        try {
            $planner = static function (array $spec): array {
                return $spec;
            };
            $server = StdioMcpServer::new(
                name: 'planned',
                command: '/bin/true',
                env: ['S6_OVERLAY' => 'kept-last'],
                spawnPlanner: $planner,
            );
            $env = $this->spawnEnvOf($server);
        } finally {
            putenv($secret);
        }

        $this->assertIsArray($env);
        $this->assertSame('kept-last', $env['S6_OVERLAY'] ?? null);
        $this->assertArrayHasKey($secret, $env, 'a planner caller keeps the historical ambient shape');
    }

    /**
     * Read the child environment the server would spawn with. Null is the
     * historical full-inheritance sentinel; an array is exactly what the
     * child receives.
     *
     * @return array<string,string>|null
     */
    private function spawnEnvOf(StdioMcpServer $server): ?array
    {
        $buildEnv = new \ReflectionMethod(StdioMcpServer::class, 'buildEnv');

        return $buildEnv->invoke($server);
    }
}
