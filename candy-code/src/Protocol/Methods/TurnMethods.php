<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use SugarCraft\Code\Attachment;
use SugarCraft\Code\Attachments\FileMentions;
use SugarCraft\Code\AttachmentType;
use SugarCraft\Code\Backend\QueueMode;
use SugarCraft\Code\Host\AccessRefusal;
use SugarCraft\Code\Host\ChatApproval;
use SugarCraft\Code\Host\ChatRow;
use SugarCraft\Code\Host\CutShort;
use SugarCraft\Code\Host\SessionEvent;
use SugarCraft\Code\Host\SessionHost;
use SugarCraft\Code\Host\SubmitOptions;
use SugarCraft\Code\Host\TranscriptStore;
use SugarCraft\Code\Host\TurnTicket;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\RpcError;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\ServerContext;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Session\EnhancedSessionStore;

/**
 * Prompting (Appendix O §6.3 "turn", §6.6): send, steer, interrupt, cancel,
 * and the queue behind a running turn.
 *
 * `session.send` SEPARATES ADMISSION FROM THE TRANSCRIPT. Its answer says how
 * the prompt was admitted — `started` (a new turn, with its `turnId`),
 * `queued` (behind the running turn, with the `queueId` `session.dequeue`
 * takes), `steered` (handed to the running turn at its next step, and held as
 * a follow-up so it is never lost), or `pending` (parked behind off-thread
 * work such as a forked hook) — while the prompt's own row arrives as the
 * durable `message.created` event, under its seq.
 *
 * Delivery while a turn runs: `queue` (the default), `steer`, or `interrupt`
 * (a steer that skips the running step's unstarted calls; nothing running is
 * cancelled). The server caps the turns running at once
 * (`server.maxConcurrentTurns`); a prompt that would start one more is
 * refused `busy`, retryable.
 *
 * `session.send` also carries `images` (WEB-5b): up to four pasted base64
 * rasters, sniffed at the door and attached to the prompt that STARTS a turn.
 * Sent while a turn runs, on any delivery, they wait on the host's queued
 * entry and go out at the settle: whole with their text when it was queued
 * or its steer was never read, alone under a caption when the turn read it.
 *
 * Alongside them `session.send` carries `documents` (C-WEB-4.e): up to two
 * base64 PDFs, sniffed the same way, sharing one decoded-byte budget with the
 * images. The command lane refuses them by name — `documents_with_command` —
 * and uploads re-enter the
 * model context on every later turn until the CTX-2-P1 resend fix lands, so
 * the window an uploaded document stays billable is the session, not the turn.
 */
final class TurnMethods
{
    /** A request's `delivery` => what the host does with the prompt while a turn runs (`bg.inject` takes it too). */
    public const DELIVERY = ['queue' => QueueMode::Followup, 'steer' => QueueMode::Steer, 'interrupt' => QueueMode::Interrupt];

    /** Raster kinds `session.send`'s `images` may declare; the handler re-sniffs and this list must match what {@see FileMentions::sniffImage()} recognizes. */
    public const PASTED_IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /** How many keys one `session.received` may ask about. */
    public const MAX_ASKED_KEYS = 64;

    /** How many base64 images one `session.send` may carry (WEB-5b, the composer paste strip). */
    public const MAX_IMAGES = 4;

    /** Decoded-byte ceiling across every image of one `session.send` (per image stays {@see FileMentions::IMAGE_MAX_BYTES}). */
    public const MAX_IMAGE_TOTAL_BYTES = 10 * 1024 * 1024;

    /**
     * The exact base64 length of an at-ceiling image
     * ({@see FileMentions::IMAGE_MAX_BYTES} decoded bytes, three chars per
     * four): the ingress cap and the handler's byte check then bound the
     * same size, so an oversized paste always gets the named error, never a
     * generic one. Pure-integer const arithmetic — casts are not valid in
     * constant expressions.
     */
    public const MAX_IMAGE_B64_CHARS = (FileMentions::IMAGE_MAX_BYTES + 2 - ((FileMentions::IMAGE_MAX_BYTES + 2) % 3)) / 3 * 4;

