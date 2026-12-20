<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests\Exception;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\Exception\UnsupportedPlatformException;
use SugarCraft\Pty\PtyException;

final class UnsupportedPlatformExceptionTest extends TestCase
{
    public function testExtendsPtyException(): void
    {
        $e = new UnsupportedPlatformException('POSIX only');
        $this->assertInstanceOf(PtyException::class, $e);
    }

    /**
     * Since C-TUI-6.c the POSIX message serves platforms outside BOTH
     * backends, so the detected-platform pin must use a name that appears
     * nowhere in the boilerplate — 'Windows' would stay green even if the
     * %s interpolation broke (the sentence names Windows as supported).
     */
    public function testForPosixOnlyIncludesDetectedPlatform(): void
    {
        $e = UnsupportedPlatformException::forPosixOnly('Haiku');
        $this->assertStringContainsString('Haiku', $e->getMessage());
        $this->assertStringContainsString('POSIX', $e->getMessage());
    }

    public function testForPosixOnlyStatesTheTwoShippedBackendFamilies(): void
    {
        $e = UnsupportedPlatformException::forPosixOnly('Haiku');
        $this->assertStringContainsString('ConPTY', $e->getMessage());
        $this->assertStringContainsString('ffi', $e->getMessage());
        $this->assertStringNotContainsString('sidecar', $e->getMessage(), 'ConPTY is no longer reserved for a sidecar plan');
    }

    public function testForPosixOnlyIncludesIssueTrackerUrl(): void
    {
        $e = UnsupportedPlatformException::forPosixOnly('Haiku');
        $this->assertStringContainsString('github.com', $e->getMessage());
    }

    public function testForPosixOnlyLinux(): void
    {
        $e = UnsupportedPlatformException::forPosixOnly('Linux');
        $this->assertStringContainsString('Linux', $e->getMessage());
    }

    public function testForPosixOnlyDarwin(): void
    {
        $e = UnsupportedPlatformException::forPosixOnly('Darwin');
        $this->assertStringContainsString('Darwin', $e->getMessage());
    }

    /**
     * sugar-pty-006: Solaris got its own named refusal instead of riding
     * the generic POSIX arm into a first-libc-use explosion.
     */
    public function testForSolarisUnavailableNamesThePlatformAndTheEarlyRefusal(): void
    {
        $msg = UnsupportedPlatformException::forSolarisUnavailable()->getMessage();
        $this->assertStringContainsString('Solaris', $msg);
        $this->assertStringContainsString('first libc', $msg, 'the message must state that it refuses before the deep bind');
        $this->assertStringContainsString('github.com', $msg, 'the bindings genuinely do not exist, so the tracker pointer belongs here');
        $this->assertInstanceOf(PtyException::class, UnsupportedPlatformException::forSolarisUnavailable());
    }

    /**
     * Docblock-and-message lockstep: once Solaris is refused by name, the
     * generic sentences must stop selling it as a POSIX platform.
     */
    public function testTheGenericMessagesNoLongerClaimSolarisIsPosix(): void
    {
        $this->assertStringNotContainsString(
            'Solaris',
            UnsupportedPlatformException::forPosixOnly('Haiku')->getMessage(),
            'the generic refusal must not list Solaris among the POSIX platforms',
        );
        $this->assertStringNotContainsString(
            'Solaris',
            UnsupportedPlatformException::forPosixFfiUnavailable('Windows')->getMessage(),
            'the posix-ffi pin refusal must not list Solaris among the platforms it exists on',
        );
    }

    /**
     * i18n every-or-none (sugar-pty-006): the whole refusal family speaks
     * through cataloged platform.* keys — a fresh `new self(` that does not
     * interpolate a Lang::t call goes red here before it ships an
     * untranslated operator sentence (PTY-25: these are operator-visible).
     */
    public function testEveryRefusalMessageSpeaksThroughLang(): void
    {
        $src = \file_get_contents(\dirname(__DIR__, 2) . '/src/Exception/UnsupportedPlatformException.php');
        $this->assertNotFalse($src);
        $sites = \substr_count($src, 'new self(');
        $this->assertGreaterThan(0, $sites, 'the census found no message sites at all');
        $this->assertSame(
            $sites,
            \substr_count($src, 'Lang::t('),
            'every UnsupportedPlatformException message must be built from a Lang::t platform.* key (i18n every-or-none)',
        );
    }

