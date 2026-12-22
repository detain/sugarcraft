<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\App;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\App\App;
use SugarCraft\Code\App\ClipboardImagePastedMsg;
use SugarCraft\Code\App\CoveringView;
use SugarCraft\Code\App\ToolEventPumpMsg;
use SugarCraft\Code\Backend\EchoBackend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Backend\PendingAsk;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Commands\KeyBindingRegistry;
use SugarCraft\Code\Config\Trust\TrustTarget;
use SugarCraft\Code\Events\PermissionAsked;
use SugarCraft\Code\Events\StepStarted;
use SugarCraft\Code\Events\SubAgentActivity;
use SugarCraft\Code\Events\ToolStarted;
use SugarCraft\Code\Message;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionPromptStage;
use SugarCraft\Code\Permissions\PermissionReply;
use SugarCraft\Code\Providers\EchoProvider;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Skills\Skill;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tui\Components\MenuBar;
use SugarCraft\Code\Tui\ComposerVim;
use SugarCraft\Code\Tui\DiffReview\DiffReview;
use SugarCraft\Code\Tui\DirectoryPicker\DirectoryPicker;
use SugarCraft\Code\Tui\FirstRunWizard\FirstRunWizard;
use SugarCraft\Code\Tui\KeyboardHandler;
use SugarCraft\Code\Tui\MediaForm\MediaForm;
use SugarCraft\Code\Tui\Menu\PermissionModeMenu;
use SugarCraft\Code\Tui\Pane;
use SugarCraft\Code\Tui\Runs\RunListKeys;
use SugarCraft\Code\Tui\SessionPicker;
use SugarCraft\Code\Tui\TrustDialog;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\MouseAction;
use SugarCraft\Core\MouseButton;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\MouseClickMsg;
use SugarCraft\Core\Msg\MouseReleaseMsg;
use SugarCraft\Core\Msg\MouseWheelMsg;
use SugarCraft\Core\Msg\PasteMsg;
use SugarCraft\Core\Msg\WindowSizeMsg;
use SugarCraft\Core\Util\Ansi;
use SugarCraft\Forms\TextInput\TextInput;

/**
 * An open permission prompt is on screen and answers the keys over every view
 * that covers the chat, and the view is back unchanged after it.
 */
final class CoveringViewTest extends TestCase
{
    use HomeSandboxTrait;

    /** @var \ArrayObject<int, array{0: int, 1: object}> */
    private \ArrayObject $inbox;

