<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Context\InstructionFileLoader;
use SugarCraft\Code\Memory\MemoryStore;
use SugarCraft\Code\Protocol\InstructionDocument;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\TrustAsks;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * `context.instructionRead` hands the text of an instruction file to a client
 * that may write it. The rule it is held to: listed files only, the write
 * scope only, and a client names a row of the server's own listing, never a
 * path. What is listed can change before it is read, so the file is judged
 * again when it is opened.
 */
final class ContextInstructionReadTest extends TestCase
{
    use HomeSandboxTrait;

    private ProtocolFixture $fixture;

    private string $home = '';

    protected function setUp(): void
    {
        TrustAsks::resetForTesting();
        $this->home = \sys_get_temp_dir() . '/instruction-read-' . \bin2hex(\random_bytes(6));
        $this->useHomeSandbox($this->home);
        \mkdir($this->home . '/.candy-code', 0o700, true);
        \mkdir($this->home . '/memory', 0o700, true);
        $this->fixture = ProtocolFixture::new(memoryStore: new MemoryStore($this->home . '/memory'));
    }

    protected function tearDown(): void
    {
        TrustAsks::resetForTesting();
        $this->fixture->tearDown();
        $this->restoreHomeSandbox();
        ProtocolFixture::removeTree($this->home);
    }

    public function testAListedFileIsReadWholeAndSavedUnderItsRevision(): void
    {
        // An import makes the listed size another one than the file's.
        \file_put_contents($this->fixture->root . '/notes.md', "imported\n");
        \file_put_contents($this->fixture->root . '/CLAUDE.md', "Größe\r\n@./notes.md\n");
        [$client, $sessionId] = $this->session();
        $row = $this->row($client, $sessionId, '/CLAUDE.md');

        $read = $client->call('context.instructionRead', ['sessionId' => $sessionId, 'entry' => $row['entry']]);

        self::assertSame("Größe\r\n@./notes.md\n", $read['content']);
        self::assertSame(\strlen($read['content']), $read['bytes']);
        self::assertNotSame($row['bytes'], $read['bytes']);
        self::assertSame(['entry', 'bytes', 'revision', 'content'], \array_keys($read), 'the answer names no path');

        $written = $client->call('context.instructionWrite', ['sessionId' => $sessionId, 'entry' => $row['entry'], 'content' => "new\n", 'expectRevision' => $read['revision']]);
        self::assertSame(4, $written['bytes']);
        self::assertSame("new\n", \file_get_contents($this->fixture->root . '/CLAUDE.md'));
        self::assertSame($row['entry'], $this->row($client, $sessionId, '/CLAUDE.md')['entry'], 'a row keeps its name while its file keeps its place');
    }

    public function testEveryPersonalFileIsItsOwnEntry(): void
    {
        \file_put_contents($this->home . '/.candy-code/AGENTS.md', "mine\n");
        \file_put_contents($this->home . '/.candy-code/SOUL.md', "voice\n");
        [$client, $sessionId] = $this->session();
        $soul = $this->row($client, $sessionId, '/SOUL.md');

        $read = $client->call('context.instructionRead', ['sessionId' => $sessionId, 'entry' => $soul['entry']]);
        self::assertSame("voice\n", $read['content']);
        $client->call('context.instructionWrite', ['sessionId' => $sessionId, 'entry' => $soul['entry'], 'content' => "other\n", 'expectRevision' => $read['revision']]);

        self::assertSame("other\n", \file_get_contents($this->home . '/.candy-code/SOUL.md'));
        self::assertSame("mine\n", \file_get_contents($this->home . '/.candy-code/AGENTS.md'));
    }

    public function testOnlyANameOfTheListingIsAccepted(): void
    {
        \file_put_contents($this->fixture->root . '/AGENTS.md', "listed\n");
        \file_put_contents($this->fixture->root . '/secret.md', "SECRET\n");
        [$client, $sessionId] = $this->session();
        $names = [
            $this->fixture->root . '/AGENTS.md', 'AGENTS.md', '../project/AGENTS.md', 'personal', '',
            (string) InstructionDocument::entryOf($this->fixture->root . '/secret.md', 'project', $this->fixture->root),
        ];
        foreach ($names as $name) {
            $answer = $client->request('context.instructionRead', ['sessionId' => $sessionId, 'entry' => $name]);
            self::assertArrayNotHasKey('result', $answer, $name);
            self::assertStringNotContainsString('SECRET', (string) \json_encode($answer));
        }
        $path = $client->request('context.instructionRead', ['sessionId' => $sessionId, 'path' => $this->fixture->root . '/AGENTS.md']);
        self::assertSame(-32602, $path['error']['code'], 'there is no path parameter');
    }

