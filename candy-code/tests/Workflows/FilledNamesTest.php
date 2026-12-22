<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Workflows;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Workflows\CallerWords;
use SugarCraft\Code\Workflows\FilledNames;
use SugarCraft\Code\Workflows\ReviewFix\ReviewFixLoop;
use SugarCraft\Code\Workflows\RunTokens;
use SugarCraft\Code\Workflows\WorkflowEngine;
use SugarCraft\Code\Workflows\WorkflowGrammarGlossary;
use SugarCraft\Code\Workflows\WorkflowRegistry;

/**
 * A name the engine fills in and {@see CallerWords} does not know of is a way
 * for a limited caller to have an agent or a command do what he says.
 */
final class FilledNamesTest extends TestCase
{
    /** Beside `{{key}}` and what is written behind the name of a stage, a step or an agent. */
    public function testEveryNameTheEngineFillsIsListed(): void
    {
        $filled = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src/Workflows', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            // `$itemContext['prevResult'] = ...`, `$textMap['input'] = ...` and `$context += ['path' => ...]`.
            preg_match_all('/\$(?:\w*[cC]ontext|textMap|typedRows|results|typed)\[\'(\w+)\'\]\s*=[^=>]/', $source, $set);
            preg_match_all('/\$\w*[cC]ontext\s*\+?=\s*\[\'(\w+)\'\s*=>/', $source, $added);
            // `{{budget.remaining}}` and the patterns of the item's tokens are looked for by themselves.
            preg_match_all('/str_replace\(\'\{\{(\w+)/', $source, $replaced);
            foreach ([...$set[1], ...$added[1], ...$replaced[1]] as $name) {
                $filled[$name] = basename($file->getPathname());
            }
        }
        $engine = new \ReflectionClass(WorkflowEngine::class);
        foreach ([...$engine->getConstant('LOOP_TOKENS'), ...ReviewFixLoop::TOKENS] as $name) {
            $filled[$name] = 'a list of the engine';
        }
        self::assertGreaterThan(10, \count($filled), 'the search finds them');

        self::assertSame([], array_diff_key($filled, FilledNames::OF), 'say in FilledNames what the name holds, so that CallerWords can tell whose words it brings in');
    }

    public function testEveryNameOfTheReferenceIsListed(): void
    {
        preg_match_all('/\{\{(\w+)[^{}]*\}\}\'\s*=>/', (string) file_get_contents((string) (new \ReflectionClass(WorkflowGrammarGlossary::class))->getFileName()), $said);

        self::assertSame(['key', 'name', 'stage'], self::sorted(array_diff(array_unique($said[1]), array_keys(FilledNames::OF))), 'only names that stand for others');
        self::assertSame([], array_diff(array_keys(FilledNames::OF), $said[1]), 'and nothing is listed that is not explained');
        self::assertArrayHasKey('error', RunTokens::MEMBERS);
    }

    /** Asked of every name in a stage where all that can be the caller's is his. */
    public function testWhoseWordsEachNameBrings(): void
    {
        $words = CallerWords::in((new WorkflowRegistry(sys_get_temp_dir()))->fromYamlString("name: plan\nstages:\n"
            . "  - {name: go, type: map, from: {context: x}, steps: [{name: s, type: command, command: [echo, '{{item}}']}, {name: t, prompt: p}], loop: {max: 2, until: {stage: go, contains: OK}}}\n", 'plan'), ['x']);
        $his = array_filter(array_keys(FilledNames::OF), static fn (string $name): bool => $words->fill("{{{$name}}}", 'go', 't', ['go']));

        self::assertSame(['fresh', 'input', 'item', 'path', 'prevResult', 'previous', 'seen'], self::sorted($his));
        self::assertSame([], array_filter(array_keys(FilledNames::OF), static fn (string $name): bool => $words->fill("{{{$name}}}", 'other', null, ['more'])));
    }

    /**
     * @param array<array-key, string> $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        sort($names);

        return array_values($names);
    }
}
