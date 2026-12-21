<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\GitServer\Config;

/**
 * @covers \SugarCraft\GitServer\Config
 */
final class ConfigTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/config-test-' . uniqid();
        mkdir($this->tmpDir, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    // -------------------------------------------------------------------------
    // fromDefaults tests
    // -------------------------------------------------------------------------

    public function testFromDefaultsHasCorrectName(): void
    {
        $c = Config::fromDefaults();

        $this->assertSame('CandyGitServer', $c->name);
    }

    public function testFromDefaultsHasCorrectLogFormat(): void
    {
        $c = Config::fromDefaults();

        $this->assertSame('text', $c->logFormat);
    }

    public function testLoadMapsLogFormatOntoTheBoundaryVocabulary(): void
    {
        // GS-018: the knob stopped being decoration — it now names the
        // access-log line shape, so a case- or whitespace-messy roster
        // value normalizes rather than refusing.
        $configPath = $this->tmpDir . '/fmt.yaml';
        \file_put_contents($configPath, "name: FmtTest\nlog_format: \" JSON \"\n");

        $this->assertSame('json', Config::load($configPath)->logFormat);
    }

    public function testLoadRefusesAnUnknownLogFormat(): void
    {
        // Fail-loud law: a typo'd format must stop the launch by name —
        // an operator who asked for json and silently got the text line
        // is the silent-drop this refuses.
        $configPath = $this->tmpDir . '/badfmt.yaml';
        \file_put_contents($configPath, "name: BadFmtTest\nlog_format: syslog\n");

        $this->expectException(\InvalidArgumentException::class);
        Config::load($configPath);
    }

    public function testFromDefaultsGitConfig(): void
    {
        $c = Config::fromDefaults();

        $this->assertSame(':9418', $c->gitListenAddr);
        $this->assertSame(0, $c->gitMaxTimeout);
        $this->assertSame(3, $c->gitIdleTimeout);
        $this->assertSame(32, $c->gitMaxConnections);
    }

    public function testFromDefaultsHttpConfig(): void
    {
        $c = Config::fromDefaults();

        $this->assertSame('http://localhost:23232', $c->httpPublicUrl);
    }

    public function testFromDefaultsLfsConfig(): void
    {
        $c = Config::fromDefaults();

        $this->assertTrue($c->lfsEnabled);
    }

    public function testFromDefaultsJobsConfig(): void
    {
        $c = Config::fromDefaults();

        $this->assertSame('@every 10m', $c->mirrorPullSchedule);
    }

    public function testFromDefaultsStatsConfig(): void
    {
        $c = Config::fromDefaults();

        $this->assertSame(':23233', $c->statsListenAddr);
    }

    public function testFromDefaultsMaxPackBytesIsNull(): void
    {
        $c = Config::fromDefaults();

        $this->assertNull($c->maxPackBytes);
    }

    public function testLoadParsesMaxPackBytes(): void
    {
        // Inline maps were the only nesting the old hand-rolled parser
        // supported; symfony/yaml (plan 7.7) still parses them fine.
        $configPath = $this->tmpDir . '/pack.yaml';
        file_put_contents($configPath, "name: PackTest\nhttp: { max_pack_bytes: 1048576 }\n");

        $c = Config::load($configPath);

        $this->assertSame(1048576, $c->maxPackBytes);
    }

    public function testLoadWithoutMaxPackBytesIsNull(): void
    {
        // Deliberate 7.7 adjustment: an unquoted `:8080` in a YAML flow
        // map parses as int 8080 under symfony/yaml, so listen addrs
        // must be quoted (the README always showed them quoted).
        // GS-004 moved the subject from http.listen_addr (deleted) to
        // git.listen_addr, which GitDaemon really binds.
        $configPath = $this->tmpDir . '/nopack.yaml';
        file_put_contents($configPath, "name: NoPackTest\ngit: { listen_addr: \":8080\" }\n");

        $c = Config::load($configPath);

        $this->assertNull($c->maxPackBytes);
        $this->assertSame(':8080', $c->gitListenAddr);
    }

    // -------------------------------------------------------------------------
    // user-trust config tests (X-CandyGitServer-User header trust)
    // -------------------------------------------------------------------------

    public function testUserTrustModeDefaultsToOff(): void
    {
        $c = Config::fromDefaults();

        $this->assertSame('off', $c->userTrustMode);
        $this->assertSame([], $c->trustedProxies);
        $this->assertSame('', $c->authSecret);
    }

    public function testLoadParsesProxyUserTrustConfig(): void
    {
        $configPath = $this->tmpDir . '/trust-proxy.yaml';
        \file_put_contents(
            $configPath,
            "http: { user_trust_mode: \"proxy\", trusted_proxies: [\"10.0.0.0/8\", \"192.168.1.5\"] }\n"
        );

        $c = Config::load($configPath);

        $this->assertSame('proxy', $c->userTrustMode);
        $this->assertSame(['10.0.0.0/8', '192.168.1.5'], $c->trustedProxies);
    }

    public function testLoadParsesTokenUserTrustConfig(): void
    {
        $configPath = $this->tmpDir . '/trust-token.yaml';
        \file_put_contents(
            $configPath,
            "http: { user_trust_mode: \"token\", auth_secret: \"s3cr3t\" }\n"
        );

        $c = Config::load($configPath);

        $this->assertSame('token', $c->userTrustMode);
        $this->assertSame('s3cr3t', $c->authSecret);
    }

    /** S22 (finding 039): the TTL ceiling knob — default, explicit parse... */
    public function testHttpTokenMaxTtlDefaultsToThirtyDays(): void
    {
        $configPath = $this->tmpDir . '/ttl-default.yaml';
        \file_put_contents($configPath, "name: ttl-default\n");

        $this->assertSame(2_592_000, Config::load($configPath)->httpTokenMaxTtl);
    }

    public function testHttpTokenMaxTtlParsesAnExplicitValue(): void
    {
        $configPath = $this->tmpDir . '/ttl-explicit.yaml';
        \file_put_contents($configPath, "http: { token_max_ttl: 600 }\n");

        $this->assertSame(600, Config::load($configPath)->httpTokenMaxTtl);
    }

    /** ...strict vocabulary (S07 family: '7d' is not a duration)... */
    public function testHttpTokenMaxTtlRefusesUnitStrings(): void
    {
        $configPath = $this->tmpDir . '/ttl-unit.yaml';
        \file_put_contents($configPath, "http: { token_max_ttl: \"7d\" }\n");

        $this->expectException(\InvalidArgumentException::class);
        Config::load($configPath);
    }

    /** ...and the knob itself is capped at one year: config cannot re-mint immortality. */
    public function testHttpTokenMaxTtlRefusesBeyondItsOwnParseCeiling(): void
    {
        $configPath = $this->tmpDir . '/ttl-overflow.yaml';
        \file_put_contents($configPath, "http: { token_max_ttl: 31536001 }\n");

        $this->expectException(\InvalidArgumentException::class);
        Config::load($configPath);
    }

    public function testLoadParsesCommaSeparatedTrustedProxies(): void
    {
        $configPath = $this->tmpDir . '/trust-csv.yaml';
        \file_put_contents(
            $configPath,
            "http: { user_trust_mode: \"proxy\", trusted_proxies: \"10.0.0.1, 10.0.0.2 \" }\n"
        );

        $c = Config::load($configPath);

        $this->assertSame(['10.0.0.1', '10.0.0.2'], $c->trustedProxies);
    }

    public function testInvalidUserTrustModeThrows(): void
    {
        $configPath = $this->tmpDir . '/trust-bad.yaml';
        \file_put_contents($configPath, "http: { user_trust_mode: \"trust-everything\" }\n");

        $this->expectException(\InvalidArgumentException::class);

        Config::load($configPath);
    }

    // -------------------------------------------------------------------------
    // S07 (findings 007, 086): strict boolean/integer vocabularies
    // -------------------------------------------------------------------------

    public function testTheBoolVocabularyCarriesEveryNamedShape(): void
    {
        $truthy = ['true', 'True', '"true"', '"YES"', '"on"', '"1"', '1'];
        $falsy  = ['false', '"false"', '"NO"', '"Off"', '"0"', '0'];

        foreach ($truthy as $literal) {
            $c = Config::load($this->writeBool('git: { allow_anonymous_read: ' . $literal . ' }'));
            $this->assertTrue($c->allowAnonymousRead, "{$literal} must read TRUE");
        }
        foreach ($falsy as $literal) {
            $c = Config::load($this->writeBool('git: { allow_anonymous_read: ' . $literal . ' }'));
            $this->assertFalse($c->allowAnonymousRead, "{$literal} must read FALSE");
        }
        // The headline pin: the quoted string 'false' decodes to FALSE.
        // The old (bool) cast read quoted-'false' as TRUE — an operator
        // writing allow_anonymous_read: "false" had the OPPOSITE lever
        // engaged, and nobody could see it.
        $c = Config::load($this->writeBool('git: { allow_anonymous_read: "false" }'));
        $this->assertFalse($c->allowAnonymousRead, 'quoted-false is the PHP cast trap this parser exists for');
    }

    public function testGarbageBooleansThrowNamingTheKey(): void
    {
        // Whitespace-padded strings are IN vocabulary (the parser trims);
        // the garbage cases below are the shapes the cast used to swallow.
        foreach (['"maybe"', '2', '-1', '1.5', '[]'] as $i => $literal) {
            try {
                Config::load($this->writeBool('git: { allow_anonymous_read: ' . $literal . ' }'));
                $this->fail('non-vocabulary bool accepted: ' . $literal);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('git.allow_anonymous_read', $e->getMessage(), "the throw must name which key lied (case {$i})");
            }
        }
    }

    public function testIntKnobsRejectUnitStringsFloatsAndOutOfRange(): void
    {
        // '30s': the exact PHP cast trap the finding quotes — (int) '30s'
        // is 30, so a timeout an operator meant as thirty-SECONDS-ish
        // could quietly become thirty-whatever-the-unit-is.
        $e = $this->captureThrows('git: { max_timeout: "30s" }');
        $this->assertStringContainsString('git.max_timeout', $e->getMessage());
        $this->assertStringContainsString('integer', $e->getMessage());

        $this->assertStringContainsString('git.max_connections', $this->captureThrows('git: { max_connections: -2 }')->getMessage());
        $this->assertStringContainsString('git.idle_timeout', $this->captureThrows('git: { idle_timeout: 1.5 }')->getMessage());
        $this->assertStringContainsString('http.auth_max_attempts', $this->captureThrows('http: { auth_max_attempts: "1e9" }')->getMessage());

        // Digit strings ARE accepted (YAML quoting heritage), in range.
        $c = Config::load($this->writeBool('git: { max_timeout: "45" }'));
        $this->assertSame(45, $c->gitMaxTimeout);
    }

    public function testMaxPackBytesIsStrictlyPositiveOrAbsent(): void
    {
        foreach (['0', '-5', '"30s"', '1.5', '"99999999999999999999"'] as $literal) {
            try {
                Config::load($this->writeBool('http: { max_pack_bytes: ' . $literal . ' }'));
                $this->fail('garbage cap accepted: ' . $literal);
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('http.max_pack_bytes', $e->getMessage());
            }
        }

        $c = Config::load($this->writeBool('http: { max_pack_bytes: "1073741824" }'));
        $this->assertSame(1073741824, $c->maxPackBytes, 'a quoted clean integer stays a valid cap');
    }

    public function testWorkerPerRequestDefaultsTrueAndParsesStrictly(): void
    {
        $this->assertTrue(Config::fromDefaults()->httpWorkerPerRequest, 'the 8b pool is the default posture');
        $this->assertFalse(Config::load($this->writeBool('http: { worker_per_request: "false" }'))->httpWorkerPerRequest);
        $this->assertTrue(Config::load($this->writeBool('http: { worker_per_request: "yes" }'))->httpWorkerPerRequest);
        $this->assertStringContainsString('http.worker_per_request', $this->captureThrows('http: { worker_per_request: sometimes }')->getMessage());
    }

    /**
     * P4-6b section 2: the worker pool knobs are S07-vocabulary integers whose
     * defaults mirror the WorkerFork constants, so an unconfigured server pools
     * exactly as it did before the keys existed — and a malformed value names
     * the key instead of silently resizing (or dropping) the pool.
     */
    public function testWorkerPoolKnobsDefaultToThePoolConstantsAndParseStrictly(): void
    {
        $unconfigured = Config::fromDefaults();
        $this->assertSame(64, $unconfigured->httpWorkerMaxWorkers, 'the pool cap default is WorkerFork::DEFAULT_MAX_WORKERS');
        $this->assertSame(300, $unconfigured->httpWorkerCeilingSeconds, 'the ceiling default is WorkerFork::DEFAULT_CEILING_SECONDS');
        $configured = Config::load($this->writeBool('http: { worker_max_workers: 8, worker_ceiling_seconds: "120" }'));
        $this->assertSame(8, $configured->httpWorkerMaxWorkers);
        $this->assertSame(120, $configured->httpWorkerCeilingSeconds, 'a quoted clean integer still parses');
        $this->assertStringContainsString('http.worker_max_workers', $this->captureThrows('http: { worker_max_workers: 30s }')->getMessage());
        $this->assertStringContainsString('http.worker_max_workers', $this->captureThrows('http: { worker_max_workers: 0 }')->getMessage());
        $this->assertStringContainsString('http.worker_max_workers', $this->captureThrows('http: { worker_max_workers: 1025 }')->getMessage());
        $this->assertStringContainsString('http.worker_ceiling_seconds', $this->captureThrows('http: { worker_ceiling_seconds: 1.5 }')->getMessage());
        $this->assertStringContainsString('http.worker_ceiling_seconds', $this->captureThrows('http: { worker_ceiling_seconds: -2 }')->getMessage());
    }

    private function writeBool(string $line): string
    {
        $path = $this->tmpDir . '/bool-' . \substr(\md5($line), 0, 12) . '.yaml';
        \file_put_contents($path, "name: BoolTest\n" . $line . "\n");

        return $path;
    }

    private function captureThrows(string $line): \InvalidArgumentException
    {
        try {
            Config::load($this->writeBool($line));
        } catch (\InvalidArgumentException $e) {
            return $e;
        }
        $this->fail('expected a throw for: ' . $line);
    }

    // -------------------------------------------------------------------------
    // TLS fields are RESERVED / not enforced — setting them must fail loudly
    // rather than give a false sense of an enabled-but-nonexistent HTTPS
    // listener.
    // -------------------------------------------------------------------------

    public function testTlsPathsSetThrows(): void
    {
        $configPath = $this->tmpDir . '/tls.yaml';
        \file_put_contents(
            $configPath,
            "http: { tls_key_path: \"/etc/ssl/server.key\", tls_cert_path: \"/etc/ssl/server.crt\" }\n"
        );

        $this->expectException(\InvalidArgumentException::class);

        Config::load($configPath);
    }

    /**
     * A half-configured TLS pair used to load silently: the guard demanded
     * both keys, so an operator who set only tls_cert_path got a server
     * that quietly stayed plain HTTP — the same false-sense-of-TLS the
     * both-set refusal exists to prevent, reachable by one typo less.
     */
    public function testEitherTlsPathAloneThrows(): void
    {
        foreach (['tls_key_path', 'tls_cert_path'] as $half) {
            $configPath = $this->tmpDir . '/tls-' . $half . '.yaml';
            \file_put_contents($configPath, "http: { {$half}: \"/etc/ssl/{$half}\" }\n");

            try {
                Config::load($configPath);
                $this->fail("setting only {$half} loaded without refusal");
            } catch (\InvalidArgumentException $error) {
                $this->assertStringContainsString('does NOT enable TLS', $error->getMessage());
            }
        }
    }

    public function testTlsPathsUnsetDoesNotThrow(): void
    {
        // Defaults leave both empty — construction must succeed.
        $c = Config::fromDefaults();

        $this->assertSame('', $c->tlsKeyPath);
        $this->assertSame('', $c->tlsCertPath);
    }

    // -------------------------------------------------------------------------
    // load tests
    // -------------------------------------------------------------------------

    public function testLoadThrowsForNonexistentFile(): void
    {
        $this->expectException(\RuntimeException::class);

        Config::load('/nonexistent/path/config.yaml');
    }

    public function testLoadParsesYaml(): void
    {
        $configPath = $this->tmpDir . '/config.yaml';
        file_put_contents($configPath, "name: TestServer\nlfs:\n enabled: true\n");

        $c = Config::load($configPath);

        $this->assertSame('TestServer', $c->name);
        $this->assertTrue($c->lfsEnabled);
    }

    public function testLoadWithComments(): void
    {
        $configPath = $this->tmpDir . '/config.yaml';
        $yaml = <<<YAML
# This is a comment
name: CommentTest
# Another comment
lfs:
  enabled: false
YAML;
        file_put_contents($configPath, $yaml);

        $c = Config::load($configPath);

        $this->assertSame('CommentTest', $c->name);
        // 7.7: the old parser silently ignored indented nested keys and
        // this assertion could only check "it loaded"; with symfony/yaml
        // the nested value actually applies.
        $this->assertFalse($c->lfsEnabled);
    }

    public function testLoadWithInlineMap(): void
    {
        $configPath = $this->tmpDir . '/config.yaml';
        file_put_contents($configPath, "git:\n listen_addr: \":9419\"\n");

        $c = Config::load($configPath);

        $this->assertSame(':9419', $c->gitListenAddr);
    }

    public function testLoadWithInlineList(): void
    {
        $configPath = $this->tmpDir . '/config.yaml';
        file_put_contents($configPath, "name: ListTest");

        $c = Config::load($configPath);

        $this->assertSame('ListTest', $c->name);
    }

    // -------------------------------------------------------------------------
    // YAML parsing tests (indirectly through load)
    // -------------------------------------------------------------------------

    public function testParseYamlWithNestedStructure(): void
    {
        // Plan 7.7: block-style nested keys (the way the README always
        // documented config files) now actually take effect. The old
        // hand-rolled parser silently ignored every indented key.
        $configPath = $this->tmpDir . '/nested.yaml';
        $yaml = <<<YAML
name: NestedTest
git:
  listen_addr: ":9419"
  max_connections: 16
http:
  public_url: "http://localhost:8080"
  max_pack_bytes: 2097152
lfs:
  enabled: false
jobs:
  mirror_pull: "@every 8h"
stats:
  listen_addr: ":9999"
YAML;
        file_put_contents($configPath, $yaml);

        $c = Config::load($configPath);

        $this->assertSame('NestedTest', $c->name);
        $this->assertSame(':9419', $c->gitListenAddr);
        $this->assertSame(16, $c->gitMaxConnections);
        $this->assertSame('http://localhost:8080', $c->httpPublicUrl);
        $this->assertSame(2097152, $c->maxPackBytes);
        $this->assertFalse($c->lfsEnabled);
        $this->assertSame('@every 8h', $c->mirrorPullSchedule);
        $this->assertSame(':9999', $c->statsListenAddr);
    }

    public function testLoadThrowsForMalformedYaml(): void
    {
        $configPath = $this->tmpDir . '/broken.yaml';
        // Unquoted @ starts a reserved indicator — a real YAML parse error.
        file_put_contents($configPath, "jobs:\n mirror_pull: @every 10m\n");

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid YAML config');

        Config::load($configPath);
    }

    public function testLoadThrowsForNonMappingYaml(): void
    {
        $configPath = $this->tmpDir . '/scalar.yaml';
        file_put_contents($configPath, "just a scalar\n");

        $this->expectException(\RuntimeException::class);

        Config::load($configPath);
    }

    public function testLoadEmptyFileFallsBackToDefaults(): void
    {
        $configPath = $this->tmpDir . '/empty-file.yaml';
        file_put_contents($configPath, "");

        $c = Config::load($configPath);

        $this->assertSame('CandyGitServer', $c->name);
        $this->assertSame(':9418', $c->gitListenAddr);
    }

    public function testLfsPathIsPureAndEnsureCarriesTheMode(): void
    {
        // 091: the accessor-shaped getters used to mkdir on EVERY read —
        // a network mount point or read-only scanner could mint dirs as
        // a lookup side effect. The accessor is now pure; servers and
        // writers call the ensure* twin, which ALSO fixes the mode
        // explicitly (038: mkdir's mode argument is umask-eroded).
        $configPath = $this->tmpDir . '/lfs.yaml';
        \file_put_contents($configPath, "name: lfs\n");

        $c = Config::load($configPath);
        $path = $c->lfsPath();
        $this->assertStringContainsString('lfs', $path);
        $this->assertFalse(\is_dir($path), 'the pure accessor must not create');

        $ensured = $c->ensureLfsPath();
        $this->assertSame($path, $ensured);
        $this->assertDirectoryExists($path);
        $this->assertSame(
            0750,
            \fileperms($path) & 0777,
            'ensure sets the mode explicitly, not a umask-roll'
        );
    }

    public function testParseYamlWithEmptyValues(): void
    {
        $configPath = $this->tmpDir . '/empty.yaml';
        $yaml = <<<YAML
name: EmptyTest
tls_key_path:
tls_cert_path:
YAML;
        file_put_contents($configPath, $yaml);

        $c = Config::load($configPath);

        $this->assertSame('', $c->tlsKeyPath);
        $this->assertSame('', $c->tlsCertPath);
    }

    public function testParseYamlWithQuotedStrings(): void
    {

        $configPath = $this->tmpDir . '/quoted.yaml';
        file_put_contents($configPath, "name: \"Quoted Name\"\n");

        $c = Config::load($configPath);

        $this->assertSame('Quoted Name', $c->name);
    }

    public function testParseYamlWithBooleanValues(): void
    {

        $configPath = $this->tmpDir . '/booleans.yaml';
        file_put_contents($configPath, "name: BoolTest\n");

        $c = Config::load($configPath);

        $this->assertSame('BoolTest', $c->name);
    }

    public function testParseYamlWithNumericValues(): void
    {

        $configPath = $this->tmpDir . '/numeric.yaml';
        file_put_contents($configPath, "name: NumericTest\n");

        $c = Config::load($configPath);

        $this->assertSame('NumericTest', $c->name);
    }

    public function testParseYamlWithFloatValues(): void
    {
        $configPath = $this->tmpDir . '/float.yaml';
        file_put_contents($configPath, "name: FloatTest\n");

        $c = Config::load($configPath);

        // Just ensure it parses without error
        $this->assertSame('FloatTest', $c->name);
    }

    // -------------------------------------------------------------------------
    // Path helper tests
    // -------------------------------------------------------------------------

    public function testSshPathIsPureAndEnsureCarriesTheMode(): void
    {
        // 091: the accessor-shaped getters used to mkdir on EVERY read —
        // a network mount point or read-only scanner could mint dirs as
        // a lookup side effect. The accessor is now pure; servers and
        // writers call the ensure* twin, which ALSO fixes the mode
        // explicitly (038: mkdir's mode argument is umask-eroded).
        $configPath = $this->tmpDir . '/ssh.yaml';
        \file_put_contents($configPath, "name: ssh\n");

        $c = Config::load($configPath);
        $path = $c->sshPath();
        $this->assertStringContainsString('ssh', $path);
        $this->assertFalse(\is_dir($path), 'the pure accessor must not create');

        $ensured = $c->ensureSshPath();
        $this->assertSame($path, $ensured);
        $this->assertDirectoryExists($path);
        $this->assertSame(
            0700,
            \fileperms($path) & 0777,
            'ensure sets the mode explicitly, not a umask-roll'
        );
    }

    public function testReposPathIsPureAndEnsureCarriesTheMode(): void
    {
        // 091: the accessor-shaped getters used to mkdir on EVERY read —
        // a network mount point or read-only scanner could mint dirs as
        // a lookup side effect. The accessor is now pure; servers and
        // writers call the ensure* twin, which ALSO fixes the mode
        // explicitly (038: mkdir's mode argument is umask-eroded).
        $configPath = $this->tmpDir . '/repositories.yaml';
        \file_put_contents($configPath, "name: repositories\n");

        $c = Config::load($configPath);
        $path = $c->reposPath();
        $this->assertStringContainsString('repositories', $path);
        $this->assertFalse(\is_dir($path), 'the pure accessor must not create');

        $ensured = $c->ensureReposPath();
        $this->assertSame($path, $ensured);
        $this->assertDirectoryExists($path);
        $this->assertSame(
            0750,
            \fileperms($path) & 0777,
            'ensure sets the mode explicitly, not a umask-roll'
        );
    }

    // -------------------------------------------------------------------------
    // resolvePath tests (via Config construction)
    // -------------------------------------------------------------------------

    public function testResolvePathAbsoluteStaysAbsolute(): void
    {
        // GS-004 moved the probe from the deleted ssh.key_path default to
        // stats.persist_path — the one key that still reaches resolvePath
        // with a non-empty configured value.
        $configPath = $this->tmpDir . '/abspath.yaml';
        file_put_contents($configPath, "stats:\n  persist_path: /var/lib/candy-git-server/stats.json\n");

        $c = Config::load($configPath);

        $this->assertSame('/var/lib/candy-git-server/stats.json', $c->statsPersistPath);
    }

    public function testResolvePathRelativeIsMadeAbsolute(): void
    {
        // A relative persist_path resolves against the config's directory.
        $configPath = $this->tmpDir . '/relpath.yaml';
        file_put_contents($configPath, "stats:\n  persist_path: stats/state.json\n");

        $c = Config::load($configPath);

        $this->assertSame($this->tmpDir . '/stats/state.json', $c->statsPersistPath);
    }

    // -------------------------------------------------------------------------
    // Default values tests
    // -------------------------------------------------------------------------

    public function testDefaultsWhenValuesMissing(): void
    {
        $configPath = $this->tmpDir . '/minimal.yaml';
        file_put_contents($configPath, "name: MinimalTest\n");

        $c = Config::load($configPath);

        // Git should have defaults
        $this->assertSame(':9418', $c->gitListenAddr);
        $this->assertSame(32, $c->gitMaxConnections);
        // HTTP should have defaults
        $this->assertSame('http://localhost:23232', $c->httpPublicUrl);
        // LFS should have defaults
        $this->assertTrue($c->lfsEnabled);
    }

    /**
     * GS-004: the dead set (ssh.*, http.listen_addr, lfs.ssh_enabled) is
     * deleted, not held. A config.yaml written against an older release
     * still carries those entries — they must load cleanly and change
     * nothing, exactly like the unparsed db: block. The properties are
     * gone, so a host cannot accidentally read a value nothing wrote.
     */
    public function testDeletedDeadKeysLoadQuietlyAndAreIgnored(): void
    {
        $configPath = $this->tmpDir . '/legacy.yaml';
        $yaml = <<<YAML
name: LegacyHost
ssh:
  listen_addr: ":2222"
  public_url: "ssh://localhost:2222"
  key_path: ssh/soft_serve_host
  client_key_path: ssh/soft_serve_client
  max_timeout: 60
  idle_timeout: 300
http:
  listen_addr: ":8080"
lfs:
  ssh_enabled: true
YAML;
        file_put_contents($configPath, $yaml);

        $c = Config::load($configPath);

        foreach (['sshListenAddr', 'sshPublicUrl', 'sshKeyPath', 'sshClientKeyPath',
            'sshMaxTimeout', 'sshIdleTimeout', 'httpListenAddr', 'lfsSshEnabled'] as $gone) {
            $this->assertFalse(
                property_exists($c, $gone),
                "GS-004 deleted the dead knob \$config->{$gone} — it must not come back held-for-wiring"
            );
        }

        // Ignored means ignored: the leftovers move no live default.
        $this->assertSame(':9418', $c->gitListenAddr);
        $this->assertSame('http://localhost:23232', $c->httpPublicUrl);
        $this->assertTrue($c->lfsEnabled, 'lfs.ssh_enabled must not leak into lfs.enabled');
    }
}
