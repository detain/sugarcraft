<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Server;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Attachments\FileMentions;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Message;
use SugarCraft\Code\Protocol\Methods\TurnMethods;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Support\TinyPng;

/**
 * `session.send`'s `images` (plan_comparison WEB-5b): the base64 paste strip
 * of the web composer, decoded at the door and attached to the prompt that
 * STARTS a turn. What is pinned: the SNIFF is the authority (a declared mime
 * is a claim; non-raster bytes — a data-URL pasted as text, a PDF — never
 * ride), the budgets bound (count at ingress, decoded bytes at the handler),
 * the busy law (while a turn runs, every delivery holds them for the settle,
 * checked the same as an idle send), and the reload
 * path (the saved row replays the snapshot exactly as the TUI's paste does).
 */
final class SendImagesTest extends TestCase
{
    private ProtocolFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = ProtocolFixture::new();
    }

    protected function tearDown(): void
    {
        $this->fixture->tearDown();
    }

    public function testAPastedImageRidesThePromptThatStartsTheTurn(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $bytes = $this->png(64);

        $answer = $client->call('session.send', [
            'sessionId' => $sessionId,
            'text' => 'what is in this screenshot?',
            'images' => [['name' => 'shot.png', 'mime' => 'image/png', 'data' => \base64_encode($bytes)]],
        ]);
        self::assertSame('started', $answer['admitted']);

        $attachments = $this->fixture->backend->userMessages[0]->attachments;
        self::assertCount(1, $attachments, 'the pasted image reaches the turn as one attachment');
        self::assertSame(AttachmentType::Image, $attachments[0]->type);
        self::assertSame($bytes, $attachments[0]->data, 'the bytes ride the wire untouched');
        self::assertSame('image/png', $attachments[0]->mimeType);
        self::assertSame('shot.png', $attachments[0]->path, 'the client name is a chip label, kept as given');

        $this->fixture->backend->settle(Message::assistant('a dialog'));
    }

    public function testTheSniffedBytesAreTheAuthority(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);

        // A GIF claiming to be a PNG: the declared mime is refused rather
        // than a provider being handed a lie for a media_type.
        $gif = 'GIF89a' . \str_repeat('x', 32);
        $mismatch = $client->request('session.send', [
            'sessionId' => $sessionId, 'text' => 'x',
            'images' => [['mime' => 'image/png', 'data' => \base64_encode($gif)]],
        ]);
        self::assertSame('image_mime_mismatch', $mismatch['error']['data']['kind']);

        // The data-URL of a pasted image is TEXT: 'data:image/png;base64,…"
        // is not strict base64, and bytes that decode to a PDF decode to no
        // raster. Both are refused at the door, neither reaches a turn.
        $notBase64 = $client->request('session.send', [
            'sessionId' => $sessionId, 'text' => 'x',
            'images' => [['mime' => 'image/png', 'data' => 'data:image/png;base64,iVBOR']],
        ]);
        self::assertSame('image_not_base64', $notBase64['error']['data']['kind']);

        $pdf = '%PDF-1.7\n%\xc7\xec\x8f\x9d\n1 0 obj';
        $notImage = $client->request('session.send', [
            'sessionId' => $sessionId, 'text' => 'x',
            'images' => [['mime' => 'image/png', 'data' => \base64_encode($pdf)]],
        ]);
        self::assertSame('image_not_decodable', $notImage['error']['data']['kind']);

        // A PNG prefix whose signature tail is damaged keeps sugar-image's
        // image/png label, but the bytes ride the wire unvalidated, so it is
        // refused here exactly as an @mention refuses it.
        $damagedPng = "\x89PNG\x00\x00\x00\x00" . \str_repeat('x', 32);
        $damaged = $client->request('session.send', [
            'sessionId' => $sessionId, 'text' => 'x',
            'images' => [['mime' => 'image/png', 'data' => \base64_encode($damagedPng)]],
        ]);
        self::assertSame('image_not_decodable', $damaged['error']['data']['kind']);

        // A whole signature over a corrupt body is refused the same way: the
        // handler checks the PNG end to end, not its first eight bytes.
        $torn = $client->request('session.send', [
            'sessionId' => $sessionId, 'text' => 'x',
            'images' => [['mime' => 'image/png', 'data' => \base64_encode(TinyPng::corruptBody())]],
        ]);
        self::assertSame('image_not_decodable', $torn['error']['data']['kind']);

        // A valid PNG too large to check in full is not damaged: it is
        // refused as too large, not as undecodable.
        $huge = $client->request('session.send', [
            'sessionId' => $sessionId, 'text' => 'x',
            'images' => [['mime' => 'image/png', 'data' => \base64_encode(TinyPng::tooLargeToCheck())]],
        ]);
        self::assertSame('image_too_large', $huge['error']['data']['kind']);

        // An unnamed PNG gets the sniffed subtype for a chip label.
        $named = $client->call('session.send', [
            'sessionId' => $sessionId, 'text' => 'and this?',
            'images' => [['mime' => 'image/webp', 'data' => \base64_encode('RIFF' . \chr(0x10) . \chr(0) . \chr(0) . \chr(0) . 'WEBPVP8 body')]],
        ]);
        self::assertSame('started', $named['admitted']);
        $this->fixture->backend->settle(Message::assistant('a photo'));
        self::assertSame('pasted-image.webp', $this->fixture->backend->userMessages[0]->attachments[0]->path);
    }

    public function testTheCountIsRefusedAtIngressAndTheBytesAtTheHandler(): void
    {
        // CWPD-1 follow-up: these are the two biggest legal-shaped frames a
        // client can dial, and the send-byte meter paces that wire (burst one
        // full transport ceiling, 8 MiB/s refill) — so this ride runs on a
        // scripted clock and advances time between the two large sends, the
        // way seconds pass for a real browser between uploads.
        $now = 0.0;
        $fixture = ProtocolFixture::new(clock: static function () use (&$now): float {
            return $now;
        });
        try {
            $client = $fixture->client();
            $sessionId = $fixture->session($client);
            $entry = ['mime' => 'image/png', 'data' => \base64_encode($this->png(8))];

            $tooMany = $client->request('session.send', [
                'sessionId' => $sessionId, 'text' => 'x',
                'images' => \array_fill(0, TurnMethods::MAX_IMAGES + 1, $entry),
            ]);
            self::assertSame(-32602, $tooMany['error']['code'] ?? null, 'a fifth image never passes the params schema');

            // Four images of 2.75 MiB each are individually under the per-image
            // ceiling and together over the 10 MiB total the send carries.
            // (This leg used to feed 3 MiB each: four of those are 16,777,264
            // base64 bytes, over the transport ceiling itself — they could only
            // reach the handler because the harness writes the dispatcher
            // directly, and the dispatcher now answers that shape the way the
            // Connection would: closed, undecoded.)
            $big = \base64_encode($this->png(2883584)); // 2.75 MiB of padding
            $overBudget = $client->request('session.send', [
                'sessionId' => $sessionId, 'text' => 'x',
                'images' => \array_fill(0, TurnMethods::MAX_IMAGES, ['mime' => 'image/png', 'data' => $big]),
            ]);
            self::assertSame('image_budget_exceeded', $overBudget['error']['data']['kind']);

            // One image over the per-image ceiling names that ceiling: the
            // ingress string cap is the exact base64 length of a full 5 MiB
            // decode, so ONE byte more still fits the wire but not the handler.
            $now += 1.0; // refill the meter past the frame's 6.99 MiB
            $single = $client->request('session.send', [
                'sessionId' => $sessionId, 'text' => 'x',
                'images' => [['mime' => 'image/png', 'data' => \base64_encode($this->png(FileMentions::IMAGE_MAX_BYTES + 1 - 8))]],
            ]);
            self::assertSame('image_too_large', $single['error']['data']['kind']);

            // The size gate runs before the sniff: an oversize PNG whose body
            // is corrupt is named too large, not undecodable, and is never
            // verified end to end only to be refused.
            $now += 1.0;
            $corrupt = "\x89PNG\r\n\x1a\n" . \str_repeat("\x00", FileMentions::IMAGE_MAX_BYTES + 1 - 8);
            $oversizeCorrupt = $client->request('session.send', [
                'sessionId' => $sessionId, 'text' => 'x',
                'images' => [['mime' => 'image/png', 'data' => \base64_encode($corrupt)]],
            ]);
            self::assertSame('image_too_large', $oversizeCorrupt['error']['data']['kind']);
        } finally {
            $fixture->tearDown();
        }
    }

    /**
     * While a turn runs, every delivery admits images: they never ride the
     * running turn, and never cancel it, but wait on the host's queued entry
     * and go out at the settle. `queue` sends its message whole.
     */
    public function testImagesQueuedWhileATurnRunsGoOutWholeAtTheSettle(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $first = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'running']);
        self::assertSame('started', $first['admitted']);
        $image = [['mime' => 'image/png', 'data' => \base64_encode($this->png(8))]];

        $queued = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'look', 'images' => $image, 'delivery' => 'queue']);
        self::assertSame('queued', $queued['admitted']);
        self::assertCount(1, $this->fixture->backend->userMessages, 'no turn of their own yet, and the running one is not cancelled');
        self::assertFalse($this->fixture->backend->cancellation()?->isCancelled() ?? true);

        $this->fixture->backend->settle(Message::assistant('done'));
        self::assertCount(2, $this->fixture->backend->userMessages, 'they go out at the settle');
        self::assertSame('look', $this->fixture->backend->userMessages[1]->content, 'with their text, as one message');
        self::assertCount(1, $this->fixture->backend->userMessages[1]->attachments);
        self::assertSame($image[0]['data'], \base64_encode($this->fixture->backend->userMessages[1]->attachments[0]->data));

        $this->fixture->backend->settle(Message::assistant('seen'));
        self::assertCount(2, $this->fixture->backend->userMessages, 'sent exactly once');
    }

    /** A `steer` or `interrupt` the turn never read goes out whole at the settle, once. */
    public function testImagesSteeredWhileATurnRunsGoOutWholeWhenTheTurnNeverReadTheText(): void
    {
        foreach (['steer', 'interrupt'] as $delivery) {
            $fixture = ProtocolFixture::new();
            try {
                $client = $fixture->client();
                $sessionId = $fixture->session($client);
                $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'running']);
                $image = [['mime' => 'image/png', 'data' => \base64_encode($this->png(8))]];

                $steered = $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'look', 'images' => $image, 'delivery' => $delivery]);
                self::assertSame('steered', $steered['admitted'], "{$delivery}: the text steers in; the running turn is not cancelled");
                self::assertCount(1, $fixture->backend->userMessages, "{$delivery}: no turn of their own yet");

                $fixture->backend->settle(Message::assistant('ended before the step boundary'));
                self::assertCount(2, $fixture->backend->userMessages, "{$delivery}: they go out at the settle");
                self::assertSame('look', $fixture->backend->userMessages[1]->content, "{$delivery}: the unread text goes with them");
                self::assertSame($image[0]['data'], \base64_encode($fixture->backend->userMessages[1]->attachments[0]->data));

                $fixture->backend->settle(Message::assistant('seen'));
                self::assertCount(2, $fixture->backend->userMessages, "{$delivery}: sent exactly once");
            } finally {
                $fixture->tearDown();
            }
        }
    }

    /** The sniff and the size ceiling hold while a turn runs, on every delivery. */
    public function testImagesSentWhileATurnRunsAreCheckedTheSameWay(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $client->call('session.send', ['sessionId' => $sessionId, 'text' => 'running']);
        $gif = 'GIF89a' . \str_repeat('x', 32);

        foreach (['queue', 'steer', 'interrupt'] as $delivery) {
            $mismatch = $client->request('session.send', [
                'sessionId' => $sessionId, 'text' => 'x', 'delivery' => $delivery,
                'images' => [['mime' => 'image/png', 'data' => \base64_encode($gif)]],
            ]);
            self::assertSame('image_mime_mismatch', $mismatch['error']['data']['kind'] ?? null, "{$delivery}: a lying mime is refused while busy");

            $huge = $client->request('session.send', [
                'sessionId' => $sessionId, 'text' => 'x', 'delivery' => $delivery,
                'images' => [['mime' => 'image/png', 'data' => \base64_encode(TinyPng::tooLargeToCheck())]],
            ]);
            self::assertSame('image_too_large', $huge['error']['data']['kind'] ?? null, "{$delivery}: an oversize image is refused while busy");
        }
        self::assertSame([], $client->call('session.queue', ['sessionId' => $sessionId])['items'], 'nothing refused was queued');
    }

    public function testACommandOrBangTakingNoImagesIsRefusedNotStripped(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $image = [['mime' => 'image/png', 'data' => \base64_encode($this->png(8))]];

        foreach (['/model sonnet', '!ls', '  /compact'] as $text) {
            $refused = $client->request('session.send', ['sessionId' => $sessionId, 'text' => $text, 'images' => $image]);
            self::assertSame('images_with_command', $refused['error']['data']['kind'], "{$text} routes ahead of the prose path; its images would vanish");
        }
    }

    public function testTheSavedRowReplaysTheImageForAReload(): void
    {
        $client = $this->fixture->client();
        $sessionId = $this->fixture->session($client);
        $bytes = $this->png(48);

        $client->call('session.send', [
            'sessionId' => $sessionId, 'text' => 'look',
            'images' => [['name' => 'shot.png', 'mime' => 'image/png', 'data' => \base64_encode($bytes)]],
        ]);
        $this->fixture->backend->settle(Message::assistant('seen'));
        $snapshot = $client->call('session.get', ['sessionId' => $sessionId]);

        $row = null;
        foreach ($snapshot['messages'] as $candidate) {
            if ($candidate['role'] === 'user') {
                $row = $candidate;
            }
        }
        self::assertNotNull($row);
        self::assertSame(\base64_encode($bytes), $row['attachments'][0]['dataBase64'], 'a reload shows the paste the live tab sent, from the same snapshot a resumed TUI session reads');
        self::assertSame('image/png', $row['attachments'][0]['mimeType']);
    }

    /** @return string a real PNG of 8 + $padding bytes, or the smallest padded one when that is less */
    private function png(int $padding): string
    {
        return TinyPng::ofSize(\max(8 + $padding, \strlen(TinyPng::BYTES) + 12));
    }
}
