<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Background\DelegatedPermissionGate;
use SugarCraft\Code\Permissions\ChannelToolScope;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\ToolCall;
use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\ApproveLevel;
use SugarCraft\Plugins\Authorization\ModeCeiling;

/**
 * A gate is copied, rebuilt in another mode and replaced on the way to the
 * call it judges, and a limit that is lost on the way is lost silently: the
 * call simply runs. So every place that makes a gate is listed here with what
 * happens to the limits, and everything a gate hands out is tried.
 */
final class PermissionGateHandOverTest extends TestCase
{
    /**
     * Every `new PermissionGate(` in the source, by file. A new one belongs
     * here once it ends in `withLimitsOf()` or needs no limits.
     */
    private const BUILT = [
        // The launch's own gate, and the factory whose product AgentManager puts under the limits.
        'Cli/Bootstrap.php' => 2,
        // Under the limits of the delegating session's gate, both of them.
        'Agents/AgentManager.php' => 1,
        'Background/DelegatedPermissionGate.php' => 1,
        // The session's gate in the session's mode, limited in the same place.
        'Host/SessionHost.php' => 1,
        // Reads the configured rules only; the limits of the turn are asked beside it.
        'Tools/BuiltIn/WebFetch.php' => 1,
        // A note about a plan. The run is judged by the session's gate.
        'Workflows/PlanCommandLint.php' => 2,
    ];

    /** Who may put one limit on a gate or read one off it. Everybody else copies them all, or asks isLimited(). */
    private const KNOW_THE_LIMITS = ['Host/SessionHost.php'];

    public function testEveryPlaceThatBuildsAGateIsKnown(): void
    {
        $found = [];
        foreach (self::sources() as $file => $source) {
            $built = 0;
            $tokens = self::code($source);
            foreach ($tokens as $i => $token) {
                $next = $tokens[$i + 1] ?? null;
                if ($token->id === \T_NEW && $next !== null && \in_array($next->id, [\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED], true)
                    && preg_match('/(^|\\\\)PermissionGate$/D', $next->text) === 1) {
                    $built++;
                }
            }
            if ($built > 0) {
                $found[$file] = $built;
            }
        }
        $expected = self::BUILT;
        ksort($expected);
        ksort($found);

        self::assertSame($expected, $found);
    }

    public function testNobodyCopiesOneLimitByHand(): void
    {
        $found = [];
        foreach (self::sources() as $file => $source) {
            $tokens = self::code($source);
            foreach ($tokens as $i => $token) {
                if ($token->id === \T_STRING && \in_array($token->text, ['channelScope', 'withChannelScope', 'withAccess', 'withAccessPolicy'], true)
                    && \in_array($tokens[$i - 1]->id ?? 0, [\T_OBJECT_OPERATOR, \T_NULLSAFE_OBJECT_OPERATOR], true)
                    && ($tokens[$i + 1]->text ?? '') === '(') {
                    $found[$file] = true;
                }
            }
        }

        self::assertSame(self::KNOW_THE_LIMITS, array_keys($found));
    }

