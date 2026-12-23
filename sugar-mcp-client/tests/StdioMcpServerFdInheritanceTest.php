<?php

declare(strict_types=1);

namespace SugarCraft\McpClient\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use SugarCraft\McpClient\StdioMcpServer;

/**
 * The descriptor half of the stdio trust boundary (register
 * sugar-mcp-client-008, seated as sugar-mcp-client-STEP-38).
 *
 * Probe-first decision, measured on Linux/PHP 8.3 before this file existed:
 * the argv-array proc_open this transport spawns with maps exactly three
 * descriptors into the child (0/1/2, the stdio pipes), and the exec boundary
 * closes NOTHING else — a plain fopen handle, a listening socket and the
 * controlling tty all turned up in the child's /proc/self/fd, while every
 * handle opened with the 'e' (O_CLOEXEC) mode stayed behind. So the
 * library-owned half is safe by construction: the exchange handle opens on
 * demand with an 'e' mode (ExchangeLock::handle()), and the two-server test
 * below is the receipt that a LATER spawn cannot inherit it. The ambient
 * half is the embedder's own descriptors riding their own inheritance, and
 * PHP's proc_open offers no explicit descriptor set to filter — the same
 * doctrine the environment paragraphs already state: disclose precisely,
 * contain downstream. The cure is therefore the README trust-boundary
 * paragraph naming exactly what crosses, and this pin that the inherited set
 * is what the docs claim — not a code change.
 *
 * Mutation arms the seat demands this file fail under:
 *  - the 'e' dropped from ExchangeLock::handle() (or any library descriptor
 *    opened without it before a spawn): testALockDescriptorOpenedBeforeALaterSpawn
 *    goes red; a fourth mapped spawn descriptor: the spawn census goes red;
 *  - the doc sentence deleted: testTheReadmeDisclosesTheDescriptorBoundary
 *    goes red;
 *  - a scrub that closes the ambient half the docs promise rides (or the
 *    'e' mode made a no-op): the straddle test goes red.
 */
final class StdioMcpServerFdInheritanceTest extends TestCase
{
    /** Upper bound any bounded give-up must complete under. */
    private const BOUND_SECONDS = 6.0;

    private ?string $dir = null;

    /** @var list<StdioMcpServer> servers still up when the test ends */
    private array $live = [];

    /** @var list<resource> probe handles still open when the test ends */
    private array $handles = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mcpfd-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach ($this->live as $server) {
            $server->stop();
        }
        $this->live = [];

        foreach ($this->handles as $handle) {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
        $this->handles = [];

        if ($this->dir !== null) {
            foreach (glob($this->dir . '/*') ?: [] as $leftover) {
                @unlink($leftover);
            }
            @rmdir($this->dir);
            $this->dir = null;
        }
    }

    private static function fixture(): string
    {
        return __DIR__ . '/Fixtures/fd_census_server.php';
    }

