<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Tests\Workflows\Support\DrivesPlansTrait;

/** A token in what an agent answered or a command printed is text: only the plan's own tokens are filled in. */
final class OutputIsDataTest extends TestCase
{
    use DrivesPlansTrait;

    private const SHOWN = 'see {{task}}, {{say.output}}, {{run.id}} and {{missing}}';

    /** @return iterable<string, array{string, string}> how a later stage reads it, and what it is asked then */
    public static function ways(): iterable
    {
        $answer = json_encode(['text' => self::SHOWN, 'yes' => true, 'list' => [self::SHOWN]], \JSON_UNESCAPED_SLASHES);
        yield 'as a whole' => ['{{say.output}}', $answer];
        yield 'as an answer by name' => ['{{say.results}}', $answer];
        yield 'a member' => ['{{say.text}} for {{task}}', self::SHOWN . ' for the task'];
        yield 'a list' => ['{{say.list}}', json_encode([self::SHOWN], \JSON_UNESCAPED_SLASHES)];
        yield 'a yes' => ['{{say.yes}} {{task}}', 'true the task'];
        yield 'of a command' => ['{{shown.output}} {{task}}', self::SHOWN . ' the task'];
    }

    /** @dataProvider ways */
    public function testATokenInAnOutputStaysAsItIs(string $prompt, string $asked): void
    {
        file_put_contents($this->root . '/shown.txt', self::SHOWN);
        $this->answers = ['say it' => json_encode(['text' => self::SHOWN, 'yes' => true, 'list' => [self::SHOWN]], \JSON_UNESCAPED_SLASHES)];
        $result = $this->runPlan($this->plan("  - {name: say, agent: coder, prompt: say it, outputSchema: {type: object}}\n"
            . "  - {name: shown, type: command, command: [cat, shown.txt]}\n"
            . "  - {name: end, agent: coder, prompt: 'Read: {$prompt}'}\n"), ['task' => 'the task']);

        self::assertSame('completed', $result->status->value, (string) $result->firstFailure()?->error);
        self::assertSame("Read: {$asked}", $this->prompts()[1]);
    }

    /** What is handed on to an included workflow is read there as it stands. */
    public function testItStaysSoInAnIncludedWorkflow(): void
    {
        file_put_contents($this->root . '/shown.txt', 'see {{task}}');
        file_put_contents($this->root . '/workflows/inner.yaml', "name: inner\nstages:\n  - {name: in, agent: coder, prompt: 'in {{text}}'}\n");
        $this->runPlan($this->plan("  - {name: shown, type: command, command: [cat, shown.txt]}\n  - {name: all, uses: inner, with: {text: '{{shown.output}}', task: other}}\n"), ['task' => 'the task']);

        self::assertSame(['in see {{task}}'], $this->prompts());
    }
}