    public function testAClientWithoutTheWriteScopeIsRefused(): void
    {
        \file_put_contents($this->fixture->root . '/AGENTS.md', "listed\n");
        [$client, $sessionId] = $this->session();
        $entry = $this->row($client, $sessionId, '/AGENTS.md')['entry'];
        foreach ([['read'], ['read', 'approve']] as $scopes) {
            $viewer = WireClient::open($this->fixture->dispatcher, 'v' . \count($scopes), 'viewer', $scopes, 'tok');
            $viewer->hello();
            $error = $viewer->request('context.instructionRead', ['sessionId' => $sessionId, 'entry' => $entry])['error'];
            self::assertSame(-32003, $error['code']);
            self::assertStringNotContainsString('listed', (string) \json_encode($error));
        }
    }

    public function testAFileThatBecameALinkIsNeitherReadNorWritten(): void
    {
        $file = $this->fixture->root . '/AGENTS.md';
        \file_put_contents($file, "listed\n");
        \file_put_contents($this->fixture->root . '/README.md', "inside\n");
        \file_put_contents($this->fixture->dir . '/outside.md', "SECRET\n");
        // The home directory is no part of the project either.
        \file_put_contents($this->home . '/private.md', "SECRET\n");
        [$client, $sessionId] = $this->session();
        $entry = $this->row($client, $sessionId, '/AGENTS.md')['entry'];

        foreach ([$this->fixture->dir . '/outside.md', $this->home . '/private.md', $this->fixture->root . '/README.md'] as $target) {
            $before = \file_get_contents($target);
            \unlink($file);
            HostFs::symlinkOrSkip($target, $file);
            foreach (['context.instructionRead' => [], 'context.instructionWrite' => ['content' => "over\n"]] as $method => $params) {
                $answer = $client->request($method, ['sessionId' => $sessionId, 'entry' => $entry, ...$params]);
                self::assertSame('instruction_symlink', $answer['error']['data']['kind'] ?? null, $method . ' ' . $target);
                self::assertStringNotContainsString('SECRET', (string) \json_encode($answer));
            }
            self::assertSame($before, \file_get_contents($target));
        }
    }

    public function testALinkThatWasReplacedByARealFileIsListedAndReadAtOnce(): void
    {
        $file = $this->fixture->root . '/AGENTS.md';
        \file_put_contents($this->fixture->dir . '/outside.md', "SECRET\n");
        HostFs::symlinkOrSkip($this->fixture->dir . '/outside.md', $file);
        [$client, $sessionId] = $this->session();
        $ask = ['sessionId' => $sessionId, 'entry' => InstructionDocument::entryOf($file, 'project', $this->fixture->root)];
        self::assertNull($client->call('context.sources', ['sessionId' => $sessionId])['instructionFiles'] ?: null);
        self::assertSame('instruction_symlink', $client->request('context.instructionRead', $ask)['error']['data']['kind']);

        // By another program: PHP forgets what it knew about a path it changes itself.
        \file_put_contents($this->fixture->dir . '/real.md', "real\n");
        self::assertTrue($this->replacedByAnotherProgram($this->fixture->dir . '/real.md', $file));

        self::assertSame("real\n", $client->call('context.instructionRead', $ask)['content']);
        self::assertSame($ask['entry'], $this->row($client, $sessionId, '/AGENTS.md')['entry']);
    }