    private function requireProcfs(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('/proc/self/fd is a Linux view of the descriptor table');
        }
    }

    /**
     * Open named probe handles IN THE PARENT before the spawn, so the census
     * answers whether they ride into the child.
     *
     * @param array<string,string> $probe descriptor-file name => fopen mode
     */
    private function openProbes(array $probe): void
    {
        foreach ($probe as $fileName => $mode) {
            $handle = @fopen($this->dir . '/' . $fileName, $mode);
            self::assertIsResource($handle, sprintf('probe descriptor %s (%s) must open', $fileName, $mode));
            $this->handles[] = $handle;
        }
    }

    private function startServer(): StdioMcpServer
    {
        $server = new StdioMcpServer(
            'fd-inheritance',
            PHP_BINARY,
            [self::fixture()],
            startTimeoutSeconds: self::BOUND_SECONDS,
            lockDir: $this->dir,
        );
        $this->live[] = $server;
        $server->start();

        return $server;
    }

    /** The exchange lock path a started server holds (private state, reached by reflection). */
    private function lockPathOf(StdioMcpServer $server): string
    {
        $lockProp = (new ReflectionClass(StdioMcpServer::class))->getProperty('lock');
        $lockProp->setAccessible(true);
        $lock = $lockProp->getValue($server);
        self::assertIsObject($lock, 'a started server must hold its exchange lock');

        return $lock->path;
    }

    /**
     * The child's own descriptor table, read from inside the child.
     *
     * @return array<string,string|null> fd number => readlink target
     */
    private function censusOf(StdioMcpServer $server): array
    {
        $result = $server->callTool('fdcensus', []);
        $text = (string) ($result['content'][0]['text'] ?? '');
        self::assertNotSame('', $text, 'the fdcensus tool must answer with a payload');

        $census = json_decode($text, true);
        self::assertIsArray($census, 'the fdcensus payload must be a JSON object of descriptors');

        /** @var array<string,string|null> $census */
        return $census;
    }

    /** @param array<string,string|null> $census @return list<string> */
    private static function targets(array $census): array
    {
        return array_values(array_filter($census, static fn ($t): bool => is_string($t)));
    }

    public function testTheSpawnArgumentsMapExactlyTheStdioTrio(): void
    {
        // Census over the spawn arguments: the descriptor spec handed to
        // proc_open IS the complete set the spawn itself maps — the 0/1/2
        // pipes and nothing else. A fourth mapping (a log fd, a socket) is
        // the "open an extra descriptor" mutation this pin exists to catch.
        $src = (string) file_get_contents(__DIR__ . '/../src/StdioMcpServer.php');
        $open = strpos($src, '@proc_open(');
        self::assertIsInt($open, 'the stdio spawn must stay a proc_open call');
        $pipesAt = strpos($src, '$this->pipes', $open);
        self::assertIsInt($pipesAt, 'the spawn must fill the pipes out-parameter');

        $spec = (string) preg_replace('/\s+/', ' ', substr($src, $open, $pipesAt - $open));
        preg_match_all('/(\d+) => \[\'(\w+)\'(?:, \'(\w+)\')?\]/', $spec, $m, PREG_SET_ORDER);
        self::assertSame(
            [['0', 'pipe', 'r'], ['1', 'pipe', 'w'], ['2', 'pipe', 'w']],
            array_map(static fn (array $one): array => [$one[1], $one[2], $one[3]], $m),
            'the spawn maps exactly the stdio trio — no extra descriptor crosses by construction',
        );
        self::assertStringContainsString('], ', $spec, 'the census ran over a descriptor-spec literal, not a mis-parse');
    }

    public function testTheChildHoldsTheStdioTrioOnItsFirstThreeDescriptors(): void
    {
        $this->requireProcfs();

        $census = $this->censusOf($this->startServer());

        foreach (['0', '1', '2'] as $fd) {
            self::assertArrayHasKey($fd, $census, "the spawn must hand the child fd {$fd}");
            self::assertStringStartsWith('pipe:', (string) $census[$fd], "child fd {$fd} must be a pipe");
        }
    }

    public function testALockDescriptorOpenedBeforeALaterSpawnNeverCrosses(): void
    {
        $this->requireProcfs();

        // The hazard the CLOEXEC law closes is a LATER child: the exchange
        // handle opens on demand, so a fresh start() holds nothing across
        // proc_open — but once a session has exchanged, the parent keeps an
        // open descriptor, and every child spawned after that point would
        // inherit it without O_CLOEXEC. Exchange the first session, THEN
        // spawn the second, and read the second child's table: the first
        // lock must not be in it. Drop the 'e' from ExchangeLock::handle()
        // and this goes red.
        $first = $this->startServer();
        $this->censusOf($first); // the call opens the lock handle in THIS pid
        $firstLock = $this->lockPathOf($first);

        $secondCensus = $this->censusOf($this->startServer());

        $targets = self::targets($secondCensus);
        self::assertNotContains($firstLock, $targets, 'a lock descriptor opened before the spawn rode into the child');
        self::assertSame(
            [],
            array_values(array_filter($targets, static fn (string $t): bool => str_contains($t, basename($firstLock)))),
            'no child descriptor may point at another session\'s exchange lock',
        );
    }

    public function testNonCloexecDescriptorsRideThroughAndCloexecOnesDoNot(): void
    {
        $this->requireProcfs();

        // The straddle the README paragraph claims: two probe handles opened
        // in the parent before the spawn, identical but for the 'e' mode.
        // The ambient one must appear in the child's table (that is the
        // disclosed hazard); the CLOEXEC one must not (that is the line the
        // disclosure names).
        $this->openProbes(['ambient' => 'w', 'cloexec' => 'we']);
        $targets = self::targets($this->censusOf($this->startServer()));

        self::assertContains($this->dir . '/ambient', $targets, 'a non-CLOEXEC parent descriptor must ride into the child — the docs disclose it because it does');
        self::assertNotContains($this->dir . '/cloexec', $targets, 'an O_CLOEXEC parent descriptor must stay behind — that is the line the docs draw');
    }

    public function testTheReadmeDisclosesTheDescriptorBoundary(): void
    {
        // The docs half of the acceptance: the paragraph naming exactly
        // which descriptors cross is load-bearing, and deleting it (or
        // falsifying either half of the claim) turns this red.
        $readme = (string) file_get_contents(__DIR__ . '/../README.md');

        self::assertStringContainsString(
            'inherits every non-CLOEXEC descriptor',
            $readme,
            'the Trust boundary must disclose that a stdio child inherits the parent\'s non-CLOEXEC descriptors',
        );
        self::assertStringContainsString(
            'maps exactly three descriptors',
            $readme,
            'the disclosure must name what the spawn itself maps (the stdio trio)',
        );
        self::assertStringContainsString(
            'never holds a descriptor on your session',
            $readme,
            'the disclosure must say the library\'s own exchange-lock handle never crosses',
        );
        self::assertStringContainsString(
            'StdioMcpServerFdInheritanceTest',
            $readme,
            'the disclosure must name the pin that keeps it honest',
        );
    }
}
