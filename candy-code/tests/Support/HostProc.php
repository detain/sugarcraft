<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Support;

use PHPUnit\Framework\Assert;
use SugarCraft\Code\Support\PosixShellQuote;
use SugarCraft\Code\Support\WindowsShell;
use SugarCraft\Core\Util\Proc\WindowsPipes;

/**
 * Host-shaped child-process fixtures for tests that run on Linux and on
 * native Windows.
 *
 * WHY. A test that launches `bin/candy-code` (or any PHP child) as
 * `exec 'php' 'bin/candy-code' …` speaks POSIX sh: on Windows proc_open hands
 * a string command to `cmd.exe /s /c`, which has no `exec` and answers
 * "'exec' is not recognized", so the child never runs. {@see phpCommand()}
 * keeps the exact sh string on POSIX — `exec` makes the reported pid the PHP
 * process itself — and on Windows answers the argv-array form, which runs the
 * binary directly and so gives the same pid guarantee without a shell.
 *
 * Windows pipes also ignore `stream_set_blocking(false)`: a poll loop's
 * `stream_get_contents()` blocks until the child closes that pipe, so a child
 * that fills its other pipe meanwhile deadlocks and the loop's deadline never
 * runs. {@see read()} reads only what is already buffered there.
 *
 * Every method is the identity on POSIX hosts, so the Linux suite runs the
 * bytes it ran before.
 */
final class HostProc
{
    /**
     * The `stream_socket_pair()` domain a fixture can get on this host:
     * Windows PHP refuses `STREAM_PF_UNIX` pairs and builds `STREAM_PF_INET`
     * ones over loopback TCP; POSIX keeps the UNIX domain it always had.
     */
    public const SOCKET_PAIR_DOMAIN = \DIRECTORY_SEPARATOR === '\\' ? \STREAM_PF_INET : \STREAM_PF_UNIX;

    public static function windows(): bool
    {
        return \PHP_OS_FAMILY === 'Windows';
    }

    /**
     * The command that runs PHP_BINARY with $args: on POSIX the
     * `exec 'php' 'a' 'b'` sh string (with $shellPrefix, such as
     * {@see ChildOpcache::iniArgsForShell()}, spliced in verbatim after the
     * binary), on Windows the argv array ($argvPrefix in the same seat).
     *
     * @param list<string> $args
     * @param list<string> $argvPrefix the Windows spelling of $shellPrefix
     * @return string|list<string>
     */
    public static function phpCommand(array $args, string $shellPrefix = '', array $argvPrefix = []): string|array
    {
        if (self::windows()) {
            return [\PHP_BINARY, ...$argvPrefix, ...$args];
        }

        $command = 'exec ' . \escapeshellarg(\PHP_BINARY);
        if ($shellPrefix !== '') {
            $command .= ' ' . $shellPrefix;
        }
        foreach ($args as $arg) {
            $command .= ' ' . \escapeshellarg($arg);
        }

        return $command;
    }

    /**
     * The variables a Windows child cannot start without, for a test that
     * hands its child a whitelisted environment: no `SystemRoot` and Winsock,
     * the CRT and git's runtime fail, so the child dies before it reaches the
     * line under test. Empty on POSIX, where `PATH` + `HOME` is a whole world.
     *
     * @return array<string, string>
     */
    public static function baseEnv(): array
    {
        if (!self::windows()) {
            return [];
        }
        $env = [];
        foreach (['SystemRoot', 'SystemDrive', 'WINDIR', 'ComSpec', 'PATHEXT', 'TEMP', 'TMP'] as $name) {
            $value = \getenv($name);
            if (\is_string($value) && $value !== '') {
                $env[$name] = $value;
            }
        }

        return $env;
    }

    /**
     * A POSIX sh command line, made runnable by `exec()` on this host.
     *
     * POSIX: $command itself, so the Linux suite runs the bytes it ran before.
     * Windows: `exec()` hands its string to `cmd.exe`, which has no `HOME=x cmd`
     * prefix, no `timeout -s KILL`, no `env -u`, and reads `&&`/quotes its own
     * way. The sh text is written to a script and run by Git Bash (named by
     * its absolute path, never through the `.sh` file association, which opens
     * an editor), so the command keeps its POSIX meaning: the exit status,
     * stdout lines and redirects `exec()` reports are bash's. The test skips
     * on a Windows host without Git Bash.
     */
    public static function sh(string $command): string
    {
        if (!self::windows()) {
            return $command;
        }

        $bash = WindowsShell::bash();
        if ($bash === '') {
            Assert::markTestSkipped('this POSIX sh fixture needs Git Bash on Windows, and none was found');
        }

        $script = self::scratchDir() . '\\cmd-' . \bin2hex(\random_bytes(6)) . '.sh';
        \file_put_contents($script, "export PATH=\"/usr/bin:\$PATH\"\n" . $command . "\n");

        return '"' . $bash . '" "' . $script . '"';
    }

    /**
     * One argument quoted for a {@see sh()} command line: `escapeshellarg()`
     * on POSIX, and on Windows the POSIX single-quote form
     * ({@see PosixShellQuote}) instead of the cmd.exe form, which wraps in
     * double quotes and blanks `%`, `!` and `"` (`--format=%s` would reach git
     * as `--format= s`).
     */
    public static function shArg(string $argument): string
    {
        return self::windows() ? PosixShellQuote::quote($argument) : \escapeshellarg($argument);
    }