    public function testAFileListedThroughALinkedHomeDirectoryIsReadAndSaved(): void
    {
        \file_put_contents($this->fixture->root . '/AGENTS.md', "listed\n");
        \mkdir($this->home . '/notes');
        \file_put_contents($this->home . '/notes/x.md', "mine\n");
        $linked = $this->fixture->dir . '/linked-home';
        HostFs::symlinkOrSkip($this->home, $linked);
        $this->useHomeSandbox($linked, false);
        \file_put_contents($this->home . '/.candy-code/config.json', (string) \json_encode(['instructions' => [$linked . '/notes/x.md']]));
        [$client, $sessionId] = $this->session();
        $ask = ['sessionId' => $sessionId, 'entry' => $this->row($client, $sessionId, '/notes/x.md')['entry']];

        $read = $client->call('context.instructionRead', $ask);
        self::assertSame("mine\n", $read['content']);
        $client->call('context.instructionWrite', [...$ask, 'content' => "saved\n", 'expectRevision' => $read['revision']]);
        self::assertSame("saved\n", \file_get_contents($this->home . '/notes/x.md'));

        // Out of the home directory is still out.
        \mkdir($this->fixture->dir . '/elsewhere');
        \file_put_contents($this->fixture->dir . '/elsewhere/x.md', "SECRET\n");
        \rename($this->home . '/notes', $this->home . '/moved');
        HostFs::symlinkOrSkip($this->fixture->dir . '/elsewhere', $this->home . '/notes');
        $answer = $client->request('context.instructionRead', $ask);
        self::assertArrayHasKey('error', $answer);
        self::assertStringNotContainsString('SECRET', (string) \json_encode($answer));
    }

    public function testADirectoryThatBecomesALinkAfterTheListingLeadsNowhere(): void
    {
        \mkdir($this->fixture->root . '/.github');
        \file_put_contents($this->fixture->root . '/.github/copilot-instructions.md', "listed\n");
        \mkdir($this->home . '/private');
        \file_put_contents($this->home . '/private/copilot-instructions.md', "SECRET\n");
        $document = $this->listed('.github/copilot-instructions.md');
        self::assertSame("listed\n", $document->read()['content']);

        \rename($this->fixture->root . '/.github', $this->fixture->root . '/moved');
        HostFs::symlinkOrSkip($this->home . '/private', $this->fixture->root . '/.github');

        self::assertSame('instruction_symlink', $this->refusal($document));
    }

    public function testAFileThatChangesBetweenListingAndReading(): void
    {
        $file = $this->fixture->root . '/AGENTS.md';
        \file_put_contents($file, "listed\n");
        $document = $this->listed('AGENTS.md');

        \file_put_contents($file, "edited since\n");
        $read = $document->read();
        self::assertSame("edited since\n", $read['content'], 'the text is the file\'s, whatever the listing measured');
        self::assertSame(\hash('sha256', "edited since\n"), $read['revision']);

        \file_put_contents($file, \str_repeat('a', InstructionFileLoader::MAX_DOCUMENT_BYTES + 1));
        self::assertSame('instruction_too_large', $this->refusal($document));
        \unlink($file);
        self::assertSame('instruction_not_listed', $this->refusal($document));
        \mkdir($file);
        self::assertSame('instruction_not_listed', $this->refusal($document));
    }

    public function testASaveIsRefusedWhenTheFileChangedSinceItWasOpened(): void
    {
        $file = $this->fixture->root . '/AGENTS.md';
        \file_put_contents($file, "aaa\n");
        [$client, $sessionId] = $this->session();
        $entry = $this->row($client, $sessionId, '/AGENTS.md')['entry'];
        $revision = $client->call('context.instructionRead', ['sessionId' => $sessionId, 'entry' => $entry])['revision'];

        // The same length: a byte count would not have told.
        \file_put_contents($file, "bbb\n");
        $save = ['sessionId' => $sessionId, 'entry' => $entry, 'content' => "mine\n", 'expectRevision' => $revision];
        self::assertSame('instruction_changed', $client->request('context.instructionWrite', $save)['error']['data']['kind']);
        self::assertSame("bbb\n", \file_get_contents($file));
        \unlink($file);
        self::assertSame('instruction_not_listed', $client->request('context.instructionWrite', $save)['error']['data']['kind']);
        self::assertFileDoesNotExist($file);
    }

    public function testAFileCanBeEmptiedByAClientThatHasReadIt(): void
    {
        $file = $this->fixture->root . '/AGENTS.md';
        \file_put_contents($file, "listed\n");
        [$client, $sessionId] = $this->session();
        $ask = ['sessionId' => $sessionId, 'entry' => $this->row($client, $sessionId, '/AGENTS.md')['entry']];
        self::assertSame('invalid_params', $client->request('context.instructionWrite', [...$ask, 'content' => ''])['error']['data']['kind']);
        self::assertSame("listed\n", \file_get_contents($file));

        $revision = $client->call('context.instructionRead', $ask)['revision'];
        self::assertSame(0, $client->call('context.instructionWrite', [...$ask, 'content' => '', 'expectRevision' => $revision])['bytes']);
        self::assertSame('', \file_get_contents($file));

        $empty = $client->call('context.instructionRead', $ask);
        self::assertSame('', $empty['content'], 'it stays in the list, so it can be filled again');
        $client->call('context.instructionWrite', [...$ask, 'content' => "again\n", 'expectRevision' => $empty['revision']]);
        self::assertSame("again\n", \file_get_contents($file));
    }

