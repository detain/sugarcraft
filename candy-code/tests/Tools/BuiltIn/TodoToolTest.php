<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools\BuiltIn;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Hooks\BuiltIn\ProtectFilesHook;
use SugarCraft\Code\Hooks\HookConfig;
use SugarCraft\Code\Permissions\PermissionAction;
use SugarCraft\Code\Permissions\PermissionDecision;
use SugarCraft\Code\Permissions\PermissionGate;
use SugarCraft\Code\Permissions\PermissionMode;
use SugarCraft\Code\Permissions\PermissionRule;
use SugarCraft\Code\Permissions\SafetyClassifier;
use SugarCraft\Code\Todo\TodoItem;
use SugarCraft\Code\Todo\TodoList;
use SugarCraft\Code\Todo\TodoStatus;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\Tools\BuiltIn\Todo;
use SugarCraft\Code\Tools\Catalog\ToolCatalog;
use SugarCraft\Code\Tools\Catalog\ToolPermissionClass;

/**
 * Roadmap 3.C: the `Todo` tool rewrites the session's whole checklist, at
 * most one item in progress, and is no-ask — it writes only the session's own
 * list.
 */
final class TodoToolTest extends TestCase
{
    public function testItIsCatalogedNoAskAfterTheExistingWireOrder(): void
    {
        $tool = new Todo();

        self::assertSame('Todo', $tool->name());
        self::assertSame(ToolPermissionClass::NoAsk, ToolCatalog::permissionOf(Todo::NAME));
        self::assertContains(Todo::NAME, array_map(static fn ($e): string => $e->name, ToolCatalog::built()));
        self::assertNotContains(Todo::NAME, ToolCatalog::namesOf(ToolPermissionClass::Read));
        self::assertNotContains(Todo::NAME, ToolCatalog::namesOf(ToolPermissionClass::Write));
    }

    public function testTheSchemaAsksForTheWholeListOfContentAndStatus(): void
    {
        $schema = (new Todo())->inputSchema();

        self::assertSame(['todos'], $schema['required']);
        $item = $schema['properties']['todos']['items'];
        self::assertSame(['content', 'status'], $item['required']);
        self::assertSame(TodoStatus::values(), $item['properties']['status']['enum']);
    }

    public function testTheDescriptionCarriesTheRulesAndGoosesNeverRedoLine(): void
    {
        $description = (new Todo())->description();

        self::assertStringContainsString('replaces the WHOLE list', $description);
        self::assertStringContainsString('At most one item may be in_progress', $description);
        self::assertStringContainsString(TodoList::NEVER_REDO, $description);
    }

    public function testASuccessfulCallReturnsTheRenderedListTheParentReadsBack(): void
    {
        $result = (new Todo())->execute(['todos' => [
            ['content' => 'Write the parser', 'status' => 'completed'],
            ['content' => 'Wire the pane', 'status' => 'in_progress'],
        ]]);

        self::assertFalse($result->isError());
        self::assertStringStartsWith(Todo::UPDATED . "\n\nTodo list (1 of 2 done, 1 in progress):", $result->content());
        $parsed = TodoList::parse($result->content());
        self::assertNotNull($parsed);
        self::assertSame('Wire the pane', $parsed->inProgress()?->content);
    }

    /**
     * Each call replaces the whole list, so one over-long item used to reject
     * every item; the session review counted six such refusals in a row. The
     * item is now clipped, the list kept, and the result names the item.
     */
    public function testAnOverLongItemIsClippedAndTheWholeListKept(): void
    {
        $result = (new Todo())->execute(['todos' => [
            ['content' => 'Short one', 'status' => 'pending'],
            ['content' => str_repeat('word ', 200), 'status' => 'in_progress'],
        ]]);

        self::assertFalse($result->isError(), $result->content());
        $parsed = TodoList::parse($result->content());
        self::assertNotNull($parsed);
        self::assertCount(2, $parsed->items());
        $clipped = $parsed->inProgress()?->content ?? '';
        self::assertSame(TodoItem::MAX_CONTENT, mb_strlen($clipped));
        self::assertStringEndsWith('…', $clipped);
        self::assertStringEndsWith("Item 2 clipped to 500 characters; keep each item to one short line.", $result->content());
        self::assertStringContainsString('longer text is clipped', (new Todo())->inputSchema()['properties']['todos']['items']['properties']['content']['description']);
    }

    public function testAnEmptyListClears(): void
    {
        $result = (new Todo())->execute(['todos' => []]);

        self::assertFalse($result->isError());
        self::assertTrue(TodoList::parse($result->content())?->isEmpty());
    }

    public function testAnInvalidListIsAnErrorThatChangesNothing(): void
    {
        $result = (new Todo())->execute(['todos' => [
            ['content' => 'a', 'status' => 'in_progress'],
            ['content' => 'b', 'status' => 'in_progress'],
        ]]);

        self::assertTrue($result->isError());
        self::assertStringContainsString('at most one item may be in_progress', $result->content());
        self::assertStringContainsString('The list was not changed.', $result->content());
        self::assertNull(TodoList::parse($result->content()), 'an error carries no list for the parent to adopt');
    }

    public function testMissingArgumentsAreAnErrorNotAThrow(): void
    {
        $result = (new Todo())->execute([]);

        self::assertTrue($result->isError());
        self::assertStringContainsString('`todos` must be an array', $result->content());
    }

    /** @return iterable<string, array{PermissionMode}> */
    public static function modes(): iterable
    {
        foreach (PermissionMode::cases() as $mode) {
            yield $mode->value => [$mode];
        }
    }

    #[DataProvider('modes')]
    public function testEveryModeAllowsIt(PermissionMode $mode): void
    {
        $gate = new PermissionGate($mode, [], new SafetyClassifier());

        self::assertSame(
            PermissionDecision::Allow,
            $gate->evaluate(new ToolCall(Todo::NAME, ['todos' => [['content' => 'x', 'status' => 'pending']]])),
        );
    }

    public function testADenyRuleStillTurnsItOff(): void
    {
        $gate = new PermissionGate(PermissionMode::BypassPermissions, [new PermissionRule('Todo', PermissionAction::Deny)]);

        self::assertSame(PermissionDecision::Deny, $gate->evaluate(new ToolCall(Todo::NAME, ['todos' => []])));
    }

    public function testProtectFilesHookIsNotAskedAboutTodoCalls(): void
    {
        // An item's content is prose, not a path.
        self::assertSame(0, preg_match(HookConfig::pattern((new ProtectFilesHook())->matcher()), Todo::NAME));
    }
}
