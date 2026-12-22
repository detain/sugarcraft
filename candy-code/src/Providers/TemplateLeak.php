<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers;

use SugarCraft\Code\Diagnostics\RuntimeNoticeSink;
use SugarCraft\Code\Lang;

/**
 * Cuts a reply where the model wrote its own chat-template control tokens.
 *
 * An open-weight model served raw can write `<|im_end|>`, `<|im_start|>user`
 * and an instruction nobody gave, all inside its own reasoning or text. Read
 * as ordinary text that invented turn was stored, sent back, and believed. So
 * the reply ends at the first such token: the text after it is dropped, and so
 * is every tool call that arrives after it.
 *
 * Only for the providers that hand such output through ({@see applies()}).
 *
 * A token merely mentioned is left alone, because this project's own files and
 * the talk about them contain them: one inside a code fence or a backtick
 * span, an end token with more text on its line, a start token that no role
 * line follows. In the template both are always followed by exactly those.
 *
 * One instance reads one reply. Text is held back only while its last bytes
 * could still turn out to be a control token.
 */
final class TemplateLeak
{
    private const TOKEN = '/<\|im_(start|end)\|>/';
    private const ROLES = ['system', 'user', 'assistant', 'tool', 'developer'];

    /** Bytes of dropped text the log keeps. */
    private const EXCERPT_BYTES = 200;

    /** @var array{reasoning: string, content: string} text already let through */
    private array $passed = ['reasoning' => '', 'content' => ''];

    /** @var array{reasoning: string, content: string} text not decided yet */
    private array $held = ['reasoning' => '', 'content' => ''];

    private bool $cut = false;
    private string $dropped = '';
    private int $droppedCalls = 0;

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
    public static function stream(ProviderInterface $provider, iterable $chunks): iterable
    {
        return self::applies($provider) ? self::filtered($chunks) : $chunks;
    }

    /** The same for a reply that arrives whole. */
    public static function reply(ProviderInterface $provider, CompleteResponse $response): CompleteResponse
    {
        if (!self::applies($provider)) {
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
        $wasCut = $this->cut;

        // Whatever comes next on the other channel, or a call, settles what a
        // channel still holds: its text ended there.
        $content = $reasoning !== '' ? $this->settle('content') : '';
        $reasoning = $this->feed('reasoning', $reasoning);
        if ($chunk->content !== '' || $calls !== []) {
            $reasoning .= $this->settle('reasoning');
        }
        $content .= $this->feed('content', $chunk->content);
        if ($calls !== []) {
            $content .= $this->settle('content');
        }

        if ($this->cut) {
            $this->droppedCalls += \count($calls);
        } elseif ($content === $chunk->content && $reasoning === ($chunk->reasoning ?? '')) {
            return $chunk;
        }

        return self::with($chunk, [
            'content' => $content,
            'reasoning' => $reasoning === '' ? null : $reasoning,
            'toolCalls' => $this->cut ? null : $chunk->toolCalls,
            'thinkingBlocks' => $wasCut ? [] : $chunk->thinkingBlocks,
            'templateLeaked' => $this->cut,
        ]);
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

        $from = 0;
        while (preg_match(self::TOKEN, $text, $token, \PREG_OFFSET_CAPTURE, $from) === 1) {
            $at = $token[0][1];
            $from = $at + \strlen($token[0][0]);
            $leaked = self::leaked($token[1][0], substr($text, $from), $ended);
            if ($leaked === false || self::inCode($this->passed[$channel] . substr($text, 0, $at))) {
                continue;
            }
            if ($leaked === null) {
                return $this->pass($channel, $text, $at);
            }
            $this->cut = true;
            $this->drop(substr($text, $at));

            return $this->pass($channel, substr($text, 0, $at), $at);
        }

        return $this->pass($channel, $text, $ended ? \strlen($text) : \strlen($text) - self::partialToken($text));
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
     * Whether a token followed by $after is the template's own use of it, or
     * null while more text could decide it.
     */
    private static function leaked(string $kind, string $after, bool $ended): ?bool
    {
        if ($kind === 'end') {
            $after = ltrim($after, " \t\r");
            if ($after === '') {
                return $ended ? true : null;
            }
            if ($after[0] === "\n" || str_starts_with($after, '<|im_')) {
                return true;
            }

            return !$ended && str_starts_with('<|im_', $after) ? null : false;
        }

        $line = strcspn($after, "\r\n");
        $role = rtrim(substr($after, 0, $line), " \t");
        if ($line < \strlen($after) || $ended) {
            return $role === '' || \in_array($role, self::ROLES, true);
        }
        foreach (self::ROLES as $known) {
            if (str_starts_with($known, $role)) {
                return null;
            }
        }

        return false;
    }

    /** Whether text ending as $before does is inside a code fence or a backtick span. */
    private static function inCode(string $before): bool
    {
        if (preg_match_all('/^[ \t>]*(?:```|~~~)/m', $before) % 2 === 1) {
            return true;
        }
        $lineStart = strrpos($before, "\n");

        return substr_count($lineStart === false ? $before : substr($before, $lineStart), '`') % 2 === 1;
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
