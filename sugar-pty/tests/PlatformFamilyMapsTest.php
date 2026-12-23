<?php

declare(strict_types=1);

namespace SugarCraft\Pty\Tests;

use PHPUnit\Framework\TestCase;
use SugarCraft\Pty\ControllingTerminal;
use SugarCraft\Pty\Libc;
use SugarCraft\Pty\PtyException;
use SugarCraft\Pty\SizeIoctl;
use SugarCraft\Pty\Support\OpenFlags;

/**
 * PTY-27: the per-family maps (soname / errno accessor / winsize /
 * TIOCSCTTY / O_NOCTTY) each carry real values for the families sugar-pty
 * claims and THROW for every family it has not validated — no more
 * ternary tails handing Solaris and unknown BSDs the Linux number.
 *
 * Linux values are runner-measured; Darwin values are runner-measured;
 * FreeBSD values are transcribed from the public `sys/sys/ttycom.h` /
 * `sys/filio.h` / `fcntl.h` encodings and remain UNEXERCISED until a BSD
 * CI seat (the refusal-to-guess half is exercised right here, on any
 * host, because the seams take the family as data).
 *
 * sugar-pty-007 re-pinned this file's BSD truth: the old pins celebrated
 * the family-wide "BSD == FreeBSD" conflation as intent. It is not.
 * Inside the BSD family the soname seam branches on `PHP_OS`
 * ({@see Libc::bsdLibraryPath()}): FreeBSD gets its candidate set,
 * OpenBSD/NetBSD/DragonFly get refusals that name THEIR system (their
 * base libc is release-versioned, so there is nothing to guess from),
 * and the errno map's `__error` is documented as FreeBSD-scoped because
 * the other three never reach a symbol binding.
 */
final class PlatformFamilyMapsTest extends TestCase
{
    public function testLinuxLegsKeepTheirMeasuredValues(): void
    {
        $this->assertSame(['set' => 0x5414, 'get' => 0x5413], SizeIoctl::requestsFor('Linux'));
        $this->assertSame(0x540E, ControllingTerminal::cttyRequestFor('Linux'));
        $this->assertSame(0o400, OpenFlags::oNoCttyFor('Linux'));
        $this->assertSame('__errno_location', Libc::errnoSymbolFor('Linux'));
        $this->assertSame(Libc::DEFAULT_LINUX, Libc::libraryPathFor('Linux'));
    }

    public function testDarwinLegsKeepTheirMeasuredValues(): void
    {
        $this->assertSame(['set' => 0x80087467, 'get' => 0x40087468], SizeIoctl::requestsFor('Darwin'));
        $this->assertSame(0x20007461, ControllingTerminal::cttyRequestFor('Darwin'));
        $this->assertSame(0x20000, OpenFlags::oNoCttyFor('Darwin'));
        $this->assertSame('__error', Libc::errnoSymbolFor('Darwin'));
        $this->assertSame(Libc::DEFAULT_DARWIN, Libc::libraryPathFor('Darwin'));
    }

    public function testFreebsdLegsCarryTheirHeaderTrueValues(): void
    {
        // The shape this row exists for: sys/sys/ttycom.h gives FreeBSD
        // the SAME winsize pair Darwin carries — _IOW('t', 103) and
        // _IOR('t', 104) — so the BSD leg must equal Darwin's numbers.
        // The 't' 105 set request (0x80087469) PTY-27 shipped is in no
        // FreeBSD header, and an undefined request answers ENOTTY, so
        // the shortcut this row used to pin would have failed every
        // FreeBSD resize (sugar-pty-040's shipped-constant leg). The
        // FreeBSD leg stays UNEXERCISED: there is no BSD CI seat.
        $freebsd = SizeIoctl::requestsFor('BSD');
        $this->assertSame(0x80087467, $freebsd['set'], 'FreeBSD TIOCSWINSZ is _IOW(t,103) per sys/sys/ttycom.h');
        $this->assertSame(0x40087468, $freebsd['get'], 'FreeBSD TIOCGWINSZ is _IOR(t,104) per sys/sys/ttycom.h');
        $this->assertSame(SizeIoctl::DARWIN_TIOCSWINSZ, $freebsd['set']);
        $this->assertSame(SizeIoctl::DARWIN_TIOCGWINSZ, $freebsd['get']);

        // TIOCSCTTY genuinely shares Darwin's number (_IO('t', 97)).
        $this->assertSame(0x20007461, ControllingTerminal::cttyRequestFor('BSD'));

        // O_NOCTTY does NOT: 0o200 there; Linux's 0o400 is O_NOFOLLOW
        // on FreeBSD, the symlink-semantics landmine sugar-pty-026 named.
        $this->assertSame(0o200, OpenFlags::oNoCttyFor('BSD'));
        $this->assertNotSame(OpenFlags::oNoCttyFor('Linux'), OpenFlags::oNoCttyFor('BSD'));

        // The family-keyed errno seam still answers 'BSD' with FreeBSD's
        // `__error` — that is the FreeBSD-scoped value, kept because
        // sugar-pty's only MAPPED BSD is FreeBSD. OpenBSD/NetBSD/DragonFly
        // (accessor `__errno`) never reach a symbol binding: the soname
        // seam below refuses them first, per-OS. sugar-pty-007 re-pinned
        // this from "the family IS FreeBSD" to "FreeBSD is the family's
        // only resolved member".
        $this->assertSame('__error', Libc::errnoSymbolFor('BSD'));
        $this->assertNotSame([], Libc::FREEBSD_LIBRARY_CANDIDATES);
    }

