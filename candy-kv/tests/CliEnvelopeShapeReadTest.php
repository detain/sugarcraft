<?php

declare(strict_types=1);

namespace SugarCraft\Kv\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Kv\Support\ValueCipher;
use SugarCraft\Kv\Tests\Support\SpawnBounded;

/**
 * candy-kv-009: an envelope-shaped plaintext value must not brick the CLI.
 *
 * The old openRow() gate asked "does this value LOOK like a KVENC1:
 * envelope?" before ever asking "is this store even encrypted?" — so any
 * path that writes raw user bytes (`set`, `import` of an untrusted
 * document) could plant a shape that made `get`, `list` and `export` die
 * forever on an UNENCRYPTED store, with no way to locate and delete the
 * poisonous row. These pins plant the shape through both write doors and
 * assert every read door hands the bytes back. Mutation: reverting
 * openRow() to the shape-only gate reddens exactly these legs (plus the
 * flipped pins in SupportValueCipherStoreWiringTest and
 * CliEncryptVerbTest).
 */
final class CliEnvelopeShapeReadTest extends TestCase
{
    use SpawnBounded;

    private string $tmpDir;
    private string $xdg;

    protected function setUp(): void
    {
        if (!\extension_loaded('sqlite3')) {
            $this->markTestSkipped('ext-sqlite3 is required for the CLI read pins.');
        }

        $this->tmpDir = \sys_get_temp_dir() . '/candy-kv-cli-shape-' . \uniqid('', true);
        \mkdir($this->tmpDir, 0o700, true);
        $this->xdg = $this->tmpDir . '/xdg';
        \mkdir($this->xdg, 0o700, true);
    }

    protected function tearDown(): void
    {
        if (!\is_dir($this->tmpDir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? \rmdir($item->getPathname()) : \unlink($item->getPathname());
        }
        \rmdir($this->tmpDir);
    }

    /** A deterministic value with the complete envelope shape. */
    private static function shape(string $filler): string
    {
        return ValueCipher::PREFIX . \base64_encode(\str_repeat($filler, 45));
    }

    public function testShapePlantedBySetSurvivesGetListAndExport(): void
    {
        $shape = self::shape('K');

        $set = self::spawnKv(['set', 'poison', $shape], $this->xdg);
        self::assertSame(0, $set['exit'], $set['stderr']);

        $get = self::spawnKv(['get', 'poison'], $this->xdg);
        self::assertSame(0, $get['exit'], 'a cipherless store must not refuse the shape it stored: ' . $get['stderr']);
        self::assertSame($shape, $get['stdout']);

        $list = self::spawnKv(['list'], $this->xdg);
        self::assertSame(0, $list['exit'], 'the list walk must not abort on the shape: ' . $list['stderr']);
        self::assertStringContainsString('poison', $list['stdout']);

        $export = self::spawnKv(['export', 'json'], $this->xdg);
        self::assertSame(0, $export['exit'], 'export must round-trip the planted bytes: ' . $export['stderr']);
        self::assertStringContainsString($shape, $export['stdout']);
    }

    public function testShapePlantedByImportSurvivesGetAndTheExistencePreread(): void
    {
        $shape = self::shape('M');
        $document = $this->tmpDir . '/seed.json';
        \file_put_contents($document, \json_encode(['pk' => $shape], JSON_THROW_ON_ERROR));

        $import = self::spawnKv(['import', 'json', $document], $this->xdg);
        self::assertSame(0, $import['exit'], $import['stderr']);
        self::assertStringContainsString('Imported 1', $import['stdout']);

        $get = self::spawnKv(['get', 'pk'], $this->xdg);
        self::assertSame(0, $get['exit'], $get['stderr']);
        self::assertSame($shape, $get['stdout']);

        // ImportCommit's per-row existence pre-read is a plaintext read
        // (Store::entry): re-importing the planted key walks it straight
        // into the stored shape. Under the old gate this second import died
        // on the row the first one planted.
        $again = self::spawnKv(['import', 'json', $document, '--if-exists=replace'], $this->xdg);
        self::assertSame(0, $again['exit'], 'the existence pre-read must not brick recovery import: ' . $again['stderr']);
        self::assertStringContainsString('Imported 1', $again['stdout']);
    }

    public function testPlantedShapeIsStillLocatableAndDeletable(): void
    {
        // The DoS's sharp edge was unlocatability: the poisonous row could
        // not be found to be deleted. Under the cipher-gated law `list`
        // names it and `delete` removes it.
        $shape = self::shape('D');
        self::assertSame(0, self::spawnKv(['set', 'poison', $shape], $this->xdg)['exit']);

        $deleted = self::spawnKv(['delete', 'poison'], $this->xdg);
        self::assertSame(0, $deleted['exit'], $deleted['stderr']);

        $get = self::spawnKv(['get', 'poison'], $this->xdg);
        self::assertSame(1, $get['exit'], 'after deletion the key is simply gone');
    }
}
