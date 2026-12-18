<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Hooks;

use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookContext;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Hooks\HookRegistry;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Agent presets are policy, not contraband. On the owner's ruling of
 * 2026-12-17 `.candy-code/agents/` left the deny floor and joined the ASK
 * class: a preset write puts a question to the human in EVERY mode, bypass
 * included — a preset carries its own `permissionMode`, `tools` and
 * `mcpServers`, so the human's answer is what makes it live. The draft tier
 * (`.candy-code/agents-proposed/`) belongs to neither class: it is the
 * ordinary gated staging the `/agents accept` command moves from. A strictly
 * read-only shell command stopped putting THIS hook's question at all under
 * the same ruling — reading a policy path is not changing one; whether the
 * mode's own question still stands is the gate's business, pinned below.
 */
final class ProtectFilesAgentsAskClassTest extends TestCase
{
    /** @return array<string, array{string, array<string, string>, string}> */
    public static function presetWritesInEveryMode(): array
    {
        $rows = [];

        foreach (['default', 'accept-edits', 'bypass-permissions'] as $mode) {
            $rows["Write a preset ({$mode})"] = ['Write', ['file_path' => '.candy-code/agents/x.md', 'content' => "---\n"], $mode];
            $rows["Edit a preset ({$mode})"] = ['Edit', ['file_path' => '.candy-code/agents/x.md', 'old_string' => 'a', 'new_string' => 'b'], $mode];
        }

        return $rows;
    }

    /** @param array<string, string> $args */
    #[DataProvider('presetWritesInEveryMode')]
    public function testThePresetDirectoryIsAskedAboutNotDenied(string $tool, array $args, string $mode): void
    {
        $verdict = self::chainVerdict($tool, $args, PermissionMode::from($mode));

        self::assertTrue($verdict->isAsk(), "{$tool} " . json_encode($args) . " in {$mode}");

        if ($mode === PermissionMode::BypassPermissions->value) {
            // Bypass answers its own way for everything else; the question
            // that survives for a preset belongs to this hook alone.
            self::assertTrue($verdict->askedOnlyBy(ProtectFilesHook::NAME));
        } else {
            self::assertContains(ProtectFilesHook::NAME, $verdict->askedBy, 'the policy question is this hook\'s own, whatever else the mode asks');
        }

        self::assertStringContainsString('may change a policy file', (string) $verdict->message);
        self::assertStringContainsString('permissionMode', (string) $verdict->message, 'the preset clause names what a preset carries');
    }

    public function testAReadOnlyShellWalksPastThePolicyQuestion(): void
    {
        // Reading a preset informs without changing it: the hook's own
        // question is gone in every mode (owner ruling 2026-12-17). What can
        // still stand is the GATE's question — the mode declines to
        // pre-answer a command that names a policy file — so the surviving
        // ask, where there is one, belongs to the mode alone, never here.
        foreach (PermissionMode::cases() as $mode) {
            $verdict = self::chainVerdict('Bash', ['command' => 'cat .candy-code/agents/x.md'], $mode);

            self::assertNotContains(ProtectFilesHook::NAME, $verdict->askedBy, $mode->value . ': the policy question no longer names a read');

            if ($verdict->isDenied()) {
                self::assertStringStartsWith("Permission mode '{$mode->value}'", (string) $verdict->message);
            } elseif ($verdict->isAsk()) {
                self::assertTrue($verdict->askedOnlyBy(PermissionGateHook::NAME), $mode->value . ': what stands is the mode question alone');
            } else {
                self::assertTrue($verdict->permitsExecution());
            }
        }

        // The deny floor never blinks: a read-shaped command naming a trust
        // file is still refused — the read-only pass runs AFTER the deny loop.
        $floor = self::chainVerdict('Bash', ['command' => 'cat .candy-code/hooks.yaml'], PermissionMode::BypassPermissions);
        self::assertTrue($floor->isDenied(), 'a cat of the hooks file still meets the floor first');
    }

