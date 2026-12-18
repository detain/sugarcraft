<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host\Commands;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandEffect;
use SugarCraft\Code\Host\Commands\CommandEffectKind;
use SugarCraft\Code\Host\Commands\PermissionsCommand;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\Role;

/**
 * `/permissions` meets the session's policy answers. A protect-files question
 * answered with `a` (one file) or a twice-pressed `d` (a whole protected
 * directory) leaves a grant that is neither a memo rule nor a saved rule — it
 * lives in `PolicyPathGrants` and must be LISTED and TAKEN BACK through its
 * own heading and its own verb, `/permissions revoke-path <n>|all`. These pins
 * hold the three promises that make that safe to read: the rows are numbered
 * the way `revoke-path` numbers them; a policy answer never rides the memo's
 * revoke (one verb, one store); and none of it is ever written to disk, so a
 * session that allowed a path quietly stops allowing it the moment the row is
 * revoked — or the session ends.
 */
#[Group('permissions')]
final class PermissionsCommandPolicyGrantsTest extends TestCase
{
    private string $project = '';

    private string $skillFile = '';

    private string $skillDir = '';

    private string $workflowDir = '';

    private string $workflowFile = '';

    protected function setUp(): void
    {
        $this->project = sys_get_temp_dir() . '/crush-perm-paths-' . \bin2hex(\random_bytes(6));
        $this->skillDir = $this->project . '/.candy-code/skills';
        $this->workflowDir = $this->project . '/.candy-code/workflows';
        $this->skillFile = $this->skillDir . '/a.md';
        $this->workflowFile = $this->workflowDir . '/deploy.sh';
        \mkdir($this->skillDir, 0700, true);
        \mkdir($this->workflowDir, 0700, true);
    }

    protected function tearDown(): void
    {
        if ($this->project !== '' && \is_dir($this->project)) {
            \exec('rm -rf ' . \escapeshellarg($this->project) . ' 2>&1');
        }
    }

    public function testPolicyRowsAppearUnderTheirOwnHeading(): void
    {
        [$result, $body] = $this->ask($this->permCtx($this->twoPathGrants()), '/permissions');

        self::assertStringContainsString('Session policy grants (2)', $body, 'the heading counts its own rows');
        self::assertStringContainsString($this->policyFileRow(), $body, 'the file row names its kind');
        self::assertStringContainsString($this->policyDirRow(), $body, 'the dir row names its kind');
        self::assertStringContainsString('revoke-path <n>', $body, 'the hint teaches the verb that owns these rows');
        self::assertSame([], $result->effects, 'listing changes nothing');
    }

    public function testEmptyPolicyGrantsAddNoNoise(): void
    {
        [, $body] = $this->ask($this->permCtx(PolicyPathGrants::new()), '/permissions');

        self::assertStringNotContainsString('Session policy grants', $body, 'an empty store prints no heading at all');
    }

    public function testAContextCarryingNoPolicyStorePrintsThePlainReport(): void
    {
        $plain = CommandContext::new(
            root: $this->project,
            workspace: WorkspaceContext::new(root: $this->project),
            permissionGate: new PermissionGate(PermissionMode::Default),
            grants: SessionPermissionMemo::new(),
        );

        [, $plainBody] = $this->ask($plain, '/permissions');
        [, $nullBody] = $this->ask($this->permCtx(null), '/permissions');
        [, $emptyBody] = $this->ask($this->permCtx(PolicyPathGrants::new()), '/permissions');

        self::assertSame($plainBody, $nullBody, 'a driver that carries no store prints exactly what it printed before');
        self::assertSame($plainBody, $emptyBody, 'and so does an empty one — no section, no blank line, no reflow');
    }

    public function testRevokeOnePathTakesBackExactlyThatRow(): void
    {
        [$result, $body] = $this->ask($this->permCtx($this->twoPathGrants()), '/permissions revoke-path 1');

        self::assertStringContainsString('Took back the session grant for', $body);
        self::assertStringContainsString($this->workflowFile, $body, 'the row names what it removed');

        $effect = $this->policyEffect($result);
        self::assertNotNull($effect, 'the answer carries exactly one path effect');
        $kept = $effect->policyGrants();
        self::assertNotNull($kept);
        self::assertFalse($kept->covers($this->workflowFile), 'the revoked file row is no longer answered');
        self::assertTrue($kept->covers($this->skillFile), 'the directory row stands exactly as it was');
        self::assertCount(1, $kept->entries(), 'one row taken, one row left — nothing else moved');
    }