    public function testAFileThatCannotBeShownWholeIsRefused(): void
    {
        $file = $this->fixture->root . '/AGENTS.md';
        \file_put_contents($file, \str_repeat('a', InstructionFileLoader::MAX_DOCUMENT_BYTES));
        [$client, $sessionId] = $this->session();
        $entry = $this->row($client, $sessionId, '/AGENTS.md')['entry'];
        $ask = ['sessionId' => $sessionId, 'entry' => $entry];
        self::assertSame(InstructionFileLoader::MAX_DOCUMENT_BYTES, $client->call('context.instructionRead', $ask)['bytes']);

        foreach (['instruction_too_large' => \str_repeat('a', InstructionFileLoader::MAX_DOCUMENT_BYTES + 1), 'instruction_not_text' => "caf\xe9\n"] as $kind => $bytes) {
            \file_put_contents($file, $bytes);
            self::assertSame($kind, $client->request('context.instructionRead', $ask)['error']['data']['kind']);
        }
        \file_put_contents($file, "a\0b");
        self::assertSame('instruction_not_text', $client->request('context.instructionRead', $ask)['error']['data']['kind']);
    }

    public function testAWriteTakesNoPathEither(): void
    {
        \file_put_contents($this->fixture->root . '/AGENTS.md', "listed\n");
        [$client, $sessionId] = $this->session();
        foreach ([$this->fixture->root . '/AGENTS.md', 'AGENTS.md', $this->fixture->dir . '/nothing', '/etc/passwd'] as $path) {
            $error = $client->request('context.instructionWrite', ['sessionId' => $sessionId, 'path' => $path, 'content' => 'x'])['error'];
            self::assertSame([-32602, 'instruction_path_retired'], [$error['code'], $error['data']['kind']], $path);
            self::assertStringContainsString('entry', $error['message']);
            self::assertStringContainsString('Reload the page', $error['message'], 'a page from before this protocol shows the message as it is');
        }
        self::assertSame("listed\n", \file_get_contents($this->fixture->root . '/AGENTS.md'));
    }

    public function testADocumentFetchedFromAUrlHasNoEntry(): void
    {
        self::assertNull(InstructionDocument::entryOf('https://example.org/rules.md', 'project', $this->fixture->root));
    }

    public function testAnEntryDoesNotTellWhereTheProjectIs(): void
    {
        self::assertSame(
            InstructionDocument::entryOf('/a/AGENTS.md', 'project', '/a'),
            InstructionDocument::entryOf('/b/c/AGENTS.md', 'project', '/b/c/'),
        );
        self::assertNotSame(InstructionDocument::entryOf('/a/AGENTS.md', 'project', '/a'), InstructionDocument::entryOf('/a/AGENTS.md', 'personal', '/a'));
    }

    private function replacedByAnotherProgram(string $from, string $to): bool
    {
        \exec(\sprintf('mv -f %s %s 2>&1', \escapeshellarg($from), \escapeshellarg($to)), $output, $status);

        return $status === 0;
    }

    /** @return array{WireClient, string} */
    private function session(): array
    {
        $client = $this->fixture->client();

        return [$client, $this->fixture->session($client)];
    }

    /** @return array{path: string, bytes: int, tier: string, entry: string} the listed row whose path ends in $suffix */
    private function row(WireClient $client, string $sessionId, string $suffix): array
    {
        foreach ($client->call('context.sources', ['sessionId' => $sessionId])['instructionFiles'] ?? [] as $row) {
            if (\str_ends_with($row['path'], $suffix)) {
                return $row;
            }
        }
        self::fail('no listed row ends in ' . $suffix);
    }

    private function listed(string $name): InstructionDocument
    {
        $root = $this->fixture->root;

        return InstructionDocument::listed($root, (string) InstructionDocument::entryOf($root . '/' . $name, 'project', $root));
    }

    private function refusal(InstructionDocument $document): string
    {
        try {
            $document->read();
        } catch (RpcError $e) {
            return $e->refusalKind();
        }
        self::fail('the document was read');
    }
}
