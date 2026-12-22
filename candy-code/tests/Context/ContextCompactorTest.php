<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Context;

use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;
use SugarCraft\Core\AsyncCmd;
use SugarCraft\Core\BatchMsg;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Code\Attachment;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Backend;
use SugarCraft\Async\CancellationSource;
use SugarCraft\Code\Backend\ReportsContextWindow;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Context\CompactorConfig;
use SugarCraft\Code\Context\Compaction\StateSummaryTemplate;
use SugarCraft\Code\Context\ContextCompactor;
use SugarCraft\Code\Host\CompactionService;
use SugarCraft\Code\Message;
use SugarCraft\Code\Role;
use SugarCraft\Code\ToolCall;
use SugarCraft\Code\ToolResult;
use SugarCraft\Code\Usage;

final class ContextCompactorTest extends TestCase
{
    private function cfg(
        int $reminderThreshold = 70,
        int $backgroundCompactionThreshold = 85,
        int $foregroundBlockingThreshold = 95,
        int $recentPreserveCount = 10,
    ): CompactorConfig {
        return new CompactorConfig(
            reminderThreshold: $reminderThreshold,
            backgroundCompactionThreshold: $backgroundCompactionThreshold,
            foregroundBlockingThreshold: $foregroundBlockingThreshold,
            recentPreserveCount: $recentPreserveCount,
        );
    }

    private function msg(string $role, string $content): array
    {
        return ['role' => $role, 'content' => $content];
    }

    // ─── shouldCompact() ─────────────────────────────────────────

    public function testShouldCompactReturnsFalseWhenEmpty(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $this->assertFalse($compactor->shouldCompact([], 1000));
    }

    public function testShouldCompactReturnsFalseWhenBelowThreshold(): void
    {
        $compactor = new ContextCompactor($this->cfg(backgroundCompactionThreshold: 85));
        $messages = array_fill(0, 10, $this->msg('user', '01234567890123456789'));
        $this->assertFalse($compactor->shouldCompact($messages, 1000));
    }

    public function testShouldCompactReturnsTrueWhenAboveThreshold(): void
    {
        $compactor = new ContextCompactor($this->cfg(backgroundCompactionThreshold: 85));
        // Each ~400-char message ≈ 110 tokens (10 + 400/4). 10 msgs ≈ 1100 tokens.
        // 85% of 1200 = 1020 → 1100 >= 1020 → should compact
        $messages = array_fill(0, 10, $this->msg('user', str_repeat('x', 400)));
        $this->assertTrue($compactor->shouldCompact($messages, 1200));
    }

    public function testShouldCompactReturnsFalseWhenTokenLimitIsZero(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $this->assertFalse($compactor->shouldCompact([$this->msg('user', 'hello')], 0));
    }

    public function testShouldCompactReturnsFalseWhenTokenLimitIsNegative(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $this->assertFalse($compactor->shouldCompact([$this->msg('user', 'hello')], -100));
    }

    public function testShouldCompactRespectsCustomThreshold(): void
    {
        $compactor = new ContextCompactor($this->cfg(backgroundCompactionThreshold: 50));
        // 10 msgs × ~60 tokens (10 + 200/4) = 600. 50% of 1000 = 500.
        $messages = array_fill(0, 10, $this->msg('user', str_repeat('x', 200)));
        $this->assertTrue($compactor->shouldCompact($messages, 1000));
    }

    // ─── shouldSendReminder() ────────────────────────────────────

    public function testShouldSendReminderReturnsFalseWhenEmpty(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $this->assertFalse($compactor->shouldSendReminder([], 1000));
    }

    public function testShouldSendReminderReturnsFalseWhenBelowThreshold(): void
    {
        $compactor = new ContextCompactor($this->cfg(reminderThreshold: 70));
        $messages = array_fill(0, 10, $this->msg('user', '01234567890123456789'));
        $this->assertFalse($compactor->shouldSendReminder($messages, 1000));
    }

    public function testShouldSendReminderReturnsTrueAtOrAboveThreshold(): void
    {
        $compactor = new ContextCompactor($this->cfg(reminderThreshold: 70));
        // Each ~400-char message ≈ 110 tokens (10 + 400/4). 10 msgs ≈ 1100 tokens.
        // 70% of 1500 = 1050 → 1100 >= 1050 → should send reminder.
        $messages = array_fill(0, 10, $this->msg('user', str_repeat('x', 400)));
        $this->assertTrue($compactor->shouldSendReminder($messages, 1500));
    }

    public function testShouldSendReminderReturnsFalseWhenTokenLimitIsZero(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $this->assertFalse($compactor->shouldSendReminder([$this->msg('user', 'hello')], 0));
    }

    public function testShouldSendReminderReturnsFalseWhenTokenLimitIsNegative(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $this->assertFalse($compactor->shouldSendReminder([$this->msg('user', 'hello')], -100));
    }

    public function testShouldSendReminderRespectsCustomThreshold(): void
    {
        $compactor = new ContextCompactor($this->cfg(reminderThreshold: 50));
        // 10 msgs × ~60 tokens (10 + 200/4) = 600. 50% of 1000 = 500.
        $messages = array_fill(0, 10, $this->msg('user', str_repeat('x', 200)));
        $this->assertTrue($compactor->shouldSendReminder($messages, 1000));
    }

    // ─── compact() ────────────────────────────────────────────────

    public function testCompactReturnsEmptyWhenGivenEmpty(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $result = $compactor->compact([]);
        $this->assertSame([], $result);
    }

