<?php

declare(strict_types=1);

/**
 * Pins for the block-list YAML subset absorbed from candy-ssh-launcher's
 * hand-written config reader (Config::parseYaml and its scalar helpers).
 *
 * The launcher keeps its own copy until the fold step flips its call sites;
 * these tests exist so the shared lib is already the tested authority the
 * fold consumes.
 */

namespace SugarCraft\Codec\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Codec\BlockListYaml;

final class BlockListYamlTest extends TestCase
{
    public function testAnEmptyDocumentIsAnEmptyList(): void
    {
        $this->assertSame([], BlockListYaml::parse(''));
    }

    public function testMarkersCommentsAndBlankLinesAreSkipped(): void
    {
        $document = <<<'YAML'
            ---
            # a comment line

              # an indented comment

            - name: box
              host: h.example
            ...
            YAML;
        $this->assertSame(
            [['name' => 'box', 'host' => 'h.example']],
            BlockListYaml::parse($document . "\n"),
        );
    }

    public function testEntriesAndContinuationsFlushInOrder(): void
    {
        $document = <<<'YAML'
            - name: server-a
              host: 1.2.3.4
              port: 2222
            - name: server-b
              host: h2
            YAML;
        $this->assertSame([
            ['name' => 'server-a', 'host' => '1.2.3.4', 'port' => '2222'],
            ['name' => 'server-b', 'host' => 'h2'],
        ], BlockListYaml::parse($document . "\n"));
    }

    public function testScalarsResolveToTheYamlTwelveCoreFamily(): void
    {
        $document = <<<'YAML'
            - name: s
              t1: true
              t2: TRUE
              f1: False
              n1:
              n2: ~
              n3: NULL
              yes: yes
              offv: on
              port: 3600
              rate: 1.5e3
            YAML;
        $row = BlockListYaml::parse($document . "\n")[0];
        $this->assertTrue($row['t1']);
        $this->assertTrue($row['t2']);
        $this->assertFalse($row['f1']);
        $this->assertSame([], $row['n1']);
        $this->assertNull($row['n2']);
        $this->assertNull($row['n3']);
        $this->assertSame('yes', $row['yes']);
        $this->assertSame('on', $row['offv']);
        $this->assertSame('3600', $row['port']);
        $this->assertSame('1.5e3', $row['rate']);
    }

    public function testANestedListCollectsItemsUnderItsField(): void
    {
        $document = <<<'YAML'
            - name: box
              options:
                - Compression=no
                - ForwardAgent=yes
              identityFiles:
                - ~/.ssh/id_a
            YAML;
        $this->assertSame([[
            'name' => 'box',
            'options' => ['Compression=no', 'ForwardAgent=yes'],
            'identityFiles' => ['~/.ssh/id_a'],
        ]], BlockListYaml::parse($document . "\n"));
    }

    public function testAFieldWithNoItemsLoadsAsAnEmptyList(): void
    {
        $document = <<<'YAML'
            - name: box
              options:
            YAML;
        $this->assertSame([['name' => 'box', 'options' => []]], BlockListYaml::parse($document . "\n"));
    }

    public function testAListAtTheCapLoadsInFull(): void
    {
        $document = "- name: big\n  options:\n"
            . \implode('', \array_map(
                static fn (int $i): string => '    - o' . $i . "\n",
                \range(1, BlockListYaml::MAX_LIST_ITEMS),
            ));
        $row = BlockListYaml::parse($document)[0];
        $this->assertCount(BlockListYaml::MAX_LIST_ITEMS, $row['options']);
        $this->assertSame('o1', $row['options'][0]);
        $this->assertSame('o1000', $row['options'][BlockListYaml::MAX_LIST_ITEMS - 1]);
    }

