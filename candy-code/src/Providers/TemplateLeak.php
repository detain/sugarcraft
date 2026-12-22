<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers;

use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Messages\ToolResultMessage;
use SugarCraft\Code\Messages\UserMessage;
use SugarCraft\Code\Tools\ToolCall;

/**
 * Cuts a reply where the model went on to write the next turn itself.
 *
 * An open-weight model served raw can write `<|im_end|>`, `<|im_start|>user`
 * and an instruction nobody gave, all inside its own reasoning or text. Read
 * as ordinary text that invented turn was stored, sent back, and believed. So
 * the reply ends where it starts: the text after it is dropped, and so is
 * every tool call begun after it.
 *
 * Only for the providers that hand such output through ({@see applies()}).
 *
 * A WRONG CUT COSTS A REAL ANSWER, a missed one is only text, so only the
 * template's own sequence counts: an end token, nothing but white space, a
 * start token and a role on a line of its own, outside code. And only while
 * nothing says that the tokens are the subject: once the request's user text
 * or a tool result holds one, or the reply has used one in any other way,
 * everything passes through.
 *
 * One instance reads one reply. Text is held back only while its last bytes
 * could still turn out to be that sequence.
 */
final class TemplateLeak
{
    private const TOKEN = '/<\|im_(start|end)\|>/';
    private const START = '<|im_start|>';
    private const ROLES = ['system', 'user', 'assistant', 'tool', 'developer'];

    /** The end of a sentence, which an end token after it does not belong to. In bytes: the text may be cut inside a character. */
    private const SENTENCE_END = '/(?:[.!?]|…|。|！|？)(?:["\')*_\]]|”|’|」)*$/D';

    /** Bytes of dropped text the log keeps. */
    private const EXCERPT_BYTES = 200;

    /** @var array{reasoning: string, content: string} text already let through */
    private array $passed = ['reasoning' => '', 'content' => ''];

    /** @var array{reasoning: string, content: string} text not decided yet */
    private array $held = ['reasoning' => '', 'content' => ''];

    /** The reply writes about the tokens: nothing is cut any more. */
    private bool $subject = false;

    private bool $cut = false;
    private string $dropped = '';
    private int $droppedCalls = 0;

    /** @var list<string> ids of the calls begun so far ('' for one without) */
    private array $begun = [];

    /** @var list<string> the same at the cut */
    private array $begunBeforeCut = [];

    /** Whether the reply makes a tool call at all. */
    private bool $calls = false;

    private function __construct()
    {
    }

    /** Whether $provider serves models whose template tokens can reach the reply. */
    public static function applies(ProviderInterface $provider): bool
    {
        return $provider instanceof SglangProvider || $provider instanceof CustomProvider;
    }

    /**
     * $chunks as $provider streamed them, ended at a leaked token. The chunks
     * after it still come through, emptied: they carry the usage, the stop
     * reason and the proof that the connection is alive.
     *
     * @param iterable<CompleteResponse> $chunks
     * @return iterable<CompleteResponse>
     */
    public static function stream(ProviderInterface $provider, CompleteRequest $request, iterable $chunks): iterable
    {
        return self::applies($provider) && !self::isSubjectOf($request) ? self::filtered($chunks) : $chunks;
    }

    /** The same for a reply that arrives whole. */
    public static function reply(ProviderInterface $provider, CompleteRequest $request, CompleteResponse $response): CompleteResponse
    {
        if (!self::applies($provider) || self::isSubjectOf($request)) {
            return $response;
        }
        $leak = new self();
        $read = $leak->read($response);
        $rest = $leak->finish();
        $leak->report();

        return $rest === null ? $read : self::with($read, [
            'content' => $read->content . $rest->content,
            'reasoning' => $rest->reasoning === null ? $read->reasoning : $read->reasoning . $rest->reasoning,
            'templateLeaked' => $rest->templateLeaked,
        ]);
    }

