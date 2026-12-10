<?php

declare(strict_types=1);

namespace SugarCraft\Sql\Tests\App;

use PDO;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Sql\App;
use SugarCraft\Sql\App\ExportState;
use SugarCraft\Sql\Core\Msg\QueryRowsLoadedMsg;
use SugarCraft\Sql\Db\SqliteDatabase;

/**
 * P4-5 export leg (RPT-EXP): the export confirm must never write an empty
 * CSV for a result that vanished since the line opened.
 *
 * Both openers (Ctrl+S and 'x') gate on live rows, but the message folds
 * are not blocked by the open prompt: an async query error landing
 * mid-typing empties the pane (the applyQueryRows error arm stores
 * rows = []), and the confirming Enter would otherwise export nothing
 * while claiming "exported 0 rows" — the same truth-in-UI family P4-5
 * fixed at ingestion. The guard refuses loudly at the confirm arm.
 */
final class ExportNeedsLiveResultTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = (string) (sys_get_temp_dir() . '/candy-sql-rpt-exp-' . bin2hex(random_bytes(6)));
        mkdir($this->dir, 0o700, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    /** App::start loads 'posts' (alphabetically first) — 2 live preview rows. */
    private function previewApp(): App
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)');
        $pdo->exec("INSERT INTO posts (title) VALUES ('hello'), ('world')");

        $a = App::start(new SqliteDatabase($pdo));
        $this->assertNotSame([], $a->browse->rows, 'fixture sanity: a preview is live');

        return $a;
    }

    private function typeIntoLine(App $a, string $line): App
    {
        foreach (mb_str_split($line) as $ch) {
            [$a, ] = $a->update(new KeyMsg(KeyType::Char, $ch));
        }

        return $a;
    }

    public function testAnEmptyLineStillAsksForAPathAndNotForAResult(): void
    {
        $a = $this->previewApp();
        [$a, ] = $a->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertSame(ExportState::STAGE_EXPORT_PATH, $a->io->stage);

        [$a, ] = $a->update(new KeyMsg(KeyType::Enter, ''));

        $this->assertSame(
            'a path is required — esc cancels',
            $a->ui->status,
            'the empty-buffer gate answers first; the empty-result guard never hijacks it'
        );
        $this->assertSame(ExportState::STAGE_EXPORT_PATH, $a->io->stage, 'the line stays open for typing');
    }

    public function testAResultEmptiedMidTypingRefusesInsteadOfWritingAnEmptyFile(): void
    {
        $path = $this->dir . '/race.csv';
        $a = $this->previewApp();
        [$a, ] = $a->update(new KeyMsg(KeyType::Char, 'x'));
        $this->assertSame(ExportState::STAGE_EXPORT_PATH, $a->io->stage);

        // The race: an async query error lands while the line is open and
        // empties the pane (the applyQueryRows error arm stores rows = []).
        [$a, ] = $a->update(new QueryRowsLoadedMsg('SELECT nope', [], 'boom', $a->query->queryGen));
        $this->assertSame([], $a->browse->rows, 'the error arm empties the live result');
        $this->assertSame(ExportState::STAGE_EXPORT_PATH, $a->io->stage, 'the fold does not close the line');

        $a = $this->typeIntoLine($a, $path);
        [$a, ] = $a->update(new KeyMsg(KeyType::Enter, ''));

        $this->assertSame('nothing to export — run a query or pick a table first', $a->ui->status);
        $this->assertFileDoesNotExist($path, 'no empty CSV is written for a result that vanished');
        $this->assertSame(ExportState::STAGE_CLOSED, $a->io->stage);
    }

    public function testALiveResultStillExportsThroughTheSameArms(): void
    {
        $path = $this->dir . '/live.csv';
        $a = $this->previewApp();
        [$a, ] = $a->update(new KeyMsg(KeyType::Char, 'x'));
        $a = $this->typeIntoLine($a, $path);
        [$a, ] = $a->update(new KeyMsg(KeyType::Enter, ''));

        $this->assertFileExists($path);
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->assertIsArray($lines);
        $this->assertCount(3, $lines, 'header + exactly the live rows');
        $this->assertStringContainsString('id', $lines[0]);
        $this->assertStringContainsString('hello', implode("\n", $lines));
        $this->assertStringContainsString('world', implode("\n", $lines));
        $this->assertSame('exported 2 rows to ' . $path, $a->ui->status, 'the successful arm is byte-untouched');
    }
}