    /** @return iterable<string, array{\Closure(PermissionGate): PermissionGate}> */
    public static function handOvers(): iterable
    {
        yield 'clone' => [static fn (PermissionGate $g): PermissionGate => clone $g];
        yield 'withMode' => [static fn (PermissionGate $g): PermissionGate => $g->withMode(PermissionMode::BypassPermissions)];
        yield 'relaunchedIn' => [static fn (PermissionGate $g): PermissionGate => $g->relaunchedIn(PermissionMode::BypassPermissions)];
        yield 'withSessionRules' => [static fn (PermissionGate $g): PermissionGate => $g->withSessionRules([])];
        yield 'withTurnGrants' => [static fn (PermissionGate $g): PermissionGate => $g->withTurnGrants([], [])];
        yield 'withReadOnlyAutoAllow' => [static fn (PermissionGate $g): PermissionGate => $g->withReadOnlyAutoAllow(true)];
        yield 'withChannelScope' => [static fn (PermissionGate $g): PermissionGate => $g->withChannelScope(null)];
        yield 'withAccess' => [static fn (PermissionGate $g): PermissionGate => $g->withAccess(null)];
        yield 'withAccessPolicy' => [static fn (PermissionGate $g): PermissionGate => $g->withAccessPolicy(self::policy())];
        yield 'withLimitsOf' => [static fn (PermissionGate $g): PermissionGate => (new PermissionGate(PermissionMode::BypassPermissions))->withLimitsOf($g)];
        yield 'a second hand-over' => [static fn (PermissionGate $g): PermissionGate => $g->withMode(PermissionMode::AcceptEdits)->withMode(PermissionMode::BypassPermissions)];
        yield 'a daemon of a session' => [static fn (PermissionGate $g): PermissionGate => DelegatedPermissionGate::foresee($g)];
        foreach (PermissionMode::cases() as $mode) {
            yield 'a daemon under ' . $mode->value => [static fn (PermissionGate $g): PermissionGate => DelegatedPermissionGate::clamp(
                EngineBackend::new(new ScriptedProvider([]), 'stub')->withPermissionGate($g),
                $mode->value,
                'this',
            )->permissionGate() ?? new PermissionGate(PermissionMode::BypassPermissions)];
        }
    }

    /** @param \Closure(PermissionGate): PermissionGate $handOver */
    #[DataProvider('handOvers')]
    public function testTheLimitsAreStillThereAfterwards(\Closure $handOver): void
    {
        $gate = $handOver((new PermissionGate(PermissionMode::BypassPermissions))
            ->withChannelScope(ChannelToolScope::of('a room', 'group', [], [], ['WebFetch']))
            ->withAccessPolicy(self::policy()));

        self::assertSame(PermissionDecision::Deny, $gate->evaluate(new ToolCall('Bash', ['command' => 'touch a'])), 'not listed for the person');
        self::assertSame(PermissionDecision::Deny, $gate->evaluate(new ToolCall('WebFetch', ['url' => 'https://example.com'])), 'denied to the room');
        self::assertSame(PermissionDecision::Allow, $gate->evaluate(new ToolCall('Read', ['file_path' => 'a'])));
        self::assertTrue($gate->mode()->strictness() >= PermissionMode::AcceptEdits->strictness(), 'the ceiling still caps the mode');
    }

    /** A method added later that returns a gate has to be tried above. */
    public function testEveryMethodThatReturnsAGateIsTried(): void
    {
        $tried = array_keys(iterator_to_array(self::handOvers()));
        foreach ((new \ReflectionClass(PermissionGate::class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (\in_array((string) $method->getReturnType(), ['self', 'static', '?self', '?static'], true)) {
                self::assertContains($method->getName(), $tried);
            }
        }
    }

    private static function policy(): AccessPolicy
    {
        return new AccessPolicy(['Read', 'WebFetch'], [], ModeCeiling::AcceptEdits, [], ApproveLevel::None);
    }

    /** @return iterable<string, string> */
    private static function sources(): iterable
    {
        $root = \dirname(__DIR__, 2) . '/src/';
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = str_replace('\\', '/', substr((string) $file, \strlen($root)));
            if (str_ends_with($name, '.php') && !str_starts_with($name, 'Permissions/')) {
                $files[$name] = (string) file_get_contents((string) $file);
            }
        }
        ksort($files);

        yield from array_filter($files, static fn (string $source): bool => str_contains($source, 'PermissionGate') || str_contains($source, 'Scope(') || str_contains($source, 'withAccess'));
    }

    /** @return list<\PhpToken> $source without comments and spaces */
    private static function code(string $source): array
    {
        return array_values(array_filter(\PhpToken::tokenize($source), static fn (\PhpToken $token): bool => !$token->isIgnorable()));
    }
}