    public function testRevokeTheLastRowReportsOnlyWhatRemains(): void
    {
        [$result, $body] = $this->ask($this->permCtx($this->twoPathGrants()), '/permissions revoke-path 2');

        self::assertStringContainsString('Took back the session grant for', $body);
        self::assertStringContainsString($this->skillDir, $body, 'the row it took is named in the answer');
        $effect = $this->policyEffect($result);
        self::assertNotNull($effect);
        self::assertNotNull($effect->policyGrants());
        self::assertSame([$this->workflowFile], \array_values(
            \array_map(static fn (array $entry): string => $entry['path'], $effect->policyGrants()->entries()),
        ), 'the file row is what stands');

        [$again, $againBody] = $this->ask(
            $this->permCtx($this->twoPathGrants()->without(1)),
            '/permissions revoke-path 2',
        );
        self::assertStringContainsString('Usage: /permissions revoke-path', $againBody, 'a number past the rows is usage, not a guess');
        self::assertSame([], $again->effects);
    }

    public function testRevokeAllPathsClearsTheWholeStore(): void
    {
        [$result, $body] = $this->ask($this->permCtx($this->twoPathGrants()), '/permissions revoke-path all');

        self::assertStringContainsString('Took back all 2 session policy grants', $body);

        $effect = $this->policyEffect($result);
        self::assertNotNull($effect);
        self::assertNotNull($effect->policyGrants());
        self::assertTrue($effect->policyGrants()->isEmpty(), 'all means every row, not the first one');
    }

    public function testAnEmptyStoreSaysSoRatherThanTakingBackZeroThings(): void
    {
        foreach (['/permissions revoke-path 1', '/permissions revoke-path all'] as $text) {
            [$result, $body] = $this->ask($this->permCtx(PolicyPathGrants::new()), $text);

            self::assertStringContainsString('No session policy grants', $body, $text);
            self::assertSame([], $result->effects, $text . ' — saying so changes nothing');
        }
    }

    public function testOutOfRangeNumbersAndBlanksAnswerWithUsage(): void
    {
        foreach (['/permissions revoke-path 9', '/permissions revoke-path x', '/permissions revoke-path'] as $text) {
            [$result, $body] = $this->ask($this->permCtx($this->twoPathGrants()), $text);

            self::assertStringContainsString('Usage: /permissions revoke-path', $body, $text);
            self::assertStringContainsString($this->policyFileRow(), $body, $text . ' — the rows are re-printed to point at');
            self::assertSame([], $result->effects, $text . ' — a bad number is not a half-revoke');
        }
    }

    public function testNoPolicyStoreSaysThereIsNothingToList(): void
    {
        foreach (['/permissions revoke-path 1', '/permissions revoke-path all'] as $text) {
            [$result, $body] = $this->ask($this->permCtx(null), $text);

            self::assertStringContainsString('No session policy grants', $body, $text);
            self::assertSame([], $result->effects, $text);
        }
    }

    public function testTheMemoRevokeNeverReachesThePathStore(): void
    {
        $memo = SessionPermissionMemo::new()
            ->withGrant('Bash', ['command' => 'ls'], $this->project)
            ->withGrant('Bash', ['command' => 'make'], $this->project);
        $context = CommandContext::new(
            root: $this->project,
            workspace: WorkspaceContext::new(root: $this->project),
            permissionGate: new PermissionGate(PermissionMode::Default),
            grants: $memo,
            policyGrants: $this->twoPathGrants(),
        );

        [$result, $body] = $this->ask($context, '/permissions revoke 1');

        $kinds = \array_map(static fn (CommandEffect $effect): string => $effect->kind->value, $result->effects);
        self::assertNotContains(CommandEffectKind::SetPolicyGrants->value, $kinds, 'the memo verb never emits a path effect');
        self::assertStringContainsString('Revoked', $body, 'the memo answer names the memo row it took');
        self::assertStringNotContainsString('Took back the session grant for', $body);
    }

    /**
     * @return array{0: \SugarCraft\Code\Host\Commands\CommandResult, 1: string}
     */
    private function ask(CommandContext $context, string $text): array
    {
        $result = (new PermissionsCommand())->run($context, $text);
        $last = $result->rows[\count($result->rows) - 1];
        self::assertSame(Role::Assistant, $last->role, $text);

        return [$result, (string) $last->content];
    }

    private function permCtx(?PolicyPathGrants $paths): CommandContext
    {
        return CommandContext::new(
            root: $this->project,
            workspace: WorkspaceContext::new(root: $this->project),
            permissionGate: new PermissionGate(PermissionMode::Default),
            grants: SessionPermissionMemo::new(),
            policyGrants: $paths,
        );
    }

    private function twoPathGrants(): PolicyPathGrants
    {
        return PolicyPathGrants::new()->withFile($this->workflowFile)->withDir($this->skillDir);
    }

    private function policyFileRow(): string
    {
        return '  1. ' . $this->workflowFile . ' — this file only';
    }

    private function policyDirRow(): string
    {
        return '  2. ' . $this->skillDir . ' — everything under this directory';
    }

    private function policyEffect(object $result): ?CommandEffect
    {
        foreach ($result->effects as $effect) {
            if ($effect->kind === CommandEffectKind::SetPolicyGrants) {
                return $effect;
            }
        }

        return null;
    }
}