    public function testCompactReturnsUnchangedWhenBelowPreserveCount(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 10));
        $messages = [
            $this->msg('user', 'hello'),
            $this->msg('assistant', 'hi there'),
        ];
        $result = $compactor->compact($messages);
        $this->assertCount(2, $result);
        $this->assertSame($messages, $result);
    }

    public function testCompactReturnsUnchangedWhenFewerThanPreserveCount(): void
    {
        // With 3 messages and recentPreserveCount=10: count (3) <= preserveCount (10)
        // → no compaction, all 3 messages returned unchanged
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 10));
        $messages = [
            $this->msg('user', 'first'),
            $this->msg('assistant', 'second'),
            $this->msg('user', 'third'),
        ];
        $result = $compactor->compact($messages);
        $this->assertCount(3, $result);
        $this->assertSame($messages, $result);
    }

    public function testCompactPreservesRecentMessagesVerbatim(): void
    {
        // With 30 messages (15 pairs) and recentPreserveCount=10:
        // → first 5 pairs summarized into one row, a line each
        // → last 10 pairs preserved verbatim (20 messages)
        // → plus the state block that leads every compaction (roadmap 2.5)
        // → Total: 22 messages
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 10));
        $messages = [];
        for ($i = 0; $i < 15; $i++) {
            $messages[] = $this->msg('user', "question {$i}");
            $messages[] = $this->msg('assistant', "answer {$i}");
        }
        $result = $compactor->compact($messages);
        // Last 10 pairs (20 messages) should be preserved verbatim
        $this->assertCount(22, $result);
        // The last 20 messages should be the last 10 preserved pairs
        $lastTwenty = array_slice($result, -20);
        $expected = array_slice($messages, 10, 20); // Messages 10-29 (last 10 pairs)
        $this->assertSame($expected, $lastTwenty);
        $this->assertStringStartsWith('[summary] ' . StateSummaryTemplate::HEADER, $result[0]['content']);
        // The next is the one row for the five condensed pairs
        $this->assertStringStartsWith('[summary] Earlier exchange summaries folded: 5.', $result[1]['content']);
        $this->assertStringEndsWith("- question 0 → answer 0\n- question 1 → answer 1\n- question 2 → answer 2\n- question 3 → answer 3\n- question 4 → answer 4", $result[1]['content']);
    }

    public function testCompactSummarizesOlderMessages(): void
    {
        // With 6 messages (3 pairs) and recentPreserveCount=1:
        // → first 2 pairs summarized into one row
        // → last 1 pair preserved (2 messages)
        // → plus the leading state block (roadmap 2.5)
        // → Total: 4 messages
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 1));
        $messages = [
            $this->msg('user', 'first question'),
            $this->msg('assistant', 'first answer'),
            $this->msg('user', 'second question'),
            $this->msg('assistant', 'second answer'),
            $this->msg('user', 'third question'),
            $this->msg('assistant', 'third answer'),
        ];
        $result = $compactor->compact($messages);
        // 2 older pairs summarized → state + 1 row, last 1 pair preserved → 2 messages
        $this->assertCount(4, $result);
        $this->assertStringStartsWith('[summary] ' . StateSummaryTemplate::HEADER, $result[0]['content']);
        // Then the row for both
        $this->assertStringEndsWith("- first question → first answer\n- second question → second answer", $result[1]['content']);
        // Last 2 should be the preserved pair
        $this->assertSame('third question', $result[2]['content']);
        $this->assertSame('third answer', $result[3]['content']);
    }

    public function testCompactAddsSummaryPrefixToSummarizedMessages(): void
    {
        // With 4 messages (2 pairs) and recentPreserveCount=1:
        // → first 1 pair summarized, last 1 pair preserved
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 1));
        $messages = [
            $this->msg('user', 'first question that is quite long'),
            $this->msg('assistant', 'first answer'),
            $this->msg('user', 'recent short message'),
            $this->msg('assistant', 'recent short response'),
        ];
        $result = $compactor->compact($messages);
        $hasSummary = false;
        foreach ($result as $msg) {
            $content = $msg['content'];
            if (strpos($content, '[summary]') !== false) {
                $hasSummary = true;
                break;
            }
        }
        $this->assertTrue($hasSummary, 'Expected at least one summary message with [summary] prefix');
    }

    public function testCompactRunsFileAndNavStagesBeforeSummarizationRegression(): void
    {
        // R21 regression: stages 4 (file-to-metadata) and 5 (remove-nav) must run
        // against the RAW pre-summarization pairs. Under the original bug, stage 2
        // ran first and (a) collapsed the file content into "[exchanged information]"
        // before stage 4 ever saw it (so the "[file:" marker never appeared), and
        // (b) folded the navigation call into the summary text, so stage 5 never
        // dropped it. Since audit 0.7 both stages key on the tool row (the `tool`
        // key Chat::compactionWire() stamps), and a user row is never dropped.
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 2));

        $fileContent = "<?php\n\ndeclare(strict_types=1);\n\nnamespace App;\n\nclass Config\n{\n    public string \$host = 'localhost';\n}\n";

        $messages = [
            // Old nav exchange — beyond the preserve window.
            $this->msg('user', 'cd into the project'),
            $this->toolRow('Bash', ['command' => 'cd /var/www/project'], 'NAV-OUTPUT-MARKER'),
            $this->msg('assistant', 'Now working in /var/www/project'),
            // Old file-read exchange — beyond the preserve window.
            $this->msg('user', 'Read the config file'),
            $this->toolRow('Read', ['file_path' => 'config.php'], $fileContent),
            // Recent exchanges — within the preserve window (recentPreserveCount = 2).
            $this->msg('user', 'third question'),
            $this->msg('assistant', 'third answer'),
            $this->msg('user', 'fourth question'),
            $this->msg('assistant', 'fourth answer'),
        ];

        $result = $compactor->compact($messages);
        $allContent = implode(' ', array_column($result, 'content'));

        // Stage 4 must have converted the raw file content into a metadata marker.
        $this->assertStringContainsString('[file: config.php', $allContent);
        $this->assertStringNotContainsString($fileContent, $allContent);

        // Stage 5 must have dropped the navigation call while keeping its outcome
        // and the user's own words.
        $this->assertStringNotContainsString('NAV-OUTPUT-MARKER', $allContent);
        $this->assertStringContainsString('Now working in /var/www/project', $allContent);
        $this->assertStringContainsString('cd into the project', $allContent);

        // Recent pairs remain preserved verbatim.
        $this->assertStringContainsString('third question', $allContent);
        $this->assertStringContainsString('fourth answer', $allContent);
    }

    // ─── savingsPercentage() ─────────────────────────────────────

    public function testSavingsPercentageReturnsZeroWhenEmpty(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $compactor->compact([]);
        $this->assertSame(0, $compactor->savingsPercentage());
    }

    public function testSavingsPercentageReturnsZeroWhenNothingCompacted(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 10));
        $messages = [
            $this->msg('user', 'hello'),
            $this->msg('assistant', 'hi'),
        ];
        $compactor->compact($messages);
        $this->assertSame(0, $compactor->savingsPercentage());
    }

    public function testSavingsPercentageReturnsPositiveAfterCompaction(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 2));
        $messages = [];
        // Long enough that condensing eight exchanges frees more than the state
        // block that leads every compaction (roadmap 2.5) costs.
        for ($i = 0; $i < 10; $i++) {
            $messages[] = $this->msg('user', "question number {$i} " . str_repeat('context ', 40));
            $messages[] = $this->msg('assistant', "answer number {$i} " . str_repeat('detail ', 40));
        }
        $compactor->compact($messages);
        $savings = $compactor->savingsPercentage();
        $this->assertGreaterThan(0, $savings);
        $this->assertLessThanOrEqual(100, $savings);
    }

    // ─── groupSimilarExchanges() ─────────────────────────────────

    public function testGroupSimilarExchangesReturnsEmptyWhenEmpty(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $result = $compactor->groupSimilarExchanges([]);
        $this->assertSame([], $result);
    }

    public function testGroupSimilarExchangesReturnsUnchangedWhenNoDuplicates(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('user', 'first'),
            $this->msg('assistant', 'second'),
            $this->msg('user', 'third'),
        ];
        $result = $compactor->groupSimilarExchanges($messages);
        $this->assertCount(3, $result);
        $this->assertSame($messages, $result);
    }

    public function testGroupSimilarExchangesGroupsConsecutiveIdentical(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('assistant', 'file not found'),
            $this->msg('assistant', 'file not found'),
            $this->msg('assistant', 'file not found'),
        ];
        $result = $compactor->groupSimilarExchanges($messages);
        $this->assertCount(1, $result);
        $this->assertSame('[3x] file not found', $result[0]['content']);
        $this->assertSame('assistant', $result[0]['role']);
    }

    public function testGroupSimilarExchangesHandlesMixedDuplicates(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('assistant', 'error'),
            $this->msg('assistant', 'error'),
            $this->msg('user', 'different'),
            $this->msg('assistant', 'error'),
        ];
        $result = $compactor->groupSimilarExchanges($messages);
        $this->assertCount(3, $result);
        $this->assertSame('[2x] error', $result[0]['content']);
        $this->assertSame('different', $result[1]['content']);
        $this->assertSame('error', $result[2]['content']); // single, not grouped
    }

    public function testGroupSimilarExchangesPreservesRoleSeparation(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('user', 'same content'),
            $this->msg('assistant', 'same content'),
            $this->msg('user', 'same content'),
        ];
        $result = $compactor->groupSimilarExchanges($messages);
        // user and assistant with same content are NOT grouped (different roles)
        $this->assertCount(3, $result);
    }

    // ─── compactFileReferences() ─────────────────────────────────

    public function testCompactFileReferencesReturnsEmptyWhenEmpty(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $result = $compactor->compactFileReferences([]);
        $this->assertSame([], $result);
    }

    public function testCompactFileReferencesReturnsUnchangedWhenNoFileContent(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('assistant', 'Hello, how can I help you?'),
            $this->msg('user', 'What is the weather?'),
        ];
        $result = $compactor->compactFileReferences($messages);
        $this->assertCount(2, $result);
        $this->assertSame('Hello, how can I help you?', $result[0]['content']);
        $this->assertSame('What is the weather?', $result[1]['content']);
    }

    public function testCompactFileReferencesDetectsPhpFileContent(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $phpContent = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Test;\n\nclass Foo {}\n";
        $messages = [
            $this->toolRow('Read', ['file_path' => 'src/Foo.php'], $phpContent),
        ];
        $result = $compactor->compactFileReferences($messages);
        $this->assertCount(1, $result);
        $this->assertStringStartsWith('[file:', $result[0]['content']);
        $this->assertStringContainsString('lines]', $result[0]['content']);
    }

    public function testCompactFileReferencesDetectsFileWithExtension(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $content = "src/Context/Compactor.php\n<?php\ndeclare(strict_types=1);\nclass Foo {}\n";
        $messages = [
            $this->toolRow('Read', ['file_path' => 'src/Context/Compactor.php'], $content),
        ];
        $result = $compactor->compactFileReferences($messages);
        $this->assertCount(1, $result);
        $this->assertStringStartsWith('[file: src/Context/Compactor.php', $result[0]['content']);
    }

    // ─── removeNavigationSteps() ──────────────────────────────────

    public function testRemoveNavigationStepsReturnsEmptyWhenEmpty(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $result = $compactor->removeNavigationSteps([]);
        $this->assertSame([], $result);
    }

    public function testRemoveNavigationStepsReturnsUnchangedWhenNoNavCommands(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('user', 'Hello there'),
            $this->msg('assistant', 'Hi! How can I help?'),
        ];
        $result = $compactor->removeNavigationSteps($messages);
        $this->assertCount(2, $result);
        $this->assertSame($messages, $result);
    }

    public function testRemoveNavigationStepsRemovesCdCommand(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->toolRow('Bash', ['command' => 'cd /home/sites/sugarcraft'], ''),
            $this->msg('assistant', 'Working in the right directory now'),
        ];
        $result = $compactor->removeNavigationSteps($messages);
        $this->assertCount(1, $result);
        $this->assertSame('Working in the right directory now', $result[0]['content']);
    }

    public function testRemoveNavigationStepsRemovesLsCommand(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->toolRow('Bash', ['command' => 'ls -la'], "README.md\nsrc"),
            $this->msg('assistant', 'Here are the files...'),
        ];
        $result = $compactor->removeNavigationSteps($messages);
        $this->assertCount(1, $result);
        $this->assertSame('Here are the files...', $result[0]['content']);
    }

    public function testRemoveNavigationStepsRemovesPwdCommand(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->toolRow('Bash', ['command' => 'pwd'], '/home/sites/sugarcraft'),
            $this->msg('assistant', 'You are in the repo root.'),
        ];
        $result = $compactor->removeNavigationSteps($messages);
        $this->assertCount(1, $result);
        $this->assertSame('You are in the repo root.', $result[0]['content']);
    }

    public function testRemoveNavigationStepsPreservesNonNavMessages(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->toolRow('Bash', ['command' => 'cd /tmp'], ''),
            $this->msg('user', 'Tell me about files'),
            $this->msg('assistant', 'I can help you with that'),
            $this->toolRow('Bash', ['command' => 'mkdir newproject'], ''),
            $this->msg('assistant', 'Created the directory'),
        ];
        $result = $compactor->removeNavigationSteps($messages);
        // Only the cd row goes: mkdir changes the tree, so its record stays.
        $this->assertCount(4, $result);
        $this->assertSame('Tell me about files', $result[0]['content']);
        $this->assertSame('I can help you with that', $result[1]['content']);
        $this->assertSame('mkdir newproject', $result[2]['tool']['arguments']['command']);
        $this->assertSame('Created the directory', $result[3]['content']);
    }

    /**
     * A wire row as {@see Chat::compactionWire()} stamps a tool result.
     *
     * @param array<string, mixed> $arguments
     * @return array{role:string,content:string,tool:array{name:string,arguments:array<string,mixed>,error:bool}}
     */
    private function toolRow(string $name, array $arguments, string $content, bool $error = false): array
    {
        return [
            'role' => 'assistant',
            'content' => $content,
            'tool' => ['name' => $name, 'arguments' => $arguments, 'error' => $error],
        ];
    }

    // ─── shouldCompactForeground() ───────────────────────────────

    public function testShouldCompactAt95Percent(): void
    {
        $compactor = new ContextCompactor($this->cfg(foregroundBlockingThreshold: 95));
        // Each ~460-char message ≈ 125 tokens (10 + 460/4). 20 msgs ≈ 2500 tokens.
        // 95% of 2600 = 2470 → 2500 >= 2470 → should compact foreground
        $messages = array_fill(0, 20, $this->msg('user', str_repeat('x', 460)));
        $this->assertTrue($compactor->shouldCompactForeground($messages, 2600));
    }

    public function testShouldCompactForegroundReturnsFalseBelow95Percent(): void
    {
        $compactor = new ContextCompactor($this->cfg(foregroundBlockingThreshold: 95));
        // 15 msgs × ~110 tokens = 1650. 95% of 2000 = 1900. 1650 < 1900 → false
        $messages = array_fill(0, 15, $this->msg('user', str_repeat('x', 400)));
        $this->assertFalse($compactor->shouldCompactForeground($messages, 2000));
    }

    public function testShouldCompactForegroundReturnsFalseWhenEmpty(): void
    {
        $compactor = new ContextCompactor($this->cfg(foregroundBlockingThreshold: 95));
        $this->assertFalse($compactor->shouldCompactForeground([], 2000));
    }

    // ─── filterSkills() ─────────────────────────────────────────

    public function testFilterSkillsTruncatesLargeSkill(): void
    {
        // skillBudgetPerSkill = 5000 tokens → 5000 * 4 = 20000 chars max per skill
        // Content longer than 20000 chars should be truncated with "..."
        $compactor = new ContextCompactor($this->cfg());
        $largeContent = str_repeat('x', 25000); // 25000 chars > 20000 limit
        $skills = [
            ['name' => 'large_skill', 'content' => $largeContent, 'lastInvokedAt' => 1000],
        ];
        $result = $compactor->filterSkills($skills);
        $this->assertCount(1, $result);
        $this->assertSame(20000, mb_strlen($result[0]['content']));
        $this->assertStringEndsWith('...', $result[0]['content']);
    }

    public function testFilterSkillsDropsLruWhenOverCombinedBudget(): void
    {
        // skillBudgetCombined = 25000 tokens = 100000 chars combined max
        // 11 skills at 12000 chars each = 132000 chars > 100000 limit
        // After truncation (12000 each, under 20000 limit): combined = 132000 > 100000
        // The LRU skill (lowest lastInvokedAt) is dropped first until under budget
        $compactor = new ContextCompactor($this->cfg());
        $skills = [
            ['name' => 'skill_lru',     'content' => str_repeat('A', 12000), 'lastInvokedAt' => 1000],
            ['name' => 'skill_2',       'content' => str_repeat('B', 12000), 'lastInvokedAt' => 2000],
            ['name' => 'skill_3',       'content' => str_repeat('C', 12000), 'lastInvokedAt' => 3000],
            ['name' => 'skill_4',       'content' => str_repeat('D', 12000), 'lastInvokedAt' => 4000],
            ['name' => 'skill_5',       'content' => str_repeat('E', 12000), 'lastInvokedAt' => 5000],
            ['name' => 'skill_6',       'content' => str_repeat('F', 12000), 'lastInvokedAt' => 6000],
            ['name' => 'skill_7',       'content' => str_repeat('G', 12000), 'lastInvokedAt' => 7000],
            ['name' => 'skill_8',       'content' => str_repeat('H', 12000), 'lastInvokedAt' => 8000],
            ['name' => 'skill_9',       'content' => str_repeat('I', 12000), 'lastInvokedAt' => 9000],
            ['name' => 'skill_10',      'content' => str_repeat('J', 12000), 'lastInvokedAt' => 10000],
            ['name' => 'skill_mru',     'content' => str_repeat('K', 12000), 'lastInvokedAt' => 11000],
        ];
        $result = $compactor->filterSkills($skills);
        // 11 skills at 12000 = 132000 > 100000, LRU removed → 10 at 120000 > 100000, LRU removed → 9 at 108000 > 100000, LRU removed → 8 at 96000 < 100000
        $this->assertCount(8, $result);
        $names = array_column($result, 'name');
        $this->assertNotContains('skill_lru', $names);
        $this->assertContains('skill_mru', $names);
    }

    public function testFilterSkillsUnchangedWhenUnderBudget(): void
    {
        // 2 skills each under 20000 chars, combined under 100000 → both unchanged
        $compactor = new ContextCompactor($this->cfg());
        $skills = [
            ['name' => 'skill_one', 'content' => str_repeat('x', 15000), 'lastInvokedAt' => 1000],
            ['name' => 'skill_two', 'content' => str_repeat('y', 15000), 'lastInvokedAt' => 2000],
        ];
        $result = $compactor->filterSkills($skills);
        $this->assertCount(2, $result);
        $this->assertSame('skill_one', $result[0]['name']);
        $this->assertSame('skill_two', $result[1]['name']);
        $this->assertStringEndsNotWith('...', $result[0]['content']);
        $this->assertStringEndsNotWith('...', $result[1]['content']);
    }

    // ─── removeToolResults() ────────────────────────────────────

    public function testRemoveToolResultsFiltersSystemToolMessages(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('user', 'Show me the file'),
            ['role' => 'system', 'content' => 'tool output', 'tool_results' => ['foo' => 'bar']],
            $this->msg('assistant', 'Here is the content'),
        ];
        $result = $compactor->removeToolResults($messages);
        $this->assertCount(2, $result);
        $this->assertSame('Show me the file', $result[0]['content']);
        $this->assertSame('Here is the content', $result[1]['content']);
    }

    public function testStage1RemovesToolResults(): void
    {
        // Stage 1 (stage 0 in code) removes tool result messages to free context space.
        // Successful Read tool results are voluminous intermediate outputs that are
        // summarized by stage 2 anyway, so they are safe to remove early.
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('user', 'Read the configuration file'),
            ['role' => 'system', 'content' => 'File contents', 'tool_results' => [
                'name' => 'Read',
                'output' => "<?php\ndeclare(strict_types=1);\nnamespace App;\nclass Config {\n  public string \$host = 'localhost';\n}\n",
            ]],
            $this->msg('assistant', 'Here is the configuration: localhost'),
            $this->msg('user', 'Show me the database file'),
            ['role' => 'system', 'content' => 'DB file contents', 'tool_results' => [
                'name' => 'Read',
                'output' => "<?php\nclass Database {\n  private string \$dsn = 'mysql:host=127.0.0.1';\n}\n",
            ]],
            $this->msg('assistant', 'The database file shows MySQL connection'),
        ];
        $result = $compactor->removeToolResults($messages);
        // Both tool_result messages should be removed, leaving only user/assistant pairs
        $this->assertCount(4, $result);
        $this->assertSame('Read the configuration file', $result[0]['content']);
        $this->assertSame('Here is the configuration: localhost', $result[1]['content']);
        $this->assertSame('Show me the database file', $result[2]['content']);
        $this->assertSame('The database file shows MySQL connection', $result[3]['content']);
    }

    public function testRemoveToolResultsPreservesNonSystemMessages(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            ['role' => 'system', 'content' => 'regular system message'],
            $this->msg('user', 'Hello'),
            $this->msg('assistant', 'Hi there'),
        ];
        $result = $compactor->removeToolResults($messages);
        // System message without tool_results is preserved
        $this->assertCount(3, $result);
    }

    public function testRemoveToolResultsReturnsEmptyWhenEmpty(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $result = $compactor->removeToolResults([]);
        $this->assertSame([], $result);
    }

    public function testRemoveToolResultsStripsSystemToolResults(): void
    {
        // A message with role=system and tool_results content should be stripped,
        // while non-tool messages are preserved
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            ['role' => 'system', 'content' => 'file output', 'tool_results' => ['name' => 'Read', 'output' => '<?php\nclass Foo {}\n']],
            $this->msg('user', 'Show me the file'),
            $this->msg('assistant', 'Here is the content'),
        ];
        $result = $compactor->removeToolResults($messages);
        $this->assertCount(2, $result);
        $this->assertSame('Show me the file', $result[0]['content']);
        $this->assertSame('Here is the content', $result[1]['content']);
    }

    public function testStageZeroPrunesOlderToolOutputByTheEngineRule(): void
    {
        // Roadmap 2.2-1: the wire form of the engine's age rule. Five 15k
        // reads in the oldest exchange, then three short exchanges preserved.
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 3));
        $messages = [$this->msg('user', 'read everything')];
        for ($i = 1; $i <= 5; $i++) {
            $messages[] = $this->bigReadRow("f{$i}.php");
        }
        foreach (['second', 'third', 'fourth'] as $prompt) {
            $messages[] = $this->msg('user', $prompt);
            $messages[] = $this->msg('assistant', 'ok');
        }

        $result = $compactor->removeToolResults($messages);

        $this->assertCount(count($messages), $result, 'rows are rewritten, never removed');
        // f5 and f4 are the newest 30k of older output; f3 tips past 40k.
        foreach ([1, 2, 3] as $i) {
            $this->assertSame(
                '[Read f' . $i . '.php — output pruned to save context; re-run the tool if you need it]',
                $result[$i]['content'],
            );
            $this->assertSame('Read', $result[$i]['tool']['name'], 'the row stays a tool row');
        }
        $this->assertSame($messages[4]['content'], $result[4]['content']);
        $this->assertSame($messages[5]['content'], $result[5]['content']);
        $this->assertSame(array_slice($messages, 6), array_slice($result, 6), 'the preserved tail keeps its bytes');
    }

    public function testStageZeroNeverTouchesThePreservedTail(): void
    {
        // Everything fits in the preserved window, however large: compact()
        // has nothing to condense, so stage 0 has nothing to change.
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 10));
        $messages = [$this->msg('user', 'read everything')];
        for ($i = 1; $i <= 6; $i++) {
            $messages[] = $this->bigReadRow("f{$i}.php");
        }
        $messages[] = $this->msg('user', 'second');
        $messages[] = $this->msg('user', 'third');

        $this->assertSame($messages, $compactor->removeToolResults($messages));
        $this->assertSame($messages, $compactor->compact($messages));
        $this->assertSame(0, $compactor->savingsPercentage());
    }

    /** @return array{role:string,content:string,tool:array{name:string,arguments:array<string,string>,error:bool}} */
    private function bigReadRow(string $path): array
    {
        return [
            'role' => 'assistant',
            'content' => str_repeat('lorem ipsum ', 5_000),
            'tool' => ['name' => 'Read', 'arguments' => ['file_path' => $path], 'error' => false],
        ];
    }

    // ─── compactSkills() ────────────────────────────────────────

    public function testCompactSkillsPreservesNonSkillMessages(): void
    {
        // compactSkills should pass non-skill messages through unchanged
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('user', 'Show me the file'),
            $this->msg('assistant', '<?php\ndeclare(strict_types=1);\nclass Foo {}\n'),
        ];
        $result = $compactor->compactSkills($messages);
        // Non-skill messages should pass through unchanged
        $this->assertCount(2, $result);
        $this->assertSame('Show me the file', $result[0]['content']);
        $this->assertSame('<?php\ndeclare(strict_types=1);\nclass Foo {}\n', $result[1]['content']);
    }

    public function testCompactSkillsEvictsLruSkillWhenOverCombinedBudget(): void
    {
        // skillBudgetPerSkill = 5000 tokens = 20000 chars per skill after truncation
        // skillBudgetCombined = 8000 tokens = 32000 chars combined budget
        // 4 skills × 20000 chars = 80000 chars > 32000 budget
        // Loop removes LRU until combined fits budget and count > 1
        // After removing 2 LRU skills: 2 × 20000 = 40000 chars > 32000 → remove another
        // After removing 3 LRU skills: 1 × 20000 = 20000 chars ≤ 32000 → exit
        // Result: most recent skill (skill_mru) survives
        $cfg = new CompactorConfig(
            skillBudgetPerSkill: 5000,
            skillBudgetCombined: 8000, // 8000 tokens = 32000 chars budget
        );
        $compactor = new ContextCompactor($cfg);

        // Each skill content > 20000 chars, so truncated to 20000 chars each
        // lastInvokedAt: skill_lru=1000 (oldest), skill_middle2=2000, skill_middle1=3000, skill_mru=4000 (newest)
        $messages = [
            ['role' => 'skill', 'name' => 'skill_lru',     'content' => str_repeat('A', 25000), 'lastInvokedAt' => 1000],
            ['role' => 'skill', 'name' => 'skill_middle2', 'content' => str_repeat('B', 25000), 'lastInvokedAt' => 2000],
            ['role' => 'skill', 'name' => 'skill_middle1', 'content' => str_repeat('C', 25000), 'lastInvokedAt' => 3000],
            ['role' => 'skill', 'name' => 'skill_mru',     'content' => str_repeat('D', 25000), 'lastInvokedAt' => 4000],
            $this->msg('user', 'regular message'),
        ];

        $result = $compactor->compactSkills($messages);

        // Only the most recent skill (skill_mru) should survive
        $skillNames = array_column(array_filter($result, fn($m) => ($m['role'] ?? '') === 'skill'), 'name');
        $this->assertCount(1, $skillNames);
        $this->assertContains('skill_mru', $skillNames);
    }

    public function testStage5PreservesDecisions(): void
    {
        // Stage 5 removes navigation steps but preserves final destinations/results
        // Test that decision messages (non-nav) are preserved through compact()
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 1));
        $messages = [
            $this->msg('user', 'first question'),
            $this->msg('assistant', 'first answer'),
            $this->msg('user', 'What architecture should we use?'),
            $this->msg('assistant', 'We will use MVC architecture with a service layer.'),
        ];
        $result = $compactor->compact($messages);
        // Last pair is preserved, first pair summarized but architectural decision in last pair kept
        $this->assertGreaterThan(0, count($result));
        // Check that the preserved messages contain the architectural decision
        $lastMessages = array_slice($result, -2);
        $foundDecision = false;
        foreach ($lastMessages as $msg) {
            if (strpos($msg['content'], 'MVC architecture') !== false) {
                $foundDecision = true;
            }
        }
        $this->assertTrue($foundDecision, 'Architectural decision should be preserved in recent messages');
    }

    public function testCompactionReducesTokens(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 2));
        // Create messages where many older pairs will be summarized
        $messages = [];
        for ($i = 0; $i < 20; $i++) {
            $messages[] = $this->msg('user', str_repeat("question number {$i} with some extra content ", 5));
            $messages[] = $this->msg('assistant', str_repeat("answer number {$i} with additional detail ", 5));
        }

        $originalTokens = $this->countTokens($messages);
        $result = $compactor->compact($messages);
        $compactedTokens = $this->countTokens($result);

        $this->assertLessThan($originalTokens, $compactedTokens, 'Compacted messages should have fewer tokens');
    }

    // ─── nothing handed to a compaction is silently dropped ──────

    /**
     * A history whose Nth exchange also carries a standalone message, plus enough
     * other exchanges that the compaction really runs.
     *
     * @return list<array{role:string,content:string}>
     */
    private function historyWithMarkerAt(string $position, string $marker, int $turns = 12): array
    {
        $messages = [];
        for ($i = 0; $i < $turns; $i++) {
            if ($i === 0 && $position === 'before-user') {
                $messages[] = $this->msg('system', $marker);
            }
            $messages[] = $this->msg('user', "question {$i} " . str_repeat('q', 200));
            if ($i === 0 && $position === 'after-user') {
                $messages[] = $this->msg('system', $marker);
            }
            $messages[] = $this->msg('assistant', "answer {$i} " . str_repeat('a', 400));
            if ($i === 0 && $position === 'after-assistant') {
                $messages[] = $this->msg('system', $marker);
            }
        }

        return $messages;
    }

    /**
     * A standalone (non-user, non-assistant) message survives a compaction from
     * EVERY position it can occupy — and the middle one is the case that did not.
     *
     * `after-user` is a message directly following a user turn whose reply has not
     * arrived yet, and {@see ContextCompactor::groupIntoPairs()} used to drop it
     * outright: the standalone was pushed only when no pair was open, and a user
     * turn leaves one open. The other two positions always worked, and they are
     * here so a fix that traded one position for another cannot pass.
     *
     * Asserted on the CONTENT surviving rather than on the pair count, because the
     * content is the property — a compaction may re-shape and truncate, it may not
     * erase.
     */
    public function testAStandaloneMessageSurvivesCompactionFromEveryPosition(): void
    {
        foreach (['before-user', 'after-user', 'after-assistant'] as $position) {
            $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 2));
            $result = $compactor->compact($this->historyWithMarkerAt($position, 'MARKER KEEP ME'));

            $text = implode("\n", array_column($result, 'content'));
            $this->assertStringContainsString(
                'MARKER KEEP ME',
                $text,
                "a standalone message {$position} must not be erased by a compaction",
            );
        }
    }

    /**
     * The same message survives when it lands in the PRESERVED tail rather than in
     * the summarized block, which is a different code path — {@see
     * ContextCompactor::flattenPairs()} rather than the summarizer — and the one
     * that has to hand the message back verbatim rather than truncated.
     */
    public function testAStandaloneMessageAfterAUserTurnSurvivesVerbatimInThePreservedTail(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 10));
        $messages = [];
        for ($i = 0; $i < 12; $i++) {
            $messages[] = $this->msg('user', "question {$i} " . str_repeat('q', 200));
            $messages[] = $this->msg('assistant', "answer {$i} " . str_repeat('a', 400));
        }
        // The newest turn, i.e. inside the preserved tail.
        $messages[] = $this->msg('user', 'the last thing asked');
        $messages[] = $this->msg('system', 'MARKER-KEEP-ME verbatim');

        $result = $compactor->compact($messages);

        $this->assertContains(
            ['role' => 'system', 'content' => 'MARKER-KEEP-ME verbatim'],
            $result,
            'a preserved standalone is handed back untouched, not summarized',
        );
        $this->assertSame(
            ['user', 'system'],
            array_column(array_slice($result, -2), 'role'),
            'and in its original position, after the user turn it followed',
        );
    }

    /**
     * `_Request cancelled._` is the ONLY record that a turn was aborted, and it
     * lands in exactly the position the grouping used to drop: directly after the
     * user prompt whose reply never came.
     *
     * Erasing it did not just lose a line of scrollback. The compacted history is
     * fed straight back to the model, so what the provider saw was a user prompt
     * with no answer and no explanation — an unanswered turn. Reachable with no
     * provider, no tier and no summary backend involved: cancel a turn, keep
     * working, wait for a compaction.
     */
    public function testTheRequestCancelledMarkerSurvivesACompaction(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 2));
        $messages = [];
        $messages[] = $this->msg('user', 'do the risky thing');
        $messages[] = $this->msg('system', '_Request cancelled._');
        for ($i = 0; $i < 12; $i++) {
            $messages[] = $this->msg('user', "question {$i} " . str_repeat('q', 200));
            $messages[] = $this->msg('assistant', "answer {$i} " . str_repeat('a', 400));
        }

        $result = $compactor->compact($messages);
        $text = implode("\n", array_column($result, 'content'));

        $this->assertStringContainsString('_Request cancelled._', $text);
        $this->assertStringContainsString(
            'do the risky thing',
            $text,
            'fixture: the prompt it belongs to is condensed, not dropped, so the pair is the real shape',
        );
    }

    /**
     * Two consecutive assistant turns both survive. The pair grouping used to
     * OVERWRITE the first with the second, and that shape is produced by the app
     * itself: every notice appended as `Message::assistant()` after a history that
     * already ends in an assistant reply — the `/compact` landing report, the
     * spend-cap refusal, the 95% blocking refusal.
     */
    public function testTwoConsecutiveAssistantTurnsBothSurviveACompaction(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 2));
        $messages = [];
        for ($i = 0; $i < 5; $i++) {
            $messages[] = $this->msg('user', "question {$i}");
            $messages[] = $this->msg('assistant', "REPLY-{$i}");
        }
        $messages[] = $this->msg('assistant', 'REPORT-APPENDED-AFTERWARDS');

        $result = $compactor->compact($messages);
        $text = implode("\n", array_column($result, 'content'));

        $this->assertStringContainsString('REPLY-4', $text, 'the real reply must not be overwritten by the notice');
        $this->assertStringContainsString('REPORT-APPENDED-AFTERWARDS', $text);
    }

    /**
     * The fix keeps the PAIR COUNT intact, and the pair count is what decides how
     * much a compaction can do: {@see ContextCompactor::stagePairs()} preserves the
     * last `recentPreserveCount` PAIRS, and
     * {@see ContextCompactor::exchangesToSummarize()} offers a model only pairs
     * holding both halves.
     *
     * Pinned on a history with a reminder after every prompt: the WORST case, not
     * the typical one. It is the state of every session written before
     * {@see \SugarCraft\Code\Chat::withoutContextReminders()} deduplicated
     * the reminder — the 70% tier fires first, its predicate is stateless, and
     * every answer was appended — so it is what pre-dedup sessions and the
     * checkpoints they wrote still hold. A deduped history carries at most one.
     *
     * The obvious alternative fix — close the open pair and push the standalone
     * as its own entry — preserves the message and takes this number from 10 to
     * 0, i.e. silently disables model-written summaries on that history. On a
     * deduped one it takes it from 10 to 12 instead, which is the same harm with
     * the opposite sign: the extra entries slide the
     * last-`recentPreserveCount`-ENTRIES window off two pairs that should have
     * been preserved verbatim. See
     * {@see ContextCompactor::groupIntoPairs()}'s docblock for the measured
     * table and for the two victims that are never deduplicated at all.
     */
    public function testAReminderAfterEveryPromptDoesNotDestroyTheOfferedExchangeSet(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 10));
        $messages = [];
        for ($i = 0; $i < 20; $i++) {
            $messages[] = $this->msg('user', "question {$i} " . str_repeat('q', 200));
            $messages[] = $this->msg('system', 'Heads up: this conversation has grown to ~1234 estimated tokens.');
            $messages[] = $this->msg('assistant', "answer {$i} " . str_repeat('a', 400));
        }

        $this->assertCount(
            10,
            $compactor->exchangesToSummarize($messages),
            '20 pairs less the 10 preserved: a reminder inside an exchange must not split it',
        );

        $text = implode("\n", array_column($compactor->compact($messages), 'content'));
        $this->assertStringContainsString('Heads up: this conversation has grown', $text);
    }

    /**
     * E38, fixed at the rider source. The 70% notice is regenerated on every
     * dispatch, so a `[summary] ` line carrying its bytes is an older figure
     * wearing a summary's label — measured on the fixture below, 130 B of the
     * 171 B notice survives the 120-char rider clip, and 94 B of a shorter one
     * rides out verbatim. Either way the model reads an app notice as a record of
     * what the compaction decided.
     *
     * BOTH shapes the compactor mints a `[summary] ` row from are pinned on ONE
     * fixture, because they are two branches of the same method: a reminder with no
     * open pair above it (the standalone branch) and a reminder riding inside an
     * exchange (the `interleaved` branch, which is the production shape —
     * `Chat::dispatchTurn()` appends the notice immediately after the echoed
     * prompt). Each reminder is paired with a GENUINE app row beside it, and the
     * genuine row's bytes are asserted too, so the guard can neither pass by
     * declining everything nor by declining nothing. The tier report is over the
     * clip on purpose: its clipped form travelling byte-exact is what proves the
     * 120-character bound and its ellipsis still run for real riders.
     */
    public function testARegeneratedReminderRowIsDeclinedFromTheSummaryMaterialAndAGenuineRowIsNot(): void
    {
        $reminder = 'Heads up: this conversation has grown to ~70123 estimated tokens, '
            . 'past the context-usage reminder threshold. Consider running /compact '
            . 'soon to keep the session responsive.';
        $tierReport = 'Context reached the automatic-compaction tier, so older exchanges were '
            . 'summarized: 40 messages -> 12 messages, ~73% of the estimated token count '
            . 'freed (~88000 estimated tokens now, against a 120000-token context window).';
        $this->assertSame(171, strlen($reminder), 'fixture: this is the notice at a five-digit figure');
        $this->assertSame(220, mb_strlen($tierReport), 'fixture: the genuine row is over the 120 bound');

        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 1));
        $messages = [
            $this->msg('system', $reminder),
            $this->msg('system', $tierReport),
            $this->msg('user', 'first question'),
            $this->msg('system', $reminder),
            $this->msg('system', '_Request cancelled._'),
            $this->msg('assistant', 'first answer'),
            $this->msg('user', 'tail question'),
            $this->msg('assistant', 'tail answer'),
        ];

        $this->assertSame([
            self::foldedRow(3, mb_substr($tierReport, 0, 117) . '...', 'first question → first answer', '_Request cancelled._'),
            ['role' => 'user', 'content' => 'tail question'],
            ['role' => 'assistant', 'content' => 'tail answer'],
        ], $this->withoutStateRow($compactor->compact($messages)), 'both reminder shapes are gone and both genuine rows are not');

        $this->assertStringNotContainsString('Heads up', $compactor->compact($messages)[0]['content'], 'nor does the state block carry it');
        $text = implode("\n", array_column($this->withoutStateRow($compactor->compact($messages)), 'content'));
        // The known-positive control beside the assertion of absence: the folded
        // row has three lines in the same output, so the zeros below are the
        // decline and not a summariser that never ran.
        $this->assertSame(3, substr_count($text, "\n- "), 'three carries survived: report, exchange, cancellation');
        $this->assertSame(0, substr_count($text, 'Heads up'), 'the notice is carried in no form at all');
        $this->assertSame(0, substr_count($text, 'grown to ~'), 'nor is its clipped form');
        $this->assertSame(
            1,
            substr_count($text, '_Request cancelled._'),
            'the only record of the aborted turn still rides out once',
        );

        $this->assertCount(
            1,
            $compactor->exchangesToSummarize($messages),
            'the declined rows do not change what is offered: the reminder still rides the '
            . 'open pair rather than closing it, which is what '
            . 'testAReminderAfterEveryPromptDoesNotDestroyTheOfferedExchangeSet pins',
        );
    }

    /**
     * The guard is anchored at offset zero and gated on the role, exactly like
     * `Chat::isContextReminder()` — so the near misses must survive. A `Re:`
     * quoting the notice is a human reply, not the app's own row, and a row whose
     * text merely CONTAINS the prefix is not an instance of it. Declining either
     * would delete a record nobody regenerates.
     */
    public function testASystemRowCarryingTheNoticeAnywhereButAtTheStartIsNotDeclined(): void
    {
        $quoted = 'Re: Heads up: this conversation has grown to ~70123 estimated tokens?';
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 1));
        $messages = [
            $this->msg('user', 'what did that mean?'),
            $this->msg('system', $quoted),
            $this->msg('assistant', 'A usage notice this app writes.'),
            $this->msg('user', 'tail question'),
            $this->msg('assistant', 'tail answer'),
        ];

        $this->assertSame([
            self::foldedRow(2, 'what did that mean? → A usage notice this app writes.', $quoted),
            ['role' => 'user', 'content' => 'tail question'],
            ['role' => 'assistant', 'content' => 'tail answer'],
        ], $this->withoutStateRow($compactor->compact($messages)), 'the quote is under the clip and rides out byte-exact');
    }

    /**
     * The one thing that makes a second spelling of `Chat`'s private prefix safe
     * rather than merely convenient: the two halves are compared by bytes, so a
     * rename on either side reddens here instead of leaving the E38 guard quietly
     * matching nothing. The literal is written out rather than read from one side
     * only, for the reason `ContextReminderDedupTest` records at its own copy —
     * an expectation derived from the implementation cannot notice the
     * implementation changing — and `assertStringContainsString` uses the
     * production emitter's own message shape at
     * {@see \SugarCraft\Code\Host\CompactionService::contextReminderMessage()}.
     */
    public function testTheReminderPrefixSpellingIsPinnedToTheChatConstThatEmitsIt(): void
    {
        $emitter = (new \ReflectionClass(Chat::class))->getConstant('CONTEXT_REMINDER_PREFIX');
        $guard = (new \ReflectionClass(ContextCompactor::class))->getConstant('CONTEXT_REMINDER_PREFIX');

        $this->assertSame(
            'Heads up: this conversation has grown to ~',
            $emitter,
            'Chat no longer opens the notice with these bytes; re-derive BOTH spellings from '
            . 'Chat.php\'s CONTEXT_REMINDER_PREFIX doc-block and this test together',
        );
        $this->assertSame(
            $emitter,
            $guard,
            "ContextCompactor's copy has drifted from Chat's: the E38 decline stops matching "
            . 'every reminder row and nothing else would notice',
        );
    }

    /**
     * Helper to count tokens using same approximation as ContextCompactor.
     */
    private function countTokens(array $messages): int
    {
        $total = 0;
        foreach ($messages as $msg) {
            $content = is_array($msg) ? ($msg['content'] ?? '') : (string) $msg;
            $total += (int) ceil(mb_strlen($content) / 4);
            $total += 10; // role overhead
        }
        return $total;
    }

    // ─── truncateOversizedExchange() — intra-exchange E18 ─────────
    //
    // Backlog §12.2 E18: one exchange LARGER THAN THE TIER is a permanent
    // refusal, because every other tier on this class frees space BETWEEN whole
    // exchanges and cannot shrink one that is itself oversized. These tests pin
    // the intra-exchange rescue and, just as loudly, the boundary that keeps it
    // OUT of the between-exchanges case the tests above already pin.

    /**
     * The E18 fixture: a single 800,000-char exchange is 200,010 estimated
     * tokens, over the 95,000 blocking tier of a 100,000-token window all by
     * itself, so whole-exchange compaction can never free enough.
     *
     * The two properties are asserted together because either alone is
     * satisfiable by a broken fix. Under the tier is the point of truncating at
     * all; still large is what proves the tier was cleared by REMOVING TEXT
     * rather than by under-counting it. A result near zero would clear the tier
     * just as well and would be the exact lie §12.2 forbids.
     */
    public function testASingleExchangeLargerThanTheTierIsTruncatedUnderIt(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('user', str_repeat('x', 800_000)),
            $this->msg('assistant', str_repeat('y', 2_000)),
        ];
        $this->assertSame(200_520, $this->countTokens($messages), 'fixture: 200,520 is 111% of the 95,000 tier');

        $truncated = $compactor->truncateOversizedExchange($messages, 100_000);

        $tokens = $this->countTokens($truncated);
        $this->assertLessThan(95_000, $tokens, 'the truncated history must clear the blocking tier, or the turn is still refused');
        $this->assertGreaterThan(90_000, $tokens, 'and it must still weigh most of the window - it was shortened, not emptied');
        $this->assertSame(92_977, $tokens, 'the exact figure this truncation produces');

        // The oversized message really was rewritten...
        $this->assertSame(369_825, mb_strlen($truncated[0]['content']), '800,000 chars became this');
        // ...and the message that was never oversized was not touched at all.
        $this->assertSame($messages[1], $truncated[1], 'a message under the tier must survive byte-for-byte');
        $this->assertSame('assistant', $truncated[1]['role']);
    }

    /**
     * The marker is an ACCOUNTING claim, so it is checked as arithmetic rather
     * than as prose: head kept plus characters reported dropped must equal the
     * original length exactly. An off-by-anywhere marker would let the
     * "estimate fell because the bytes fell" argument pass while the bytes had
     * not in fact fallen by that much.
     */
    public function testTheTruncationMarkerNamesTheExactNumberOfCharactersDropped(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $content = str_repeat('x', 800_000);
        $messages = [$this->msg('user', $content)];

        $truncated = $compactor->truncateOversizedExchange($messages, 100_000);
        $newContent = $truncated[0]['content'];

        $this->assertSame(1, preg_match('/\n\n\[\.\.\. (\d+) characters truncated to fit the context window \.\.\.\]$/', $newContent, $m), 'exactly one marker, at the very end');
        $dropped = (int) $m[1];
        // Everything before the marker's two-newline separator is the kept head.
        $head = mb_substr($newContent, 0, mb_strlen($newContent) - (mb_strlen($m[0])));

        $this->assertSame(800_000, mb_strlen($head) + $dropped, 'kept + reported-dropped must equal the original exactly');
        $this->assertSame(str_repeat('x', mb_strlen($head)), $head, 'and what it claims to have kept really is the unmodified head');
        $this->assertGreaterThan(0, $dropped, 'the marker must never report a zero drop next to a real truncation');
    }

    /**
     * The other polarity, and the one that keeps this step inside its lane: a
     * history over the tier only IN AGGREGATE - 13 exchanges of 50,003 chars,
     * 325,286 estimated tokens, largest single message 12,511 - must be returned
     * UNCHANGED. That is the between-exchanges case, which Chat refuses and
     * {@see self::testCompactSummarizesOlderMessages()} and ChatTest already pin.
     *
     * Asserted with `assertSame` on the whole array, not a length or a
     * "nothing got bigger" check: a truncation pass that quietly shortened one
     * of these would still satisfy any bound assertion while rewriting exchanges
     * the inter-exchange tiers chose to preserve.
     */
    public function testAHistoryOversizedOnlyInAggregateIsReturnedUnchanged(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [];
        for ($i = 0; $i < 13; $i++) {
            $messages[] = $this->msg('user', "u{$i} " . str_repeat('x', 50_000));
            $messages[] = $this->msg('assistant', "a{$i} " . str_repeat('y', 50_000));
        }
        $this->assertSame(325_286, $this->countTokens($messages), 'fixture: far over the tier in total');
        $this->assertSame(12_511, max(array_map(
            fn(array $m): int => $this->countTokens([$m]),
            $messages,
        )), 'fixture: and no single message reaches it');

        $this->assertSame(
            $messages,
            $compactor->truncateOversizedExchange($messages, 100_000),
            'not one byte of an aggregate-only overflow may be rewritten',
        );
    }

    /**
     * The threshold comparison is `>=`, so a message worth EXACTLY the blocking
     * tier is oversized and one character-shorter of a budget is not. Pinning
     * both sides of `>=` is what stops a later `<` flip from silently turning
     * the rescue off at the boundary.
     *
     * 379,960 chars is exactly 95,000 estimated tokens; 379,956 is 94,999.
     */
    public function testTheBlockingThresholdBoundaryIsInclusiveOnOneSideAndNotTheOther(): void
    {
        $compactor = new ContextCompactor($this->cfg());

        $at = [$this->msg('user', str_repeat('x', 379_960))];
        $this->assertSame(95_000, $this->countTokens($at), 'fixture: exactly at the 95,000 tier');
        $this->assertNotSame($at, $compactor->truncateOversizedExchange($at, 100_000), 'at the tier is oversized');

        $under = [$this->msg('user', str_repeat('x', 379_956))];
        $this->assertSame(94_999, $this->countTokens($under), 'fixture: one token below it');
        $this->assertSame($under, $compactor->truncateOversizedExchange($under, 100_000), 'below it is not - and is not rewritten');
    }

    /**
     * Two oversized exchanges split the budget equally rather than the first
     * taking everything and the second staying oversized - which would leave the
     * history over the tier and the turn refused anyway.
     */
    public function testEveryOversizedExchangeSharesTheRemainingBudget(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('user', str_repeat('x', 800_000)),
            $this->msg('assistant', str_repeat('z', 600_000)),
        ];
        $this->assertSame(350_020, $this->countTokens($messages));

        $truncated = $compactor->truncateOversizedExchange($messages, 100_000);

        $this->assertSame(92_954, $this->countTokens($truncated), 'the exact two-giant figure');
        $this->assertLessThan(95_000, $this->countTokens($truncated));
        $this->assertSame(
            mb_strlen($truncated[0]['content']),
            mb_strlen($truncated[1]['content']),
            'an equal share of the space left under the tier',
        );
        foreach ($truncated as $i => $message) {
            $this->assertLessThan(
                95_000,
                $this->countTokens([$message]),
                "neither message may still be over the tier on its own (message {$i})",
            );
        }
    }

    /**
     * Determinism, because the truncated text reaches a prompt and goldens pin
     * bytes. Two calls on the same input must be byte-identical; a clock, a
     * random salt or an mb_str_split difference would show up here first.
     */
    public function testTheTruncationIsByteIdenticalAcrossRepeatedCalls(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('user', str_repeat('x', 800_000)),
            $this->msg('assistant', str_repeat('y', 2_000)),
        ];

        $first = $compactor->truncateOversizedExchange($messages, 100_000);
        $second = $compactor->truncateOversizedExchange($messages, 100_000);

        $this->assertSame($first, $second, 'the same oversized exchange must truncate to the same bytes every time');
        $this->assertSame($first, $compactor->truncateOversizedExchange($first, 100_000), 'and re-truncating an already-truncated history must be a no-op');
    }

    /**
     * Truncating multibyte text must not cut a codepoint in half: a split UTF-8
     * sequence reaches the provider as invalid bytes and the whole request can
     * be rejected for it. 'x' repeated cannot demonstrate this at all - only a
     * multibyte payload can.
     */
    public function testTruncatingMultibyteContentLeavesValidUtf8(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [$this->msg('user', str_repeat('é', 800_000))];

        $truncated = $compactor->truncateOversizedExchange($messages, 100_000);

        $this->assertTrue(
            mb_check_encoding($truncated[0]['content'], 'UTF-8'),
            'a head cut mid-codepoint would produce invalid UTF-8 on the wire',
        );
        $this->assertLessThan(95_000, $this->countTokens($truncated));
        $this->assertStringEndsWith(
            'characters truncated to fit the context window ...]',
            $truncated[0]['content'],
            'and the marker must still close the string',
        );
    }

    /**
     * {@see \SugarCraft\Code\Message::toWire()} carries attachments and tool
     * calls beside the content. Truncation rewrites `content` only - dropping a
     * sibling key would silently delete a tool call the exchange still needs,
     * and content size has nothing to do with either.
     */
    public function testTruncationLeavesTheNonContentWireKeysAlone(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [[
            'role' => 'assistant',
            'content' => str_repeat('x', 800_000),
            'attachments' => [['type' => 'IMAGE', 'path' => '/tmp/a.png']],
            'tool_calls' => [['id' => 'tc1', 'name' => 'bash', 'arguments' => ['command' => 'ls']]],
        ]];

        $truncated = $compactor->truncateOversizedExchange($messages, 100_000);

        $this->assertSame($messages[0]['attachments'], $truncated[0]['attachments'], 'attachments ride through');
        $this->assertSame($messages[0]['tool_calls'], $truncated[0]['tool_calls'], 'and so do tool calls');
        $this->assertSame('assistant', $truncated[0]['role'], 'and the role');
        $this->assertNotSame($messages[0]['content'], $truncated[0]['content'], 'while the content does change');
    }

    /**
     * The guards on the three sibling tier predicates, re-pinned here: a
     * non-positive window disables every tier, and a history already under the
     * tier must be returned untouched rather than shortened "while we're here".
     */
    public function testANonPositiveWindowAndAnUnderTierHistoryAreBothReturnedUntouched(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $huge = [$this->msg('user', str_repeat('x', 800_000))];

        $this->assertSame($huge, $compactor->truncateOversizedExchange($huge, 0), 'a zero window disables the tier, as it does the other three');
        $this->assertSame($huge, $compactor->truncateOversizedExchange($huge, -100), 'and so does a negative one');

        $small = [$this->msg('user', 'hello')];
        $this->assertSame($small, $compactor->truncateOversizedExchange($small, 100_000), 'under the tier: nothing to rescue, nothing rewritten');
        $this->assertSame([], $compactor->truncateOversizedExchange([], 100_000), 'an empty history stays empty');
    }

    /**
     * The truncation is bounded, not omnipotent. One oversized exchange plus ten
     * exchanges of 379,956 chars (94,999 estimated tokens each, every one just
     * under the 95,000 threshold so none is individually oversized) is 1,150,000
     * estimated tokens: truncating the giant to nothing still leaves 950,000, so
     * the rescue CANNOT clear the tier here.
     *
     * This is the pathological shape, and the answer must be "no change is
     * offered", not "half a rescue sent". Chat's blocking sites both re-check
     * {@see ContextCompactor::shouldCompactForeground()} on the truncated wire
     * and fall back to the ordinary refusal when it is still over — without that
     * re-check a turn the provider is entitled to reject would be sent on the
     * strength of a truncation that truncated nowhere near enough.
     */
    public function testTruncationDoesNotClaimToRescueAnOverflowItCannotClear(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [];
        for ($i = 0; $i < 10; $i++) {
            $messages[] = $this->msg('user', str_repeat('p', 379_956));
        }
        $messages[] = $this->msg('user', str_repeat('x', 800_000));

        $this->assertSame(1_150_000, $this->countTokens($messages), 'fixture: far over the tier');
        $this->assertSame(
            94_999,
            $this->countTokens([$messages[0]]),
            'fixture: each preserved exchange is one token SHORT of being individually oversized',
        );

        $truncated = $compactor->truncateOversizedExchange($messages, 100_000);

        // ISS-016: the ten preserved exchanges already fill the tier, so the
        // one oversized message's share computes to 0 tokens - below the
        // per-message budget floor. The truncator now REFUSES that rescue
        // outright. Before the floor it mangled the giant to four characters
        // and a clipped marker ('\n\n[.') and only then let the caller's
        // re-check refuse the turn - destroying the user's text on a rescue
        // that was never going to send anything. Honest refusal rewrites
        // nothing: the wire echoes byte-identically.
        $this->assertSame($messages, $truncated, 'a sub-floor share is refused, nothing rewritten');
        $this->assertTrue(
            $compactor->shouldCompactForeground($messages, 100_000),
            'so the blocking tier still fires on the unchanged wire — this is what Chat re-tests, and the refusal now reports a history with nothing rewritten away',
        );
    }

    /**
     * The guard's own deletion experiment lives here: with only a giant and
     * nothing else, the same call DOES clear the tier. Without this second half
     * the assertion above could be satisfied by a truncator that simply never
     * worked, and the "cannot clear" case would prove nothing.
     */
    public function testTheSameTruncatorDoesClearTheTierWhenTheOverflowIsGenuinelyIntraExchange(): void
    {
        $compactor = new ContextCompactor($this->cfg());
        $messages = [
            $this->msg('user', str_repeat('x', 800_000)),
            $this->msg('assistant', str_repeat('y', 2_000)),
        ];

        $truncated = $compactor->truncateOversizedExchange($messages, 100_000);

        $this->assertFalse(
            $compactor->shouldCompactForeground($truncated, 100_000),
            'a genuinely intra-exchange overflow IS cleared, so the failure above is about the aggregate, not about a truncator that does nothing',
        );
    }

    // ─── E18 through the real Chat tier path ──────────────────────
    //
    // The assertions above prove the truncation in isolation; these drive the
    // exact reproduction the step names — one oversized exchange, repeated
    // attempts — through Chat::submit()'s blocking tier and through the parked
    // landing in applyModelCompaction(), because the runaway was a property of
    // the refusal LOOP, not of the truncator, and only the loop can show it is
    // gone. Both routes are covered: a real session with a summary backend takes
    // the parked one, and fixing only the synchronous tier would have left E18
    // live in production.

    /**
     * The reproduction, before the fix, measured on this branch by reverting
     * `src/` to its base state and driving five attempts
     * (`/home/sites/prompt-scratch/P4.S4/lead/BEFORE_sync.txt`):
     *
     *     estimate sequence: [200520, 200648, 200776, 200904, 201032]
     *     refusal sequence:  [R, R, R, R, R]      backend calls: 0
     *
     * Strictly rising, and every attempt refused: that is §12.2 E18.
     *
     * After the fix the same drive must (a) dispatch every attempt, and (b) never
     * read an estimate ABOVE the first attempt's. (b) is the literal non-rising
     * claim, and it is the shape that discriminates: the bug's maximum estimate is
     * its LAST reading, the fix's is its FIRST, because the oversized exchange is
     * truncated once and then stays truncated. It deliberately does NOT claim the
     * estimate is flat forever — a turn that proceeds appends a real user line and
     * a real reply, and honest conversation growth of ~23 tokens a turn is not the
     * defect and must not be suppressed to make an assertion read prettily.
     *
     * The third claim is the one that makes (b) unfakeable: what the provider
     * ACTUALLY RECEIVED is asserted to be under the tier and to carry the
     * truncated bytes. An undercounting "fix" — report fewer tokens, send the same
     * 800,000 characters — satisfies (a) and (b) and dies here.
     */
    public function testAnOversizedExchangeStopsBeingRefusedAndTheWireReallyGetsShorter(): void
    {
        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(
            history: [
                Message::user(str_repeat('x', 800_000)),
                Message::assistant(str_repeat('y', 2_000)),
            ],
            backend: $backend,
        );

        $estimates = [];
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $estimates[] = $chat->contextTokens();
            $chat = $this->withDraft($chat, "retry{$attempt}");

            [$chat, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));

            $this->assertNotNull(
                $cmd,
                "attempt {$attempt} was refused: an exchange that cannot fit must be truncated, not re-refused (E18)",
            );
            $this->assertStringNotContainsString(
                'This turn was NOT sent',
                $chat->history[count($chat->history) - 1]->content,
                "and attempt {$attempt} must not have written a blocking-tier refusal",
            );

            $chat = $this->settle($chat, $cmd);

            // Positive controls against a VACUOUS harness: settle() feeds back
            // whatever resolve() got, and resolve() returns null for a Cmd that
            // is not an AsyncCmd — a drive loop whose turns never actually
            // settled would still pass every estimate assert below. So each
            // attempt must PROVE it dispatched AND that its reply landed.
            $this->assertSame(
                $attempt,
                $backend->calls(),
                "positive control: attempt {$attempt} actually reached the backend — a skipped settle could not",
            );
            $this->assertSame(
                'ok',
                $chat->history[count($chat->history) - 1]->content,
                "positive control: attempt {$attempt}'s reply was applied to history, so the turn SETTLED and the next estimate reads a finished exchange, not a half-run one",
            );
        }

        // The per-attempt figures are PINNED, not merely bounded: the +23/turn
        // growth of attempts 2-5 is one user line + one two-character reply per
        // settled turn (honest conversation growth, disclosed in the docblock),
        // and only pinning the exact sequence keeps "bounded above by the first
        // reading" from quietly absorbing a regression that adds less per turn.
        // 73 lower than before audit 15b-03 from attempt 2 on: the truncation
        // notice is a UI-only row, never sent, so the estimate no longer counts it.
        $this->assertSame(
            [200_520, 93_053, 93_076, 93_099, 93_122],
            $estimates,
            'the whole measured sequence: attempt 1 reads the untruncated giant, every later attempt the once-truncated exchange plus one settled turn more',
        );

        $this->assertSame(200_520, $estimates[0], 'fixture: the first attempt reads the untruncated giant, the same figure the bug started from');
        $this->assertSame(
            $estimates[0],
            max($estimates),
            'the estimate must never rise above its first reading — the bug peaked on its LAST attempt, 201,032',
        );
        $this->assertLessThan($estimates[0], $estimates[4], 'and the last attempt must read strictly lower: the exchange was truncated once and stays truncated');
        $this->assertSame(5, $backend->calls(), 'every one of the five attempts reached the provider');

        // The unfakeable half: the estimate is of the bytes actually handed over.
        $dispatched = $backend->historyAt(0);
        $this->assertNotNull($dispatched, 'fixture: the backend must have recorded the first dispatch');
        $longest = max(array_map(static fn(Message $m): int => mb_strlen($m->content), $dispatched));
        $this->assertSame(
            369_825,
            $longest,
            'the oversized exchange reached the provider at its TRUNCATED length - fewer tokens counted because fewer characters sent',
        );
        $this->assertLessThan(95_000, $this->countTokens(array_map(
            static fn(Message $m): array => $m->toWire(),
            $dispatched,
        )), 'the wire the provider was handed is itself under the blocking tier');
    }

    /**
     * The rescue must be silent and history must be untouched when nothing is
     * individually oversized. This is the same history
     * ChatTest::testSubmitRefusesTheTurnAtTheBlockingTierWhenActiveAndPastTheWindow
     * asserts is REFUSED — 13 exchanges of 50,003 chars, over the tier only in
     * aggregate — driven through the tier Chat itself enforces.
     *
     * Without this the truncation would be un-bounded in the other direction: a
     * rescue that also shortened ordinary exchanges would quietly delete the
     * between-exchanges refusal (and this user's history) while keeping every
     * E18 assertion above green.
     */
    public function testAnAggregateOverflowIsStillRefusedAndNotRewrittenByTheRescue(): void
    {
        $history = [];
        for ($i = 0; $i < 13; $i++) {
            $history[] = Message::user("u{$i} " . str_repeat('x', 50_000));
            $history[] = Message::assistant("a{$i} " . str_repeat('y', 50_000));
        }

        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(history: $history, backend: $backend);
        $chat = $this->withDraft($chat, 'hello');

        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));

        $this->assertNull($cmd, 'an aggregate overflow is still the between-exchanges refusal');
        $this->assertSame(0, $backend->calls(), 'and nothing is sent to the provider');
        $this->assertStringContainsString(
            'This turn was NOT sent',
            $next->history[count($next->history) - 1]->content,
            'with the refusal message intact',
        );

        // Whole-exchange compaction condensed the three OLDEST pairs — six
        // messages — into summaries; the twenty messages after them are the
        // preserved ten exchanges, and they must still be the very same Message
        // objects handed in. That is `messagesFromWire()`'s tail match doing its
        // job, and it is the rescue proven absent where it has nothing to do: a
        // truncator that also shortened ordinary exchanges would satisfy every
        // E18 assertion above while silently rewriting a history nobody asked it
        // to touch. Read off the rows the model reads: since roadmap 1.B-3 the
        // six condensed originals stay in the transcript ahead of them, hidden
        // from it.
        // Past the leading state block (roadmap 2.5), the user's own messages
        // and the one row for the three exchanges.
        $preserved = array_slice(Message::agentVisible($next->history), 3, 20);
        $this->assertSame(
            array_slice($history, 6, 20),
            $preserved,
            'every exchange whole-exchange compaction chose to preserve must survive the rescue untouched',
        );
        $this->assertSame(
            50_004,
            max(array_map(static fn(Message $m): int => mb_strlen($m->content), $preserved)),
            'including their full two-digit-prefix bodies (u10..a12 are 50,004 chars)',
        );
    }

    /**
     * The shape NO test covered until review cycle 4: the SYNCHRONOUS route
     * where whole-exchange compaction freed something AND a giant still blocked
     * the 95% tier, so the rescue dispatched. The committed history then carries
     * `[summary]` lines — a rewrite under the user's feet — yet submit() held
     * one notice slot and the rescue OVERWROTE the compaction notice with the
     * truncation one, announcing only the second rewrite. The parked route never
     * had this defect: compactionChanges() writes that rewrite report into
     * history when it lands, and a parked probe on this very fixture shows both
     * notices riding. This is the sync sibling of
     * ChatTest::testTheBlockingTierReportsTheRewriteItCommitted, which enforces
     * the same doctrine on the REFUSING arm of the same tier.
     */
    public function testARescuedSyncDispatchAnnouncesBothTheRewriteAndTheTruncation(): void
    {
        $history = [];
        for ($i = 0; $i < 3; $i++) {
            $history[] = Message::user("u{$i} " . str_repeat('x', 60_000));
            $history[] = Message::assistant("a{$i} " . str_repeat('y', 60_000));
        }
        $history[] = Message::user('GIANT ' . str_repeat('z', 800_000));
        $history[] = Message::assistant('gianttail');
        for ($i = 0; $i < 8; $i++) {
            $history[] = Message::user("q{$i}");
            $history[] = Message::assistant("r{$i}");
        }

        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(history: $history, backend: $backend);
        $chat = $this->withDraft($chat, 'go');

        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd, 'fixture: twelve exchanges — compaction condenses the two oldest, the giant still blocks the tier');

        $summaries = array_values(array_filter(
            $next->history,
            static fn(Message $m): bool => str_starts_with($m->content, '[summary]'),
        ));
        $this->assertCount(3, $summaries, 'fixture: the dispatched history really carries the between-exchanges rewrite (state block, the user\'s messages, the condensed exchanges)');

        $compactionHits = array_values(array_filter(
            $next->history,
            static fn(Message $m): bool => $m->role === Role::System
                && str_contains($m->content, 'older exchanges were summarized'),
        ));
        $this->assertCount(1, $compactionHits, 'the rescued dispatch announces the rewrite exactly once — zero times was the cycle-4 defect');
        $compaction = $compactionHits[0];
        $truncation = $this->truncationNotice($next);

        $this->assertSame(Role::System, $truncation->role, 'both notices are the app reporting on itself');

        $rewriteIndex = array_search($compaction, $next->history, true);
        $truncationIndex = array_search($truncation, $next->history, true);
        $this->assertIsInt($rewriteIndex);
        $this->assertIsInt($truncationIndex);
        $this->assertSame($rewriteIndex + 1, $truncationIndex, 'the rewrite report rides immediately before the truncation report — both in commit order');
        $this->assertSame(
            'go',
            $next->history[$truncationIndex + 1]->content,
            'both ride BEFORE the user prompt, the ordering contextCompactedMessage() established for every rewrite report',
        );

        $this->assertStringContainsString(
            '24 messages -> 23 messages',
            $compaction->content,
            'the rewrite reports its OWN counts: 24 in, the two oldest exchanges condensed to a state block, the user\'s messages and one row, 23 out',
        );
        $this->assertMatchesRegularExpression(
            '/~[1-9]\d*% of the estimated token count freed/',
            $compaction->content,
            'and a strictly non-zero saving — this notice exists precisely because compaction freed something',
        );
        $this->assertStringStartsWith(
            '1 message reached the 95% blocking tier on its own',
            $truncation->content,
            'the truncation notice still counts its own unit truthfully beside it',
        );
    }

    /**
     * THE LOSING PLACEMENT, which every earlier rescue test hid: the giant as
     * the NEWEST message. Until review cycle 4 this call site rebuilt history
     * with messagesFromWire(), which preserves original objects only for a
     * matching SUFFIX — with the changed entry AT the tail, preserved was 0 and
     * every untouched earlier exchange came back as a bare
     * `Message::user`/`Message::assistant($content)`: object identity lost,
     * createdAt re-stamped to now, toolCalls, toolResults and reasoning dropped,
     * and `toWire()` no longer emitting the tool_calls that history was built
     * with — so every SUBSEQUENT turn sent a structurally different history
     * than the one already sent. The passing placements are the ones that hid
     * it: testAnOversizedExchangeStopsBeingRefusedAndTheWireReallyGetsShorter
     * and all three verbatim-notice tests put the giant FIRST, where the tail
     * match preserved everything behind it.
     */
    public function testTheRescueKeepsEveryUntouchedMessageTheSameObjectWhenTheGiantIsNewest(): void
    {
        $first = Message::user('question number 3');
        $rich = new Message(
            Role::Assistant,
            'earlier rich answer',
            1_234_567_890,
            toolCalls: [new ToolCall('bash', ['command' => 'ls'], 'tc1')],
            toolResults: [new ToolResult('bash', 'listing', null, 'tc1')],
            reasoning: 'I thought hard',
        );
        $giant = Message::user(str_repeat('x', 800_000));

        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(history: [$first, $rich, $giant], backend: $backend);
        $chat = $this->withDraft($chat, 'go');

        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd, 'fixture: an over-tier newest message reaches the rescue on the sync route');

        // The giant itself MUST show the truncation — otherwise "everything else
        // survived" would prove nothing about a rescue that never fired. Since
        // ISS-016 it shows it in a HIDE pair: the full original survives stored
        // and byte-identical at its own index, marked UI-only, and the truncated
        // model-only copy sits beside it.
        $this->assertSame($giant->content, $next->history[2]->content, 'ISS-016: the giant\'s full text survives in the stored history');
        $this->assertTrue($next->history[2]->uiOnly, 'the full original is hidden from the agent-visible wire, not rewritten away');
        $this->assertStringContainsString(
            'characters truncated to fit the context window',
            $next->history[3]->content,
            'positive control: the copy beside it really was truncated',
        );
        $this->assertFalse($next->history[3]->userVisible, 'the truncated copy rides the model slot, never the user panel');
        $this->assertNotSame($giant, $next->history[2], 'the hidden original is a one-flag copy — the only entry the splice may replace');

        // And the exchanges the truncator NEVER touched: the very same objects,
        // every field, whatever their placement.
        $this->assertSame($first, $next->history[0], 'an untouched user turn survives as the object it came in as');
        $this->assertSame($rich, $next->history[1], 'an untouched rich assistant turn survives as the object it came in as — a splice guarantee, not a suffix-match accident');
        $this->assertSame(1_234_567_890, $next->history[1]->createdAt, 'createdAt survives (the rebuild re-stamped it to now)');
        $this->assertCount(1, $next->history[1]->toolCalls, 'toolCalls survive (the rebuild dropped them)');
        $this->assertCount(1, $next->history[1]->toolResults, 'toolResults survive (the rebuild dropped them)');
        $this->assertSame('I thought hard', $next->history[1]->reasoning, 'reasoning survives (the rebuild dropped it)');
        $this->assertArrayHasKey(
            'tool_calls',
            $next->history[1]->toWire(),
            'and the wire the NEXT turn builds from this history still carries the tool_calls this history was built with',
        );
    }

    /**
     * THE FIELD-PRESERVING COPY ITSELF, driven through the real path (review
     * cycle 5, finding 2). Every metadata assertion above falls on history[1],
     * an UNCHANGED message the splice hands back verbatim — none of them ever
     * executes {@see Chat::messageWithContent()}, the one branch a TRUNCATED
     * entry takes. Measured: reducing its eleven-field copy to
     * `new Message($message->role, $content, time(), $message->attachments)` —
     * dropping toolCalls, toolResults, pendingToolCallId, reasoning, imageBytes,
     * imageProtocol and usage, and re-stamping createdAt with the CLOCK —
     * survived all 78 step tests, the 282 five-file set AND tests/Integration
     * (756) green (mutant M7, review cycle 5). The docblock calls the field list
     * a MAINTENANCE CONTRACT; this test is the pin that makes breaking it red.
     * createdAt is asserted as a KNOWN ANSWER (1,234,567,890), not merely
     * non-null, because `time()` is also non-null — and the re-stamp is the
     * exact clock the earlier F2 fix existed to remove: a determinism claim the
     * file already makes (no time() in the rescue) needs a number to prove it.
     */
    public function testTheRescueCopyOfATruncatedMessageCarriesEveryFieldUnchanged(): void
    {
        $first = Message::user('question number 3');
        $attachment = new Attachment('/tmp/data.csv', AttachmentType::File);
        $toolCall = new ToolCall('bash', ['command' => 'ls'], 'tc1');
        $toolResult = new ToolResult('bash', 'listing', null, 'tc1');
        $usage = Usage::new(1234, 0.5, 1000, 234, 50, 12);
        $rich = new Message(
            Role::Assistant,
            'GIANT ' . str_repeat('z', 800_000),
            1_234_567_890,
            attachments: [$attachment],
            toolCalls: [$toolCall],
            toolResults: [$toolResult],
            pendingToolCallId: 'tc1',
            reasoning: 'I thought hard',
            imageBytes: 'PNM-bytes',
            imageProtocol: 'image/png',
            usage: $usage,
        );

        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(history: [$first, $rich], backend: $backend);
        $chat = $this->withDraft($chat, 'go');

        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd, 'fixture: an oversized metadata-bearing assistant turn reaches the rescue');
        $cmd();

        $copy = $backend->historyAt(0)[1];

        // Positive controls first: this MUST be the messageWithContent() branch.
        // An assertion set on a message the splice returned verbatim would pin
        // nothing — that is exactly how M7 hid behind the assertions above.
        $this->assertNotSame($rich, $copy, 'the truncated giant is a copy, not the original object');
        $this->assertStringContainsString(
            'characters truncated to fit the context window',
            $copy->content,
            'and the copy really carries the truncation — the copy path executed',
        );
        $this->assertStringStartsWith('GIANT zzz', $copy->content, 'the head is intact, only the tail was dropped');
        $this->assertNotSame($rich->content, $copy->content, 'content is the ONE field the copy changes');

        // Every other field survives, object-identical where it is an object,
        // against a KNOWN ANSWER where the clock could have touched it.
        $this->assertSame(Role::Assistant, $copy->role, 'role survives');
        $this->assertSame(
            1_234_567_890,
            $copy->createdAt,
            'createdAt survives BIT-EXACT — a known answer, because time() would also be non-null, and the re-stamp is the clock defect the splice replaced',
        );
        $this->assertSame([$attachment], $copy->attachments, 'attachments survive, same objects');
        $this->assertSame([$toolCall], $copy->toolCalls, 'toolCalls survive, same objects');
        $this->assertSame([$toolResult], $copy->toolResults, 'toolResults survive, same objects');
        $this->assertSame('tc1', $copy->pendingToolCallId, 'pendingToolCallId survives');
        $this->assertSame('I thought hard', $copy->reasoning, 'reasoning survives (M7 dropped it)');
        $this->assertSame('PNM-bytes', $copy->imageBytes, 'imageBytes survives (M7 dropped it)');
        $this->assertSame('image/png', $copy->imageProtocol, 'imageProtocol survives (M7 dropped it)');
        $this->assertSame($usage, $copy->usage, 'usage survives as the same object (M7 dropped it)');
        $this->assertSame(1234, $copy->usage?->totalTokens, 'and the figure inside it is the provider-counted one, not a recomputed guess');

        // The wire rebuilt from the copy is structurally the wire the original
        // produced — the metadata is not merely stored on the object, it rides
        // the NEXT request too.
        $wire = $copy->toWire();
        $this->assertArrayHasKey('tool_calls', $wire, 'a truncated assistant still sends its tool_calls on every subsequent turn');
        $this->assertArrayHasKey('attachments', $wire, 'and its attachments');
    }

    /**
     * THE STATE THE ALIGNMENT RE-DERIVATION EXISTS FOR, pinned through the real
     * path (review cycle 5, finding 1). When compaction SHORTENS the wire but its
     * savings round to zero — eleven tiny exchanges and one dominant 800,000-char
     * giant: 24 wire entries compact to 22, and condensing two ~15-char exchanges
     * into summaries is 0% of 200,520 estimated tokens — submit() does NOT adopt
     * the rewrite, so $baseHistory is still $this->history: 24 entries, off by the
     * two dropped summaries against the 22-entry $compactedWire the rescue
     * truncates and splices. The re-derivation in `Chat` via
     * `messagesFromWire()` on the else arm of the ternary is the ONLY thing that
     * re-aligns them, and until now NOTHING covered it: replacing the whole
     * ternary with `$rescueBase = $baseHistory;` left ContextCompactorTest
     * (78/254), the five-file set (282/1185) and the compact-neighbours (130/26421)
     * ALL green (measured, review cycle 5, mutant M5b). What the mutant does in
     * THIS state is silently corrupt the dispatched history: the giant's truncated
     * content lands on q10's message, the real giant and tail vanish, and the two
     * [summary] lines are replaced by the q0/a0 they were condensed from
     * (observed: dispatched [20]=truncated-giant, [21]=a10, tail absent). The
     * assertions below are exactly those casualties: summaries survive at the
     * positions the compacted wire puts them, every untouched exchange is THE
     * ORIGINAL OBJECT at its aligned index, and the TAILMARK keeps its value.
     */
    public function testTheRescueReAlignsWithTheCompactedWireWhenCompactionSavedNothing(): void
    {
        $history = [];
        for ($i = 0; $i < 11; $i++) {
            $history[] = Message::user('q' . $i);
            $history[] = Message::assistant('a' . $i);
        }
        $history[] = Message::user(str_repeat('x', 800_000));
        $history[] = Message::assistant('tail');

        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(history: $history, backend: $backend);
        $chat = $this->withDraft($chat, 'go');

        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd, 'fixture: the giant still blocks the tier after the round-to-zero compaction, so the rescue runs');
        $cmd();
        $this->assertStringNotContainsString(
            'older exchanges were summarized',
            implode("\n", array_map(static fn(Message $m): string => $m->content, $next->history)),
            'fixture: savings rounded to 0, so the rewrite was NOT adopted and $baseHistory stayed the 24-message original — this is the else arm of the alignment ternary, not the adopted path',
        );

        $dispatched = $backend->historyAt(0);
        $this->assertIsArray($dispatched, 'the turn actually reached the provider');

        // The compacted wire rode the dispatch: it leads with the state block every
        // compaction writes (roadmap 2.5), then stage 2 condensed the two oldest
        // exchanges into [summary] lines, and the re-derived list puts them where
        // THE WIRE has them, not where $this->history has q0/a0 (the mutant's
        // dispatched [0]/[1] — zero summaries anywhere).
        $this->assertStringStartsWith(
            '[summary] Session state (compacted):',
            $dispatched[0]->content,
            'dispatched entry 0 is the state block from the compacted wire',
        );
        $this->assertSame(
            self::foldedRow(2, 'q0 → a0', 'q1 → a1')['content'],
            $dispatched[2]->content,
            'after the user\'s own messages, dispatched entry 2 stands for the two condensed exchanges — the mutant lands q0 here and carries zero summaries',
        );
        $this->assertSame(3, count(array_filter(
            $dispatched,
            static fn(Message $m): bool => str_starts_with($m->content, '[summary]'),
        )), 'exactly the state block, the user\'s messages and the row for the condensed exchanges, no more, no fewer');

        // Alignment below the summaries: entry i of the 23-entry wire is entry i of
        // the re-derived list, so the preserved exchanges are THE SAME OBJECTS at
        // the shifted indices, one before their place in the history.
        $this->assertSame($history[4], $dispatched[3], 'the first preserved exchange is the original q2 object, at the compacted wire’s index — not q1');
        $this->assertSame($history[21], $dispatched[20], 'and the last tiny exchange the original a10 object at wire index 20');

        // The giant itself: truncated in place (role and position intact) and the
        // TAILMARK retaining its value. The mutant overwrites the tail's slot with a10 and
        // drops the real tail and the real giant entirely.
        $this->assertStringContainsString(
            'characters truncated to fit the context window',
            $dispatched[21]->content,
            'the giant sits at wire index 21 and really was truncated there',
        );
        $this->assertSame(Role::User, $dispatched[21]->role, 'the truncated giant keeps the user role — the copy inherits it from the aligned original, here the giant itself');
        $this->assertNotSame($history[22], $dispatched[21], 'the truncated giant is a copy — the splice never mutates the original');
        $this->assertSame($history[23], $dispatched[22], 'the TAILMARK survives as the very same object at the last base position — the mutant lands a10 here');
        $this->assertSame('tail', $dispatched[22]->content, 'and keeps its value — under the mutant this message is absent from the wire entirely');

        // The turn’s own messages ride behind the aligned history. The truncation
        // notice submit() commits ahead of the user’s line is a UI-only row
        // (audit 15b-03): it is in the transcript, and the user’s line is what
        // follows the 23-entry aligned history on the wire.
        $this->assertSame('go', $dispatched[23]->content, 'the user prompt rides at index 23, immediately after the 23-entry aligned history');
        foreach ($dispatched as $row) {
            $this->assertStringStartsNotWith('1 message reached the 95% blocking tier on its own', $row->content, 'the rescue notice is not a turn, so no wire row carries it');
        }
        $notices = array_values(array_filter(
            $next->history,
            static fn(Message $m): bool => str_starts_with($m->content, '1 message reached the 95% blocking tier on its own'),
        ));
        $this->assertCount(1, $notices, 'the rescue notice is still in the transcript, once');
        $this->assertTrue($notices[0]->uiOnly, 'flagged UI-only, which is why the wire above skips it');
    }

    /**
     * The parked landing — the route a session WITH a summary backend takes,
     * which is what production actually does. Measured on this branch before
     * `applyModelCompaction()` was wired
     * (`/home/sites/prompt-scratch/P4.S4/lead/parked_probe.php`): estimate
     * 200,287 -> 200,518 -> 200,771, three refusals, the summariser called three
     * times and the conversation backend never once.
     *
     * The oversized exchange here is the NEWEST pair, so the model summarisation
     * condenses the twelve older ones and preserves this one verbatim — which is
     * exactly why the parked route needs its own rescue rather than inheriting
     * submit()'s.
     */
    public function testTheParkedLandingRescuesAnOversizedNewestExchangeToo(): void
    {
        $history = [];
        for ($i = 0; $i < 12; $i++) {
            $history[] = Message::user("q{$i}");
            $history[] = Message::assistant("r{$i}");
        }
        $history[] = Message::user('BIGGEST ' . str_repeat('x', 800_000));
        $history[] = Message::assistant('tail');

        $backend = new IntraExchangeTurnBackend(100_000);
        $summariser = new IntraExchangeSummariser();
        $chat = new Chat(
            history: $history,
            inputBuf: 'go',
            backend: $backend,
            summaryBackend: $summariser,
        );

        $firstEstimate = $chat->contextTokens();
        $this->assertGreaterThan(95_000, $firstEstimate, 'fixture: this history starts over the blocking tier');

        [$parked, $summaryCmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($summaryCmd, 'fixture: the 85% tier parks this behind a summarisation round-trip');

        [$landed, $turnCmd] = $parked->update($this->resolve($summaryCmd));

        $this->assertNotNull(
            $turnCmd,
            'the parked landing must truncate the oversized exchange, not refuse it (E18 on the parked route)',
        );
        $this->assertStringNotContainsString(
            'This turn was NOT sent',
            $landed->history[count($landed->history) - 1]->content,
        );

        $walking = $turnCmd();
        // P-CTX.d: the parked turn rides beside the context remeasure.
        $this->assertInstanceOf(BatchMsg::class, $walking);
        $this->assertCount(2, $walking->cmds);
        ($walking->cmds[0])();
        $this->assertSame(1, $backend->calls(), 'and the turn the user pressed Enter for actually reaches the provider');

        $dispatched = $backend->historyAt(0);
        $this->assertLessThan(
            95_000,
            $this->countTokens(array_map(static fn(Message $m): array => $m->toWire(), $dispatched)),
            'the parked dispatch is under the tier on the wire, not merely in the number quoted',
        );
        $this->assertStringContainsString(
            'characters truncated to fit the context window',
            implode("\n", array_map(static fn(Message $m): string => $m->content, $landed->history)),
            'and the truncation is marked inline where the text used to be',
        );
    }

    /**
     * The rescue declines, and the refusal stands. 1.15 million estimated tokens
     * — ten exchanges of 94,999 tokens each (one token short of being
     * individually oversized, so the truncator correctly leaves them alone) plus
     * one 200,010-token giant. Truncating the giant to nothing still leaves the
     * aggregate over the tier, so both blocking sites must re-check and refuse.
     *
     * This is the test that makes Chat's `shouldCompactForeground()` re-check on
     * the truncated wire load-bearing rather than decorative: with the re-check
     * removed, this turn is DISPATCHED at over 950,000 estimated tokens into a
     * 100,000-token window — a provider rejection paid for with the user's
     * context — and every E18 assertion above stays green, because none of them
     * feeds a history the rescue cannot clear.
     */
    public function testTheRescueDeclinesAndTheRefusalStandsWhenTruncationCannotClearTheTier(): void
    {
        $history = [];
        for ($i = 0; $i < 10; $i++) {
            $history[] = Message::user(str_repeat('p', 379_956));
            $history[] = Message::assistant('r');
        }
        $history[] = Message::user(str_repeat('x', 800_000));
        $history[] = Message::assistant('bigtail');

        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(history: $history, backend: $backend);
        $this->assertSame(1_150_122, $chat->contextTokens(), 'fixture: 1,150% of a 100,000-token window');

        $chat = $this->withDraft($chat, 'go');
        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));

        $this->assertNull($cmd, 'a rescue that cannot clear the tier must not send the turn');
        $this->assertSame(0, $backend->calls(), 'and the provider must never be handed an over-window request');
        $this->assertStringContainsString(
            'This turn was NOT sent',
            $next->history[count($next->history) - 1]->content,
            'with the ordinary blocking-tier refusal, not a silent dispatch',
        );
    }

    /**
     * The FIRST guard of intraExchangeTruncation() — the `$truncated === $wire`
     * null return — is the helper's own contract: an echo from the truncator
     * must never become a rescue, never a rebuilt history plus a notice
     * claiming "0 messages reached the 95% blocking tier" off bytes nobody
     * trimmed.
     *
     * It cannot be exercised through the turn pipeline: both Chat blocking
     * sites call the helper only from inside shouldCompactForeground($wire)
     * === true, so for every input THEY hand it the tier re-check directly
     * below the guard answers the echo identically — measured (fix-4): deleting
     * the guard left the call-site-driven set green — `vendor/bin/phpunit
     * tests/ChatTest.php tests/Chat/AutomaticCompactionModelSummaryTest.php
     * tests/Chat/ContextReminderDedupTest.php
     * tests/Integration/ContextWindowWiringTest.php
     * tests/Context/ContextWindowTest.php` → OK (282 tests, 1185 assertions).
     * So the private helper is driven DIRECTLY via reflection,
     * the established route in this repo (ChatTest does the same for
     * executionFailure and applyRewrite), with the one input for which the
     * guard is the ONLY thing returning null: an under-tier $wire, which the
     * truncator echoes byte-for-byte (first fixture assertion) and which the
     * tier re-check therefore lets through (second fixture assertion). Delete
     * the guard and the helper returns a rescue built on an untouched wire
     * instead of null, and the assertNull reddens.
     *
     * The lower half drives the SAME reflection route on the genuine E18
     * giant — over-tier through one oversized message — so the null above is
     * proven to be the contract, not a dead harness.
     */
    public function testTheRescueDeclinesAnUnderTierWireTheTruncatorEchoes(): void
    {
        $backend = new IntraExchangeTurnBackend(100_000);
        $history = [
            Message::user('hello'),
            Message::assistant('hi'),
        ];
        $chat = new Chat(history: $history, backend: $backend);
        $wire = array_map(static fn (Message $m): array => $m->toWire(), $history);

        $compactor = (new \ReflectionProperty(Chat::class, 'compactor'))->getValue($chat);
        $this->assertSame(
            $wire,
            $compactor->truncateOversizedExchange($wire, 100_000),
            'fixture: the truncator echoes this wire byte-identically, so only the first guard can decline it',
        );
        $this->assertFalse(
            $compactor->shouldCompactForeground($wire, 100_000),
            'fixture: the tier re-check below that guard would NOT stop this input either',
        );

        $truncation = new \ReflectionMethod(Chat::class, 'intraExchangeTruncation');

        $this->assertNull(
            $truncation->invoke($chat, $wire, $history, 100_000),
            'a truncation that changed nothing must decline outright — never a rescue whose notice says 0 messages were truncated',
        );

        $giant = [
            Message::user(str_repeat('x', 800_000)),
            Message::assistant(str_repeat('y', 2_000)),
        ];
        $rescued = $truncation->invoke(
            $chat,
            array_map(static fn (Message $m): array => $m->toWire(), $giant),
            $giant,
            100_000,
        );

        $this->assertIsArray(
            $rescued,
            'the same direct route must still RESCUE the oversized case — otherwise the null above proves nothing',
        );
        $this->assertSame(
            ['history', 'notice'],
            array_keys($rescued),
            'and a rescue is exactly the pair the blocking sites consume: a rebuilt history plus a notice',
        );
        $this->assertStringStartsWith(
            '1 message reached the 95% blocking tier on its own, so it was truncated',
            $rescued['notice']->content,
            'the notice counts 1 message, never 0 — the figure the guard above exists to keep honest',
        );
        // ISS-016 hide pair: the giant's full text survives (hidden from the
        // model), the truncated copy is what the model slot carries.
        $this->assertSame(str_repeat('x', 800_000), $rescued['history'][0]->content, 'the full original stays stored byte-identical');
        $this->assertTrue($rescued['history'][0]->uiOnly, 'hidden from the agent-visible wire, not deleted from history');
        $this->assertStringContainsString(
            'characters truncated to fit the context window',
            $rescued['history'][1]->content,
            'the model-only copy carries the truncation',
        );
        $this->assertFalse($rescued['history'][1]->userVisible, 'and the copy is what the user panel must never show');
        $this->assertLessThan(
            95_000,
            $this->countTokens(array_map(
                static fn (Message $m): array => $m->toWire(),
                Message::agentVisible($rescued['history']),
            )),
            'and the AGENT-VISIBLE wire the rescue hands back is under the blocking tier — the rescue is real, not nominal',
        );
    }

    /**
     * ISS-016, both edges of the per-message budget floor. Below it the rescue
     * is refused - through the truncator (byte-identical echo) and through the
     * helper (null, so the caller's "this turn was NOT sent" refusal stands
     * with nothing rewritten). At it, the arithmetic keeps its promise: the
     * full head-and-marker survives, never a clipped marker or a four-character
     * stub, and the model-only hide-copy carries no storage identity of its own.
     */
    public function testTheBudgetFloorRefusesThinRescuesAndKeepsWholeMarkersAtIt(): void
    {
        $compactor = new ContextCompactor($this->cfg());

        // Below: the ten-preserved-exchanges fixture that fills the tier, so
        // the single oversized message's share computes to 0 tokens.
        $thin = [];
        for ($i = 0; $i < 10; $i++) {
            $thin[] = $this->msg('user', str_repeat('p', 379_956));
        }
        $thin[] = $this->msg('user', str_repeat('x', 800_000));
        $this->assertSame(
            $thin,
            $compactor->truncateOversizedExchange($thin, 100_000),
            'a sub-floor share echoes the wire unchanged',
        );

        $chat = new Chat(history: [], backend: new IntraExchangeTurnBackend(100_000));
        $truncation = new \ReflectionMethod(Chat::class, 'intraExchangeTruncation');
        $history = array_map(static fn (array $m): Message => Message::user($m['content']), $thin);
        $this->assertNull(
            $truncation->invoke($chat, $thin, $history, 100_000),
            'and the helper declines outright - no notice, no rewrite, the refusal path owns the turn',
        );

        // At the floor: one preserved row weighing threshold - 256 - 2000
        // = 92,744 tokens leaves the giant a share of exactly 256 - a
        // 984-character budget, 160 of it reserved for the marker.
        $atFloor = [
            $this->msg('user', str_repeat('p', 4 * (92_744 - 10))),
            $this->msg('user', str_repeat('x', 800_000)),
        ];
        $kept = $compactor->truncateOversizedExchange($atFloor, 100_000)[1]['content'];
        $this->assertSame(
            str_repeat('x', 824) . "\n\n[... 799176 characters truncated to fit the context window ...]",
            $kept,
            'the whole marker survives with 824 characters of head - no clipped marker, no stub',
        );

        // Identity hygiene on the hide copy: the user-visible original keeps
        // its storage row; the model-only copy must never double-claim it.
        $base = [
            Message::user(str_repeat('p', 4 * (92_744 - 10))),
            Message::user(str_repeat('x', 800_000))->withIdentity('m-id', 7),
        ];
        $rescued = $truncation->invoke($chat, array_map(static fn (Message $m): array => $m->toWire(), $base), $base, 100_000);
        $this->assertIsArray($rescued, 'the at-floor rescue DOES run');
        $copy = Message::agentVisible($rescued['history'])[1];
        $rescuedHistory = $rescued['history'];
        $this->assertSame($rescuedHistory[0], Message::agentVisible($rescuedHistory)[0], 'the preserved row rides through as the object it was');
        $this->assertFalse($rescuedHistory[0]->uiOnly);
        $this->assertTrue($rescuedHistory[1]->uiOnly, 'the hidden original sits between the visible rows');
        $this->assertSame(str_repeat('x', 800_000), $rescuedHistory[1]->content, 'hidden, not rewritten - full text survives');
        $this->assertFalse($copy->userVisible, 'the copy is model-only');
        $this->assertNull($copy->id, 'the copy never carries the original row\'s storage identity');
        $this->assertNull($copy->ref);
        $this->assertSame([], $copy->turnTranscript, 'and never a stale turn window either');
    }

    // ─── The E18 truncation NOTICE, pinned verbatim ───────────────
    //
    // The rescue notice is committed into history, so the user reads it AND the
    // next provider prompt replays it. §16.8 rule 25: a guard path's message is
    // the one part of a green suite that never runs unless a test pins it, and
    // until now no test asserted this sentence at all - only the inline marker
    // substring. The wording defect it now pins: the old sentence counted changed
    // wire ENTRIES (messages) but labelled them "exchanges" behind a "A single
    // exchange" lead-in, so the one-exchange-both-halves-oversized fixture read
    // "A single exchange ... so 2 exchanges were truncated" - self-contradictory
    // in its first eight words. Each test below asserts the WHOLE sentence
    // verbatim plus the number of messages physically carrying the inline marker,
    // so the quoted count, its noun, and the bytes all have to agree.

    /**
     * The notice names the blocking tier that actually fired (W4-i handoff):
     * the configured percentage, or an absolute cap (roadmap 2.9) when that is
     * lower — it used to say "95%" whatever the compactor was configured with.
     */
    public function testTheTruncationNoticeNamesTheBlockingTierThatActuallyFired(): void
    {
        $this->assertSame('the 95% blocking tier', CompactionService::blockingTierLabel(CompactorConfig::new(), 100_000));
        $this->assertSame(
            'the 90% blocking tier',
            CompactionService::blockingTierLabel(CompactorConfig::new()->withForegroundBlockingThreshold(90), 100_000),
        );
        $this->assertSame(
            'the 80000-token blocking cap',
            CompactionService::blockingTierLabel(CompactorConfig::new()->withForegroundBlockingTokens(80_000), 100_000),
        );
        $this->assertSame(
            'the 95% blocking tier',
            CompactionService::blockingTierLabel(CompactorConfig::new()->withForegroundBlockingTokens(200_000), 100_000),
            'a cap above the percentage is not the tier that fires',
        );

        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(
            history: [
                Message::user(str_repeat('x', 800_000)),
                Message::assistant(str_repeat('y', 2_000)),
            ],
            backend: $backend,
            compactorConfig: CompactorConfig::new()->withForegroundBlockingTokens(80_000),
        );
        $chat = $this->withDraft($chat, 'go');

        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd, 'fixture: this history must reach the rescue');
        $this->assertStringStartsWith(
            '1 message reached the 80000-token blocking cap on its own, so it was truncated',
            $this->truncationNotice($next)->content,
        );
    }

    /**
     * The rescue notice for the classic E18 shape - one oversized user message,
     * the assistant half small enough to survive - in full, singular agreement
     * throughout, Role::System, riding immediately before the user's line.
     */
    public function testTheTruncationNoticeForOneOversizedMessageReadsExactly(): void
    {
        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(
            history: [
                Message::user(str_repeat('x', 800_000)),
                Message::assistant(str_repeat('y', 2_000)),
            ],
            backend: $backend,
        );
        $chat = $this->withDraft($chat, 'go');

        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd, 'fixture: this history must reach the rescue');

        $notice = $this->truncationNotice($next);
        $this->assertSame(Role::System, $notice->role, 'the app reporting on its own action stays a system line');
        $this->assertSame(
            '1 message reached the 95% blocking tier on its own, so it was truncated to fit '
            . 'the context window rather than the turn being refused: ~92977 estimated tokens '
            . 'now, against a 100000-token context window. The text the model is sent carries '
            . 'a marker where it was cut; your full original stays in the transcript, hidden '
            . 'from the model.',
            $notice->content,
            'the whole sentence verbatim: the 92,977 chars/4 ESTIMATE rides beside "estimated '
            . 'tokens" and the 100,000 advertised window beside "context window", never swapped',
        );
        $this->assertStringNotContainsString(
            'exchange',
            $notice->content,
            'the rescue counts messages - naming exchanges it never counted was the defect',
        );
        $this->assertSame(
            1,
            $this->markedTruncations($next),
            'the figure in the sentence equals the number of messages physically carrying the inline marker',
        );

        $index = array_search($notice, $next->history, true);
        $this->assertIsInt($index);
        $this->assertSame(
            'go',
            $next->history[$index + 1]->content,
            'the notice still rides immediately before the user line on submit()\'s synchronous route',
        );
    }

    /**
     * The case that exposed the contradiction: ONE exchange whose user AND
     * assistant halves each reach the blocking tier, so the truncator shortens
     * TWO messages. The old notice paired "A single exchange" with "2 exchanges
     * were truncated"; the sentence now counts messages, which is the domain the
     * code actually measures - ContextCompactor::truncateOversizedExchange()
     * decides per message and exposes no exchange-pair arithmetic.
     */
    public function testTheTruncationNoticeStaysTruthfulForTwoOversizedMessagesInOneExchange(): void
    {
        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(
            history: [
                Message::user(str_repeat('x', 800_000)),
                Message::assistant(str_repeat('z', 600_000)),
            ],
            backend: $backend,
        );
        $chat = $this->withDraft($chat, 'go');

        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd, 'fixture: this history must reach the rescue');

        $notice = $this->truncationNotice($next);
        $this->assertSame(
            '2 messages reached the 95% blocking tier on their own, so they were truncated to '
            . 'fit the context window rather than the turn being refused: ~92954 estimated '
            . 'tokens now, against a 100000-token context window. The text the model is sent '
            . 'carries a marker where each was cut; your full originals stay in the '
            . 'transcript, hidden from the model.',
            $notice->content,
            'and 92,954 is the same two-giant figure testEveryOversizedExchangeSharesTheRemainingBudget '
            . 'pins at the truncator level - notice and wire agree',
        );
        $this->assertSame(
            2,
            $this->markedTruncations($next),
            'two MESSAGES were shortened - which is ONE exchange; the count must track the former',
        );
    }

    /**
     * Count and noun must agree at every size: here THREE messages carry the
     * marker while only TWO exchanges exist at all, so any exchange-labelled
     * count - "2 exchanges" - would contradict the bytes, and "3 exchanges"
     * would contradict the conversation. Only "3 messages" is true of both.
     */
    public function testTheTruncationNoticeTracksMessagesEvenWhenTheySpanTwoExchanges(): void
    {
        $backend = new IntraExchangeTurnBackend(100_000);
        $chat = new Chat(
            history: [
                Message::user(str_repeat('x', 800_000)),
                Message::assistant(str_repeat('z', 600_000)),
                Message::user(str_repeat('w', 700_000)),
                Message::assistant(str_repeat('t', 2_000)),
            ],
            backend: $backend,
        );
        $chat = $this->withDraft($chat, 'go');

        [$next, $cmd] = $chat->update(new KeyMsg(KeyType::Enter, ''));
        $this->assertNotNull($cmd, 'fixture: this history must reach the rescue');

        $notice = $this->truncationNotice($next);
        $this->assertSame(
            '3 messages reached the 95% blocking tier on their own, so they were truncated to '
            . 'fit the context window rather than the turn being refused: ~92931 estimated '
            . 'tokens now, against a 100000-token context window. The text the model is sent '
            . 'carries a marker where each was cut; your full originals stay in the '
            . 'transcript, hidden from the model.',
            $notice->content,
        );
        $this->assertSame(
            3,
            $this->markedTruncations($next),
            'three marker-carrying messages, two exchanges - the sentence quotes the messages',
        );
    }

    /**
     * The single truncation notice a rescued history carries. The blocking-tier
     * refusal and the compaction notice use different wording, so this filter
     * cannot capture them by accident.
     */
    private function truncationNotice(Chat $chat): Message
    {
        $hits = array_values(array_filter(
            $chat->history,
            static fn (Message $m): bool => $m->role === Role::System
                && preg_match('/^\d+ messages? reached the .+ blocking (tier|cap) on (its|their) own/', $m->content) === 1,
        ));
        $this->assertCount(1, $hits, 'the rescue writes exactly one truncation notice into history');

        return $hits[0];
    }

    /** How many messages in the rescued history carry the inline truncation marker. */
    private function markedTruncations(Chat $chat): int
    {
        return count(array_filter(
            $chat->history,
            static fn (Message $m): bool => str_contains(
                $m->content,
                'characters truncated to fit the context window',
            ),
        ));
    }

    /**
     * Load a draft without typing 800,000 characters one keystroke at a time.
     * `inputBuf` is a promoted readonly property, so `mutate()` is the only
     * route — the same one AutomaticCompactionModelSummaryTest uses.
     */
    private function withDraft(Chat $chat, string $draft): Chat
    {
        return (new \ReflectionMethod(Chat::class, 'mutate'))->invoke($chat, ['inputBuf' => $draft]);
    }

    /** Run a dispatch Cmd and feed the reply back so the turn actually settles. */
    private function settle(Chat $chat, \Closure $cmd): Chat
    {
        $reply = $this->resolve($cmd);
        if ($reply === null) {
            return $chat;
        }
        // Chat is immutable: the settled state is the RETURNED chat, and dropping
        // it would leave every attempt in the loop starting from a turn that never
        // ended, which is not the sequence the bug produced.
        [$settled] = $chat->update($reply);

        return $settled;
    }

    /** Drive a Cmd built by Cmd::promise() and hand back the Msg it resolves to. */
    private function resolve(\Closure $cmd): mixed
    {
        $async = $cmd();
        if (!$async instanceof AsyncCmd) {
            return null;
        }
        $resolved = null;
        $async->promise->then(function ($msg) use (&$resolved): void {
            $resolved = $msg;
        });

        return $resolved;
    }

    // ─── P8.S4 — the bound on what the summariser is SHOWN ──────────
    //
    // §6.6 / §9.3: only the head goes to the model, and the head's tool output is
    // bounded. `exchangesToSummarize()` IS that head — `Chat::buildSummarizationRequest()`
    // hands what it returns straight to `renderExchangesForSummary()` — so these
    // tests measure the request rather than a re-implementation of it.

    /**
     * Fixture builder: `$headPairs` exchanges whose assistant half is EXACTLY
     * `$assistantChars` long, followed by the same preserved tail in every variant.
     *
     * Both halves differ per pair (`h1:`, `h2:`, …) so no two exchanges collide on a
     * key, and neither does any stage 4/5 predicate fire: one line, no path, no
     * `<?php`, so what `exchangesToSummarize()` returns is the text written here.
     *
     * @return array<array{role:string,content:string}>
     */
    private function boundableHistory(int $headPairs, int $assistantChars, int $tailPairs = 2): array
    {
        $messages = [];
        for ($i = 1; $i <= $headPairs; $i++) {
            $messages[] = $this->msg('user', "question {$i}");
            $messages[] = $this->msg('assistant', "h{$i}:" . str_repeat('y', $assistantChars - 3));
        }
        for ($i = 1; $i <= $tailPairs; $i++) {
            $messages[] = $this->msg('user', "tail question {$i}");
            $messages[] = $this->msg('assistant', "tail answer {$i}");
        }

        return $messages;
    }

    /**
     * The bytes the summariser would be handed for these exchanges.
     *
     * `Chat::renderExchangesForSummary()` is private, and the arithmetic that makes
     * this a faithful proxy rather than a stand-in is why re-spelling its two-line
     * format here is honest:
     *
     *     bytes(serialize) = sum(assistant) + sum(user) + CONST * pairCount
     *
     * CONST is the `### Exchange N\nUser: ` + `\nAssistant: ` wrapper plus the
     * `## ` join, identical per pair in both fixtures because both carry the same
     * pair count and the same single-digit ordinals. So any growth in the real
     * request shows up here byte for byte, and nothing else moves.
     *
     * @param list<array{key:string,user:string,assistant:string}> $exchanges
     */
    private function serializedHeadBytes(array $exchanges): int
    {
        $out = [];
        foreach ($exchanges as $i => $exchange) {
            $n = $i + 1;
            $out[] = "### Exchange {$n}\nUser: {$exchange['user']}\nAssistant: {$exchange['assistant']}";
        }

        return strlen(implode("\n\n", $out));
    }

    /**
     * What a head exchange carrying a tool blob costs the summariser is
     * `toolOutputMaxChars`, not the size of the blob.
     *
     * The marker is byte-asserted rather than matched loosely so a rewording is a
     * red test and not a silent change to what the model reads, and the bound is
     * re-set to 500 at the end because a constant nobody reads would pass this test
     * exactly as well as one that is wired.
     */
    public function testAHeadExchangeCarryingALargeToolBlobIsClippedBeforeTheSummariserSeesIt(): void
    {
        $blob = 'h1:' . str_repeat('y', 19_000);
        $this->assertSame(19_003, strlen($blob), 'fixture: the blob is 9.5x the default bound');

        $compactor = new ContextCompactor(CompactorConfig::new()->withRecentPreserveCount(2));
        $head = $compactor->exchangesToSummarize([
            $this->msg('user', 'question 1'),
            $this->msg('assistant', $blob),
            ...$this->boundableHistory(2, 100),
        ]);

        $clipped = $head[0]['assistant'];
        $this->assertSame(
            'h1:' . str_repeat('y', 1_997) . "\n\n[... 17003 characters truncated ...]",
            $clipped,
            'the first toolOutputMaxChars characters, then a marker naming the rest',
        );
        $this->assertSame(2_038, strlen($clipped), 'the bound is on the retained text; the marker rides outside it');
        $this->assertSame('question 1', $head[0]['user'], 'the user half is not bounded (§6.6 bounds the tool transcript)');

        $rewired = new ContextCompactor(
            CompactorConfig::new()->withRecentPreserveCount(2)->withToolOutputMaxChars(500),
        );
        $short = $rewired->exchangesToSummarize([
            $this->msg('user', 'question 1'),
            $this->msg('assistant', $blob),
            ...$this->boundableHistory(2, 100),
        ])[0]['assistant'];
        $this->assertSame(
            'h1:' . str_repeat('y', 497) . "\n\n[... 18503 characters truncated ...]",
            $short,
            'and the number the config carries is the number that bites',
        );
    }

    /**
     * THE LOAD-BEARING PIN: the key is the ORIGINAL pair's, never the clipped text's.
     *
     * A model summary comes back keyed by what the caller was shown, and the caller
     * joins it to the transcript by recomputing {@see ContextCompactor::exchangeKey()}
     * from the messages as they were stored. Clip first and hash the clip, and every
     * summary of a clipped exchange lands on nothing — the round trip would fail
     * silently, in production, on exactly the exchanges large enough to need one.
     *
     * Pinned three ways because each is satisfiable by a different broken fix: a
     * literal hash computed off the original strings (so the pin does not reuse the
     * function it tests), the live recomputation from the originals, and a negative
     * assertion that the key is NOT the hash of the returned halves.
     */
    public function testTheKeyOfAClippedHeadExchangeIsStillTheKeyOfTheUnclippedPair(): void
    {
        $user = 'question 1';
        $assistantUnclipped = 'h1:' . str_repeat('y', 4_000);

        $compactor = new ContextCompactor(CompactorConfig::new()->withRecentPreserveCount(2));
        $head = $compactor->exchangesToSummarize([
            $this->msg('user', $user),
            $this->msg('assistant', $assistantUnclipped),
            ...$this->boundableHistory(2, 100),
        ]);

        $this->assertSame(
            'eb3b870eab375596909da4119c7e5a4e7543420a03978167cc6122c6745fc453',
            $head[0]['key'],
            'sha256 of "question 1" + NUL + the 4,003-char assistant, computed by hand from the ORIGINALS',
        );
        $this->assertSame(
            ContextCompactor::exchangeKey($user, $assistantUnclipped),
            $head[0]['key'],
            'and it is what a caller re-deriving the key from the transcript arrives at',
        );
        $this->assertNotSame(
            ContextCompactor::exchangeKey($head[0]['user'], $head[0]['assistant']),
            $head[0]['key'],
            'the exchange WAS clipped, so the shown text keys differently — by design',
        );
        $this->assertSame(2_037, strlen($head[0]['assistant']), 'fixture: the clipping really happened');
    }

    /**
     * §9.3's "never prune skill outputs", pinned on the one path that can reach the
     * head: a skill body is assistant content opening with the `## Skill: ` heading
     * `SkillTool::execute()` writes.
     *
     * Byte-identical is the assertion, not "longer than the bound": the exempt
     * branch has to leave the string ALONE, and a clip that happens to re-add
     * something similar would satisfy a weaker claim.
     */
    public function testASkillBodyInTheHeadIsHandedToTheSummariserWhole(): void
    {
        $skill = "## Skill: demo\n\n" . str_repeat('s', 9_000);

        $compactor = new ContextCompactor(CompactorConfig::new()->withRecentPreserveCount(2));
        $head = $compactor->exchangesToSummarize([
            $this->msg('user', 'question 1'),
            $this->msg('assistant', $skill),
            ...$this->boundableHistory(2, 100),
        ]);

        $this->assertSame(9_016, strlen($skill), 'fixture: four and a half times the default bound');
        $this->assertSame($skill, $head[0]['assistant'], 'a skill body is emitted whole at any length');
        $this->assertStringNotContainsString('characters truncated', $head[0]['assistant']);
    }

    /**
     * The two boundaries the exemption does NOT cross, pinned because the exemption is
     * a test of CONTENT AT OFFSET 0 rather than of skill provenance: a heading that
     * appears anywhere else in the text, and a heading whose colon has no space behind
     * it, are both body text, and both are clipped.
     *
     * WHY BOTH HALVES, since they look interchangeable and are not. The regression this
     * guards is a widening of the matcher rather than of the bound, and each fixture
     * catches a different one: `str_starts_with()` becoming `str_contains()` ships the
     * first fixture whole — 9,023 bytes that merely mention a skill heading at offset
     * 7 — while leaving
     * {@see testASkillBodyInTheHeadIsHandedToTheSummariserWhole()} green, because a
     * genuine prefix is still a prefix under either matcher; matching `## Skill:`
     * without its trailing space ships the second. So every value here is
     * byte-asserted, marker arithmetic included, rather than compared to the bound:
     * the bound is on the RETAINED text alone, which makes the clipped length
     * 2,000 characters plus a 37-byte marker for a 4-digit dropped count, and 2,000
     * plus a 38-byte marker for a 5-digit one.
     */
    public function testTheSkillExemptionKeysOnTheMarkerAtOffsetZeroAndNowhereElse(): void
    {
        $midText = 'prefix ' . "## Skill: demo\n\n" . str_repeat('s', 9_000);
        $this->assertSame(9_023, strlen($midText), 'fixture: the heading sits at offset 7, not at offset 0');

        $compactor = new ContextCompactor(CompactorConfig::new()->withRecentPreserveCount(2));
        $clipped = $compactor->exchangesToSummarize([
            $this->msg('user', 'question 1'),
            $this->msg('assistant', $midText),
            ...$this->boundableHistory(2, 100),
        ])[0]['assistant'];

        $this->assertSame(
            'prefix ' . "## Skill: demo\n\n" . str_repeat('s', 1_977) . "\n\n[... 7023 characters truncated ...]",
            $clipped,
            'a heading planted mid-text is text, and text of that size is clipped',
        );
        $this->assertSame(2_037, strlen($clipped), '2,000 retained characters + a 37-byte marker naming 7,023 dropped');
        $this->assertSame('## Skill: ', substr($clipped, 7, 10), 'the marker really is present, at offset 7');

        $noSpace = "## Skill:nosummariser\n\n" . str_repeat('t', 12_000);
        $this->assertStringNotContainsString('## Skill: ', $noSpace, 'fixture: the near miss carries no marker at all');
        $this->assertSame(12_023, strlen($noSpace), 'fixture: six times the default bound');

        $noSpaceClipped = $compactor->exchangesToSummarize([
            $this->msg('user', 'question 2'),
            $this->msg('assistant', $noSpace),
            ...$this->boundableHistory(2, 100),
        ])[0]['assistant'];

        $this->assertSame(
            "## Skill:nosummariser\n\n" . str_repeat('t', 1_977) . "\n\n[... 10023 characters truncated ...]",
            $noSpaceClipped,
            'and the heading without its trailing space is body text too',
        );
        $this->assertSame(2_038, strlen($noSpaceClipped), '2,000 retained characters + a 38-byte marker naming 10,023 dropped');
        $this->assertSame('## Skill:', substr($noSpaceClipped, 0, 9), 'nine bytes of near miss is not ten bytes of marker');
    }

    /**
     * DONE-WHEN, as a measurement rather than a claim.
     *
     * Two fixtures, the SAME three condensed head pairs and the SAME preserved
     * tail, where B's head assistants are exactly ten times A's (1,900 vs 19,000
     * characters). The plan's property is that the serialised head does NOT grow
     * proportionally, and the second half of the test is what stops that from being
     * an accident of a fixture too small to notice: the same B measured against a
     * huge bound DOES cost about ten times what A costs.
     *
     * Bytes are the {@see serializedHeadBytes()} proxy — see its docblock for why
     * `bytes(serialize) = sum(assistant) + sum(user) + CONST * pairCount` makes
     * growth here growth in the real request.
     */
    public function testAHeadTenTimesLongerInToolOutputDoesNotCostTheSummariserTenTimes(): void
    {
        $historyA = $this->boundableHistory(3, 1_900);
        $historyB = $this->boundableHistory(3, 19_000);
        $bounded = new ContextCompactor(CompactorConfig::new()->withRecentPreserveCount(2));

        $headA = $bounded->exchangesToSummarize($historyA);
        $headB = $bounded->exchangesToSummarize($historyB);

        $this->assertCount(3, $headA, 'fixture: three condensed pairs, two preserved');
        $this->assertCount(3, $headB, 'and the same in B — only the head got bigger');
        $this->assertSame(array_column($headA, 'user'), array_column($headB, 'user'), 'same user halves');
        $this->assertSame(
            array_map(static fn(array $e): int => strlen($e['assistant']), $headA),
            [1_900, 1_900, 1_900],
            'A is under the bound, so it reaches the summariser untouched',
        );

        $bytesA = $this->serializedHeadBytes($headA);
        $bytesB = $this->serializedHeadBytes($headB);
        $this->assertSame(5_833, $bytesA, 'the measured head of fixture A');
        $this->assertSame(6_247, $bytesB, 'the measured head of fixture B, bounded');

        $this->assertLessThan(
            1.2,
            $bytesB / $bytesA,
            'a head carrying ten times the tool output costs the summariser 1.07x, not 10x',
        );

        $unbounded = new ContextCompactor(
            CompactorConfig::new()->withRecentPreserveCount(2)->withToolOutputMaxChars(1_000_000),
        );
        $bytesBUnbounded = $this->serializedHeadBytes($unbounded->exchangesToSummarize($historyB));
        $this->assertSame(57_133, $bytesBUnbounded, 'the same fixture B with the bound lifted out of the way');
        $this->assertEqualsWithDelta(
            9.8,
            $bytesBUnbounded / $bytesA,
            0.2,
            'the fixtures discriminate: unbounded, B really is ~10x A, so the bounded result above is the bound biting',
        );
    }

    // ─── ISS-015: the tiers read the calibrated, tool-aware numerator ──

    /**
     * A wire whose CONTENT-only tally sits under the 85% cap but whose
     * calibrated, tool-argument-aware count does not must fire the automatic
     * tier — the exact disagreement between status bar and tier that
     * sugar_issues.md ISS-015 reports, pinned at the predicate level.
     */
    public function testACalibratedNumeratorFiresTheBackgroundTierTheWireTallyMisses(): void
    {
        $compactor = new ContextCompactor(CompactorConfig::new());
        $wire = [$this->msg('user', str_repeat('x', 1_000))];
        // Fixture: the raw tally lands a quarter of the way to the 8,500-token
        // threshold of a 10,000-token window.
        $this->assertFalse($compactor->shouldCompact($wire, 10_000), 'without a numerator the content-only tally decides');
        $this->assertTrue($compactor->shouldCompact($wire, 10_000, 9_000), 'the calibrated figure the caller measured crosses the tier');
    }

    public function testACalibratedNumeratorFiresTheBlockingTierAndTheReminder(): void
    {
        $compactor = new ContextCompactor(CompactorConfig::new());
        $wire = [$this->msg('user', str_repeat('x', 1_000))];

        $this->assertFalse($compactor->shouldCompactForeground($wire, 10_000));
        $this->assertTrue($compactor->shouldCompactForeground($wire, 10_000, 9_500));

        $this->assertFalse($compactor->shouldSendReminder($wire, 10_000));
        $this->assertTrue($compactor->shouldSendReminder($wire, 10_000, 7_000));
    }

    /**
     * The stand-down's floor is scaled into the numerator's unit
     * (`absoluteTierIsFutile`): with a calibrated count in play, comparing a
     * content-only floor against the calibrated threshold lets the tier fire
     * forever on a preserved tail that, measured in the tier's OWN unit, is
     * already at or over the cap — the state N-P4b exists to refuse.
     */
    public function testTheFutilityStandDownComparesFloorAndThresholdInTheSameUnit(): void
    {
        $config = CompactorConfig::new()->withBackgroundCompactionTokens(5_000);
        $compactor = new ContextCompactor($config);
        $count = fn(array $messages): int => (new \ReflectionMethod(ContextCompactor::class, 'countTokens'))->invoke($compactor, $messages);

        // An exchange set BELOW the preserve count: compact() returns it
        // unchanged, so the floor equals the raw count — the tail can never get
        // under the cap no matter what the wire says.
        $stuck = [];
        foreach (range(1, 4) as $i) {
            $stuck[] = $this->msg('user', str_repeat('s', 400));
        }
        $this->assertSame(4 * (intdiv(400, 4) + 10), $count($stuck), 'fixture: 440 tokens, under the 5,000 cap in the wire unit');
        $this->assertFalse($compactor->shouldCompact($stuck, 100_000), 'uncalibrated: below the cap, the tier simply does not fire');
        $this->assertFalse(
            $compactor->shouldCompact($stuck, 100_000, 5_000),
            'calibrated over the cap: the floor in the SAME unit is at the cap — compacting buys nothing, stand down (pre-ISS-015 this fired every prompt)',
        );

        // A history that really does shrink: scale the floor, don't gag on it.
        $wire = [];
        foreach (range(1, 12) as $i) {
            $wire[] = $this->msg('user', "question {$i} " . str_repeat('u', 2_000));
            $wire[] = $this->msg('assistant', "answer {$i} " . str_repeat('a', 4_000));
        }
        $raw = $count($wire);
        $floor = $count((clone $compactor)->compact($wire));
        $this->assertLessThan($raw, $floor, 'fixture: compaction genuinely shrinks this history');

        // The smallest calibrated count whose SCALED floor reaches the cap.
        $standDownAt = $floor === 0 ? 0 : ($raw * 5_000 + $floor - 1) / $floor;
        $this->assertGreaterThan(5_000, $standDownAt, 'fixture: the crossing sits above the cap, so it is the scaling that decides');
        $this->assertLessThan(85_000, (int) $standDownAt, 'fixture: still in the cap case, not the percentage one');
        $this->assertTrue(
            $compactor->shouldCompact($wire, 100_000, 5_000),
            'a tail that scales under the cap fires: unit conversion, not a second stand-down rule',
        );
        $this->assertFalse($compactor->shouldCompact($wire, 100_000, (int) ceil($standDownAt)));
    }

    /**
     * A compaction's own output comes back to the next compaction as standalone
     * rows. Each round used to prefix every one of them with `[summary] ` again
     * and clip it to 120 characters, so a long session carried rows nested 13
     * deep that held nothing but markers. Compacting a compacted history must
     * keep every summary row byte for byte.
     */
    public function testACompactionOfItsOwnOutputCarriesEverySummaryRowUnchanged(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 2));
        $history = [];
        for ($i = 0; $i < 8; $i++) {
            $history[] = $this->msg('user', "question {$i} " . str_repeat('q', 200));
            $history[] = $this->msg('assistant', "answer {$i}");
        }

        $once = $compactor->compact($history);
        $twice = $compactor->compact($once);
        $thrice = $compactor->compact($twice);

        $this->assertSame(\array_slice($once, 1), \array_slice($twice, 1), 'the second round keeps every row after the state block');
        $this->assertSame(\array_slice($once, 1), \array_slice($thrice, 1), 'and so does the third');
        $this->assertCount(\count($once), $thrice, 'the row count does not grow');
        foreach ($thrice as $row) {
            $this->assertStringStartsNotWith('[summary] [summary]', $row['content']);
        }
        $this->assertSame(
            1,
            \count(array_filter($thrice, static fn (array $row): bool => StateSummaryTemplate::isStateRow($row['content']))),
            'one state block, merged rather than stacked',
        );
    }

    /**
     * Rows written by older releases are healed as they pass: a stacked marker
     * collapses to one, and a stage-3 count written ahead of the marker moves
     * behind it, so every carried row starts with the marker the next round reads.
     */
    public function testLegacyStackedAndCountedSummaryRowsAreHealedNotNestedFurther(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 1));
        $messages = [
            $this->msg('assistant', '[summary] [summary] [summary] asked: read the plan | did: read it'),
            $this->msg('assistant', '[2x] [summary] run the test suite → All 42 tests passed.'),
            $this->msg('system', '[summary] _Request cancelled._'),
            $this->msg('user', 'tail question'),
            $this->msg('assistant', 'tail answer'),
        ];

        $this->assertSame([
            ['role' => 'assistant', 'content' => '[summary] asked: read the plan | did: read it'],
            ['role' => 'assistant', 'content' => '[summary] [2x] run the test suite → All 42 tests passed.'],
            ['role' => 'system', 'content' => '[summary] _Request cancelled._'],
            ['role' => 'user', 'content' => 'tail question'],
            ['role' => 'assistant', 'content' => 'tail answer'],
        ], $this->withoutStateRow($compactor->compact($messages)));
    }

    /**
     * A long session compacts again and again. The summary part of the history
     * has to stay bounded (the carried rows past the budget fold into ONE
     * counted line), or the rows that cannot be compacted crowd out the room
     * each round frees — measured in a real session, the history kept 97 of 104
     * messages at one compaction and 238 of 243 a few rounds later.
     */
    public function testRepeatedCompactionsStayBoundedAndKeepFreeingAsMuchAsTheFirst(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 4));
        $chars = static fn (array $rows): int => array_sum(array_map(static fn (array $row): int => mb_strlen($row['content']), $rows));

        $history = [];
        $after = [];
        $freed = [];
        $exchange = 0;
        for ($round = 0; $round < 12; $round++) {
            for ($i = 0; $i < 40; $i++, $exchange++) {
                $history[] = $this->msg('user', "request {$exchange}: " . str_repeat('please look at this ', 10));
                $history[] = $this->msg('assistant', "reply {$exchange} " . str_repeat('x', 1_500));
            }
            $before = $chars($history);
            $history = $compactor->compact($history);
            $after[$round] = ['rows' => \count($history), 'chars' => $chars($history)];
            $freed[$round] = $before - $after[$round]['chars'];
            foreach ($history as $row) {
                $this->assertStringStartsNotWith('[summary] [summary]', $row['content'], "round {$round}");
            }
        }

        $folded = array_values(array_filter($history, static fn (array $row): bool => str_starts_with($row['content'], '[summary] Earlier exchange summaries folded: ')));
        $this->assertCount(1, $folded, 'the overflow is ONE counted line, re-written each round, never stacked');
        $this->assertStringStartsWith('[summary] Earlier exchange summaries folded: 476. ', $folded[0]['content'], 'every exchange condensed so far is counted');

        $this->assertSame($after[8]['rows'], $after[11]['rows'], 'past the budget the row count is steady');
        $this->assertLessThanOrEqual($after[8]['chars'] + 200, $after[11]['chars'], 'and so is the size, within the folded line\'s digits and the state block\'s churn');
        $this->assertGreaterThanOrEqual(
            (int) ($freed[0] * 0.95),
            $freed[11],
            'the twelfth compaction frees as much as the first: what is kept does not crowd out what is freed',
        );
    }

    public function testAThousandExchangesLeaveOneRowAndASecondCompactionAddsNone(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 2));
        $history = [];
        for ($i = 0; $i < 1_000; $i++) {
            $history[] = $this->msg('user', "request {$i}");
            $history[] = $this->msg('assistant', '');
            $history[] = $this->msg('assistant', 'appended');
            $history[] = ['role' => 'user', 'content' => "<turn-context>\nstate {$i}", 'origin' => 'harness'];
            $history[] = $this->msg('assistant', "did the work for {$i}");
        }

        $once = $compactor->compact($history);
        $summaries = static fn (array $rows): array => array_values(array_filter($rows, static fn (array $row): bool => str_starts_with($row['content'], '[summary]')));
        $this->assertCount(2, $summaries($once), 'the state block and one row');
        foreach ($once as $row) {
            $this->assertNotSame('[summary]', trim($row['content']));
        }
        $folded = $summaries($once)[1]['content'];
        $this->assertSame(20, substr_count($folded, "\n- "), 'the newest that say something');
        $this->assertStringNotContainsString("\n- appended", $folded);
        $this->assertStringNotContainsString('turn-context', $folded, 'turn state leaves no line');

        for ($i = 1_000; $i < 1_030; $i++) {
            $once[] = $this->msg('user', "request {$i}");
            $once[] = $this->msg('assistant', "did the work for {$i}");
        }
        $twice = $compactor->compact($once);
        $this->assertCount(2, $summaries($twice));
        $this->assertStringContainsString("\n- request 1027 → did the work for 1027", $summaries($twice)[1]['content']);
        $this->assertSame(20, substr_count($summaries($twice)[1]['content'], "\n- "));
    }

    public function testTheLinesOfAnEarlierRoundStayUntilNewerOnesReplaceThem(): void
    {
        $compactor = new ContextCompactor($this->cfg(recentPreserveCount: 1));
        $rows = $compactor->compact([
            $this->msg('user', 'first question'), $this->msg('assistant', 'first answer'),
            $this->msg('user', 'second question'), $this->msg('assistant', 'second answer'),
        ]);
        $rows = $compactor->compact([...$rows, $this->msg('user', 'third question'), $this->msg('assistant', 'third answer')]);

        $this->assertSame(
            [self::foldedRow(2, 'first question → first answer', 'second question → second answer'), $this->msg('user', 'third question'), $this->msg('assistant', 'third answer')],
            $this->withoutStateRow($rows),
        );
    }

    /** @return array{role:string,content:string} the row that stands for $count condensed rows, showing $lines */
    private static function foldedRow(int $count, string ...$lines): array
    {
        return ['role' => 'assistant', 'content' => "[summary] Earlier exchange summaries folded: {$count}. No model wrote a record of them; "
            . "the session state above carries their outcome. The newest, clipped:\n- " . implode("\n- ", $lines)];
    }

    /**
     * $compacted with the state block that leads every compaction (roadmap 2.5)
     * taken off — asserted to be there first, so a test pinning the rest of the
     * output byte for byte still proves the block was written.
     *
     * @param array<array{role:string,content:string}> $compacted
     * @return array<array{role:string,content:string}>
     */
    private function withoutStateRow(array $compacted): array
    {
        $this->assertNotSame([], $compacted);
        $this->assertSame('assistant', $compacted[0]['role']);
        $this->assertTrue(StateSummaryTemplate::isStateRow($compacted[0]['content']), 'a compaction leads with its state block');

        return array_slice($compacted, 1);
    }
}

