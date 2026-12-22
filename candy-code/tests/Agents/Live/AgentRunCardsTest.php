<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Agents\Live;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Agents\Live\AgentRunCards;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;

/**
 * Cards that were parsed once are not parsed again — and one that changed is.
 */
final class AgentRunCardsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = \sys_get_temp_dir() . '/cc-run-cards-' . \bin2hex(\random_bytes(6));
        \mkdir($this->root, 0o700);
    }

    protected function tearDown(): void
    {
        ProtocolFixture::removeTree($this->root);
    }

    public function testACardIsReadAgainOnlyWhenItsFileChanged(): void
    {
        $file = $this->card('one', ['description' => 'first']);
        $this->age($file);
        self::assertSame(['first'], $this->descriptions());

        // Same size, same time, same file: not read again. Nothing writes a
        // card in place, so this stands for "the file is as it was".
        $stat = \stat($file);
        self::assertIsArray($stat);
        \file_put_contents($file, \str_replace('first', 'FIRST', (string) \file_get_contents($file)));
        \touch($file, $stat['mtime']);
        self::assertSame(['first'], $this->descriptions());

        AgentRunCards::updateRun('s1', 'one', static fn (array $card): array => ['description' => 'second'] + $card, $this->root);
        self::assertSame(['second'], $this->descriptions());

        AgentRunCards::updateRun('s1', 'one', static fn (array $card): array => ['description' => 'thirds'] + $card, $this->root);
        self::assertSame(['thirds'], $this->descriptions(), 'a second write within the same second');

        $this->card('two', ['description' => 'other', 'startedAt' => 5]);
        self::assertSame(['thirds', 'other'], $this->descriptions());
        \unlink($file);
        self::assertSame(['other'], $this->descriptions());
    }

    public function testTheCardsOfAWholePageOfSessionsAreKept(): void
    {
        for ($i = 0; $i < 200; $i++) {
            AgentRunCards::recordRun('page' . $i, ['runId' => 'one', 'parent' => AgentRunCards::MAIN, 'inboxSession' => 's', 'startedAt' => 1, 'description' => 'first'], $this->root);
            $this->age($this->root . '/page' . $i . '/one/' . AgentRunCards::CARD_FILE);
        }
        $read = fn (): array => \array_count_values(\array_map(fn (int $i): string => AgentRunCards::runs('page' . $i, $this->root)[0]['description'], \range(0, 199)));
        self::assertSame(['first' => 200], $read());

        // As above: changed in place, so only a card that is read again shows it.
        for ($i = 0; $i < 200; $i++) {
            $file = $this->root . '/page' . $i . '/one/' . AgentRunCards::CARD_FILE;
            $at = (int) \filemtime($file);
            \file_put_contents($file, \str_replace('first', 'FIRST', (string) \file_get_contents($file)));
            \touch($file, $at);
        }
        self::assertSame(['first' => 200], $read());
    }

    public function testATallyCountsCardsAndNothingElse(): void
    {
        self::assertSame(['count' => 0, 'changedAt' => 0], AgentRunCards::tally('s1', $this->root));
        $this->age($this->card('one'), 5_000);
        $newest = $this->age($this->card('two'), 100);
        // The mailbox of the session's own agent has no card.
        \mkdir($this->root . '/s1/main');

        self::assertSame(['count' => 2, 'changedAt' => $newest], AgentRunCards::tally('s1', $this->root));
    }

    public function testTheStoredSessionIsKeptOnlyWhenItIsAnId(): void
    {
        $this->card('one', ['childSessionId' => 'abc123']);
        $this->card('two', ['childSessionId' => '../../etc', 'startedAt' => 5]);

        self::assertSame(['abc123', ''], \array_column(AgentRunCards::runs('s1', $this->root), 'childSessionId'));
    }

    /** @param array<string, mixed> $with */
    private function card(string $run, array $with = []): string
    {
        self::assertTrue(AgentRunCards::recordRun('s1', $with + ['runId' => $run, 'parent' => AgentRunCards::MAIN, 'inboxSession' => 's1', 'startedAt' => 1], $this->root));

        return $this->root . '/s1/' . $run . '/' . AgentRunCards::CARD_FILE;
    }

    private function age(string $file, int $seconds = 100): int
    {
        \touch($file, $at = \time() - $seconds);

        return $at;
    }

    /** @return list<string> */
    private function descriptions(): array
    {
        return \array_column(AgentRunCards::runs('s1', $this->root), 'description');
    }
}
