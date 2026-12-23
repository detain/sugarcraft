<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Authorization\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SugarCraft\Core\I18n\T;
use SugarCraft\Plugins\Authorization\AccountPins;
use SugarCraft\Plugins\Authorization\Cli\AuthorizerCheckProgram;
use SugarCraft\Plugins\Tests\Support\Scratch;

final class AuthorizerCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        T::setLocale('en');
        $this->dir = Scratch::dir('check');
        Scratch::put($this->dir . '/channels.json', '{"platforms":{"msteams":{"accounts":{"default":{"tenantId":"t-1","appPassword":"hunter2"}}}}}');
        \chmod($this->dir . '/channels.json', 0600);
        $this->settings();
    }

    protected function tearDown(): void
    {
        T::setLocale('en');
        Scratch::remove($this->dir);
    }

    /** @param array<string, mixed> $change */
    private function settings(array $change = []): void
    {
        Scratch::put($this->dir . '/config.json', \json_encode(['theme' => 'dark', 'channels.msteams' => ['authorization' => $change + [
            'enabled' => true,
            'authorizer' => ['type' => 'static', 'people' => [
                ['email' => 'jane@example.com', 'account' => '42', 'label' => 'Jane', 'grants' => ['role:staff', 'perm:shell']],
                ['email' => 'joe@example.com', 'account' => '43', 'grants' => ['role:other']],
            ]],
            'profiles' => [
                'reader' => ['tools' => ['Read(/srv/project/*)', 'Grep'], 'modeCeiling' => 'default'],
                'shell' => ['tools' => ['Bash', 'Recall'], 'dmOnly' => true],
            ],
            'assign' => [['grant' => 'role:staff', 'profile' => 'reader'], ['grant' => 'perm:shell', 'profile' => 'shell']],
        ]]], \JSON_THROW_ON_ERROR));
        \chmod($this->dir . '/config.json', 0600);
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function check(string ...$arguments): array
    {
        $out = \fopen('php://memory', 'w+');
        $err = \fopen('php://memory', 'w+');
        $status = (new AuthorizerCheckProgram($out, $err))->run(['--channel=msteams', "--settings={$this->dir}/config.json", ...$arguments]);

        return [$status, (string) \stream_get_contents($out, null, 0), (string) \stream_get_contents($err, null, 0)];
    }

    public function testShowsTheProfilesAndTheMergedPolicyOfBothPlaces(): void
    {
        [$status, $out, $err] = $this->check('--email=Jane@Example.com', '--user-id=u-1');

        self::assertSame([0, ''], [$status, $err]);
        self::assertStringContainsString("Account: 42 (Jane)\nGrants: role:staff, perm:shell\n", $out);
        self::assertStringContainsString("In a direct message:\n  Profiles: reader, shell\n  tools: Read(/srv/project/*), Grep, Bash, Recall\n", $out);
        self::assertStringContainsString("In a room:\n  Profiles: reader\n  tools: Read(/srv/project/*), Grep\n", $out);
        self::assertStringEndsWith("Result: allowed\n", $out);
    }

    public function testWarnsAboutToolsThatMakeOtherLimitsPointless(): void
    {
        $this->settings(['rooms' => ['modeCeiling' => 'auto']]);
        $out = $this->check('--email=jane@example.com', '--user-id=u-1')[1];

        self::assertStringContainsString('- Bash: whoever has a shell', $out);
        self::assertStringContainsString('- Grep: not limited to a path', $out, 'Read has a path here');
        self::assertStringContainsString('- Recall: reaches other sessions', $out);
        self::assertStringContainsString('auto mode', $out);
        self::assertStringNotContainsString('can be changed too', $out);
    }

    public function testLookingChangesNothing(): void
    {
        $this->check('--email=jane@example.com', '--user-id=u-1');

        self::assertFileDoesNotExist(AccountPins::pathIn($this->dir, 'msteams'));
    }

    /** @param list<string> $arguments */
    #[DataProvider('refused')]
    public function testARefusalSaysWhy(array $arguments, string $why): void
    {
        [$status, $out] = $this->check(...$arguments);

        self::assertSame(1, $status);
        self::assertStringContainsString($why, $out);
        self::assertStringEndsWith("Result: refused\n", $out);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refused(): iterable
    {
        yield 'unknown' => [['--email=nobody@example.com', '--user-id=u-1'], 'does not know this person'];
        yield 'no profile' => [['--email=joe@example.com', '--user-id=u-1'], 'no profile applies'];
        yield 'guest' => [['--email=jane@example.com', '--user-id=u-1', '--guest'], 'guests are not allowed'];
        yield 'guest by name' => [['--email=jane@example.com', '--user-id=u-1', '--upn=jane#EXT#@example.com'], 'guests are not allowed'];
        yield 'address' => [['--email=jane', '--user-id=u-1'], 'no usable email address'];
    }

    public function testAPinnedPersonIsToldApartInBothDirectionsAndCanBeForgotten(): void
    {
        $pins = AccountPins::open(AccountPins::pathIn($this->dir, 'msteams'));
        $pins->pin('msteams', 't-1', 'u-1', '42');
        $pins->pin('msteams', 't-1', 'u-9', '99');

        self::assertSame(0, $this->check('--email=jane@example.com', '--user-id=u-1')[0]);

        [$status, $out] = $this->check('--email=jane@example.com', '--user-id=u-2');
        self::assertSame(1, $status);
        self::assertStringContainsString('tied to user u-1', $out);

        [$status, $out] = $this->check('--email=jane@example.com', '--user-id=u-9');
        self::assertSame(1, $status);
        self::assertStringContainsString('tied to account 99', $out);

        self::assertSame(1, $this->check('--forget=u-1', '--tenant=other')[0]);
        self::assertSame([0, "The pin was removed. The next message ties this user to an account again.\n", ''], $this->check('--forget=u-1'));
        self::assertSame(1, $this->check('--forget=u-1')[0]);
        self::assertNull($pins->accountOf('msteams', 't-1', 'u-1'));
        self::assertSame('99', $pins->accountOf('msteams', 't-1', 'u-9'));
    }

    public function testAPinIsFoundHoweverTheIdsAreSpelled(): void
    {
        [$tenant, $user] = ['aaaaaaaa-2222-4333-8444-555555555555', 'bbbbbbbb-2222-4333-8444-555555555555'];
        $pins = AccountPins::open(AccountPins::pathIn($this->dir, 'msteams'));
        $pins->pin('msteams', $tenant, $user, '42');
        $given = ['--email=jane@example.com', '--tenant=' . \strtoupper($tenant)];

        self::assertSame(0, $this->check('--user-id=' . \strtoupper($user), ...$given)[0]);
        self::assertStringContainsString("tied to user {$user}", $this->check('--user-id=u-2', ...$given)[1]);
        self::assertSame(0, $this->check('--forget=' . \strtoupper($user), '--tenant=' . \strtoupper($tenant))[0]);
        self::assertNull($pins->accountOf('msteams', $tenant, $user));
    }

    public function testASwitchedOffSectionIsCheckedAsIfItWereOn(): void
    {
        $this->settings(['enabled' => false]);
        [$status, $out] = $this->check('--email=jane@example.com', '--user-id=u-1');
        self::assertSame(0, $status);
        self::assertStringStartsWith('Access control is switched off', $out);

        $this->settings(['enabled' => false, 'assign' => []]);
        [$status, , $err] = $this->check('--email=jane@example.com', '--user-id=u-1');
        self::assertSame(2, $status);
        self::assertStringContainsString('authorization.assign', $err);
    }

    public function testMistakesEndWithStatusTwoAndNoValue(): void
    {
        $person = ['--email=jane@example.com', '--user-id=u-1'];
        self::assertSame(2, $this->check('--email=jane@example.com')[0]);
        self::assertSame(2, $this->check(...$person, ...['--colour=red'])[0]);
        self::assertSame(2, $this->check(...$person, ...['--guest=yes'])[0]);
        self::assertSame(2, $this->check(...$person, ...['--channel=discord'])[0], 'the same option twice');

        $this->settings(['authorizer' => ['type' => 'command', 'argv' => [$this->dir . '/hunter2']]]);
        [$status, $out, $err] = $this->check(...$person);
        self::assertSame([2, ''], [$status, $out]);
        self::assertStringContainsString('authorization.authorizer.argv[0]', $err);
        self::assertStringNotContainsString('hunter2', $err);

        if (\is_executable('/bin/false')) {
            $this->settings(['authorizer' => ['type' => 'command', 'argv' => ['/bin/false']]]);
            self::assertStringContainsString('No answer', $this->check(...$person)[2]);
        }

        $this->settings(['surprise' => 'hunter2']);
        $err = $this->check(...$person)[2];
        self::assertStringContainsString('authorization.surprise', $err);
        self::assertStringNotContainsString('hunter2', $err);

        \unlink($this->dir . '/channels.json');
        $this->settings();
        self::assertStringContainsString('No tenant id', $this->check(...$person)[2]);
        self::assertSame(0, $this->check(...$person, ...['--tenant=t-1'])[0]);

        Scratch::put($this->dir . '/config.json', '{}');
        self::assertStringContainsString('no section', $this->check(...$person)[2]);
        if (\DIRECTORY_SEPARATOR !== '\\') {
            \chmod($this->dir . '/config.json', 0666);
            self::assertStringContainsString('can be changed by other users', $this->check(...$person)[2]);
        }
    }

    public function testAKeyThatIsWrittenTwiceInTheSectionIsAMistake(): void
    {
        $person = ['--email=jane@example.com', '--user-id=u-1'];
        $file = $this->dir . '/config.json';
        $good = (string) \file_get_contents($file);
        $cases = [
            'channels.msteams.authorization.profiles.shell.dmOnly' => ['"dmOnly":true', '"dmOnly":true,"dmOnly":false'],
            'channels.msteams.authorization.assign[1].grant' => ['"grant":"perm:shell"', '"grant":"role:hunter2","grant":"perm:shell"'],
            'channels.msteams.authorization is' => ['"authorization":{', '"authorization":{"enabled":false},"authorization":{'],
            'channels.msteams is' => ['"channels.msteams":{', '"channels.msteams":{},"channels.msteams":{'],
        ];
        foreach ($cases as $path => [$search, $replace]) {
            \file_put_contents($file, \str_replace($search, $replace, $good));
            [$status, $out, $err] = $this->check(...$person);
            self::assertSame([2, ''], [$status, $out], $path);
            self::assertStringContainsString($path, $err);
            self::assertStringNotContainsString('hunter2', $err);
        }

        // The rest of the file is the host's business, however deep it goes.
        $deep = \str_repeat('[', 40) . \str_repeat(']', 40);
        \file_put_contents($file, \str_replace('"theme":"dark"', '"theme":"dark","theme":"light","deep":' . $deep, $good));
        self::assertSame(0, $this->check(...$person)[0]);
    }

    public function testAPipeInPlaceOfTheSettingsIsNotWaitedFor(): void
    {
        if (!\function_exists('posix_mkfifo')) {
            self::markTestSkipped('needs ext-posix');
        }
        \unlink($this->dir . '/config.json');
        \posix_mkfifo($this->dir . '/config.json', 0600);
        try {
            [$status, , $err] = $this->check('--email=jane@example.com', '--user-id=u-1');
        } finally {
            \unlink($this->dir . '/config.json');
        }
        self::assertSame(2, $status);
        self::assertStringContainsString('cannot be read', $err);
    }

    public function testSomebodyWithoutAProfileIsNotToldThatTheyWillBeTied(): void
    {
        self::assertStringContainsString('Pin: none yet', $this->check('--email=jane@example.com', '--user-id=u-1')[1]);
        self::assertStringNotContainsString('Pin:', $this->check('--email=joe@example.com', '--user-id=u-1')[1]);
    }

    public function testTheProgramReadsTheBotsOwnSettingsByDefaultAndSpeaksTheUsersLanguage(): void
    {
        \mkdir($this->dir . '/home');
        \mkdir($this->dir . '/home/.candy-code', 0700);
        \rename($this->dir . '/config.json', $this->dir . '/home/.candy-code/config.json');
        \rename($this->dir . '/channels.json', $this->dir . '/home/.candy-code/channels.json');

        $process = \proc_open(
            [\PHP_BINARY, \dirname(__DIR__, 3) . '/bin/authorizer-check', '--channel=msteams', '--email=jane@example.com', '--user-id=u-1'],
            [1 => ['pipe', 'w'], 2 => ['file', $this->dir . '/stderr', 'w']],
            $pipes,
            '/',
            ['HOME' => $this->dir . '/home', 'LC_ALL' => 'de_DE.UTF-8', 'PATH' => (string) \getenv('PATH')],
        );
        self::assertIsResource($process);
        $out = (string) \stream_get_contents($pipes[1]);
        self::assertSame(0, \proc_close($process), (string) \file_get_contents($this->dir . '/stderr'));
        self::assertStringEndsWith("Ergebnis: erlaubt\n", $out);
    }

    public function testEndingTheProgramEndsTheAuthorizer(): void
    {
        if (!\function_exists('pcntl_signal')) {
            self::markTestSkipped('needs ext-pcntl');
        }
        foreach ([1, 2, 15] as $signal) {
            $pids = $this->dir . "/pid-{$signal}";
            $script = Scratch::put($this->dir . '/lookup', "#!/bin/sh\necho \$\$ > '{$pids}'\nexec sleep 300\n");
            \chmod($script, 0700);
            $this->settings(['authorizer' => ['type' => 'command', 'argv' => [$script], 'timeoutSeconds' => 60]]);
            $process = \proc_open([
                \PHP_BINARY, \dirname(__DIR__, 3) . '/bin/authorizer-check', '--channel=msteams',
                '--email=jane@example.com', '--user-id=u-1', "--settings={$this->dir}/config.json",
            ], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            self::assertIsResource($process);
            self::assertTrue(self::soon(static fn (): bool => \trim((string) @\file_get_contents($pids)) !== ''));
            \proc_terminate($process, $signal);

            self::assertSame(2, \proc_close($process), "signal {$signal}");
            $pid = (int) \file_get_contents($pids);
            self::assertGreaterThan(1, $pid);
            self::assertTrue(self::soon(static fn (): bool => !\posix_kill($pid, 0)), "signal {$signal}");
        }
    }

    /** @param \Closure(): bool $done */
    private static function soon(\Closure $done): bool
    {
        for ($i = 0; $i < 7500 && !$done(); $i++) {
            \usleep(2000);
        }

        return $done();
    }

    public function testHelpNamesEveryOption(): void
    {
        [$status, $out] = $this->check('--help');

        self::assertSame(0, $status);
        foreach (['channel', 'email', 'user-id', 'tenant', 'account', 'upn', 'settings', 'forget', 'guest', 'help'] as $name) {
            self::assertStringContainsString("  --{$name} ", $out);
        }
        self::assertStringNotContainsString('check.help', $out, 'every option has its text');
    }
}