    /** A per-process directory for {@see sh()} scripts, removed at shutdown. */
    private static function scratchDir(): string
    {
        static $dir = null;
        if ($dir === null) {
            $dir = \sys_get_temp_dir() . '\\hostproc-' . \getmypid() . '-' . \bin2hex(\random_bytes(4));
            \mkdir($dir, 0o700, true);
            \register_shutdown_function(static function () use ($dir): void {
                foreach (\scandir($dir) ?: [] as $name) {
                    if ($name !== '.' && $name !== '..') {
                        @\unlink($dir . '\\' . $name);
                    }
                }
                @\rmdir($dir);
            });
        }

        return $dir;
    }

    /**
     * The path to spawn for the `#!php` fake binary at $script.
     *
     * POSIX: $script itself; the kernel reads its shebang.
     * Windows has no shebangs: an argv-form `proc_open()` of the bare file
     * fails, so a `<script>.bat` beside it runs PHP_BINARY on the script (the
     * CLI skips a leading `#!` line) and that is the path returned. A bare
     * name looked up on PATH finds the `.bat` through PATHEXT, the way a real
     * npm-installed `codex.cmd` or `claude.cmd` is found.
     */
    public static function spawnable(string $script): string
    {
        if (!self::windows()) {
            return $script;
        }

        $shim = $script . '.bat';
        \file_put_contents($shim, '@"' . \PHP_BINARY . '" "' . $script . "\" %*\r\n");

        return $shim;
    }

    /**
     * The path to spawn for the `#!/bin/sh` fixture at $script, as a program
     * name handed to proc_open's argv form.
     *
     * POSIX: $script itself; the kernel honors the shebang. Windows:
     * CreateProcess cannot start an extensionless script, so a `.bat` shim
     * beside it runs it under Git for Windows' bash.exe, with `/usr/bin` put
     * first on its PATH so the coreutils the fixture names resolve. Skips
     * where no bash.exe exists.
     */
    public static function spawnableSh(string $script): string
    {
        if (!self::windows()) {
            return $script;
        }

        $bash = WindowsShell::bash();
        if ($bash === '') {
            Assert::markTestSkipped('running a #!/bin/sh fixture on Windows needs Git for Windows\' bash.exe');
        }

        $body = (string) \file_get_contents($script);
        if (\str_starts_with($body, '#!')) {
            $body = (string) \substr($body, (int) \strpos($body . "\n", "\n") + 1);
        }
        \file_put_contents($script, "#!/bin/sh\nexport PATH=\"/usr/bin:\$PATH\"\n" . $body);
        $shim = $script . '.bat';
        \file_put_contents($shim, '@"' . $bash . '" "' . \strtr($script, '\\', '/') . "\" %*\r\n");

        return $shim;
    }

    /**
     * $directory prepended to the PATH value $path, with this host's list
     * separator (`:` on POSIX, `;` on Windows).
     */
    public static function prependPath(string $directory, string|false $path): string
    {
        return $directory . ($path !== false ? \PATH_SEPARATOR . $path : '');
    }

    /**
     * Windows only: plant an npm cmd-shim at "$path.cmd" in the shape
     * {@see \SugarCraft\Code\Support\WindowsShell::npmShimTarget()} reads (its
     * script, and a node.exe beside it), and return the shim's path. There
     * is_executable() is true only for a PE image, so a `#!/bin/sh` fixture
     * at mode 0755 is never an installed tool; npm's real artifact is this.
     */
    public static function npmShim(string $path): string
    {
        $dir = \dirname($path);
        $name = \basename($path);
        \file_put_contents($dir . '/' . $name . '.js', "// fixture\n");
        \file_put_contents($dir . '/node.exe', '');
        \file_put_contents($path . '.cmd', "@ECHO off\r\n\"%_prog%\"  \"%dp0%\\" . $name . ".js\" %*\r\n");

        return $path . '.cmd';
    }

    /**
     * Skip unless this host can make the AF_UNIX/SOCK_DGRAM pair that
     * RuntimeNoticeSink's cross-fork transport is built on. Windows PHP
     * cannot; the sink then runs its documented in-process backend (there
     * is no fork on Windows for a transport to cross).
     */
    public static function requireUnixDatagramPair(): void
    {
        $pair = @\stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_DGRAM, 0);
        if ($pair === false) {
            Assert::markTestSkipped('no AF_UNIX datagram socket pair on this host, so the notice sink has no cross-fork transport to test');
        }
        \fclose($pair[0]);
        \fclose($pair[1]);
    }

    /** The null device's path: `/dev/null`, or `NUL` on Windows. */
    public static function devNull(): string
    {
        return self::windows() ? 'NUL' : '/dev/null';
    }

    /**
     * Whatever $pipe holds right now, without waiting for more: on POSIX the
     * non-blocking `stream_get_contents()` a poll loop already did, on
     * Windows only the buffered bytes.
     *
     * @param resource $pipe
     */
    public static function read($pipe): string
    {
        if (self::windows()) {
            return WindowsPipes::readAvailable($pipe, 1 << 20);
        }

        return (string) \stream_get_contents($pipe);
    }
}
