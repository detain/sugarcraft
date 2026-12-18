<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Events\PermissionResolved;
use SugarCraft\Code\Hooks\BuiltIn\PermissionGateHook;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookResult;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Permissions\PolicyAskScope;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Permissions\PolicyPathGrants;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\ToolCall;

/**
 * The served answer to a protect-files policy question: `always` records the
 * question's own canonical subjects as session grants — files by default,
 * the matched protected roots under `dir` — and NEVER the memo or the store.
 * A question that cannot name files (a bare glob) has only the directory to
 * answer for, so its default answer takes the roots too.
 */
final class SessionHostPolicyGrantTest extends TestCase
{
    private string $dir;

    private string $storeDir;

    private EnhancedSessionStore $store;

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/crush-policy-grants-' . bin2hex(random_bytes(6));
        self::assertNotFalse(mkdir($this->dir . '/project/.candy-code/skills', 0700, true));
        self::assertNotFalse(mkdir($this->dir . '/project/.candy-code/workflows', 0700, true));
        $this->storeDir = $this->dir . '/store';
        self::assertNotFalse(mkdir($this->storeDir, 0700, true));
        $this->store = new EnhancedSessionStore($this->storeDir . '/session.db');
        $this->store->createSession('s', 'p', 'm');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->storeDir . '/*') ?: [] as $path) {
            @unlink($path);
        }
        foreach (glob($this->dir . '/project/.candy-code/*/*') ?: [] as $path) {
            @unlink($path);
        }
        @rmdir($this->dir . '/project/.candy-code/skills');
        @rmdir($this->dir . '/project/.candy-code/workflows');
        @rmdir($this->dir . '/project/.candy-code');
        @rmdir($this->dir . '/project');
        @rmdir($this->storeDir);
        @rmdir($this->dir);
    }

    public function testAFileAnswerRecordsOnlyThatFileAndNothingOnDisk(): void
    {
        $host = $this->policyGrantHost();
        $ask = $this->seedPolicyAsk($host, 'Edit', ['file_path' => $this->projectFile('skills/a.md')]);
        self::assertTrue($ask->isPolicyAsk(), 'the frame must carry its subjects');

        $resolution = $host->answer($ask->askId, PermissionReply::Always);

        self::assertNotNull($resolution);
        self::assertSame('', $resolution->scope, 'a bare always is the file answer');
        $grants = $this->grantsOf($host);
        self::assertTrue($grants->covers($ask->policyScope['files'][0]), 'the questioned file is covered');
        self::assertFalse(
            $grants->covers($this->projectFile('skills/b.md')),
            'its sibling is not — the answer covered exactly one file',
        );
        self::assertSame([], $host->grants()->grants(), 'the memo never sees a policy answer');
        self::assertSame(
            [],
            TranscriptStore::new($this->store)->loadPermissionGrants('s'),
            'nothing reaches the permission store',
        );
    }

    public function testADirAnswerRecordsTheProtectedRootNotTheFileAlone(): void
    {
        $host = $this->policyGrantHost();
        $ask = $this->seedPolicyAsk($host, 'Edit', ['file_path' => $this->projectFile('skills/a.md')]);

        $resolution = $host->answer($ask->askId, PermissionReply::Always, null, 'dir');

        self::assertNotNull($resolution);
        self::assertSame('dir', $resolution->scope, 'the answer names its scope for the transcript row');
        $grants = $this->grantsOf($host);
        $root = $ask->policyScope['dirs'][0] ?? '';
        self::assertNotSame('', $root, 'the matched skills directory is the answer subject');
        self::assertTrue($grants->covers($this->projectFile('skills/b.md')), 'anything under it is covered');
        self::assertFalse(
            $grants->covers($this->projectFile('workflows/w.js')),
            'a different protected directory stays unasked-for',
        );
    }

    public function testAGlobOnlyQuestionRecordsNothingWithoutAnExplicitDirAnswer(): void
    {
        $host = $this->policyGrantHost();
        // The wildcard is assembled, not spelled, so the test file itself
        // stays out of the glob corpus.
        $command = 'cat ' . $this->projectFile('skills/') . chr(42) . '.md';
        $ask = $this->seedPolicyAsk($host, 'Bash', ['command' => $command]);

        self::assertSame([], $ask->policyScope['files'] ?? [], 'a bare glob leaves no file to answer for');

        // A plain `always` (no scope: the wire's "file") has no file to
        // record here, and must not fall through to the directory — that
        // grant is only ever the explicit `dir` answer.
        $resolution = $host->answer($ask->askId, PermissionReply::Always);

        self::assertNotNull($resolution);
        self::assertTrue($this->grantsOf($host)->isEmpty(), 'a file answer never becomes a directory grant');
        self::assertSame([], $host->grants()->grants());

        $again = $this->seedPolicyAsk($host, 'Bash', ['command' => $command]);
        self::assertNotNull($host->answer($again->askId, PermissionReply::Always, null, 'dir'));
        self::assertTrue($this->grantsOf($host)->covers($this->projectFile('skills/a.md')), 'the explicit dir answer records the root');
    }

    public function testOnceAndRejectRecordNoPolicyGrants(): void
    {
        foreach ([PermissionReply::Once, PermissionReply::Reject] as $answer) {
            $host = $this->policyGrantHost();
            $ask = $this->seedPolicyAsk($host, 'Edit', ['file_path' => $this->projectFile('skills/a.md')]);

            $resolution = $host->answer($ask->askId, $answer, null, 'dir');

            self::assertNotNull($resolution);
            self::assertSame('', $resolution->scope, 'scope only exists on an always');
            self::assertTrue($this->grantsOf($host)->isEmpty(), (string) $answer->value . ' grants nothing');
        }
    }

    public function testAScopeOnANonPolicyAnswerNeverReachesThePolicyGrants(): void
    {
        $host = $this->policyGrantHost();
        $gateFrame = PendingAsk::describe(
            new ToolCall('c-gate', 'Edit', ['file_path' => 'plain.txt']),
            (new HookResult(HookResult::ASK, 'Edit needs approval'))->withAskedBy([PermissionGateHook::NAME]),
            'default',
            $this->projectRoot(),
        );
        self::assertArrayNotHasKey('policyScope', $gateFrame, 'a gate question carries no subjects');
        $ask = PendingAsk::fromFrame($gateFrame, static function (): void {
        });
        self::assertNotNull($ask);
        $this->injectAsk($host, $ask);

        $resolution = $host->answer($ask->askId, PermissionReply::Always, null, 'dir');

        self::assertNotNull($resolution);
        self::assertSame('', $resolution->scope, 'the scope is ignored by a question it cannot answer');
        self::assertTrue($this->grantsOf($host)->isEmpty());
        self::assertNotSame([], $host->grants()->grants(), 'it took the ordinary memo path instead');
    }

    public function testTheFrameRoundTripKeepsOnlyCleanAbsoluteSubjects(): void
    {
        $scope = PolicyAskScope::of(
            'Edit',
            ['file_path' => $this->projectFile('skills/a.md')],
            ProtectFilesHook::POLICY_ASK_PATTERNS,
            $this->projectRoot(),
        );
        self::assertNotNull($scope);
        $frame = PendingAsk::describe(
            new ToolCall('c-forged', 'Edit', ['file_path' => $this->projectFile('skills/a.md')]),
            HookResult::ask('may change a policy file')
                ->withPolicyScope($scope)
                ->withAskedBy([ProtectFilesHook::NAME]),
            'default',
            $this->projectRoot(),
        );
        self::assertSame($scope->files(), $frame['policyScope']['files']);

        $clean = PendingAsk::fromFrame($frame, static function (): void {
        });
        self::assertNotNull($clean);
        self::assertSame($scope->files(), $clean->policyScope['files'] ?? []);

        // One forged spelling poisons the whole list: dropping just that
        // entry would leave coverage judged over the subjects that are left.
        $frame['policyScope']['files'][] = '../escape.md';
        $frame['policyScope']['files'][] = 'relative.md';
        $ask = PendingAsk::fromFrame($frame, static function (): void {
        });
        self::assertNotNull($ask);
        self::assertFalse($ask->isPolicyAsk(), 'a forged spelling makes the frame no policy question at all');
        self::assertFalse($ask->offers(PermissionReply::Always), 'and takes its always off the table');
    }

    private function policyGrantHost(): SessionHost
    {
        $answer = new CompleteResponse(content: 'done');

        return SessionHost::new(
            's',
            WorkspaceContext::new(
                sessionStore: $this->store,
                backend: EngineBackend::new(new ScriptedProvider([$answer]), 'm')
                    ->withoutHooks()
                    ->withRoot($this->projectRoot()),
            ),
            history: [],
            customCommands: [],
            transcripts: TranscriptStore::new($this->store),
        );
    }

    /** @param array<string, mixed> $arguments */
    private function seedPolicyAsk(SessionHost $host, string $tool, array $arguments): PendingAsk
    {
        $scope = PolicyAskScope::of($tool, $arguments, ProtectFilesHook::POLICY_ASK_PATTERNS, $this->projectRoot());
        self::assertNotNull($scope, 'the fixture must name a real policy subject');
        $frame = PendingAsk::describe(
            new ToolCall('call_1', $tool, $arguments),
            HookResult::ask('may change a policy file (test)')
                ->withPolicyScope($scope)
                ->withAskedBy([ProtectFilesHook::NAME]),
            'default',
            $this->projectRoot(),
        );
        self::assertArrayHasKey('policyScope', $frame, 'a policy question carries its subjects');
        $ask = PendingAsk::fromFrame($frame, static function (): void {
        });
        self::assertNotNull($ask);
        $this->injectAsk($host, $ask);

        return $ask;
    }

    private function injectAsk(SessionHost $host, PendingAsk $ask): void
    {
        $slot = new \ReflectionProperty(SessionHost::class, 'pendingAsks');
        $slot->setValue($host, [$ask->askId => $ask]);
    }

    private function grantsOf(SessionHost $host): PolicyPathGrants
    {
        return (new \ReflectionProperty(SessionHost::class, 'policyGrants'))->getValue($host);
    }

    private function projectRoot(): string
    {
        return $this->dir . '/project';
    }

    private function projectFile(string $relative): string
    {
        return $this->projectRoot() . '/.candy-code/' . $relative;
    }
}
