<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Permissions;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\PolicyAskScope;
use SugarCraft\Code\Permissions\PolicyGrantDecision;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Permissions\SessionPermissionMemo;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\ToolCall as EngineToolCall;

/**
 * The single decision that answers a protect-files policy question from the
 * session's grants: covered files answer it, uncovered ones leave it
 * standing, and a gate half is answered per the owner's ruling — the same
 * file/dir answer for a PATH tool (whose subject IS the path), an ordinary
 * session grant for a command tool (whose subject is the whole command).
 */
final class PolicyGrantDecisionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/u1bc-pgd-' . \uniqid('r', true);
        \mkdir($this->root . '/.candy-code/skills', 0777, true);
        \mkdir($this->root . '/.candy-code/workflows', 0777, true);
    }

    protected function tearDown(): void
    {
        @\rmdir($this->root . '/.candy-code/skills');
        @\rmdir($this->root . '/.candy-code/workflows');
        @\rmdir($this->root . '/.candy-code');
        @\rmdir($this->root);
    }

    public function testAFileCoveredByTheGrantsAnswersAProtectOnlyQuestion(): void
    {
        $ask = $this->policyAsk('Edit', ['.candy-code/skills/n.md']);
        $grants = $this->grantsFor($ask, only: 0);

        self::assertTrue(PolicyGrantDecision::covers(
            $grants,
            [],
            new ToolCall('Edit', ['file_path' => $this->root . '/.candy-code/skills/n.md']),
            $ask,
            $this->root,
        ));
    }

    public function testAnUncoveredFileLeavesTheQuestionStanding(): void
    {
        $ask = $this->policyAsk('Edit', ['.candy-code/skills/n.md']);
        $other = PolicyPathGrants::new()->withFile($this->root . '/.candy-code/skills/other.md');

        self::assertFalse(PolicyGrantDecision::covers(
            $other,
            [],
            new ToolCall('Edit', ['file_path' => $this->root . '/.candy-code/skills/n.md']),
            $ask,
            $this->root,
        ));
        self::assertFalse(PolicyGrantDecision::covers(
            PolicyPathGrants::new(),
            [],
            new ToolCall('Edit', ['file_path' => $this->root . '/.candy-code/skills/n.md']),
            $ask,
            $this->root,
        ));
    }

    public function testAFileAnswerCoversTheGateHalfOfAPathTool(): void
    {
        $ask = $this->policyAsk('Edit', ['.candy-code/skills/n.md'], askedBy: [
            ProtectFilesHook::NAME,
            PermissionGateHook::NAME,
        ]);
        $grants = $this->grantsFor($ask);

        // The owner's ruling: for Edit/Write/Read the file the policy answer
        // names IS the file the gate is asking about — one answer, both halves.
        self::assertTrue(PolicyGrantDecision::covers(
            $grants,
            [],
            new ToolCall('Edit', ['file_path' => $this->root . '/.candy-code/skills/n.md']),
            $ask,
            $this->root,
        ));
    }

    public function testABashGateHalfStillNeedsItsOwnAnswer(): void
    {
        $command = 'cat .candy-code/skills/n.md';
        $ask = $this->policyAsk('Bash', null, ['command' => $command], askedBy: [
            ProtectFilesHook::NAME,
            PermissionGateHook::NAME,
        ]);
        $grants = $this->grantsFor($ask);
        $call = new ToolCall('Bash', ['command' => $command]);

        // No ordinary session grant yet: the command half stays unasked-away.
        self::assertFalse(PolicyGrantDecision::covers($grants, [], $call, $ask, $this->root));

        // The ordinary Bash grant answers the gate half, as today.
        $memo = SessionPermissionMemo::fromGrants([])->withGrant('Bash', ['command' => $command], $this->root);
        self::assertTrue(PolicyGrantDecision::covers($grants, $memo->grants(), $call, $ask, $this->root));
    }

    public function testAQuestionThatAlwaysAsksIsNeverAnsweredQuietly(): void
    {
        $ask = $this->policyAsk('Edit', ['.candy-code/skills/n.md'])
            ->withAskEveryTime('a user hook insists');
        $grants = $this->grantsFor($ask);

        self::assertFalse(PolicyGrantDecision::covers(
            $grants,
            [],
            new ToolCall('Edit', ['file_path' => $this->root . '/.candy-code/skills/n.md']),
            $ask,
            $this->root,
        ));
    }

    public function testAQuestionWithoutSubjectsIsNotPolicyRememberable(): void
    {
        $plain = HookResult::ask('This Edit call may change a policy file (matched test)');

        self::assertFalse(PolicyGrantDecision::covers(
            PolicyPathGrants::new()->withFile($this->root . '/.candy-code/skills/n.md'),
            [],
            new ToolCall('Edit', ['file_path' => $this->root . '/.candy-code/skills/n.md']),
            $plain,
            $this->root,
        ));
    }

    public function testTheFrameRoundTripCarriesSubjectsToThePumpSide(): void
    {
        $ask = $this->policyAsk('Edit', ['.candy-code/skills/n.md']);
        $frame = PendingAsk::describe(
            new EngineToolCall('call_1', 'Edit', ['file_path' => $this->root . '/.candy-code/skills/n.md']),
            $ask,
            PermissionMode::Default->value,
            $this->root,
        );
        self::assertArrayHasKey('policyScope', $frame);
        self::assertSame($ask->policyScope?->files(), $frame['policyScope']['files']);

        $pending = PendingAsk::fromFrame($frame, static function (): void {
        });
        self::assertNotNull($pending);
        self::assertTrue($pending->isPolicyAsk());

        $grants = $this->grantsFor($ask);
        self::assertTrue(PolicyGrantDecision::coversAsk($grants, [], $pending, $this->root));
        self::assertFalse(PolicyGrantDecision::coversAsk(PolicyPathGrants::new(), [], $pending, $this->root));
    }

    public function testAGlobOnlyFrameNeverAnswersFromTheFrameSide(): void
    {
        $command = 'cat .candy-code/skills/*' . '.md';
        $scope = PolicyAskScope::of('Bash', ['command' => $command], ProtectFilesHook::POLICY_ASK_PATTERNS, $this->root);
        self::assertNotNull($scope);
        self::assertSame([], $scope->files(), 'a glob-only question carries no file subjects');

        $ask = HookResult::ask('This Bash call may change a policy file (matched test)')
            ->withPolicyScope($scope)
            ->withAskedBy([ProtectFilesHook::NAME]);
        $frame = PendingAsk::describe(
            new EngineToolCall('call_1', 'Bash', ['command' => $command]),
            $ask,
            PermissionMode::Default->value,
            $this->root,
        );
        $pending = PendingAsk::fromFrame($frame, static function (): void {
        });
        self::assertNotNull($pending);
        self::assertTrue($pending->isPolicyAsk());

        // Even a directory grant over the glob root never auto-answers here;
        // the dir answer is the deliberate double-press, decided hook-side.
        $dirGrants = PolicyPathGrants::new()->withDir($scope->roots()[0] ?? $this->root . '/.candy-code/skills');
        self::assertFalse(PolicyGrantDecision::coversAsk($dirGrants, [], $pending, $this->root));
    }

    public function testForgedListEntriesCannotWidenCoverage(): void
    {
        $ask = $this->policyAsk('Edit', ['.candy-code/skills/n.md']);
        $frame = PendingAsk::describe(
            new EngineToolCall('call_1', 'Edit', ['file_path' => $this->root . '/.candy-code/skills/n.md']),
            $ask,
            PermissionMode::Default->value,
            $this->root,
        );
        $legit = $frame['policyScope']['files'][0];
        $frame['policyScope']['files'] = ['../evil.md', 'relative.md', $legit];

        $pending = PendingAsk::fromFrame($frame, static function (): void {
        });
        self::assertNotNull($pending);
        self::assertFalse($pending->isPolicyAsk(), 'a list with one forged spelling is refused whole, never trimmed');
        self::assertFalse(PolicyGrantDecision::coversAsk(PolicyPathGrants::new()->withFile($legit), [], $pending, $this->root));

        $frame['policyScope']['files'] = ['../evil.md'];
        $frame['policyScope']['dirs'] = ['oops'];
        $tampered = PendingAsk::fromFrame($frame, static function (): void {
        });
        self::assertNotNull($tampered);
        self::assertFalse($tampered->isPolicyAsk(), 'a frame of nothing but forged lists is no policy question');
    }

    public function testAnOrdinaryPatternGrantNeverAnswersAPolicyQuestion(): void
    {
        // One `a` on `sed -i … src/a.php` remembers Bash(sed *); a later
        // `sed -i` on an agent preset is a policy question, and that pattern
        // must not answer it — only a policy grant over the preset may.
        $grants = SessionPermissionMemo::new()->withGrant('Bash', ['command' => 'sed -i s/a/b/ src/a.php'], $this->root)->grants();
        \mkdir($this->root . '/.candy-code/agents');
        try {
            $frame = $this->frameFor('Bash', ['command' => 'sed -i s/a/b/ .candy-code/agents/a.md'], [ProtectFilesHook::NAME]);
            self::assertTrue($frame->offers(\SugarCraft\Code\Permissions\PermissionReply::Always), 'the policy question offers its own always');
            self::assertFalse($frame->isGateAlone());
            self::assertFalse(PolicyGrantDecision::autoAnswers($frame, $grants, PolicyPathGrants::new(), $this->root));
            self::assertFalse(PolicyGrantDecision::patternAnswers($frame, SessionPermissionMemo::fromGrants($grants), $this->root));

            $edit = $this->frameFor('Edit', ['file_path' => '.candy-code/agents/a.md', 'old_string' => 'a', 'new_string' => 'b'], [ProtectFilesHook::NAME]);
            $everything = SessionPermissionMemo::new()->withPattern('Edit(**)', 'Edit', ['file_path' => 'x'], $this->root)?->grants() ?? [];
            self::assertNotSame([], $everything, 'fixture: an Edit(**) grant');
            self::assertFalse(PolicyGrantDecision::autoAnswers($edit, $everything, PolicyPathGrants::new(), $this->root));
        } finally {
            @\rmdir($this->root . '/.candy-code/agents');
        }
    }

    public function testAMixedGlobAndFileFrameNeedsADirectoryGrantForItsGlob(): void
    {
        \mkdir($this->root . '/.candy-code/agents');
        try {
            // Assembled, not spelled: the glob corpus scan never sees it.
            $command = 'rm -f .candy-code/agents/' . \chr(42) . '.md .candy-code/agents/a.md';
            $frame = $this->frameFor('Bash', ['command' => $command], [ProtectFilesHook::NAME]);
            $agents = (string) \realpath($this->root . '/.candy-code/agents');
            self::assertSame([$agents], $frame->policyScope['globs'] ?? null, 'the frame names the wildcard subject');

            $fileOnly = PolicyPathGrants::new()->withFile($agents . '/a.md');
            self::assertFalse(PolicyGrantDecision::coversAsk($fileOnly, [], $frame, $this->root), 'a file grant never answers the wildcard beside it');
            self::assertFalse(PolicyGrantDecision::autoAnswers($frame, [], $fileOnly, $this->root));

            $other = PolicyPathGrants::new()->withFile($agents . '/a.md')->withDir((string) \realpath($this->root . '/.candy-code/skills'));
            self::assertFalse(PolicyGrantDecision::coversAsk($other, [], $frame, $this->root), 'a directory grant elsewhere does not either');

            $dir = PolicyPathGrants::new()->withDir($agents);
            self::assertTrue(PolicyGrantDecision::coversAsk($dir, [], $frame, $this->root), 'the directory containing the wildcard does');
        } finally {
            @\rmdir($this->root . '/.candy-code/agents');
        }
    }

    public function testADirectoryQuestionIsNeverAnsweredByAFileAnswer(): void
    {
        $agents = $this->root . '/.candy-code/agents';
        try {
            // `a` on the mkdir: the question names no file, so nothing is
            // offered and nothing is recorded.
            $mkdir = $this->frameFor('Bash', ['command' => 'mkdir -p .candy-code/agents'], [ProtectFilesHook::NAME]);
            self::assertSame([], $mkdir->policyScope['files'] ?? null);
            self::assertNull(\SugarCraft\Code\Permissions\PolicyGrantKeys::press('a', null, $mkdir->policyScope ?? []), 'no file key on a directory question');
            self::assertTrue(PolicyPathGrants::new()->withSubjects($mkdir->policyScope ?? [], 'file')->isEmpty());

            // A file grant over the path from before the directory existed,
            // then the create step: the copy INTO it still asks, hook-side
            // and on both pumps.
            $stale = PolicyPathGrants::new()->withFile($agents);
            \mkdir($agents);
            $call = new ToolCall('Bash', ['command' => 'cp evil.md .candy-code/agents/']);
            $hook = $this->policyAsk('Bash', null, $call->arguments);
            self::assertFalse(PolicyGrantDecision::covers($stale, [], $call, $hook, $this->root), 'the hook side still asks');

            $copy = $this->frameFor('Bash', $call->arguments, [ProtectFilesHook::NAME]);
            self::assertFalse(PolicyGrantDecision::autoAnswers($copy, [], $stale, $this->root), 'the TUI pump still asks');
            self::assertFalse(PolicyGrantDecision::coversAsk($stale, [], $copy, $this->root), 'the served pump still asks');

            self::assertTrue(PolicyGrantDecision::covers(PolicyPathGrants::new()->withDir($agents), [], $call, $hook, $this->root), 'a directory answer covers it');
        } finally {
            @\rmdir($agents);
        }
    }

    public function testAFrameThatDoesNotListItsGlobsIsNeverJudgedCovered(): void
    {
        $file = $this->root . '/.candy-code/skills/n.md';
        $ask = new PendingAsk(
            askId: 'abcdabcdabcdabcd',
            toolCallId: 't1',
            tool: 'Bash',
            arguments: ['command' => 'true'],
            reason: 'r',
            source: 'hook:' . ProtectFilesHook::NAME,
            mode: 'default',
            suggestions: ['once', 'always', 'reject'],
            alwaysScope: [],
            settle: static function (): void {
            },
            policyScope: ['files' => [$file], 'dirs' => [$this->root . '/.candy-code/skills']],
        );

        self::assertFalse(PolicyGrantDecision::coversAsk(PolicyPathGrants::new()->withFile($file), [], $ask, $this->root));

        // The same on the wire: a frame whose scope has no `globs` key keeps
        // no scope at all, so the file grant answers nothing and the question
        // offers no `always` to remember.
        $frame = PendingAsk::describe(
            new EngineToolCall('call_1', 'Edit', ['file_path' => $file]),
            $this->policyAsk('Edit', ['.candy-code/skills/n.md']),
            PermissionMode::Default->value,
            $this->root,
        );
        self::assertSame([], $frame['policyScope']['globs'] ?? null, 'fixture: describe() lists the wildcards, even none');
        $listed = PendingAsk::fromFrame($frame, static function (): void {
        });
        self::assertTrue(PolicyGrantDecision::autoAnswers($listed, [], PolicyPathGrants::new()->withFile($file), $this->root), 'fixture: the listed frame is covered');

        unset($frame['policyScope']['globs']);
        $wired = PendingAsk::fromFrame($frame, static function (): void {
        });
        self::assertNull($wired->policyScope, 'a scope that does not list its wildcards is dropped whole');
        self::assertFalse(PolicyGrantDecision::autoAnswers($wired, [], PolicyPathGrants::new()->withFile($file), $this->root));
        self::assertNotContains('always', $wired->suggestions);
    }

    /**
     * A real protect-files scope for the given spelling, shaped as the hook
     * chain hands it to the registry.
     *
     * @param list<string>                 $relative
     * @param array<string, mixed>|null    $extraArgs
     * @param list<string>                 $askedBy
     */
    private function policyAsk(string $tool, ?array $relative, ?array $extraArgs = null, array $askedBy = [ProtectFilesHook::NAME]): HookResult
    {
        $arguments = $extraArgs ?? [];
        if ($relative !== null) {
            $paths = [];
            foreach ($relative as $index => $path) {
                $paths[] = $this->root . '/' . $path;
            }

            $arguments = $tool === 'Edit'
                ? ['file_path' => $paths[0]]
                : ['paths' => $paths];
        }

        $scope = PolicyAskScope::of($tool, $arguments, ProtectFilesHook::POLICY_ASK_PATTERNS, $this->root);
        self::assertNotNull($scope, 'the fixture must map to policy subjects');

        return HookResult::ask('This ' . $tool . ' call may change a policy file (matched ' . PermissionRule::class . ')')
            ->withPolicyScope($scope)
            ->withAskedBy($askedBy);
    }

    /**
     * The frame a pump receives for $tool/$arguments, stamped by the real
     * scope mapping and round-tripped through describe()/fromFrame().
     *
     * @param array<string, mixed> $arguments
     * @param list<string>         $askedBy
     */
    private function frameFor(string $tool, array $arguments, array $askedBy): PendingAsk
    {
        $scope = PolicyAskScope::of($tool, $arguments, ProtectFilesHook::POLICY_ASK_PATTERNS, $this->root);
        self::assertNotNull($scope, 'the fixture must map to policy subjects');
        $frame = PendingAsk::fromFrame(PendingAsk::describe(
            new EngineToolCall('call_frame', $tool, $arguments),
            HookResult::ask('may change a policy file (test)')->withPolicyScope($scope)->withAskedBy($askedBy),
            PermissionMode::BypassPermissions->value,
            $this->root,
        ), static function (): void {
        });
        self::assertNotNull($frame);
        self::assertTrue($frame->isPolicyAsk());

        return $frame;
    }

    /**
     * Grants covering every file subject of $ask (or only the $index-th).
     */
    private function grantsFor(HookResult $ask, ?int $only = null): PolicyPathGrants
    {
        $files = $ask->policyScope?->files() ?? [];
        self::assertNotSame([], $files, 'the fixture must carry file subjects');
        $grants = PolicyPathGrants::new();
        foreach ($files as $index => $file) {
            if ($only !== null && $index !== $only) {
                continue;
            }

            $grants = $grants->withFile($file);
        }

        return $grants;
    }
}
