<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Bridge;

use SugarCraft\Plugins\Host\HostRefusal;

/**
 * An approval ask as a chat shows it: what is shown is what runs, or the chat does not offer to
 * allow it.
 *
 * The model writes the call, so nothing in it may hide a part of it. Every argument gets a line of
 * its own, what runs or is written first, with its value in JSON: no line break, control character,
 * direction mark or letter that only looks like another gets through that. A backtick is written as
 * `\u0060`, so a face can put {@see $call} into a code block. Whatever is left out or changed takes
 * the offer away ({@see allows()}); denying is always possible.
 *
 * The other texts are one line each and not escaped: a face shows them as literal text.
 */
final readonly class ApprovalPrompt
{
    /** Arguments that say what runs or where, shown before the others. */
    private const RUNS = ['command', 'cmd', 'script', 'code', 'file_path', 'path', 'url'];

    /** The argument in which the model describes the call; shown last, and as its words. */
    private const OWN_WORDS = 'description';

    private const REASON_CHARS = 300;

    /** What is left of a tool name that has no room. */
    private const TOOL_CHARS = 100;

    /** More than any platform takes in one message. */
    private const CUT_CHARS = 25000;

    private const ENCODE = \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @param string $headline which tool asks
     * @param string $reason why the host asks, '' when it does not say
     * @param string $call the arguments, a line each
     * @param string $scope what "always" would cover, '' when it is not on offer
     * @param string $note why the chat cannot allow it, '' when it can
     * @param \Closure(string, array<string,string>=): string $t
     */
    private function __construct(
        private string $tool,
        public string $headline,
        public string $reason,
        public string $call,
        public string $scope,
        public string $note,
        private bool $isWhole,
        private \Closure $t,
    ) {
    }

    /**
     * @param array<string,mixed> $ask an open ask as the host lists or announces it
     * @param \Closure(string): string $redact takes the secrets out of a text
     * @param \Closure(string, array<string,string>=): string $t a text of the bundle, by its core key
     */
    public static function of(array $ask, \Closure $redact, \Closure $t): self
    {
        $rawTool = \is_string($ask['tool'] ?? null) ? $ask['tool'] : '';
        $tool = $redact($rawTool);
        $isWhole = $tool !== '' && $tool === $rawTool;
        if (\preg_match('/^[\x21-\x5f\x61-\x7e]+$/D', $tool) !== 1) {
            $tool = self::json($tool, $isWhole);
        }

        $arguments = $ask['arguments'] ?? null;
        $isWhole = $isWhole && $arguments !== null;
        $call = self::call(self::redacted($arguments ?? [], $redact, $isWhole), $isWhole, $t);
        // Once more as it is shown: escaped, a text can spell a secret it did not have before.
        $shown = $redact($call);
        $isWhole = $isWhole && $shown === $call;

        $reason = \is_string($ask['reason'] ?? null) ? self::line($redact($ask['reason']), self::REASON_CHARS) : '';

        return new self(
            $tool,
            $t('approval.asks', ['tool' => $tool]),
            $reason === '' ? '' : $t('approval.reason', ['reason' => $reason]),
            $shown,
            $isWhole ? self::scope($ask, $redact, $t) : '',
            $isWhole ? '' : $t('approval.inexact'),
            $isWhole,
            $t,
        );
    }

    /**
     * This prompt if $fits takes it, otherwise what it takes: first without the offer to allow it
     * always, whose scope may be the long part, then with the call cut and nothing to allow.
     *
     * @param \Closure(self): bool $fits
     */
    public function fitting(\Closure $fits): self
    {
        if ($fits($this)) {
            return $this;
        }
        if ($this->scope !== '' && $fits($once = $this->with(['scope' => '']))) {
            return $once;
        }
        // The longest beginning of the call that still fits.
        [$low, $high] = [0, \min(self::CUT_CHARS, \mb_strlen($this->call) - 1)];
        while ($low < $high) {
            $middle = \intdiv($low + $high + 1, 2);
            if ($fits($this->cutTo($middle))) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return $this->cutTo($low);
    }

    /** Whether the chat may give $verdict (`once`, `always` or `reject`) on what it is shown here. */
    public function allows(string $verdict): bool
    {
        return match ($verdict) {
            'once' => $this->isWhole,
            'always' => $this->isWhole && $this->scope !== '',
            default => true,
        };
    }

    /** @return list<'once'|'always'|'deny'> the words `/approve` takes for this ask */
    public function words(): array
    {
        return [...($this->allows('once') ? ['once'] : []), ...($this->allows('always') ? ['always'] : []), 'deny'];
    }

    /** The whole prompt in one text, for a chat that gets no buttons. It is not escaped. */
    public function text(): string
    {
        $call = \implode("\n", \array_map(static fn (string $line): string => '`' . $line . '`', \explode("\n", $this->call)));

        return \implode("\n", \array_filter([$this->headline, $this->reason, $call, $this->scope, $this->note], static fn (string $part): bool => $part !== ''));
    }

    private function cutTo(int $chars): self
    {
        $total = \mb_strlen($this->call);

        return $this->with([
            'headline' => ($this->t)('approval.asks', ['tool' => self::line($this->tool, self::TOOL_CHARS)]),
            'call' => \mb_substr($this->call, 0, $chars) . '…',
            'scope' => '',
            'note' => ($this->t)('approval.cut', ['shown' => (string) \max(0, $chars), 'total' => (string) $total]),
            'isWhole' => false,
        ]);
    }

    /** @param array<string,string|bool> $changes */
    private function with(array $changes): self
    {
        return new self(...\array_replace(\get_object_vars($this), $changes));
    }

    /** @param \Closure(string, array<string,string>=): string $t */
    private static function call(mixed $arguments, bool &$isWhole, \Closure $t): string
    {
        $arguments = $arguments instanceof \stdClass ? (array) $arguments : $arguments;
        if (!\is_array($arguments) || $arguments === []) {
            return $arguments === [] ? '{}' : self::json($arguments, $isWhole);
        }
        $names = \array_map('strval', \array_keys($arguments));
        $first = \array_values(\array_intersect(self::RUNS, $names));
        $last = \array_values(\array_intersect([self::OWN_WORDS], $names));
        $lines = [];
        foreach ([...$first, ...\array_diff($names, $first, $last), ...$last] as $name) {
            $label = \preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $name) === 1 ? $name : self::json($name, $isWhole);
            $label .= $name === self::OWN_WORDS ? ' (' . $t('approval.own_words') . ')' : '';
            $lines[] = $label . ': ' . self::json($arguments[$name], $isWhole);
        }

        return \implode("\n", $lines);
    }

    /**
     * What "always" would cover, '' when the host does not offer it here or does not say what it
     * covers: nobody can weigh that.
     *
     * @param array<string,mixed> $ask
     * @param \Closure(string): string $redact
     * @param \Closure(string, array<string,string>=): string $t
     */
    private static function scope(array $ask, \Closure $redact, \Closure $t): string
    {
        $scope = $ask['alwaysScope'] ?? null;
        $pattern = $scope instanceof \stdClass ? ($scope->pattern ?? null) : (\is_array($scope) ? ($scope['pattern'] ?? null) : null);
        if (!\is_array($ask['options'] ?? null) || !\in_array('always', $ask['options'], true) || !\is_string($pattern) || \trim($pattern) === '' || $redact($pattern) !== $pattern) {
            return '';
        }
        $isWhole = true;
        $shown = self::line($pattern, \PHP_INT_MAX) === $pattern ? $pattern : self::json($pattern, $isWhole);

        return $isWhole ? $t('approval.scope', ['pattern' => $shown]) : '';
    }

    private static function redacted(mixed $value, \Closure $redact, bool &$isWhole): mixed
    {
        if (\is_string($value)) {
            $clean = $redact($value);
            $isWhole = $isWhole && $clean === $value;

            return $clean;
        }
        if (!\is_array($value) && !$value instanceof \stdClass) {
            return $value;
        }
        $clean = [];
        foreach ((array) $value as $name => $item) {
            $clean[\is_string($name) ? self::redacted($name, $redact, $isWhole) : $name] = self::redacted($item, $redact, $isWhole);
        }

        return $value instanceof \stdClass ? (object) $clean : $clean;
    }

    /** $value in ASCII, and without a backtick. What cannot be written so is not whole. */
    private static function json(mixed $value, bool &$isWhole): string
    {
        $json = \json_encode($value, self::ENCODE);
        if ($json === false) {
            $isWhole = false;
            $json = (string) \json_encode($value, self::ENCODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR);
        }

        return \str_replace(["\x7f", '`'], ['\u007f', '\u0060'], $json);
    }

    private static function line(string $text, int $max): string
    {
        return \str_replace("\n", ' ', HostRefusal::plain($text, $max));
    }
}
