<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Host;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\CallForecast;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Commands\Specs\BuiltInCommands;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatCommandPolicy;
use SugarCraft\Code\Host\ChatTextJudge;
use SugarCraft\Code\Host\ChatTextRefused;
use SugarCraft\Code\Host\Commands\CommandContext;
use SugarCraft\Code\Host\Commands\CommandResult;
use SugarCraft\Code\Host\Commands\CommandText;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * A command typed in a chat reads and writes files of the project alone, by
 * whatever spelling it is given one, and the file its sender is held to is the
 * file it uses.
 */
final class ChatCommandFilesTest extends TestCase
{
    use HomeSandboxTrait;

    private const SECRET = 'door4711';

    /** Every form of a command that takes a file, with the kind of file it takes. */
    private const FORMS = [
        '/export md %s' => 'notes.md',
        '/export md --path %s' => 'notes.md',
        '/export md --path=%s' => 'notes.md',
        '/export:md --path %s' => 'notes.md',
        '/share md %s' => 'notes.md',
        '/context --raw %s' => 'prompt.json',
        '/memory export %s' => 'notes.md',
        '/play %s' => 'clip.mp4',
        '/sendto %s' => 'shot.png',
        '/sendto shot.png --to inpaint --mask %s' => 'shot.png',
        '/workflow lint %s' => 'plan.yaml',
        '/workflow run plan rows:=@%s' => 'rows.json',
    ];

    private string $dir;

    private string $root;

    private string $home;

    protected function setUp(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/ccf' . bin2hex(random_bytes(4));
        $this->root = $this->dir . '/project';
        $this->home = $this->dir . '/home';
        foreach (['/project/in', '/outside', '/home/.candy-code/exports', '/state/memory'] as $directory) {
            mkdir($this->dir . $directory, 0o700, true);
        }
        $this->useHomeSandbox($this->home);
        foreach (['notes.md', 'prompt.json', 'prompt.txt', 'clip.mp4', 'shot.png', 'plan.yaml', 'rows.json'] as $name) {
            foreach (['/outside', '/home', '/home/.candy-code'] as $directory) {
                file_put_contents($this->dir . $directory . '/' . $name, self::SECRET . ': [');
            }
            symlink($this->dir . '/outside/' . $name, $this->root . '/link-' . $name);
        }
        symlink($this->dir . '/outside', $this->root . '/out');
        copy(\dirname(__DIR__, 2) . '/.assets/icon.png', $this->root . '/shot.png');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        ProtocolFixture::removeTree($this->dir);
    }

    /** Refused in the same words whether the file is there or not, and nothing outside has changed. */
    #[TestWith([ChatApproval::None])]
    #[TestWith([ChatApproval::Open])]
    #[TestWith([ChatApproval::Named])]
    public function testNoCommandLeavesTheProject(ChatApproval $approval): void
    {
        $before = $this->outside();
        $places = ['~/%s', '~/.candy-code/%s', $this->home . '/%s', $this->dir . '/outside/%s', '../outside/%s', 'in/../../outside/%s', 'out/%s', 'link-%s'];

        foreach (self::FORMS as $form => $name) {
            foreach ($places as $place) {
                foreach ([$name, 'missing-' . $name] as $file) {
                    if ($place === 'link-%s' && $file !== $name) {
                        continue;
                    }
                    if (str_starts_with($form, '/play') && str_contains($place, '..')) {
                        continue; // Refused as a word, by everybody's /play.
                    }
                    $text = sprintf($form, sprintf($place, $file));
                    if (str_starts_with($text, '/memory') && $approval !== ChatApproval::Named) {
                        continue; // Refused for the operator's notes it would hold, wherever it goes.
                    }
                    self::assertSame(Lang::t('host.chat.reason.outside'), $this->answer($text, $approval), $text);
                }
            }
        }

        self::assertSame($before, $this->outside());
    }

    /** Where a command without a name puts its file is no place for a chat either. */
    #[TestWith(['/export'])]
    #[TestWith(['/share'])]
    #[TestWith(['/context --raw'])]
    #[TestWith(['/memory export'])]
    public function testTheShelfInTheHomeIsNoPlaceForAChat(string $text): void
    {
        $before = $this->outside();

        self::assertSame(Lang::t('host.chat.reason.outside'), $this->answer($text, ChatApproval::Named));

        self::assertSame($before, $this->outside());
    }

    /**
     * Every command there is, given a path, so that a new one that opens it is
     * noticed. Two reach for the network and are judged as the tool they are.
     */
    public function testNoCommandAtAllGivesAwayAFileOutside(): void
    {
        $before = $this->outside();
        $rules = [new PermissionRule('WebSearch', PermissionAction::Deny), new PermissionRule('GenerateImage', PermissionAction::Deny)];

        foreach (BuiltInCommands::all() as $command) {
            if ($command->hostCommand === null) {
                continue;
            }
            foreach (['~/plan.yaml', $this->dir . '/outside/plan.yaml', '../outside/rows.json', 'link-notes.md'] as $path) {
                $answer = $this->answer('/' . $command->name() . ' ' . $path, ChatApproval::Open, $rules);
                $said = \is_string($answer) ? $answer : implode("\n", array_map(static fn (Message $row): string => $row->content, $answer->rows));
                self::assertStringNotContainsString(self::SECRET, $said, $command->name() . ' ' . $path);
            }
        }

        // What the program keeps there for itself is no file somebody named.
        $own = '~/\.candy-code/(\.?policy-snapshot\.json(\.lock)?|session\.db(-wal|-shm)?)$~';
        self::assertSame($before, array_filter($this->outside(), static fn (string $path): bool => preg_match($own, $path) !== 1, \ARRAY_FILTER_USE_KEY));
    }