    private string $home = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->home = $this->useHomeSandbox(sys_get_temp_dir() . '/covering_view_home_' . uniqid('', true));
        $this->inbox = new \ArrayObject();
        MenuBar::closeMenu();
    }

    protected function tearDown(): void
    {
        MenuBar::closeMenu();
        $this->restoreHomeSandbox();
        @rmdir($this->home);
        parent::tearDown();
    }

    /** @return iterable<string, array{CoveringView}> */
    public static function views(): iterable
    {
        foreach (CoveringView::cases() as $view) {
            yield $view->name => [$view];
        }
    }

    #[DataProvider('views')]
    public function testAPromptIsShownAndAnsweredOverTheView(CoveringView $view): void
    {
        foreach ([[80, 24], [120, 40]] as [$cols, $rows]) {
            $app = $this->with($view, $this->app($cols, $rows));
            self::assertSame($view, $app->viewInFront());
            // Something selected in it.
            [$app] = $app->update(new KeyMsg(KeyType::Down));
            $before = self::state($app);
            self::assertStringNotContainsString('make install', self::frame($app), 'fixture: the view covers the chat');

            $asked = $this->ask($app);
            self::assertNull($asked->viewInFront());
            $frame = self::frame($asked);
            self::assertStringContainsString('make install', $frame, "{$cols}x{$rows}");
            self::assertStringContainsString('Esc reject', $frame);

            // The user was typing into the view when it came up.
            [$typed] = $asked->update(new KeyMsg(KeyType::Char, 'y'));
            self::assertNotNull($typed->chat?->pendingPermission(), 'a letter meant for the view approves nothing');
            [$typed] = $typed->update(new MouseWheelMsg(5, 10, MouseButton::WheelDown, MouseAction::Press));
            self::assertSame($before, self::state($typed), 'neither key nor wheel reaches the view behind');

            foreach ([false, true] as $shift) {
                [$tabbed] = $typed->update(new KeyMsg(KeyType::Tab, shift: $shift));
                self::assertSame($before, self::state($tabbed), 'nor does Tab, which would move the focus behind the prompt');
            }

            [$armed] = $typed->update(new KeyMsg(KeyType::Enter));
            self::assertSame(PermissionPromptStage::Armed, $armed->chat?->permissionStage());
            [$answered] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
            self::assertNull($answered->chat?->pendingPermission(), 'then it answers');
            self::assertSame($view, $answered->viewInFront());
            self::assertSame($before, self::state($answered), 'the view is as it was left');
            self::assertStringNotContainsString('permission required', self::frame($answered));

            [$refused] = $asked->update(new KeyMsg(KeyType::Escape));
            self::assertNull($refused->chat?->pendingPermission(), 'the first Escape answers');
            self::assertSame($before, self::state($refused), 'and closes nothing else');
        }
    }

    /** The clipboard is read in the background: a prompt that comes up meanwhile does not move the image into the chat's draft. */
    public function testAnImagePastedIntoTheMediaFormStaysInItWhenAPromptComesUp(): void
    {
        $image = $this->home . '/pasted.png';
        file_put_contents($image, (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true));
        try {
            $asked = $this->ask($this->with(CoveringView::MediaForm, $this->app(80, 24)));
            [$pasted] = $asked->update(new ClipboardImagePastedMsg($image));
        } finally {
            @unlink($image);
        }

        self::assertNotEquals($asked->mediaForm, $pasted->mediaForm, 'the form has it');
        self::assertSame('', $pasted->chat?->inputBuf);
    }

    /** What is pasted into the wizard is a key: a prompt that came up over it must not send it to the chat's draft. */
    public function testAKeyPastedIntoTheWizardStaysInItWhenAPromptIsInFront(): void
    {
        $asked = $this->ask($this->with(CoveringView::FirstRunWizard, $this->app(80, 24)));
        [$pasted] = $asked->update(new PasteMsg('sk-secret'));
        self::assertSame('', $pasted->chat?->inputBuf);
        self::assertNotNull($pasted->chat?->pendingPermission());

        [$armed] = $asked->update(new KeyMsg(KeyType::Enter));
        [$noting] = $armed->update(new KeyMsg(KeyType::Char, 'r'));
        [$noted] = $noting->update(new PasteMsg('not this one'));
        self::assertSame('not this one', $noted->chat?->inputBuf, 'a note being typed takes the paste');
        self::assertEquals($noting->firstRunWizard, $noted->firstRunWizard);
    }

    /** Over the chat itself nothing changes: the prompt answers at once. */
    public function testAPromptOverTheChatIsArmed(): void
    {
        $asked = $this->ask($this->app(80, 24));
        self::assertSame(PermissionPromptStage::Armed, $asked->chat?->permissionStage());
        [$answered] = $asked->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertNull($answered->chat?->pendingPermission());
    }

    /**
     * What can have the keys when a prompt comes up, each under the property
     * that holds it; {@see testEveryPlaceThatTakesKeysIsWalked()} keeps the
     * list whole.
     *
     * @return iterable<string, array{\Closure(App): App}>
     */
    public static function elsewhere(): iterable
    {
        $chat = static fn (string $field, mixed $value): array => [static fn (App $app): App => $app->withChat(self::chatWith($app->chat, $field, $value))];

        yield 'chat inputBuf' => [static fn (App $app): App => self::type($app, 'please st')];
        yield 'chat keyHelp' => $chat('keyHelp', new \SugarCraft\Code\Tui\Keys\KeyReferenceView());
        yield 'chat titleEditor' => $chat('titleEditor', TextInput::new());
        yield 'chat pendingQuickAdd' => $chat('pendingQuickAdd', ['note' => 'use tabs', 'draft' => '# use tabs']);
        yield 'chat composerVim' => $chat('composerVim', new ComposerVim(pending: 'd'));
        yield 'chat palette' => [static fn (App $app): App => self::type($app->update(new KeyMsg(KeyType::Char, 'p', ctrl: true))[0], 's')];
        yield 'chat sessionPicker' => $chat('sessionPicker', self::sessions());
        yield 'chat dirPicker' => $chat('dirPicker', DirectoryPicker::open(\dirname(__DIR__)));
        yield 'chat historySearch' => [static fn (App $app): App => $app->update(new KeyMsg(KeyType::Char, 'g', ctrl: true))[0]];

        yield 'app pane' => [static fn (App $app): App => $app->withPane(Pane::Files)];
        yield 'app skillPickerOptions' => [static fn (App $app): App => $app->withPane(Pane::Skills)->withSkillPickerOptions([self::skill('one')])];
        yield 'app runList' => [static function (App $app): App {
            $app->chat?->agentLive()->apply(new \SugarCraft\Code\Events\SubAgentActivity(\SugarCraft\Code\Events\SubAgentActivity::OP_STARTED, 'run-1', 'explore', '', 1, ''));
            $entries = $app->runEntries();

            return $entries === [] ? self::fail('fixture: the run is listed') : $app->withRunList(\SugarCraft\Code\Tui\Runs\RunListState::open($entries));
        }];
        yield 'app agentViewLeader' => [static fn (App $app): App => self::appWith($app, ['agentViewTarget' => 'run-1', 'agentViewLeader' => true])];
        yield 'app modeMenu' => [static fn (App $app): App => self::appWith($app, ['modeMenu' => PermissionModeMenu::open(new Chat(backend: EngineBackend::new(new EchoProvider(), 'm')->withPermissionGate(new PermissionGate(PermissionMode::Default))), 1, 1)])];
    }

    /**
     * Read from the code that hands the keys out: a state added there needs a
     * row above, and an arm in Chat::isTakingKeys() or App::keysAreTaken().
     */
    public function testEveryPlaceThatTakesKeysIsWalked(): void
    {
        $walked = array_keys(iterator_to_array(self::elsewhere()));

        $source = self::source(Chat::class, 'handleKeysMessages');
        preg_match_all('/if \(\$this->(\w+) !== null\) \{\s*return \$this->handle\w+\(\$msg\);/', $source, $owners);
        preg_match_all('/\$this->(\w+)->isArmed\(\)/', $source, $armed);
        self::assertGreaterThanOrEqual(7, \count($owners[1]), 'fixture: the routing is still read');
        foreach ([...$owners[1], ...$armed[1]] as $field) {
            self::assertContains("chat {$field}", $walked);
        }

        $views = ['trustDialog', 'firstRunWizard', 'settingsEditor', 'mediaForm', 'diffReview', 'messagePicker', 'videoPlayer'];
        $noOwners = ['chat', 'deck', 'dock', 'agentViewTarget', 'workflowView'];
        $fields = [];
        foreach ([[App::class, 'handleKey', 'this'], [KeyboardHandler::class, 'claims', 'app'], [RunListKeys::class, 'claims', 'app'], [RunListKeys::class, 'hasTheKeys', 'app'],
            [KeyboardHandler::class, 'agentViewKey', 'app'], [KeyboardHandler::class, 'shellOwnsKeyboard', 'app'], [KeyboardHandler::class, 'skillPickerOwnsKeys', 'app']] as [$class, $method, $name]) {
            preg_match_all('/\$' . $name . '->(\w+)\b(?!\()/', self::source($class, $method), $read);
            $fields = [...$fields, ...$read[1]];
        }
        self::assertContains('runList', $fields, 'fixture: the routing is still read');
        foreach (array_diff(array_unique($fields), $views, $noOwners) as $field) {
            self::assertContains("app {$field}", $walked);
        }
    }

    /** The body of $class::$method(), without its comments. */
    private static function source(string $class, string $method): string
    {
        $at = new \ReflectionMethod($class, $method);
        $lines = \array_slice((array) file((string) $at->getFileName()), (int) $at->getStartLine() - 1, (int) $at->getEndLine() - (int) $at->getStartLine() + 1);
        $code = '';
        foreach (\PhpToken::tokenize('<?php ' . implode('', $lines)) as $token) {
            $code .= $token->is([\T_COMMENT, \T_DOC_COMMENT]) ? '' : $token->text;
        }

        return $code;
    }

    /** @param array<string, mixed> $changes */
    private static function appWith(App $app, array $changes): App
    {
        return (new \ReflectionMethod(App::class, 'mutate'))->invoke($app, $changes);
    }

    private static function sessions(): SessionPicker
    {
        return SessionPicker::new([
            ['sessionId' => 'one', 'sessionName' => 'one', 'summary' => 'one', 'gitBranch' => 'master', 'lastActivity' => '2026-01-01T00:00:00+00:00'],
            ['sessionId' => 'two', 'sessionName' => 'two', 'summary' => 'two', 'gitBranch' => 'master', 'lastActivity' => '2026-01-01T00:00:00+00:00'],
        ]);
    }

    /**
     * @param \Closure(App): App $typing
     */
    #[DataProvider('elsewhere')]
    public function testAKeyMeantForSomethingElseAnswersNoPrompt(\Closure $typing): void
    {
        $plain = $this->app(80, 24);
        $busy = $typing($plain);
        self::assertNotEquals($plain, $busy, 'fixture: something has the keys');
        $asked = $this->ask($busy);
        self::assertStringContainsString('make install', self::frame($asked));
        foreach (['a', 'y', 'n', 'p', 'x', 'c'] as $key) {
            [$typed] = $asked->update(new KeyMsg(KeyType::Char, $key));
            self::assertNotNull($typed->chat?->pendingPermission(), $key);
        }
        [$armed] = $asked->update(new KeyMsg(KeyType::Enter));
        [$answered] = $armed->update(new KeyMsg(KeyType::Char, 'y'));
        self::assertNull($answered->chat?->pendingPermission(), 'Enter makes the answer keys live');
        self::assertSame($asked->chat?->inputBuf, $answered->chat?->inputBuf, 'and the draft is kept');
    }

    /**
     * What Escape closes, each opened over an app: the covering views, the
     * places that take keys, and what is held elsewhere.
     * {@see testEveryOverlayIsClosedOverARun()} keeps the list whole.
     *
     * @return array<string, \Closure(self, App): App>
     */
    private static function overlays(): array
    {
        $over = [];
        foreach (CoveringView::cases() as $view) {
            $over["view {$view->name}"] = static fn (self $test, App $app): App => $test->with($view, $app);
        }
        foreach (self::elsewhere() as $name => [$open]) {
            $over[$name] = static fn (self $test, App $app): App => $open($app);
        }
        // A draft is nothing open, and the list and the view are what the others lie over.
        unset($over['chat inputBuf'], $over['app runList'], $over['app agentViewLeader']);

        return $over + [
            'nothing' => static fn (self $test, App $app): App => $app,
            'a prompt' => static fn (self $test, App $app): App => $test->ask($app),
            'a prompt with its scope open' => static fn (self $test, App $app): App => $test->ask($app)->update(new KeyMsg(KeyType::Char, 'e'))[0],
            'a menu' => static function (self $test, App $app): App {
                [$app] = $app->update(new KeyMsg(KeyType::F10));
                self::assertNotSame(0, MenuBar::activeMenu(), 'fixture: a menu is open');

                return $app;
            },
            'chat slashMenuOwnsTab()' => static fn (self $test, App $app): App => $app->withChat($app->chat?->withDraft('/he', 3)),
            'chat mentionPopupOpen()' => static fn (self $test, App $app): App => $app->withChat($app->chat?->withDraft('@C', 2)),
        ];
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function overARun(): iterable
    {
        foreach (array_keys(self::overlays()) as $name) {
            foreach (['the list' => ['list'], 'a view' => ['view'], 'the list over a view' => ['view', 'list']] as $where => $under) {
                yield "{$name} over {$where}" => [$name, $under];
            }
        }
    }

    /**
     * Escape until nothing is left to close, and twice more: neither is a
     * press for the turn, whatever it was that closed.
     *
     * @param list<string> $under
     */
    #[DataProvider('overARun')]
    public function testTheEscapeAfterTheLastThingClosedDoesNotReachTheTurn(string $name, array $under): void
    {
        $token = new CancellationSource();
        $app = $this->app(120, 40);
        foreach (['inFlightCancellation' => $token, 'liveStep' => new StepStarted(2, 1000), 'liveStepGeneration' => 1] as $field => $value) {
            $app = $app->withChat(self::chatWith($app->chat, $field, $value));
        }
        self::assertSame(0, $app->chat?->escapesHeard());
        [$stopping] = $app->update(new KeyMsg(KeyType::Escape));
        self::assertSame([true, 1], [$token->isSoftCancelled(), $stopping->chat?->escapesHeard()], 'fixture: Escape alone stops this turn');

        $token = new CancellationSource();
        $app = $app->withChat(self::chatWith($app->chat, 'inFlightCancellation', $token));
        $app->chat?->agentLive()->apply(new SubAgentActivity(SubAgentActivity::OP_STARTED, 'run-1', 'explore', '', 1, ''));
        foreach ($under as $what) {
            $app = $what === 'view' ? $app->openAgentView('run-1') : $app->update(new KeyMsg(KeyType::Down, alt: true))[0];
        }
        self::assertSame([\in_array('view', $under, true), \in_array('list', $under, true)], [$app->agentViewTarget !== null, $app->runList !== null], 'fixture');
        $before = $app;
        $app = self::overlays()[$name]($this, $app);
        self::assertTrue($name === 'nothing' || $app != $before || MenuBar::activeMenu() !== 0, 'fixture: it is open');

        $closed = 0;
        while ($app->chat?->escapesHeard() === 0 && $closed < 8) {
            [$app] = $app->update(new KeyMsg(KeyType::Escape));
            ++$closed;
        }
        self::assertGreaterThan(1, $closed, 'the first one closed something');
        self::assertLessThan(8, $closed, 'and at some time nothing is left');
        self::assertSame([null, null, null, 0], [$app->agentViewTarget, $app->runList, $app->viewInFront(), MenuBar::activeMenu()]);
        [$app] = $app->update(new KeyMsg(KeyType::Escape));

        self::assertSame([false, false, true], [$token->isSoftCancelled(), $token->isCancelled(), $app->chat?->inFlight]);
        self::assertSame([], $token->takeToolCancels());
    }

    /**
     * Read from the code: whatever the chat's Escape closes, and every place
     * the key reference says Escape works in, is opened above.
     */
    public function testEveryOverlayIsClosedOverARun(): void
    {
        $known = array_keys(self::overlays());

        preg_match('/KeyType::Escape && \(((?:\$this->\w+\(\)(?: \|\| )?)+)\)/', self::source(Chat::class, 'handleKeysMessages'), $popups);
        preg_match_all('/\w+\(\)/', $popups[1] ?? '', $names);
        self::assertNotSame([], $names[0], 'fixture: the routing is still read');
        foreach ($names[0] as $popup) {
            self::assertContains("chat {$popup}", $known);
        }

        foreach (KeyBindingRegistry::live() as $binding) {
            if (preg_match('/\bEsc\b/', $binding->keys) !== 1) {
                continue;
            }
            $where = match ($binding->context) {
                KeyBindingRegistry::CONTEXT_CHAT, KeyBindingRegistry::CONTEXT_RUN_LIST, KeyBindingRegistry::CONTEXT_AGENT_TRANSCRIPT => null,
                KeyBindingRegistry::CONTEXT_SHELL, KeyBindingRegistry::CONTEXT_CONTEXT_PANE => 'app pane',
                KeyBindingRegistry::CONTEXT_PALETTE => 'chat palette',
                KeyBindingRegistry::CONTEXT_PICKER => 'chat sessionPicker',
                KeyBindingRegistry::CONTEXT_DIRPICKER => 'chat dirPicker',
                KeyBindingRegistry::CONTEXT_PERMISSION => 'a prompt',
                KeyBindingRegistry::CONTEXT_SKILLS => 'app skillPickerOptions',
                KeyBindingRegistry::CONTEXT_MENU => 'a menu',
                KeyBindingRegistry::CONTEXT_AGENTS => 'view Agents',
                KeyBindingRegistry::CONTEXT_SETTINGS => 'view Settings',
                KeyBindingRegistry::CONTEXT_MEDIA => 'view MediaForm',
                KeyBindingRegistry::CONTEXT_DIFF_REVIEW => 'view DiffReview',
                KeyBindingRegistry::CONTEXT_MSG_PICKER => 'view MessagePicker',
                KeyBindingRegistry::CONTEXT_WIZARD => 'view FirstRunWizard',
                default => self::fail("Escape works in \"{$binding->context}\": say in overlays() how that is opened"),
            };
            if ($where !== null) {
                self::assertContains($where, $known);
            }
        }
    }

    /** A tab whose prompt has its scope open for editing comes to the front as it was left. */
    public function testAChatThatComesBackWithItsScopeEditorOpenKeepsIt(): void
    {
        [$editing] = $this->ask($this->app(80, 24))->update(new KeyMsg(KeyType::Char, 'e'));
        self::assertSame(PermissionPromptStage::EditingScope, $editing->chat?->permissionStage(), 'fixture');

        $other = $this->app(80, 24)->withPane(Pane::Agents)->withChat($editing->chat);
        self::assertSame(PermissionPromptStage::EditingScope, $other->chat?->permissionStage());
    }

    /** What stands in front is what the keys go to: two views open at once agree on it. */
    public function testTheKeysGoToTheViewThatIsPainted(): void
    {
        $app = $this->with(CoveringView::DiffReview, $this->with(CoveringView::VideoPlayer, $this->app(80, 24)));
        self::assertStringContainsString('file.txt', self::frame($app));
        [$app] = $app->update(new KeyMsg(KeyType::Escape));
        self::assertNull($app->diffReview, 'Escape closes the review on screen');
        self::assertNotNull($app->videoPlayer, 'not the player behind it');
    }

    public function testAnOpenSkillPickerLeavesTheKeysToThePrompt(): void
    {
        $skills = [self::skill('one'), self::skill('two')];
        $app = $this->app(120, 40)->withPane(Pane::Skills)->withSkillPickerOptions($skills)->withSkillPickerIndex(0);
        [$moved] = $app->update(new KeyMsg(KeyType::Down));
        self::assertSame(1, $moved->skillPickerIndex, 'fixture: the picker has the keys');

        [$refused] = $this->ask($app)->update(new KeyMsg(KeyType::Escape));
        self::assertNull($refused->chat?->pendingPermission());
        self::assertSame($skills, $refused->skillPickerOptions, 'the picker is still open');
    }

    /** @return iterable<string, array{\Closure(App): App}> */
    public static function pickers(): iterable
    {
        yield 'the palette' => [static fn (App $app): App => $app->update(new KeyMsg(KeyType::Char, 'p', ctrl: true))[0]];
        yield 'the history search' => [static fn (App $app): App => $app->withChat(self::chatWith($app->chat, 'history', [Message::user('one'), Message::user('two')]))
            ->update(new KeyMsg(KeyType::Char, 'g', ctrl: true))[0]];
        yield 'the folder picker' => [static fn (App $app): App => $app->withChat(self::chatWith($app->chat, 'dirPicker', DirectoryPicker::open(\dirname(__DIR__))))];
        yield 'the session picker' => [static fn (App $app): App => $app->withChat(self::chatWith($app->chat, 'sessionPicker', self::sessions()))];
        yield 'the skill picker' => [static fn (App $app): App => $app->withPane(Pane::Skills)->withSkillPickerOptions([self::skill('one'), self::skill('two')])];
    }

    /**
     * The pointer goes to what is in front, as the keys do.
     *
     * @param \Closure(App): App $open
     */
    #[DataProvider('pickers')]
    public function testNeitherClickNorWheelReachesAPickerBehindThePrompt(\Closure $open): void
    {
        $held = static fn (App $app): array => [
            $app->skillPickerOptions, $app->skillPickerIndex, $app->chat?->palette(), $app->chat?->historySearch(),
            $app->chat?->dirPicker(), $app->chat?->sessionPicker(), $app->chat?->inputBuf,
        ];
        $picking = $open($this->app(80, 24));
        self::assertNotEquals($held($this->app(80, 24)), $held($picking), 'fixture: it is open');
        $picking->view();
        $asked = $this->ask($picking);
        self::assertStringContainsString('make install', self::frame($asked));

        for ($row = 2; $row <= 24; ++$row) {
            foreach ([10, 40] as $col) {
                [$clicked] = $asked->update(new MouseClickMsg($col, $row, MouseButton::Left, MouseAction::Press));
                [$clicked] = $clicked->update(new MouseReleaseMsg($col, $row, MouseButton::Left, MouseAction::Release));
                self::assertEquals($held($asked), $held($clicked), "click at {$col},{$row}");
                [$wheeled] = $asked->update(new MouseWheelMsg($col, $row, MouseButton::WheelDown, MouseAction::Press));
                self::assertEquals($held($asked), $held($wheeled), "wheel at {$col},{$row}");
            }
        }
    }

    private static function chatWith(?Chat $chat, string $field, mixed $value): Chat
    {
        return (new \ReflectionMethod(Chat::class, 'mutate'))->invoke($chat, [$field => $value]);
    }

    private function app(int $cols, int $rows): App
    {
        $chat = new Chat(history: [Message::user('go')], backend: new EchoBackend(), inFlight: true, generation: 1, liveToolEvents: $this->inbox);
        [$app] = App::new($this->createMock(ProviderInterface::class), 'test-model')->withChat($chat)->update(new WindowSizeMsg($cols, $rows));

        return $app;
    }

    private function with(CoveringView $view, App $app): App
    {
        return match ($view) {
            CoveringView::TrustDialog => $app->withTrustDialog(TrustDialog::new('/x', [TrustTarget::Hooks])),
            CoveringView::FirstRunWizard => $app->withFirstRunWizard(FirstRunWizard::open(['openai', 'anthropic'])),
            CoveringView::Settings => $app->openSettings('model'),
            CoveringView::MediaForm => $app->withMediaForm(MediaForm::open()),
            CoveringView::DiffReview => $app->openDiffReview(DiffReview::open([
                ['status' => 'M', 'path' => 'file.txt', 'added' => 1, 'removed' => 1, 'patch' => "@@ -1 +1 @@\n-gone\n+here"],
                ['status' => 'M', 'path' => 'other.txt', 'added' => 1, 'removed' => 1, 'patch' => "@@ -1 +1 @@\n-gone\n+here"],
            ], 1, 2, false, 0)),
            CoveringView::MessagePicker => $app->openMessagePicker(['first', 'second', 'third']),
            CoveringView::VideoPlayer => $app->openVideoPlayer('/x/clip.mp4')[0],
            CoveringView::Agents => $app->withPane(Pane::Agents),
        };
    }

    private function ask(App $app): App
    {
        $arguments = ['command' => 'make install'];
        $this->inbox[] = [1, new ToolStarted('call_1', 'Bash', $arguments)];
        $this->inbox[] = [1, new PermissionAsked(new PendingAsk(
            PendingAsk::askId('call_1', 'Bash', $arguments),
            'call_1',
            'Bash',
            $arguments,
            'needs approval',
            'gate',
            'default',
            [PermissionReply::Once->value, PermissionReply::Always->value, PermissionReply::Reject->value],
            ['tool' => 'Bash'],
            static function (): void {
            },
        ))];
        for ($i = 0; $i < 3; ++$i) {
            [$app] = $app->update(new ToolEventPumpMsg());
        }
        self::assertNotNull($app->chat?->pendingPermission(), 'fixture: the prompt is open');

        return $app;
    }

    private static function type(App $app, string $text): App
    {
        foreach (str_split($text) as $char) {
            [$app] = $app->update($char === ' ' ? new KeyMsg(KeyType::Space, ' ') : new KeyMsg(KeyType::Char, $char));
        }

        return $app;
    }

    private static function skill(string $name): Skill
    {
        return new Skill($name, 'does it', true, false, null, null, null, null, '', [], '', '/x/SKILL.md');
    }

    /** @return list<mixed> everything the covering views hold */
    private static function state(App $app): array
    {
        return [
            $app->trustDialog, $app->firstRunWizard, $app->settingsEditor, $app->mediaForm, $app->diffReview,
            $app->messagePicker, $app->videoPlayer, $app->pane, $app->selectedAgentIndex,
        ];
    }

    private static function frame(App $app): string
    {
        return Ansi::strip($app->view()->body);
    }
}