    public function testTheDeferredBackendFactoryIsRemoved(): void
    {
        // P1-8e: the sidecar and pecl backends were declared and never
        // built; with them gone nothing raises a "deferred backend" refusal.
        $this->assertFalse(\method_exists(UnsupportedPlatformException::class, 'forDeferredBackend'));
    }

    /**
     * The four availability reasons all reach the user through this one factory,
     * so the message carries the reason VERBATIM — a rewrite here is how "install
     * the ffi extension" turns back into "Windows is not supported".
     */
    public function testForConPtyUnavailableCarriesTheProbeReasonVerbatim(): void
    {
        $reason = 'the ffi extension is not loaded, and ConPTY is reached through FFI';
        $e = UnsupportedPlatformException::forConPtyUnavailable($reason);

        $this->assertStringContainsString($reason, $e->getMessage());
        $this->assertStringContainsString('ConPTY', $e->getMessage());
        $this->assertStringContainsString('not available', $e->getMessage());
        $this->assertInstanceOf(PtyException::class, $e);
    }

    /**
     * Each of the four shapes names a different fix, so each must survive into the
     * message intact. The pair that is easy to lose is the version one: a user on
     * 8.3 with ext-ffi present has to be told to upgrade PHP, and a user on 8.4
     * without the extension has to be told to install it.
     */
    public function testForConPtyUnavailableReasonsDistinguishTheFourCauses(): void
    {
        $reasons = [
            'this host is Linux, and ConPTY is a Windows API',
            'this PHP is 8.3.6; FFI binding to Win32 in this package requires 8.4 or newer',
            'the ffi extension is not loaded, and ConPTY is reached through FFI',
            'kernel32.dll does not export CreatePseudoConsole (...); ConPTY needs Windows 10 1809 or newer',
        ];

        $messages = [];

        foreach ($reasons as $reason) {
            $messages[] = UnsupportedPlatformException::forConPtyUnavailable($reason)->getMessage();
        }

        // Four distinct messages, each containing its own cause and not another's.
        $this->assertCount(4, \array_unique($messages));

        foreach ($reasons as $index => $reason) {
            $this->assertStringContainsString($reason, $messages[$index]);

            foreach ($reasons as $otherIndex => $other) {
                if ($otherIndex !== $index) {
                    $this->assertStringNotContainsString($other, $messages[$index]);
                }
            }
        }
    }

    public function testForConPtyUnavailablePointsAtTheHostNotTheIssueTracker(): void
    {
        // forPosixOnly() sends the reader to the tracker because the work did not
        // exist. Once the primitives exist the remaining cause is this host, and
        // sending someone to an issue tracker for a missing extension is a
        // dead end — so the two messages are deliberately different in kind.
        $e = UnsupportedPlatformException::forConPtyUnavailable('no ffi');

        $this->assertStringNotContainsString('github.com', $e->getMessage());
        $this->assertStringContainsString('SUGARCRAFT_PTY_BACKEND', $e->getMessage());
    }

    public function testForConPtyUnavailableIsCaughtByTheGenericPtyCatch(): void
    {
        $thrown = false;

        try {
            throw UnsupportedPlatformException::forConPtyUnavailable('no ffi');
        } catch (PtyException $e) {
            $thrown = true;
        }

        $this->assertTrue($thrown);
    }

    public function testCanBeCaughtAsPtyException(): void
    {
        $thrown = false;
        try {
            throw UnsupportedPlatformException::forPosixOnly('Windows');
        } catch (PtyException $e) {
            $thrown = true;
            $this->assertInstanceOf(UnsupportedPlatformException::class, $e);
        }
        $this->assertTrue($thrown);
    }

    public function testCanBeCaughtAsRuntimeException(): void
    {
        $thrown = false;
        try {
            throw UnsupportedPlatformException::forPosixOnly('Windows');
        } catch (\RuntimeException $e) {
            $thrown = true;
        }
        $this->assertTrue($thrown);
    }
}
