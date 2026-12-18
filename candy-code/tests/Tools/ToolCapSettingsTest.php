<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\Settings\ApplyMode;
use SugarCraft\Code\Config\Settings\RiskClass;
use SugarCraft\Code\Config\Settings\SettingsSchema;
use SugarCraft\Code\MCP\McpClient;
use SugarCraft\Code\MCP\McpTool;
use SugarCraft\Code\Message;
use SugarCraft\Code\Providers\CompleteResponse;
use SugarCraft\Code\Context\InstructionFileLoader;
use SugarCraft\Code\Support\ProcessContainment;
use SugarCraft\Code\Support\ToolOutputSpill;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\ScriptedProvider;
use SugarCraft\Code\Tools\BuiltIn\Bash;
use SugarCraft\Code\Tools\BuiltIn\Edit;
use SugarCraft\Code\Tools\BuiltIn\Glob;
use SugarCraft\Code\Tools\BuiltIn\Grep;
use SugarCraft\Code\Tools\BuiltIn\LspTool;
use SugarCraft\Code\Tools\BuiltIn\Read;
use SugarCraft\Code\Tools\BuiltIn\Write;
use SugarCraft\Code\Tools\BuiltIn\WebFetch;
use SugarCraft\Code\Tools\BuiltIn\WebSearch;
use SugarCraft\Code\Tools\McpToolBridge;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolLimits;
use SugarCraft\Code\Tools\Web\Search\SearchBackends;

/**
 * Roadmap N-P4c: the tool bounds are settings.
 *
 * Pins the defaults (each key's default IS the constant the tool is built
 * with), the parsing (only a value its schema definition accepts is honoured;
 * anything else leaves the tool as built), the tier (a cap on what reaches the
 * model is never project-settable), the rebind ({@see ToolLimits::applyTo()}
 * replaces exactly the named bound and nothing else), and the wiring: a saved
 * key reaches the tools a launch built through `EngineBackend::turnTools()`,
 * the search tool's constructor, and the interactive-Bash idle ceiling.
 */
final class ToolCapSettingsTest extends TestCase
{
    use HomeSandboxTrait;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/sc_tool_caps_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/work', 0700, true);
        $this->useHomeSandbox($this->dir . '/home');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        $this->removeTree($this->dir);