    public function testOtherBsdOsesAreRefusedByNameNeverFreebsdWorded(): void
    {
        // sugar-pty-007's core pin: the old code handed OpenBSD, NetBSD
        // and DragonFly the FreeBSD candidate list and a FreeBSD-worded
        // refusal ("found none of the known FreeBSD libc sonames") — a
        // clean-looking lie naming files that have never existed there.
        // Each recognized non-FreeBSD BSD must now be refused with ITS OWN
        // name and no FreeBSD soname in sight.
        foreach (['OpenBSD', 'NetBSD', 'DragonFly'] as $os) {
            try {
                Libc::bsdLibraryPath($os);
                $this->fail("{$os} must be refused by name, not resolved");
            } catch (PtyException $e) {
                $this->assertStringContainsString($os, $e->getMessage(), "{$os} refusal must name {$os}");
                $this->assertStringNotContainsString('FreeBSD', $e->getMessage(), "{$os} refusal must not be FreeBSD-worded");
                $this->assertStringNotContainsString('libc.so.8', $e->getMessage(), "{$os} refusal must not leak FreeBSD sonames");
                $this->assertStringContainsString('SUGARCRAFT_LIBC', $e->getMessage(), "{$os} refusal must point at the override escape hatch");
            }
        }

        // A host whose PHP_OS does not name a recognized BSD cannot reach
        // the FreeBSD leg either: the family/OS contradiction is refused
        // by name (this is what 'BSD' + PHP_OS='Linux' means on a Linux
        // CI box driving the seam with data).
        try {
            Libc::bsdLibraryPath('Linux');
            $this->fail('an unrecognized BSD-family PHP_OS must be refused');
        } catch (PtyException $e) {
            $this->assertStringContainsString('Linux', $e->getMessage());
            $this->assertStringContainsString('SUGARCRAFT_LIBC', $e->getMessage());
        }
    }

    public function testFreebsdSonameResolverRefusesToGuessWhenNothingExists(): void
    {
        // The FreeBSD leg, driven per-OS so the pin means what it says on
        // any host (sugar-pty-007): on a real FreeBSD CI seat a candidate
        // exists and must be returned; everywhere else the refusal is the
        // FreeBSD-worded one — and it is only ever shown on FreeBSD's own
        // route now.
        foreach (Libc::FREEBSD_LIBRARY_CANDIDATES as $candidate) {
            if (\is_file($candidate)) {
                $this->assertSame($candidate, Libc::bsdLibraryPath('FreeBSD'));

                return;
            }
        }

        $this->expectException(PtyException::class);
        $this->expectExceptionMessage('libc.so.8');
        Libc::bsdLibraryPath('FreeBSD');
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unmappedFamilies(): array
    {
        return [
            'Solaris' => ['Solaris'],
            'Windows' => ['Windows'],
            'Cygnus' => ['Cygnus'],
            'garbage' => ['not-a-family'],
        ];
    }

    /**
     * @dataProvider unmappedFamilies
     */
    public function testUnmappedFamiliesFailFastOnEverySeam(string $family): void
    {
        $seams = [
            'winsize' => static fn () => SizeIoctl::requestsFor($family),
            'ctty' => static fn () => ControllingTerminal::cttyRequestFor($family),
            'noctty' => static fn () => OpenFlags::oNoCttyFor($family),
            'errno' => static fn () => Libc::errnoSymbolFor($family),
            'soname' => static fn () => Libc::libraryPathFor($family),
        ];

        foreach ($seams as $name => $call) {
            try {
                $call();
                $this->fail("seam {$name} accepted unmapped family {$family}");
            } catch (PtyException $e) {
                $this->assertStringContainsString($family, $e->getMessage(), "{$name} refusal must name the family");
            }
        }
    }

    public function testHostAccessorsDelegateToTheMaps(): void
    {
        // The live zero-arg accessors must be exactly the host family's
        // mapped values — proof the old ternaries are gone, on any host.
        $this->assertSame(SizeIoctl::requestsFor(\PHP_OS_FAMILY)['set'], SizeIoctl::setRequest());
        $this->assertSame(SizeIoctl::requestsFor(\PHP_OS_FAMILY)['get'], SizeIoctl::getRequest());
        $this->assertSame(OpenFlags::oNoCttyFor(\PHP_OS_FAMILY), OpenFlags::oNoCtty());
        $this->assertSame(Libc::errnoSymbolFor(\PHP_OS_FAMILY), Libc::errnoSymbol());
    }
}
