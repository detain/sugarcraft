<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;

/** A list or an object out of a typed answer: in a prompt, in a command, and handed to an included workflow. */
final class ListsAreFilledInTest extends TestCase
{
    use DrivesPlansTrait;

    private const FIND = "  - {name: find, prompt: find, outputSchema: {type: object, properties: {rows: {type: array}, by: {type: object}}, required: [rows]}}\n";
    private const ROWS_WITH_QUOTES = '{"rows":["a b","it\'s \"c\" {{find.output}}"],"by":{"x":1}}';

    #[Before]
    protected function answerWithLists(): void
    {
        $this->answers = ['find' => self::ROWS_WITH_QUOTES];
    }

    /** What the list holds is data: a token in it is not filled in. */
    public function testInAPrompt(): void
    {
        $this->runPlan($this->plan(self::FIND . "  - {name: use, prompt: 'use {{find.rows}} {{find.by}}'}\n"));

        self::assertSame(['find', 'use ["a b","it\'s \"c\" {{find.output}}"] {"x":1}'], $this->prompts());
    }

    /** One argument, whatever stands in it. */
    public function testInACommand(): void
    {
        $result = $this->runPlan($this->plan(self::FIND . "  - {name: count, type: command, command: [php, -r, 'echo count(\$argv) - 1, \" \", count(json_decode(\$argv[1]));', '{{find.rows}}']}\n"));

        self::assertSame('1 2', trim((string) self::outputOf($result, 'count')));
    }

    /** The answers of a parallel step, as the example "review-each-file" reads them. */
    public function testOfAStepOfAMap(): void
    {
        $this->runPlan($this->plan("  - name: each\n    type: map\n    from: {context: files}\n    steps:\n      - {name: review, type: parallel, agents: [{name: r1, prompt: find, outputSchema: {type: object}}, {name: r2, prompt: find, outputSchema: {type: object}}]}\n      - {name: verdict, prompt: 'rank {{r1.rows}} {{r2.by}}'}\n"), ['files' => ['f']]);

        self::assertSame('rank ["a b","it\'s \"c\" {{find.output}}"] {"x":1}', $this->prompts()[2]);
    }

    public function testAnIncludedWorkflowRunsOverAListItIsHanded(): void
    {
        file_put_contents($this->root . '/workflows/inner.yaml', "name: inner\nstages:\n  - {name: each, type: parallel, from: {context: rows}, prompt: 'do {{item}} {{note}}'}\n");
        $use = static fn (string $rows): string => "  - {name: use, uses: inner, with: {rows: '{$rows}', note: 'of {{find.rows}}'}}\n";

        $result = $this->runPlan($this->plan(self::FIND . $use('{{find.rows}}')));

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        $said = 'of ["a b","it\'s \"c\" {{find.output}}"]';
        self::assertSame(["do a b {$said}", "do it's \"c\" {{find.output}} {$said}"], \array_slice($this->prompts(), 1));

        $result = $this->runPlan($this->plan($use('{{list}}')), ['list' => ['x', 'y']]);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame(['do x of {{find.rows}}', 'do y of {{find.rows}}'], \array_slice($this->prompts(), 3));
    }

    public function testTheLintAcceptsTheListForAnIncludedFanOut(): void
    {
        file_put_contents($this->root . '/workflows/inner.yaml', "name: inner\nstages:\n  - {name: each, type: parallel, from: {context: rows}, prompt: 'do {{item}}'}\n");

        self::assertSame([], $this->lint($this->plan(self::FIND . "  - {name: use, uses: inner, with: {rows: '{{find.rows}}'}}\n")));
    }
}
