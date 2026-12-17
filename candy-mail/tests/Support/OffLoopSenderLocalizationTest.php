<?php

declare(strict_types=1);

namespace SugarCraft\Mail\Tests\Support;

use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use SugarCraft\Async\ChildResult;
use SugarCraft\Core\I18n\T;
use SugarCraft\Mail\Email;
use SugarCraft\Mail\Support\OffLoopSender;

/**
 * candy-mail-006: the machine states OffLoopSender::map() turns into send
 * failures (cancelled, timed out, the BAD-ENVELOPE wire sentinel, the
 * empty-stderr fallback) ride Lang::t catalog copy, not bare English
 * fragments — the CLI print seam (bin :345) and the TUI relay echo the
 * rejected message verbatim, so the localization must happen at this choke.
 * The child side of the hop is pinned end-to-end: a real worker under
 * LANG=de answers with its own localized refusal (main() pins the locale
 * before the mail-send-child dispatch and childEnvironment() forwards
 * LANG/LC_ALL/LC_CTYPE), and the parent forwards that text untranslated.
 */
final class OffLoopSenderLocalizationTest extends TestCase
{
    private string $priorLocale = 'en';

    protected function setUp(): void
    {
        $this->priorLocale = T::locale();
    }

    protected function tearDown(): void
    {
        T::setLocale($this->priorLocale);
    }

    /** Runs the private map() over a synthesized settle and returns its throw. */
    private function map(ChildResult $result): \Throwable
    {
        $method = new \ReflectionMethod(OffLoopSender::class, 'map');
        $method->setAccessible(true);
        try {
            $method->invoke(null, $result);
        } catch (\Throwable $e) {
            return $e;
        }

        $this->fail('map() settled without raising a failure');
    }

    /**
     * Launches a child (stub argv, or the real worker when null) and returns
     * the Throwable the send promise rejects with.
     *
     * @param list<string>|null $argvOverride
     */
    private function rejectWith(?array $argvOverride): \Throwable
    {
        $email   = new Email(['me@example.com'], ['you@example.com'], 'subject', 'body');
        $promise = OffLoopSender::send($email, [], null, $argvOverride);

        /** @var null|\Throwable $error */
        $error = null;
        $done  = false;
        $promise->then(
            static function () use (&$done): void {
                $done = true;
            },
            static function (\Throwable $e) use (&$error, &$done): void {
                $error = $e;
                $done  = true;
            },
        );

        $loop = Loop::get();
        $stop = $loop->addPeriodicTimer(0.01, static function () use ($loop, &$done): void {
            if ($done) {
                $loop->stop();
            }
        });
        $loop->run();
        $loop->cancelTimer($stop);

        $this->assertTrue($done, 'the send promise never settled');
        $this->assertNotNull($error, 'the send promise resolved instead of rejecting');

        return $error;
    }

    public function testTheCancelledStateThrowsTheCatalogCopyInFrench(): void
    {
        T::setLocale('fr');

        $error = $this->map(new ChildResult('', '', -1, ChildResult::CANCELLED, 0));

        $this->assertSame('Envoi annulé pendant son exécution', $error->getMessage());
    }

    public function testTheTimedOutStateThrowsTheCatalogCopyInGerman(): void
    {
        T::setLocale('de');

        $error = $this->map(new ChildResult('', '', -1, ChildResult::TIMED_OUT, 0));

        $this->assertSame('Zeitüberschreitung beim Versand vor Abschluss', $error->getMessage());
    }

    public function testTheEnvelopeSentinelIsMappedToHumanCopy(): void
    {
        T::setLocale('fr');

        $error = $this->map(new ChildResult('', "BAD-ENVELOPE\n", 1, ChildResult::EXITED, 0));

        $this->assertSame(
            'Le processus d’envoi a refusé l’enveloppe du message avant l’envoi ; rien n’a été envoyé',
            $error->getMessage(),
        );
        $this->assertStringNotContainsString('BAD-ENVELOPE', $error->getMessage());
    }

    public function testTheEmptyStderrFallbackThrowsTheCatalogCopyInSpanish(): void
    {
        T::setLocale('es');

        $error = $this->map(new ChildResult('', '', 1, ChildResult::EXITED, 0));

        $this->assertSame('El transporte de correo falló sin devolver texto de error', $error->getMessage());
    }

    public function testTheWireSentinelStaysTheMachineToken(): void
    {
        // The catalog copy may be reworded freely; the parent/child wire token
        // must never drift, or map() stops recognizing the refusal.
        $this->assertSame('BAD-ENVELOPE', OffLoopSender::ENVELOPE_REFUSAL);
    }

    public function testAChildWritingTheSentinelRejectsWithLocalizedCopyUnderAJaLocale(): void
    {
        // Stub child (argvOverride seam): the sentinel on STDERR must come
        // back as ja catalog copy, never the raw token.
        T::setLocale('ja');

        $error = $this->rejectWith([PHP_BINARY, '-r', 'fwrite(STDERR,"BAD-ENVELOPE");exit(1);']);

        $this->assertSame(
            '送信ワーカーが送信前にメッセージエンベロープを拒否しました。何も送信されていません',
            $error->getMessage(),
        );
    }

    public function testTheChildLocalizesItsOwnRefusalTextIntoTheParentSurface(): void
    {
        // End-to-end through the REAL worker: childEnvironment() forwards
        // LANG/LC_ALL/LC_CTYPE, the child's main() pins T::setLocale(T::detect())
        // before the mail-send-child dispatch, and buildTransport's refusal is
        // authored through Lang::t in the child — so the German copy crosses
        // the wire and rides the rejected message verbatim. LC_ALL must be
        // forced too: detect() consults it BEFORE LANG, and a host carrying
        // LC_ALL=en_US would otherwise keep the child English.
        $vars  = ['CANDY_MAIL_SMTP_HOST', 'RESEND_API_KEY', 'CANDY_MAIL_MAILGUN_API_KEY', 'CANDY_MAIL_MAILGUN_DOMAIN', 'LANG', 'LC_ALL', 'LC_MESSAGES'];
        $prior = [];
        foreach ($vars as $name) {
            $prior[$name] = \getenv($name);
        }
        foreach (['CANDY_MAIL_SMTP_HOST', 'RESEND_API_KEY', 'CANDY_MAIL_MAILGUN_API_KEY', 'CANDY_MAIL_MAILGUN_DOMAIN'] as $name) {
            \putenv($name);
            unset($_ENV[$name]);
        }
        \putenv('LANG=de_DE.UTF-8');
        \putenv('LC_ALL=de_DE.UTF-8');
        \putenv('LC_MESSAGES=de_DE.UTF-8');

        try {
            $error = $this->rejectWith(null);

            $this->assertStringContainsString('Kein Transport konfiguriert', $error->getMessage());
            $this->assertStringNotContainsString('No transport configured', $error->getMessage());
        } finally {
            foreach ($vars as $name) {
                if (false !== $prior[$name]) {
                    \putenv($name . '=' . $prior[$name]);
                    $_ENV[$name] = $prior[$name];
                } else {
                    \putenv($name);
                    unset($_ENV[$name]);
                }
            }
        }
    }
}