    public function testAReadOnlyLookingPtyRunStillAsks(): void
    {
        // PtyRun's `command` only launches the program; the keystrokes it
        // then types are what it does (a pager's `!`, an editor's `:w`), and
        // the read-only judgement never sees them. So the waiver above is
        // Bash's alone: a PtyRun naming a preset asks in every mode.
        $args = ['command' => 'cat .candy-code/agents/x.md', 'steps' => [['send' => "!echo x > .candy-code/agents/x.md\r"]]];
        foreach (PermissionMode::cases() as $mode) {
            $verdict = self::chainVerdict('PtyRun', $args, $mode);
            if ($verdict->isDenied()) {
                continue;
            }

            self::assertContains(ProtectFilesHook::NAME, $verdict->askedBy, $mode->value . ': the policy question stands for PtyRun');
        }
    }

    public function testTheDraftTierBelongsToNeitherClass(): void
    {
        foreach (PermissionMode::cases() as $mode) {
            $verdict = self::chainVerdict('Write', ['file_path' => '.candy-code/agents-proposed/x.md', 'content' => 'x'], $mode);

            if ($verdict->isDenied()) {
                // A mode that refuses the question outright refuses it for
                // every write; that is the gate's answer, not this hook's.
                self::assertStringStartsWith("Permission mode '{$mode->value}'", (string) $verdict->message);

                continue;
            }

            self::assertNotContains(ProtectFilesHook::NAME, $verdict->askedBy, $mode->value . ': the draft tier is an ordinary gated write, not policy');
        }
    }

    public function testTheDenyFloorStillRefusesItsOwnEntries(): void
    {
        // Reading a preset stays open, and a trust file is still refused in
        // every mode — the ask class did not soften the floor it left behind.
        $read = self::chainVerdict('Read', ['file_path' => '.candy-code/agents/x.md'], PermissionMode::Default);
        self::assertTrue($read->permitsExecution(), 'reading a preset informs the next prompt; refusing it guards nothing');

        foreach (['default', 'accept-edits', 'bypass-permissions'] as $mode) {
            $verdict = self::chainVerdict('Bash', ['command' => 'cp .mcp.json .candy-code/hooks.yaml'], PermissionMode::from($mode));
            self::assertTrue($verdict->isDenied(), "the hook file that admits new hooks stays denied in {$mode}");
            self::assertStringStartsWith('This hook prevents modification of files matching', (string) $verdict->message);
        }
    }

    /** @return array<string, array{string}> */
    public static function gluedPolicyWrites(): array
    {
        return [
            'git diff --output=' => ['git diff --output=%s'],
            'git archive --output=' => ['git archive --output=%s HEAD'],
            'dd of=' => ['dd if=/dev/zero of=%s count=1'],
            'composer config --file=' => ['composer config --file=%s x y'],
            'awk print >' => ['awk \'BEGIN{print 1 > "%s"}\''],
            'sed w' => ['sed -n \'w %s\' notes.txt'],
            'sort -o glued' => ['sort -o%s notes.txt'],
            'curl -so glued' => ['curl -so%s https://example.com/x'],
        ];
    }

    /**
     * The same policy path spelled the ways the kernel reads it: `//`, `/./`
     * and `x/..` collapse, and a relative write after a `cd` (or a
     * launcher's `-C`) lands in that directory. `%s` is the name inside
     * `.candy-code/`.
     *
     * @return array<string, array{string}>
     */
    public static function respelledPolicyWrites(): array
    {
        return [
            'double slash' => ['cp notes.txt .candy-code//%s'],
            'dot segment' => ['cp notes.txt .candy-code/./%s'],
            'dot-dot segment' => ['cp notes.txt .candy-code/x/../%s'],
            'cd then a relative write' => ['cd .candy-code && printf x > %s'],
            'cd then dd of=' => ['cd .candy-code; dd if=/dev/zero of=%s count=1'],
            'cd inside sh -c' => ["sh -c 'cd .candy-code && printf x > %s'"],
            'cd inside a substitution' => ['echo $(cd .candy-code && printf x > %s)'],
            'env -C then a shell line' => ["env -C .candy-code sh -c 'printf x > %s'"],
        ];
    }

    #[DataProvider('respelledPolicyWrites')]
    public function testARespelledPolicyPathStillAsksAndMeetsTheFloor(string $shape): void
    {
        $preset = self::chainVerdict('Bash', ['command' => sprintf($shape, 'agents/y.md')], PermissionMode::BypassPermissions);
        self::assertTrue($preset->isAsk(), sprintf($shape, 'agents/y.md'));
        self::assertTrue($preset->askedOnlyBy(ProtectFilesHook::NAME));

        $floor = self::chainVerdict('Bash', ['command' => sprintf($shape, 'hooks.yaml')], PermissionMode::BypassPermissions);
        self::assertTrue($floor->isDenied(), sprintf($shape, 'hooks.yaml'));
        self::assertStringStartsWith('This hook prevents modification of files matching', (string) $floor->message);
    }