    /** The control: the same commands do use a file of the project, spelled any way. */
    #[TestWith(['/export md in/a.md', 'in/a.md'])]
    #[TestWith(['/export md in', 'in/transcript-s1-*.md'])]
    #[TestWith(['/export md --path in/b', 'in/b.md'])]
    #[TestWith(['/share md in/c.md', 'in/c.md'])]
    #[TestWith(['/share md in', 'in/s1-*.md'])]
    #[TestWith(['/context --raw in/../in/d.json', 'in/d.txt'])]
    public function testAFileOfTheProjectIsWritten(string $text, string $written): void
    {
        self::assertInstanceOf(CommandResult::class, $this->answer($text, ChatApproval::None));

        self::assertCount(1, glob($this->root . '/' . $written) ?: []);
    }

    /** A rule on a file holds for the name it gets, not for the words that were typed. */
    #[TestWith(['/export md in/secret', 'Write(in/secret.md)'])]
    #[TestWith(['/export md in', 'Write(in/transcript-*)'])]
    #[TestWith(['/share md in', 'Write(in/s1-*)'])]
    #[TestWith(['/context --raw in/p.json', 'Write(in/p.txt)'])]
    #[TestWith(['/workflow lint in/plan.yaml', 'Read(in/plan.yaml)'])]
    #[TestWith(['/workflow run plan rows:=@in/plan.yaml', 'Read(in/plan.yaml)'])]
    #[TestWith(['/workflow run --wait plan', 'Workflow'])]
    public function testTheRuleIsAskedAboutTheFileThatIsUsed(string $text, string $rule): void
    {
        file_put_contents($this->root . '/in/plan.yaml', self::SECRET . ': [');

        $refused = $this->answer($text, ChatApproval::Named, [new PermissionRule($rule, PermissionAction::Deny)]);

        self::assertSame(Lang::t('host.chat.reason.denied', ['tool' => explode('(', $rule)[0]]), $refused);
        self::assertSame(['plan.yaml'], array_values(array_diff(scandir($this->root . '/in') ?: [], ['.', '..'])));
    }

    /** `/export` in the terminal goes where it is told, as ever. */
    public function testTheTerminalKeepsItsPaths(): void
    {
        $context = $this->context(null);
        foreach (['/export md --path ~/mine.md', '/export', '/context --raw ~/.candy-code/mine.json', '/memory export ~/.candy-code/memory.md'] as $text) {
            self::assertIsArray($this->commandOf($text)->run($context, $text)->rows);
        }

        self::assertFileExists($this->home . '/mine.md');
        self::assertFileExists($this->home . '/.candy-code/mine.txt');
        self::assertFileExists($this->home . '/.candy-code/memory.md');
        self::assertCount(1, glob($this->home . '/.candy-code/exports/transcript-*') ?: []);
    }

    /**
     * What $text answers in a chat, or the reason it is refused for.
     *
     * @param list<PermissionRule> $rules ahead of one that allows everything
     */
    private function answer(string $text, ChatApproval $approval, array $rules = []): CommandResult|string
    {
        $gate = new PermissionGate(PermissionMode::Default, [...$rules, new PermissionRule('*', PermissionAction::Allow)]);
        $judge = ChatTextJudge::new(fn (ToolCall $call): CallForecast => CallForecast::of($call, $this->root, null, $gate, null), $approval, $this->root);
        $command = $this->commandOf($text);
        $refused = ChatCommandPolicy::refusal($this->nameOf($text), $text, $judge);
        if ($refused !== null) {
            return $refused;
        }
        try {
            return $command->run($this->context($judge), $text);
        } catch (ChatTextRefused $late) {
            return $late->reason;
        }
    }

    private function context(?ChatTextJudge $judge): CommandContext
    {
        $memory = new MemoryStore($this->dir . '/state/memory');
        if ($memory->list('project') === []) {
            $memory->add('a note', 'project');
        }

        return CommandContext::new(
            history: [Message::user('hello'), Message::assistant('hi')],
            sessionId: 's1',
            root: $this->root,
            backend: EngineBackend::new(new ScriptedProvider([]), 'm')->withTools([]),
            sessionStore: new EnhancedSessionStore($this->dir . '/state/session.db'),
            memoryStore: $memory,
            workflowEngine: new WorkflowEngine(new WorkflowRegistry($this->dir . '/state/workflows')),
            chat: $judge,
        );
    }

    private function commandOf(string $text): \SugarCraft\Code\Host\Commands\HostCommand
    {
        return BuiltInCommands::forSpelling($this->nameOf($text))?->instantiateHostCommand() ?? throw new \LogicException($text);
    }

    private function nameOf(string $text): string
    {
        return ltrim(CommandText::tokens($text)[0], '/');
    }

    /** @return array<string, string> every file outside the project a command could have touched, with a hash of what it holds */
    private function outside(): array
    {
        $files = [];
        foreach (['/home', '/outside'] as $directory) {
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir . $directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($entries as $entry) {
                $files[$entry->getPathname()] = sha1((string) file_get_contents($entry->getPathname()));
            }
        }
        ksort($files);

        return $files;
    }
}