    /**
     * Whether the user or a tool result brought the tokens up. The model's own
     * earlier turns do not count: they may hold a leak from before this class.
     * Without the `<`, which quoted text has as `&lt;`.
     */
    private static function isSubjectOf(CompleteRequest $request): bool
    {
        foreach ($request->messages as $message) {
            if (($message instanceof UserMessage || $message instanceof ToolResultMessage) && str_contains($message->content(), '|im_')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param iterable<CompleteResponse> $chunks
     * @return \Generator<int, CompleteResponse>
     */
    private static function filtered(iterable $chunks): \Generator
    {
        $leak = new self();
        foreach ($chunks as $chunk) {
            yield $leak->read($chunk);
        }
        $rest = $leak->finish();
        if ($rest !== null) {
            yield $rest;
        }
        $leak->report();
    }

    private function read(CompleteResponse $chunk): CompleteResponse
    {
        $reasoning = $chunk->reasoning ?? '';
        $calls = $chunk->toolCalls ?? [];
        $begun = $chunk->toolCallsBegun === [] ? $this->begun : $chunk->toolCallsBegun;
        $anotherCall = $calls !== [] || $begun !== $this->begun;
        $this->calls = $this->calls || $anotherCall;
        $wasCut = $this->cut;

        // Whatever comes next on the other channel, or a call, settles what a
        // channel still holds: its text ended there.
        $content = $reasoning !== '' ? $this->settle('content') : '';
        $reasoning = $this->feed('reasoning', $reasoning);
        if ($chunk->content !== '' || $anotherCall) {
            $reasoning .= $this->settle('reasoning');
        }
        $content .= $this->feed('content', $chunk->content);
        if ($anotherCall) {
            $content .= $this->settle('content');
        }
        if ($this->cut && !$wasCut) {
            $this->begunBeforeCut = $this->begun;
        }
        $this->begun = $begun;

        if ($this->cut) {
            $kept = $this->begunEarlier($calls);
            $this->droppedCalls += \count($calls) - \count($kept);
            $calls = $kept;
        } elseif ($content === $chunk->content && $reasoning === ($chunk->reasoning ?? '')) {
            return $chunk;
        }

        return self::with($chunk, [
            'content' => $content,
            'reasoning' => $reasoning === '' ? null : $reasoning,
            'toolCalls' => $calls === [] ? null : $calls,
            'thinkingBlocks' => $wasCut ? [] : $chunk->thinkingBlocks,
            'templateLeaked' => $this->cut,
        ]);
    }

    /**
     * Those of $calls the model had begun when the invented turn started. A
     * provider hands a call on when it is complete, which is after the text
     * that followed it. In a reply that arrives whole the order is not known,
     * and none counts as earlier.
     *
     * @param list<ToolCall> $calls
     *
     * @return list<ToolCall>
     */
    private function begunEarlier(array $calls): array
    {
        if ($this->begunBeforeCut === []) {
            return [];
        }
        if ($this->begunBeforeCut === $this->begun) {
            return $calls;
        }

        return array_values(array_filter($calls, fn (ToolCall $call): bool => $call->id() !== '' && \in_array($call->id(), $this->begunBeforeCut, true)));
    }

    /** What the end of the reply releases, or null when nothing was held. */
    private function finish(): ?CompleteResponse
    {
        if ($this->held === ['reasoning' => '', 'content' => '']) {
            return null;
        }
        $reasoning = $this->settle('reasoning');
        $content = $this->settle('content');

        return new CompleteResponse(content: $content, reasoning: $reasoning === '' ? null : $reasoning, templateLeaked: $this->cut);
    }

    /** @param 'reasoning'|'content' $channel */
    private function feed(string $channel, string $delta): string
    {
        return $delta === '' ? '' : $this->advance($channel, $delta, false);
    }

    /** @param 'reasoning'|'content' $channel */
    private function settle(string $channel): string
    {
        return $this->held[$channel] === '' ? '' : $this->advance($channel, '', true);
    }

    /**
     * The part of $channel's text that is now known to be the reply's own.
     *
     * @param 'reasoning'|'content' $channel
     */
    private function advance(string $channel, string $delta, bool $ended): string
    {
        if ($this->cut) {
            $this->drop($delta);

            return '';
        }
        $text = $this->held[$channel] . $delta;
        $this->held[$channel] = '';

        if ($this->subject) {
            return $text;
        }
        if (preg_match(self::TOKEN, $text, $token, \PREG_OFFSET_CAPTURE) !== 1) {
            return $this->pass($channel, $text, $ended ? \strlen($text) : \strlen($text) - self::partialToken($text));
        }

        $at = $token[0][1];
        $after = ltrim(substr($text, $at + \strlen($token[0][0])));
        $before = $this->passed[$channel] . substr($text, 0, $at);
        $leaked = $token[1][0] === 'end' ? self::startsATurn($after, $ended) : false;
        if ($leaked === null) {
            return $this->pass($channel, $text, $at);
        }
        if ($leaked && !self::inCode($before)) {
            $this->cut = true;
            $this->drop(substr($text, $at));

            return $this->pass($channel, substr($text, 0, $at), $at);
        }
        // The end token by itself, last: the server let its own stop token
        // through. Taken off only where it cannot be the last word of a
        // sentence about it.
        if ($ended && $after === '' && $token[1][0] === 'end' && !self::inCode($before)
            && (trim($before) === '' ? $this->calls : preg_match(self::SENTENCE_END, $before) === 1)
        ) {
            return $this->pass($channel, substr($text, 0, $at), $at);
        }
        $this->subject = true;

        return $text;
    }

    /**
     * Let the first $length bytes of $text through and hold the rest.
     *
     * @param 'reasoning'|'content' $channel
     */
    private function pass(string $channel, string $text, int $length): string
    {
        $out = substr($text, 0, $length);
        $this->held[$channel] = substr($text, $length);
        $this->passed[$channel] .= $out;

        return $out;
    }

    /**
     * Whether $after, which follows an end token and white space, is the
     * template's opening of another turn, or null while more text could make
     * it one.
     */
    private static function startsATurn(string $after, bool $ended): ?bool
    {
        if (!str_starts_with($after, self::START)) {
            return !$ended && str_starts_with(self::START, $after) ? null : false;
        }
        $after = substr($after, \strlen(self::START));
        $line = strcspn($after, "\r\n");
        $role = rtrim(substr($after, 0, $line), " \t");
        if ($line < \strlen($after)) {
            return \in_array($role, self::ROLES, true);
        }
        foreach ($ended ? [] : self::ROLES as $known) {
            if (str_starts_with($known, $role)) {
                return null;
            }
        }

        return false;
    }

    /**
     * Whether text ending as $before does is inside code: a fence, which only
     * a fence of its own character and at least its length closes, an indented
     * line, an open `<pre>` or `<code>`, or a backtick span.
     */
    private static function inCode(string $before): bool
    {
        $lines = explode("\n", $before);
        $last = array_pop($lines);
        $fence = '';
        foreach ($lines as $line) {
            if ($fence !== '') {
                if (preg_match('/^[ \t>]*(`{3,}|~{3,})[ \t]*\r?$/D', $line, $match) === 1 && str_starts_with($match[1], $fence)) {
                    $fence = '';
                }
            } elseif (preg_match('/^(?:[ \t>]|[-*+][ \t]|\d+[.)][ \t])*(`{3,}(?=[^`]*$)|~{3,})/D', $line, $match) === 1) {
                $fence = $match[1];
            }
        }
        if ($fence !== '' || preg_match('/^(?: {4}| {0,3}\t)/', $last) === 1) {
            return true;
        }
        foreach (['pre', 'code'] as $tag) {
            $open = strripos($before, '<' . $tag);
            $close = strripos($before, '</' . $tag);
            if ($open !== false && ($close === false || $close < $open)) {
                return true;
            }
        }

        // A span is closed by a run of as many backticks as opened it.
        $span = 0;
        preg_match_all('/`+/', $last, $runs);
        foreach ($runs[0] as $run) {
            $span = match ($span) {
                0 => \strlen($run),
                \strlen($run) => 0,
                default => $span,
            };
        }

        return $span !== 0;
    }

    /** How many of $text's last bytes could be the start of a token. */
    private static function partialToken(string $text): int
    {
        $open = strrpos($text, '<');
        if ($open === false) {
            return 0;
        }
        $tail = substr($text, $open);

        return str_starts_with('<|im_start|>', $tail) || str_starts_with('<|im_end|>', $tail) ? \strlen($tail) : 0;
    }

    private function drop(string $text): void
    {
        $room = self::EXCERPT_BYTES - \strlen($this->dropped);
        if ($room > 0) {
            $this->dropped .= substr($text, 0, $room);
        }
    }

    private function report(): void
    {
        if (!$this->cut) {
            return;
        }
        RuntimeNoticeSink::warn(
            Lang::t('provider.template_leak.notice'),
            sprintf('(%d tool call(s) dropped with it; it began: %s)', $this->droppedCalls, mb_scrub($this->dropped, 'UTF-8')),
        );
    }

    /** @param array<string, mixed> $changes */
    private static function with(CompleteResponse $response, array $changes): CompleteResponse
    {
        return new CompleteResponse(...array_merge(get_object_vars($response), $changes));
    }
}