    public function testAListOnePastTheCapRefusesFailLoud(): void
    {
        $document = "- name: big\n  options:\n"
            . \implode('', \array_map(
                static fn (int $i): string => '    - o' . $i . "\n",
                \range(1, BlockListYaml::MAX_LIST_ITEMS + 1),
            ));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'block-list yaml: field [options] carries more than the 1000 list items the loader allows',
        );
        BlockListYaml::parse($document);
    }

    public function testABlockMappingUnderAListFieldIsRefusedByLineAndField(): void
    {
        $document = <<<'YAML'
            - name: box
              options:
                - Compression=no
                KeepAlive: yes
            YAML;
        $failure = null;
        try {
            BlockListYaml::parse($document . "\n");
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure);
        $this->assertStringContainsString('block mapping under `options:` on line 4', $failure);
        $this->assertStringContainsString('must be a list of `- value` items', $failure);
    }

    public function testAContinuationBeforeAnyEntryBlockIsRefused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("block-list yaml: continuation before any '- name:' block");
        BlockListYaml::parse("  host: x\n");
    }

    public function testAGarbageLineNamesItsLineNumberAndSanitizedContent(): void
    {
        $probe = '  ??' . \chr(1) . '?';
        $failure = null;
        try {
            BlockListYaml::parse("- name: ok\n" . $probe . "\n");
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure);
        $this->assertStringContainsString('unparseable line 2', $failure);
        $this->assertStringNotContainsString(\chr(1), $failure);
    }

    public function testATopLevelPairWithoutADashOrIndentIsUnparseable(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('block-list yaml: unparseable line 1: x: 1');
        BlockListYaml::parse("x: 1\n");
    }

    public function testTrailingCommentsAreStrippedAndHashesInsideQuotesSurvive(): void
    {
        $document = <<<'YAML'
            - name: box # drop this note
              description: "fix #1"
              command: "echo # hi"
              path: /tmp/a#b
            YAML;
        $row = BlockListYaml::parse($document . "\n")[0];
        $this->assertSame('box', $row['name']);
        $this->assertSame('fix #1', $row['description']);
        $this->assertSame('echo # hi', $row['command']);
        $this->assertSame('/tmp/a#b', $row['path']);
    }

    public function testDoubleQuotesResolveOnlyTheTwoEscapePairs(): void
    {
        $document = <<<'YAML'
            - name: q
              a: "said \"hi\""
              b: "back\\slash"
              c: "line\nbreak"
              d: 'raw \n stays'
              e: 'it''s here'
            YAML;
        $row = BlockListYaml::parse($document . "\n")[0];
        $this->assertSame('said "hi"', $row['a']);
        $this->assertSame('back\\slash', $row['b']);
        $this->assertSame('line\nbreak', $row['c']);
        $this->assertSame('raw \n stays', $row['d']);
        $this->assertSame("it's here", $row['e']);
    }

    public function testAnUnterminatedQuoteRefusesInsteadOfGluingBytes(): void
    {
        $failure = null;
        try {
            BlockListYaml::parse("- name: box\n  host: \"oops\n");
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure);
        $this->assertStringContainsString('unterminated quote in value', $failure);
    }

    public function testInlineFlowCollectionsAreRefusedAndQuotedFormsAreOrdinaryScalars(): void
    {
        $open = \chr(91);
        $brace = \chr(123);
        $failure = null;
        try {
            BlockListYaml::parse("- name: box\n  options: " . $open . 'a, b]' . "\n");
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure);
        $this->assertStringContainsString('inline flow collection not supported', $failure);

        $failure = null;
        try {
            BlockListYaml::parse("- name: box\n  map: " . $brace . 'k: v}' . "\n");
        } catch (\RuntimeException $e) {
            $failure = $e->getMessage();
        }
        $this->assertNotNull($failure);
        $this->assertStringContainsString('inline flow collection not supported', $failure);

        $single = \chr(39);
        $quoted = $single . $open . 'a]' . $single;
        $row = BlockListYaml::parse("- name: box\n  bracket: " . $quoted . "\n")[0];
        $this->assertSame('[a]', $row['bracket']);
    }

    public function testLeadingTabsBecomeIndentAndTabsInsideQuotesStayData(): void
    {
        $tab = \chr(9);
        $document = '- name: box' . "\n"
            . $tab . 'options:' . "\n"
            . $tab . $tab . '- A=1' . "\n"
            . '  spaced: "a' . $tab . 'b"' . "\n";
        $row = BlockListYaml::parse($document)[0];
        $this->assertSame(['A=1'], $row['options']);
        $this->assertSame("a\tb", $row['spaced']);
    }

    public function testTrailingWhitespaceIsTrimmedAndCarriageReturnsDoNotForgeValues(): void
    {
        $this->assertSame(
            [['name' => 'box', 'host' => 'h']],
            BlockListYaml::parse("- name: box \n  host: h\t\r\n"),
        );
    }
}