/**
 * A conversation backend for the E18 Chat tests: reports a fixed window, answers
 * two characters, and records every history it was handed so the test can assert
 * on the BYTES THAT WERE ACTUALLY SENT rather than on a figure the app quotes.
 *
 * The reply is two characters on purpose — echoing the last user message the way
 * `EchoBackend` does would re-add 800,000 characters every turn and walk the
 * drive loop straight back over the tier.
 *
 * Named distinctly from `ReminderWireRecorder` and `RecordingTurnBackend`, which
 * live in the `Tests\Chat` namespace; a second declaration in a full-suite run is
 * a fatal error.
 */
final class IntraExchangeTurnBackend implements Backend, ReportsContextWindow
{
    /** @var list<list<Message>> */
    private array $seen = [];

    public function __construct(private readonly int $window) {}

    public function contextWindow(): int
    {
        return $this->window;
    }

    public function calls(): int
    {
        return count($this->seen);
    }

    /** @return list<Message>|null */
    public function historyAt(int $index): ?array
    {
        return $this->seen[$index] ?? null;
    }

    public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null): Message
    {
        $this->seen[] = $history;

        return Message::assistant('ok');
    }

    public function completeAsync(
        array $history,
        ?callable $onToken = null,
        ?CancellationSource $cancellation = null,
        ?callable $onEvent = null,
    ): PromiseInterface {
        $this->seen[] = $history;

        return \React\Promise\resolve(Message::assistant('ok'));
    }
}

/**
 * A summarisation backend answering with a record for every exchange that could
 * be offered, so the parked route lands on the model's summaries instead of
 * falling back and failing to condense anything.
 */
final class IntraExchangeSummariser implements Backend
{
    public function complete(array $history, ?callable $onToken = null, ?callable $onEvent = null): Message
    {
        $records = [];
        for ($i = 1; $i <= 12; $i++) {
            $records[] = "{$i}.\nasked: condensed exchange {$i}";
        }

        return Message::assistant(implode("\n", $records));
    }

    public function completeAsync(
        array $history,
        ?callable $onToken = null,
        ?CancellationSource $cancellation = null,
        ?callable $onEvent = null,
    ): PromiseInterface {
        return \React\Promise\resolve($this->complete($history));
    }
}