    /** Document kinds `session.send`'s `documents` may declare; the handler re-sniffs and this list must match what {@see FileMentions::sniffDocument()} recognizes. */
    public const PASTED_DOCUMENT_MIMES = ['application/pdf'];

    /** How many base64 documents one `session.send` may carry (C-WEB-4.e, the composer picker and drop strip). */
    public const MAX_DOCUMENTS = 2;

    /**
     * Decoded-byte ceiling across every image AND document of one
     * `session.send` (C-WEB-4.e). 11 MiB decoded is the largest single
     * document whose base64 (15,379,116 chars) plus a full text part (1 MiB)
     * still rides one {@see ServerConfig::MAX_CLIENT_FRAME_BYTES} frame, so
     * the biggest at-cap send always reaches the handler and gets the named
     * `attachment_budget_exceeded` there — the same law the image leg lives
     * by, where several full-size pastes can only die at the frame before it.
     * It is stricter than {@see FileMentions::DOCUMENT_MAX_BYTES}
     * on purpose: a wire document never reaches the @-mention reader's page
     * ceiling, and uploads wider than that keep the `@path` route.
     */
    public const MAX_ATTACHMENT_TOTAL_BYTES = 11 * 1024 * 1024;

    /**
     * The exact base64 length of an at-ceiling document
     * ({@see self::MAX_ATTACHMENT_TOTAL_BYTES} decoded bytes, three chars per
     * four): the ingress cap and the handler's shared budget then bound the
     * same size, mirroring {@see self::MAX_IMAGE_B64_CHARS}'s law for the
     * image leg. Pure-integer const arithmetic — casts are not valid in
     * constant expressions.
     */
    public const MAX_DOCUMENT_B64_CHARS = (self::MAX_ATTACHMENT_TOTAL_BYTES + 2 - ((self::MAX_ATTACHMENT_TOTAL_BYTES + 2) % 3)) / 3 * 4;

    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('session.send', Scope::Write, 'Send a prompt: start a turn, or queue / steer / interrupt the running one.', self::send(...), true));
        $registry->add(MethodSpec::new('session.cancel', Scope::Write, 'Cancel the running turn (hard, or soft at the next step boundary).', self::cancel(...), true));
        $registry->add(MethodSpec::new('session.received', Scope::Read, 'Which messages, by the idempotencyKey they were sent with, the session has: asked after a restart, over which a repeated key is no longer recognized.', self::received(...)));
        $registry->add(MethodSpec::new('session.queue', Scope::Read, 'The prompts queued behind the running turn.', self::queue(...)));
        $registry->add(MethodSpec::new('session.dequeue', Scope::Write, 'Remove a queued prompt.', self::dequeue(...), true));
    }

    /** @return array<string, mixed> */
    private static function send(CallContext $call, Params $params): array
    {
        if ($call->server->isDraining()) {
            throw RpcError::of(ErrorCode::Busy, 'the server is shutting down', 'draining');
        }
        $host = $call->host(SessionMethods::sessionId($params));
        $authorizationId = AuthorizationMethods::check($call, $host, $params);
        $text = $params->string('text', ServerConfig::MAX_CLIENT_MESSAGE_BYTES);
        $delivery = self::DELIVERY[$params->enum('delivery', \array_keys(self::DELIVERY), 'queue')];

        $key = $params->optionalString('idempotencyKey', 64);
        $images = self::decodeImages($params);
        $documents = self::decodeDocuments($params);
        $attachments = [...$images, ...$documents];
        if ($attachments !== []) {
            $total = 0;
            foreach ($attachments as $attachment) {
                $total += \strlen($attachment->data);
            }
            if ($total > self::MAX_ATTACHMENT_TOTAL_BYTES) {
                throw RpcError::invalidParams(\sprintf('the images and documents together exceed %d decoded bytes', self::MAX_ATTACHMENT_TOTAL_BYTES), 'attachment_budget_exceeded');
            }
        }
        // Attachments ride only a prompt that starts its turn, so while one
        // runs every delivery holds them on the host's queued entry for the
        // settle ({@see \SugarCraft\Code\Host\QueuedSubmission}): `queue`
        // sends the whole message then; `steer` and `interrupt` steer the
        // text in and send the attachments alone if the turn read it, or
        // the whole message if it never did. The running turn is never
        // cancelled for them, and the checks above apply the same on every
        // delivery, busy or idle.
        // A leading `/word` or `!cmd` is routed by the host BEFORE the prose
        // path that attaches images — a command body or a shell run has no
        // attachment leg to miss them into. Refuse loudly what would
        // otherwise drop silently.
        $lead = \ltrim($text);
        if ($images !== [] && (\str_starts_with($lead, '/') || \str_starts_with($lead, '!'))) {
            throw RpcError::invalidParams('images ride a prose prompt; a /command or !bang takes none', 'images_with_command');
        }
        if ($documents !== [] && (\str_starts_with($lead, '/') || \str_starts_with($lead, '!'))) {
            throw RpcError::invalidParams('documents ride a prose prompt; a /command or !bang takes none', 'documents_with_command');
        }

        // What a chat sends is a person's words: a notice would hide who said
        // them, and leave its mentions unjudged.
        $approval = AuthorizationMethods::approval($call, $host, $params, $authorizationId);
        $notice = $params->bool('notice') && $approval === null;
        $attachments = ChatRow::attachments($attachments, $approval);

        return self::admit($call, $host, $text, $delivery, $key, !$notice, $attachments, $notice, $approval, $authorizationId);
    }

    /**
     * Decode `session.send`'s `images` into Image attachments (WEB-5b). The
     * declared mime is a claim, never a fact: the bytes are re-sniffed
     * ({@see FileMentions::attachableImageMime()}, which also refuses a PNG
     * whose signature is damaged or whose body is corrupt or truncated) and
     * the SNIFFED type is what rides
     * the attachment, so a data-URL string, an svg, or any bytes that are not
     * a real raster image are refused at the door instead of reaching a
     * provider wire as an image block whose media_type lies. The per-field
     * text budget ({@see ServerConfig::MAX_CLIENT_MESSAGE_BYTES}) is untouched
     * by this; images carry their own decoded-byte budget, and the transport
     * frame was raised for them ({@see ServerConfig::MAX_CLIENT_FRAME_BYTES}).
     *
     * @return list<Attachment>
     *
     * @throws RpcError invalidParams on any entry that is not a real image
     */
    private static function decodeImages(Params $params): array
    {
        $raw = $params->raw('images');
        if ($raw === null) {
            return [];
        }
        if (!\is_array($raw) || !\array_is_list($raw)) {
            throw RpcError::invalidParams('images must be an array of {name?, mime, data}', 'images_not_a_list');
        }

        $attachments = [];
        $total = 0;
        foreach ($raw as $image) {
            $bytes = \is_array($image) ? \base64_decode((string) ($image['data'] ?? ''), true) : false;
            if ($bytes === false || $bytes === '') {
                throw RpcError::invalidParams('each image must carry strict base64 in data', 'image_not_base64');
            }
            // The size gate runs before the sniff: the sniff verifies a PNG end
            // to end, so an oversize image would otherwise pay that verify only
            // to be refused, and an oversize corrupt one would be misreported
            // as undecodable rather than too large.
            if (\strlen($bytes) > FileMentions::IMAGE_MAX_BYTES) {
                throw RpcError::invalidParams(\sprintf('an image is %d decoded bytes; the ceiling is %d', \strlen($bytes), FileMentions::IMAGE_MAX_BYTES), 'image_too_large');
            }
            $sniffed = FileMentions::attachableImageMime($bytes);
            if ($sniffed === null && FileMentions::isUncheckedPng($bytes)) {
                // Not damaged: over the PNG check's ceilings, so too large.
                throw RpcError::invalidParams('a png image is too large to check in full', 'image_too_large');
            }
            if ($sniffed === null) {
                throw RpcError::invalidParams('each image must carry real png/jpeg/gif/webp bytes', 'image_not_decodable');
            }
            if ($sniffed !== (string) ($image['mime'] ?? '')) {
                throw RpcError::invalidParams(\sprintf('the image declared %s but carries %s bytes', (string) ($image['mime'] ?? ''), $sniffed), 'image_mime_mismatch');
            }
            $total += \strlen($bytes);
            if ($total > self::MAX_IMAGE_TOTAL_BYTES) {
                throw RpcError::invalidParams(\sprintf('the images together exceed %d decoded bytes', self::MAX_IMAGE_TOTAL_BYTES), 'image_budget_exceeded');
            }
            // basename() only: a client-supplied name is a chip label, never a
            // path. Without one, the sniffed subtype names the paste.
            $name = \basename((string) ($image['name'] ?? ''));
            if ($name === '' || $name === '.' || $name === '..') {
                $name = 'pasted-image.' . \substr($sniffed, \strlen('image/'));
            }
            $attachments[] = new Attachment($name, AttachmentType::Image, $bytes, $sniffed);
        }

        return $attachments;
    }

    /**
     * Decode `session.send`'s `documents` into Document attachments
     * (C-WEB-4.e). The declared mime is a claim, never a fact, exactly as in
     * {@see self::decodeImages()}: the bytes are re-sniffed
     * ({@see FileMentions::sniffDocument()}) and the SNIFFED type is what
     * rides the attachment, so bytes that are not a real PDF are refused at
     * the door instead of reaching a provider wire as a document block whose
     * media_type lies. Documents share the images' decoded budget at the
     * handler (`attachment_budget_exceeded` above); the per-entry wire cap
     * ({@see self::MAX_DOCUMENT_B64_CHARS}) is the exact base64 length of the
     * whole shared budget, the largest single document that still survives a
     * frame, so a too-large lone upload names the budget rather than a
     * transport death. {@see FileMentions::DOCUMENT_MAX_BYTES} stays the
     * `@path` reader's ceiling; uploads wider than the wire budget keep that
     * route.
     *
     * @return list<Attachment>
     *
     * @throws RpcError invalidParams on any entry that is not a real document
     */
    private static function decodeDocuments(Params $params): array
    {
        $raw = $params->raw('documents');
        if ($raw === null) {
            return [];
        }
        if (!\is_array($raw) || !\array_is_list($raw)) {
            throw RpcError::invalidParams('documents must be an array of {name?, mime, data}', 'documents_not_a_list');
        }

        $attachments = [];
        foreach ($raw as $document) {
            $bytes = \is_array($document) ? \base64_decode((string) ($document['data'] ?? ''), true) : false;
            $sniffed = $bytes === false || $bytes === '' ? null : FileMentions::sniffDocument($bytes);
            if ($bytes === false || $bytes === '') {
                throw RpcError::invalidParams('each document must carry strict base64 in data', 'document_not_base64');
            }
            if ($sniffed === null) {
                throw RpcError::invalidParams('each document must carry bytes that sniff as a supported document kind', 'document_not_decodable');
            }
            if ($sniffed !== (string) ($document['mime'] ?? '')) {
                throw RpcError::invalidParams(\sprintf('the document declared %s but carries %s bytes', (string) ($document['mime'] ?? ''), $sniffed), 'document_mime_mismatch');
            }
            // basename() only: a client-supplied name is a chip label, never a
            // path. Without one, the sniffed subtype names the upload.
            $name = \basename((string) ($document['name'] ?? ''));
            if ($name === '' || $name === '.' || $name === '..') {
                $name = 'pasted-document.' . \substr($sniffed, (int) \strrpos($sniffed, '/') + 1);
            }
            $attachments[] = new Attachment($name, AttachmentType::Document, $bytes, $sniffed);
        }

        return $attachments;
    }

    /**
     * Submit $text to $host and answer how it was admitted (the shape
     * `session.send`, `command.exec` and `bg.inject` share). $resolveMentions
     * is false for text the user did not type — a background session's
     * answer, quoted — whose `@path` tokens are the model's, not a request to
     * attach a file. $attachments (WEB-5b, C-WEB-4.e) are images and
     * documents the sender pasted or picked alongside the text, already
     * decoded and sniffed by the handler; the other two callers carry none.
     * $notice says the harness wrote the text ({@see SubmitOptions}).
     *
     * @param list<Attachment> $attachments
     *
     * @return array<string, mixed>
     *
     * @throws RpcError busy past the concurrent-turn cap; conflict / refused
     */
    public static function admit(CallContext $call, SessionHost $host, string $text, QueueMode $delivery, ?string $key = null, bool $resolveMentions = true, array $attachments = [], bool $notice = false, ?ChatApproval $approval = null, ?string $authorizationId = null): array
    {
        return self::admitOn($call->server, $host, $text, $delivery, $key, $resolveMentions, $attachments, $notice, $approval, $authorizationId);
    }

    /**
     * {@see admit()} for a submission no client call carries: the server
     * handing a background session's result to a conversation's agent on its
     * own ({@see \SugarCraft\Code\Host\BackgroundEvents}).
     *
     * @param list<Attachment> $attachments
     *
     * @return array<string, mixed>
     *
     * @throws RpcError busy past the concurrent-turn cap; conflict / refused
     */
    public static function admitOn(ServerContext $server, SessionHost $host, string $text, QueueMode $delivery, ?string $key = null, bool $resolveMentions = true, array $attachments = [], bool $notice = false, ?ChatApproval $approval = null, ?string $authorizationId = null): array
    {
        $limit = $server->config()->maxConcurrentTurns;
        if (!$host->isBusy() && $server->turnsRunning() >= $limit) {
            throw RpcError::of(ErrorCode::Busy, \sprintf('%d turns are already running', $limit), 'too_many_turns', ['retryAfterMs' => 1000]);
        }

        // The submission is admitted by the host, and the host is what says so:
        // `turn.queued` / `turn.steered` ride out of the admission that decided
        // them (ccweb-parity-002), so a client that sent through this door and
        // a user who typed it in the terminal are indistinguishable on the
        // wire. All that is left here is to hand the ids back to the caller.
        $ticket = $host->submit($text, SubmitOptions::new()->withDelivery($delivery)->withIdempotencyKey($key)->withResolveMentions($resolveMentions)->withAttachments($attachments)->withNotice($notice)->withApproval($approval)->withAuthorization($authorizationId));

        return match ($ticket->admitted) {
            TurnTicket::STARTED => \array_filter([
                'admitted' => TurnTicket::STARTED,
                'turnId' => $ticket->turnId,
                'messageId' => $ticket->messageId,
            ], static fn (mixed $value): bool => $value !== null),
            TurnTicket::QUEUED => [
                'admitted' => TurnTicket::QUEUED,
                'queuePosition' => $ticket->position,
                'queueId' => (string) $ticket->queueId,
            ],
            TurnTicket::STEERED => self::steered($ticket),
            TurnTicket::PENDING => ['admitted' => TurnTicket::PENDING],
            // ISS-056: a built-in or `!bang` that ran here was admitted — it
            // simply never becomes a model turn, so it answers, not refuses.
            TurnTicket::HANDLED => ['admitted' => TurnTicket::HANDLED],
            default => throw RpcError::of(ErrorCode::Conflict, (string) ($ticket->reason ?? 'the prompt was refused'), 'refused'),
        };
    }

    /** @return array<string, mixed> */
    private static function steered(TurnTicket $ticket): array
    {
        return \array_filter([
            'admitted' => TurnTicket::STEERED,
            'turnId' => $ticket->turnId,
            'steerId' => $ticket->steerId,
            'queuePosition' => $ticket->position,
            // Held as a follow-up too: it goes out after the turn unless the
            // turn read it first, and then leaves the queue (`turn.dequeued`).
            // The host announced both frames on its way to this ticket.
            'queueId' => $ticket->queueId,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> */
    private static function cancel(CallContext $call, Params $params): array
    {
        $host = $call->host(SessionMethods::sessionId($params));
        $authorizationId = AuthorizationMethods::check($call, $host, $params);
        $turnId = $params->optionalString('turnId', 64);
        $mode = $params->enum('mode', ['hard', 'soft'], 'hard');
        $stopped = $host->stopFor($authorizationId, $turnId, $mode === 'soft', $params->bool('clearQueue'));
        if ($stopped instanceof AccessRefusal) {
            throw AuthorizationMethods::error($stopped);
        }
        if ($stopped['cleared'] > 0) {
            // In a guarded session others' messages have gone out as well, and the host knows which is which.
            $call->feed($host)->reconcileQueue($host->access()->isGuarded() ? 'sent' : 'removed');
        }

        return ['cancelled' => $stopped['cancelled'], 'mode' => $mode, 'cleared' => $stopped['cleared']];
    }

    /** @return array<string, mixed> */
    private static function queue(CallContext $call, Params $params): array
    {
        $host = $call->host(SessionMethods::sessionId($params));

        return ['items' => $call->feed($host)->queueEntries()];
    }

    /**
     * Answered from the store when the session is not open here: a client asks
     * right after a restart, and asking must not start anything.
     *
     * @return array{stored: list<string>, held: list<string>, interrupted: bool}
     */
    private static function received(CallContext $call, Params $params): array
    {
        $sessionId = SessionMethods::sessionId($params);
        $keys = \array_values(\array_unique($params->strings('keys', self::MAX_ASKED_KEYS, 64)));
        $hub = $call->server->hub();
        $host = $hub->get($sessionId);
        $store = $hub->workspace()->sessionStore;
        if ($host === null && $store?->session($sessionId) === null) {
            throw RpcError::notFound(\sprintf('no session %s', $sessionId), 'session_not_found');
        }
        $events = $store instanceof EnhancedSessionStore ? $store : null;

        return ($host?->sentUnder($keys) ?? ['stored' => $events?->receivedSends($sessionId, $keys) ?? [], 'held' => []]) + [
            'interrupted' => $host?->isBusy() !== true && $events !== null && self::interrupted($sessionId, $host, $events),
        ];
    }

    /**
     * Whether what $sessionId, which is idle here, did last was cut off. A turn
     * says when it ends, whatever ends it but the death of its process; how the
     * transcript ends tells the rest ({@see CutShort}).
     */
    private static function interrupted(string $sessionId, ?SessionHost $host, EnhancedSessionStore $store): bool
    {
        if ($host === null && CutShort::underWay($store, $sessionId)) {
            return false;
        }

        return ($store->newestSessionEvent($sessionId, [SessionEvent::TURN_STARTED, SessionEvent::TURN_COMPLETED])['type'] ?? null) === SessionEvent::TURN_STARTED
            || CutShort::ends($host?->history() ?? CutShort::named(TranscriptStore::new($store)->load($sessionId), $store, $sessionId));
    }

    /** @return array<string, mixed> */
    private static function dequeue(CallContext $call, Params $params): array
    {
        $host = $call->host(SessionMethods::sessionId($params));
        $queueId = $params->string('queueId', 32);
        if (!$call->feed($host)->dequeue($queueId)) {
            throw RpcError::notFound(\sprintf('no queued prompt %s', $queueId), 'queue_entry_not_found');
        }

        return ['dequeued' => true];
    }
}