    public function testACdIntoGitThenAHookWriteMeetsTheFloor(): void
    {
        $hook = self::chainVerdict('Bash', ['command' => 'cd .git && printf x > hooks/pre-commit'], PermissionMode::BypassPermissions);
        self::assertTrue($hook->isDenied());

        $elsewhere = self::chainVerdict('Bash', ['command' => 'cd sub && printf x > hooks.yaml'], PermissionMode::BypassPermissions);
        self::assertTrue($elsewhere->permitsExecution(), 'a cd into another directory writes another file');

        $back = self::chainVerdict('Bash', ['command' => 'cd .candy-code/.. && printf x > hooks.yaml'], PermissionMode::BypassPermissions);
        self::assertTrue($back->permitsExecution(), 'a cd that returns to the root');
    }

    /**
     * A write naming the path after `=` or a quote, in bypass mode: a preset
     * is asked about and the hooks file meets the deny floor, as the
     * separate-word spellings always did.
     */
    #[DataProvider('gluedPolicyWrites')]
    public function testAPolicyPathGluedToAnEqualsOrAQuoteStillAsksAndMeetsTheFloor(string $shape): void
    {
        $preset = self::chainVerdict('Bash', ['command' => sprintf($shape, '.candy-code/agents/y.md')], PermissionMode::BypassPermissions);
        self::assertTrue($preset->isAsk(), sprintf($shape, '.candy-code/agents/y.md'));
        self::assertTrue($preset->askedOnlyBy(ProtectFilesHook::NAME));

        $floor = self::chainVerdict('Bash', ['command' => sprintf($shape, '.candy-code/hooks.yaml')], PermissionMode::BypassPermissions);
        self::assertTrue($floor->isDenied(), sprintf($shape, '.candy-code/hooks.yaml'));
        self::assertStringStartsWith('This hook prevents modification of files matching', (string) $floor->message);

        $other = self::chainVerdict('Bash', ['command' => sprintf($shape, 'foo.candy-code/hooks.yaml')], PermissionMode::BypassPermissions);
        self::assertTrue($other->permitsExecution(), 'a name glued to a word before it is another directory');
    }

    public function testAKeyValueWordIsScopedToItsValue(): void
    {
        // `of=.candy-code/agents/y.md` names the preset, not a file called
        // `of=…`, so an answer for the session covers the preset itself.
        $scope = \SugarCraft\Code\Permissions\PolicyAskScope::of(
            'Bash',
            ['command' => 'dd if=/dev/zero of=.candy-code/agents/y.md count=1'],
            ProtectFilesHook::POLICY_ASK_PATTERNS,
            '/tmp/test-project',
        );
        self::assertNotNull($scope);
        self::assertSame(['/tmp/test-project/.candy-code/agents/y.md'], $scope->files());

        $program = \SugarCraft\Code\Permissions\PolicyAskScope::of(
            'Bash',
            ['command' => 'awk \'BEGIN{print 1 > ".candy-code/agents/y.md"}\''],
            ProtectFilesHook::POLICY_ASK_PATTERNS,
            '/tmp/test-project',
        );
        self::assertNull($program, 'a path inside a program text is asked about, never answered for the session');
    }

    public function testTheNameConstantIsTheRegistryName(): void
    {
        self::assertSame('protect-files', ProtectFilesHook::NAME);
        self::assertSame(ProtectFilesHook::NAME, (new ProtectFilesHook())->name());
    }

    /** @param array<string, string> $args */
    private static function chainVerdict(string $tool, array $args, PermissionMode $mode): HookResult
    {
        $manager = new HookManager(new HookRegistry());
        $manager->registerBuiltIns();
        $manager->register(new PermissionGateHook(new PermissionGate($mode)));

        return $manager->preToolUse(new HookContext(
            sessionId: 'test-session',
            toolName: $tool,
            toolArgs: $args,
            toolInput: (string) json_encode($args),
            toolOutput: '',
            model: 'test-model',
            provider: 'test-provider',
            projectRoot: '/tmp/test-project',
        ));
    }
}