        parent::tearDown();
    }

    public function testEveryDefaultIsTheConstantTheToolIsBuiltWith(): void
    {
        self::assertSame(65536, Grep::DEFAULT_MAX_OUTPUT_BYTES);
        self::assertSame(Grep::DEFAULT_MAX_OUTPUT_BYTES, $this->field(new Bash(), 'maxOutputBytes'));
        self::assertSame(McpToolBridge::DEFAULT_MAX_OUTPUT_BYTES, $this->field($this->mcpBridge(), 'maxOutputBytes'));
        self::assertSame(Read::DEFAULT_MAX_BYTES, $this->field(new Read(), 'maxBytes'));
        self::assertSame(Read::PAGE_LINES, $this->field(new Read(), 'pageLines'));
        self::assertSame(Read::PAGE_BYTES, $this->field(new Read(), 'pageByteLimit'));
        self::assertSame(Glob::DEFAULT_MAX_MATCHES, $this->field(new Glob(), 'maxMatches'));
        self::assertSame(WebFetch::MAX_WIRE_BYTES, $this->field(new WebFetch(), 'maxWireBytes'));
        self::assertSame(WebFetch::READ_TIMEOUT_SECONDS, $this->field(new WebFetch(), 'timeoutSeconds'));
        self::assertSame(WebSearch::DEFAULT_MAX_RESULTS, $this->field(new WebSearch(), 'maxResults'));
        self::assertSame(WebSearch::DEFAULT_TIMEOUT_SECONDS, $this->field(new WebSearch(), 'timeout'));

        $expected = [
            ToolLimits::OUTPUT_CAP_KEY => Grep::DEFAULT_MAX_OUTPUT_BYTES,
            ToolLimits::MCP_RESULT_CAP_KEY => McpToolBridge::DEFAULT_MAX_OUTPUT_BYTES,
            ToolLimits::READ_MAX_BYTES_KEY => Read::DEFAULT_MAX_BYTES,
            ToolLimits::READ_PAGE_LINES_KEY => Read::PAGE_LINES,
            ToolLimits::READ_PAGE_BYTES_KEY => Read::PAGE_BYTES,
            ToolLimits::SPILL_WINDOW_PERCENT_KEY => \SugarCraft\Code\Support\ToolOutputSpill::WINDOW_SHARE_PERCENT,
            ToolLimits::INSTRUCTION_CAP_KEY => (new \ReflectionClassConstant(Edit::class, 'DEFAULT_MAX_INSTRUCTION_BYTES'))->getValue(),
            ToolLimits::SPILL_CAPTURE_BYTES_KEY => ToolOutputSpill::CAPTURE_BYTES,
            ToolLimits::SPILL_MIN_CAP_KEY => ToolOutputSpill::MIN_CAP_BYTES,
            ToolLimits::GLOB_MAX_MATCHES_KEY => Glob::DEFAULT_MAX_MATCHES,
            ToolLimits::WEB_FETCH_MAX_BYTES_KEY => WebFetch::MAX_WIRE_BYTES,
            ToolLimits::WEB_FETCH_TIMEOUT_KEY => WebFetch::READ_TIMEOUT_SECONDS,
            ToolLimits::WEB_SEARCH_MAX_RESULTS_KEY => WebSearch::DEFAULT_MAX_RESULTS,
            ToolLimits::WEB_SEARCH_TIMEOUT_KEY => WebSearch::DEFAULT_TIMEOUT_SECONDS,
            ToolLimits::WEB_SEARCH_ENDPOINT_KEY => null,
            ToolLimits::WEB_SEARCH_BACKEND_KEY => SearchBackends::BACKEND_SEARXNG,
            ToolLimits::INTERACTIVE_IDLE_KEY => (new \ReflectionClassConstant(Bash::class, 'INTERACTIVE_IDLE_CEILING_SECONDS'))->getValue(),
            ToolLimits::BASH_TIMEOUT_KEY => Bash::DEFAULT_TIMEOUT_SECONDS,
            ToolLimits::BASH_MAX_TIMEOUT_KEY => Bash::MAX_TIMEOUT_SECONDS,
            ToolLimits::PARALLEL_TIMEOUT_KEY => Chat::PARALLEL_TOOL_TIMEOUT_SECONDS,
            ToolLimits::GREP_TIMEOUT_KEY => Grep::DEFAULT_TIMEOUT_SECONDS,
            ToolLimits::REQUIRE_READ_BEFORE_WRITE_KEY => false,
            ToolLimits::WORKFLOW_BACKGROUND_DEFAULT_KEY => true,
        ];
        self::assertSame(ToolLimits::KEYS, array_keys($expected));
        foreach ($expected as $key => $default) {
            self::assertSame($default, SettingsSchema::byKey($key)?->default, "{$key}'s default");
        }
    }

    /**
     * A cap on what reaches the model costs money every later request of the
     * turn, so no repository may raise it; timeouts and memory bounds cost
     * time and are project-settable.
     */
    public function testACapOnWhatReachesTheModelIsUserTierOnly(): void
    {
        $spend = [
            ToolLimits::OUTPUT_CAP_KEY,
            ToolLimits::MCP_RESULT_CAP_KEY,
            ToolLimits::READ_MAX_BYTES_KEY,
            ToolLimits::READ_PAGE_LINES_KEY,
            ToolLimits::READ_PAGE_BYTES_KEY,
            ToolLimits::SPILL_WINDOW_PERCENT_KEY,
            ToolLimits::INSTRUCTION_CAP_KEY,
        ];
        // The endpoint and the backend choice are both Egress (the backend
        // decides WHICH host receives every model-composed query), pinned by
        // WebSearchEndpointSettingTest and SearchBackendsTest respectively — so
        // they are excluded here rather than falling into the Tuning default.
        // The read-before-write switch (roadmap C-TOOL-5) is Narrowing and
        // user-tier only: which way a clone polices the machine's files is
        // the person's call, not the repository's, in either direction.
        $gates = [ToolLimits::REQUIRE_READ_BEFORE_WRITE_KEY];
        // The workflow background default is Tuning like its task twin, but
        // stays out of a repository's reach: where the person's own runs
        // execute is their call, not the clone's.
        $backgrounds = [ToolLimits::WORKFLOW_BACKGROUND_DEFAULT_KEY];
        foreach (array_diff(ToolLimits::KEYS, [
            ToolLimits::WEB_SEARCH_ENDPOINT_KEY,
            ToolLimits::WEB_SEARCH_BACKEND_KEY,
        ]) as $key) {
            $definition = SettingsSchema::byKey($key);
            self::assertNotNull($definition);
            self::assertTrue($definition->layered, "{$key} is layered");
            if (\in_array($key, $spend, true)) {
                self::assertSame(RiskClass::Spend, $definition->riskClass, $key);
                self::assertFalse($definition->projectSettable, "{$key} must stay out of a repository's reach");
            } elseif (\in_array($key, $gates, true)) {
                self::assertSame(RiskClass::Narrowing, $definition->riskClass, $key);
                self::assertFalse($definition->projectSettable, "{$key} must stay out of a repository's reach");
            } elseif (\in_array($key, $backgrounds, true)) {
                self::assertSame(RiskClass::Tuning, $definition->riskClass, $key);
                self::assertFalse($definition->projectSettable, "{$key} must stay out of a repository's reach");
            } else {
                self::assertSame(RiskClass::Tuning, $definition->riskClass, $key);
                self::assertTrue($definition->projectSettable, $key);
            }
        }

        self::assertSame(ApplyMode::Restart, SettingsSchema::byKey(ToolLimits::WEB_SEARCH_TIMEOUT_KEY)?->applyMode);
        self::assertSame(ApplyMode::NextTurn, SettingsSchema::byKey(ToolLimits::OUTPUT_CAP_KEY)?->applyMode);
    }

    #[DataProvider('parsing')]
    public function testOnlyAValueTheSchemaAcceptsIsHonoured(mixed $value, ?int $expected): void
    {
        self::assertSame($expected, ToolLimits::fromConfig([ToolLimits::OUTPUT_CAP_KEY => $value])->int(ToolLimits::OUTPUT_CAP_KEY));
    }

    /** @return array<string, array{0: mixed, 1: ?int}> */
    public static function parsing(): array
    {
        return [
            'in range' => [32768, 32768],
            'the floor' => [4096, 4096],
            'the ceiling' => [1048576, 1048576],
            'integral float' => [8192.0, 8192],
            'below the floor' => [4095, null],
            'above the ceiling' => [1048577, null],
            'fractional' => [8192.5, null],
            'numeric string' => ['8192', null],
            'zero is not "unbounded"' => [0, null],
            'negative' => [-1, null],
            'bool' => [true, null],
            'list' => [[8192], null],
            'infinite' => [INF, null],
            'null' => [null, null],
        ];
    }

    public function testNothingSetLeavesEveryToolAsItWasBuilt(): void
    {
        $limits = ToolLimits::fromConfig([]);
        foreach ($this->tools() as $tool) {
            self::assertSame($tool, $limits->applyTo($tool), $tool->name());
        }
    }

    public function testTheOutputCapRebindsEveryToolThatTakesIt(): void
    {
        $limits = ToolLimits::fromConfig([ToolLimits::OUTPUT_CAP_KEY => 8192]);

        foreach ([new Bash($this->dir), new Grep($this->dir), new Glob($this->dir), new LspTool(), new WebFetch()] as $tool) {
            $bound = $limits->applyTo($tool);
            self::assertNotSame($tool, $bound, $tool->name());
            self::assertSame(8192, $this->field($bound, 'maxOutputBytes'), $tool->name());
            self::assertSame(Grep::DEFAULT_MAX_OUTPUT_BYTES, $this->field($tool, 'maxOutputBytes'), 'the launch-built tool is untouched');
        }

        // Bash says the figure it is held to, so the model sees the new cap.
        self::assertStringContainsString('8,192', $limits->applyTo(new Bash($this->dir))->description());

        // Read's bound is its own key; MCP has its own; Edit has no result cap.
        foreach ([new Read($this->dir), $this->mcpBridge(), new Edit($this->dir)] as $tool) {
            self::assertSame($tool, $limits->applyTo($tool), $tool->name());
        }
    }

    public function testTheRebindKeepsEveryOtherField(): void
    {
        $bash = (new Bash($this->dir))->withGitGuidance(false, 'Trailer: x');
        $bound = ToolLimits::fromConfig([ToolLimits::OUTPUT_CAP_KEY => 8192])->applyTo($bash);

        foreach (get_object_vars($this->fields($bash)) as $name => $value) {
            if ($name !== 'maxOutputBytes') {
                self::assertSame($value, $this->field($bound, $name), $name);
            }
        }
    }

    public function testTheMcpCapIsItsOwnKey(): void
    {
        $bridge = $this->mcpBridge();

        self::assertSame($bridge, ToolLimits::fromConfig([ToolLimits::OUTPUT_CAP_KEY => 8192])->applyTo($bridge));
        self::assertSame(
            16384,
            $this->field(ToolLimits::fromConfig([ToolLimits::MCP_RESULT_CAP_KEY => 16384])->applyTo($bridge), 'maxOutputBytes'),
        );
    }

    public function testReadTakesItsBoundAndPageAndPagesByThem(): void
    {
        file_put_contents($this->dir . '/work/long.txt', implode("\n", array_map(static fn (int $i): string => "line {$i}", range(1, 50))) . "\n");
        $read = ToolLimits::fromConfig([ToolLimits::READ_PAGE_LINES_KEY => 10, ToolLimits::READ_PAGE_BYTES_KEY => 2048])
            ->applyTo(new Read($this->dir . '/work'));

        self::assertInstanceOf(Read::class, $read);
        self::assertSame(Read::DEFAULT_MAX_BYTES, $this->field($read, 'maxBytes'), 'an unset bound is kept');
        self::assertStringContainsString('at most 10 lines and 2,048 bytes', $read->description());
        self::assertStringContainsString('(default 10)', $read->inputSchema()['properties']['limit']['description']);

        $page = $read->execute(['file_path' => $this->dir . '/work/long.txt', 'description' => 'page']);
        self::assertFalse($page->isError(), $page->content());
        self::assertStringContainsString('10: line 10', $page->content());
        self::assertStringNotContainsString('11: line 11', $page->content());
        self::assertStringContainsString('offset=11', $page->content());

        $bounded = ToolLimits::fromConfig([ToolLimits::READ_MAX_BYTES_KEY => 4096])->applyTo(new Read());
        self::assertSame(4096, $this->field($bounded, 'maxBytes'));
    }

    public function testGlobStopsAtTheConfiguredCount(): void
    {
        for ($i = 0; $i < 25; $i++) {
            touch(sprintf('%s/work/f%02d.txt', $this->dir, $i));
        }
        $glob = ToolLimits::fromConfig([ToolLimits::GLOB_MAX_MATCHES_KEY => 10])->applyTo(new Glob($this->dir . '/work'));

        self::assertSame(10, $this->field($glob, 'maxMatches'));
        $result = $glob->execute(['pattern' => '*.txt', 'description' => 'list']);
        self::assertSame(10, substr_count($result->content(), '.txt'), $result->content());
    }

    public function testWebFetchTakesItsTimeoutAndMemoryBound(): void
    {
        $fetch = ToolLimits::fromConfig([ToolLimits::WEB_FETCH_TIMEOUT_KEY => 5, ToolLimits::WEB_FETCH_MAX_BYTES_KEY => 65536])
            ->applyTo(new WebFetch(maxOutputBytes: 4096, saveOverflow: false));

        self::assertSame(5, $this->field($fetch, 'timeoutSeconds'));
        self::assertSame(65536, $this->field($fetch, 'maxWireBytes'));
        self::assertSame(4096, $this->field($fetch, 'maxOutputBytes'), 'the result cap is its own key');
        self::assertFalse($this->field($fetch, 'saveOverflow'));
    }

    public function testTheWithersRefuseABoundThatWouldMeanUnbounded(): void
    {
        foreach ([
            static fn () => (new Read())->withReadLimits(pageLines: 0),
            static fn () => (new Glob())->withMaxMatches(0),
            static fn () => (new WebFetch())->withFetchLimits(timeoutSeconds: 0),
        ] as $wither) {
            try {
                $wither();
                self::fail('a bound of 0 was accepted');
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testWebSearchReadsItsLimitsAtConstructionAndAnArgumentWins(): void
    {
        Bootstrap::writeUserConfig([ToolLimits::WEB_SEARCH_MAX_RESULTS_KEY => 3, ToolLimits::WEB_SEARCH_TIMEOUT_KEY => 7]);

        self::assertSame(3, $this->field(new WebSearch(), 'maxResults'));
        self::assertSame(7, $this->field(new WebSearch(), 'timeout'));
        self::assertSame(20, $this->field(new WebSearch(maxResults: 20), 'maxResults'));
        self::assertSame(7, $this->field(new WebSearch(maxResults: 20), 'timeout'));
    }

    public function testTheProcessWaitBoundsAreReadThroughTheMergedConfig(): void
    {
        self::assertNull(ToolLimits::current()->seconds(ToolLimits::INTERACTIVE_IDLE_KEY));

        Bootstrap::writeUserConfig([ToolLimits::INTERACTIVE_IDLE_KEY => 1.5, ToolLimits::PARALLEL_TIMEOUT_KEY => 90]);

        self::assertSame(1.5, ToolLimits::current()->seconds(ToolLimits::INTERACTIVE_IDLE_KEY));
        self::assertSame(90, ToolLimits::current()->int(ToolLimits::PARALLEL_TIMEOUT_KEY));
    }

    /**
     * The grep deadline (ISS-061) obeys the parsing law like every other key:
     * only a whole number its own schema accepts is honoured; anything else
     * leaves the tool at its shipped bound.
     */
    public function testTheGrepDeadlineIsHonouredOnlyWhenTheSchemaAcceptsIt(): void
    {
        self::assertSame(5, ToolLimits::fromConfig([ToolLimits::GREP_TIMEOUT_KEY => 5])->int(ToolLimits::GREP_TIMEOUT_KEY));
        self::assertSame(2.0, ToolLimits::fromConfig([ToolLimits::GREP_TIMEOUT_KEY => 2.0])->seconds(ToolLimits::GREP_TIMEOUT_KEY));

        foreach ([0, -1, 3601, 1.5, '60', true, [5]] as $rejected) {
            self::assertNull(
                ToolLimits::fromConfig([ToolLimits::GREP_TIMEOUT_KEY => $rejected])->seconds(ToolLimits::GREP_TIMEOUT_KEY),
                is_scalar($rejected) ? var_export($rejected, true) : 'a list',
            );
        }
    }

    /** The idle ceiling really is the setting: a silent program ends at 1 s, not the shipped 8. */
    public function testAnInteractiveRunEndsAtTheConfiguredIdleCeiling(): void
    {
        if (!ProcessContainment::interactiveAvailable()) {
            self::markTestSkipped('no pty mechanism on this host');
        }

        Bootstrap::writeUserConfig([ToolLimits::INTERACTIVE_IDLE_KEY => 1]);

        $started = microtime(true);
        $result = (new Bash($this->dir))->execute([
            'command' => 'sleep 30',
            'description' => 'Wait silently',
            'interactive' => true,
            'timeout' => 60,
        ]);
        $elapsed = microtime(true) - $started;

        self::assertTrue($result->isError(), $result->content());
        self::assertLessThan(6.0, $elapsed, 'the run outlived a 1-second idle ceiling');
    }

    /**
     * The nested-instruction cap (N-P4c remainder) is the setting: the same
     * rule book comes back at the shipped 16 KiB without it and at the
     * configured 2 KiB with it, through Edit and Write alike.
     */
    public function testTheNestedInstructionCapIsTheSetting(): void
    {
        mkdir($this->dir . '/work/sub', 0700, true);
        file_put_contents(
            $this->dir . '/work/sub/CLAUDE.md',
            "# BIG-RULE\n" . str_repeat("RULE: a long instruction line that keeps going.\n", 800),
        );

        $run = function (string $name): array {
            file_put_contents($this->dir . '/work/sub/' . $name . '.php', "<?php\n// original\n");
            $loader = new InstructionFileLoader($this->dir . '/work');

            return [
                'Edit' => (new Edit($this->dir . '/work', instructionLoader: $loader))->execute([
                    'file_path' => $this->dir . '/work/sub/' . $name . '.php',
                    'old_string' => '// original',
                    'new_string' => '// replaced',
                ])->content(),
                'Write' => (new Write($this->dir . '/work', instructionLoader: new InstructionFileLoader($this->dir . '/work')))->execute([
                    'file_path' => $this->dir . '/work/sub/' . $name . '-new.php',
                    'content' => "<?php\n",
                ])->content(),
            ];
        };

        foreach ($run('shipped') as $tool => $content) {
            self::assertGreaterThan(8192, strlen($content), "{$tool} keeps the shipped 16 KiB of rules");
            self::assertLessThanOrEqual(16384 + 256, strlen($content), $tool);
        }

        Bootstrap::writeUserConfig([ToolLimits::INSTRUCTION_CAP_KEY => 2048]);

        foreach ($run('configured') as $tool => $content) {
            self::assertLessThanOrEqual(2048 + 256, strlen($content), "{$tool} must clip to the configured cap");
            self::assertStringContainsString('instructions truncated:', $content, $tool);
            self::assertStringContainsString('BIG-RULE', $content, "{$tool} still names the rule book");
        }
    }

    /**
     * The spill bounds (N-P4c remainder) are read through the merged config:
     * the floor decides whether a cut Grep result is saved at all, and the
     * capture bound how much of a Bash command's output the saved file holds.
     */
    public function testTheSpillBoundsAreTheSettings(): void
    {
        ToolOutputSpill::useDirectoryForTesting($this->dir . '/spill');
        try {
            self::assertSame(ToolOutputSpill::MIN_CAP_BYTES, ToolOutputSpill::minCapBytes());
            self::assertSame(ToolOutputSpill::CAPTURE_BYTES, ToolOutputSpill::captureBytes());

            $lines = [];
            for ($i = 1; $i <= 3000; $i++) {
                $lines[] = 'needle ' . $i . ' ' . str_repeat('x', 20);
            }
            file_put_contents($this->dir . '/work/hits.txt', implode("\n", $lines) . "\n");
            $grep = fn (): string => (new Grep($this->dir . '/work', 10000))->execute(['pattern' => 'needle', 'path' => '.'])->content();
            $bash = fn (): string => (new Bash($this->dir . '/work'))->execute([
                'command' => 'head -c 300000 /dev/zero | tr "\\0" "y" | fold -w 99',
                'description' => 'Print a lot',
            ])->content();

            self::assertStringContainsString('[saved: the ', $grep(), 'a 10,000-byte cap is over the shipped 8 KiB floor');
            self::assertMatchesRegularExpression('/\[saved: the 30\d{4} bytes/', $bash(), 'the shipped 4 MiB capture holds all of it');

            Bootstrap::writeUserConfig([
                ToolLimits::SPILL_MIN_CAP_KEY => 20000,
                ToolLimits::SPILL_CAPTURE_BYTES_KEY => 100000,
            ]);

            self::assertSame(20000, ToolOutputSpill::minCapBytes());
            self::assertSame(100000, ToolOutputSpill::captureBytes());
            $grepped = $grep();
            self::assertStringNotContainsString('[saved: the ', $grepped, 'under the configured floor the cut is not saved');
            self::assertStringContainsString('PARTIAL', $grepped, 'and is still announced');
            $bashed = $bash();
            self::assertSame(1, preg_match('/\[saved: the (\d+) bytes .* further bytes were never captured/s', $bashed, $saved), 'the capture stopped at the configured bound');
            self::assertGreaterThan(90000, (int) $saved[1]);
            self::assertLessThanOrEqual(100000, (int) $saved[1], 'the file holds no more than the configured capture');
        } finally {
            ToolOutputSpill::useDirectoryForTesting(null);
        }
    }

    /** End to end: a saved key reaches the tool schema the provider is sent. */
    public function testASavedLimitReachesTheToolsATurnIsSent(): void
    {
        Bootstrap::writeUserConfig([ToolLimits::READ_PAGE_LINES_KEY => 123]);
        $provider = new ScriptedProvider([new CompleteResponse(content: 'ok')]);
        $read = new Read($this->dir);

        EngineBackend::new($provider, 'm')->withTools([$read])->complete([Message::user('hi')]);

        $sent = $provider->requests[0]->tools ?? [];
        self::assertCount(1, $sent);
        self::assertInstanceOf(Read::class, $sent[0]);
        self::assertStringContainsString('at most 123 lines', $sent[0]->description());
        self::assertSame(Read::PAGE_LINES, $this->field($read, 'pageLines'), 'the engine\'s own tool is untouched');
    }

    /** @return list<Tool> */
    private function tools(): array
    {
        return [
            new Bash($this->dir),
            new Grep($this->dir),
            new Glob($this->dir),
            new Read($this->dir),
            new LspTool(),
            new WebFetch(),
            new WebSearch(),
            new Edit($this->dir),
            $this->mcpBridge(),
        ];
    }

    private function mcpBridge(): McpToolBridge
    {
        return new McpToolBridge(
            new McpClient('/nonexistent/caps.json'),
            McpTool::fromArray(['name' => 'dump'], 'db'),
        );
    }

    private function field(object $object, string $name): mixed
    {
        return (new \ReflectionProperty($object, $name))->getValue($object);
    }

    private function fields(object $object): object
    {
        $fields = new \stdClass();
        foreach ((new \ReflectionObject($object))->getProperties() as $property) {
            if (!$property->isStatic()) {
                $fields->{$property->getName()} = $property->getValue($object);
            }
        }

        return $fields;
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            @unlink($path);

            return;
        }
        foreach ((array) scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
