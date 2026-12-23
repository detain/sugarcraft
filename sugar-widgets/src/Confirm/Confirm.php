<?php

declare(strict_types=1);

namespace SugarCraft\Widgets\Confirm;

use SugarCraft\Core\Cmd;
use SugarCraft\Core\Concerns\Mutable;
use SugarCraft\Core\KeyType;
use SugarCraft\Core\Model;
use SugarCraft\Core\Msg;
use SugarCraft\Core\Msg\KeyMsg;
use SugarCraft\Core\Msg\KeyReleaseMsg;
use SugarCraft\Core\Subscriptions;
use SugarCraft\Core\Util\Sanitize;
use SugarCraft\Style\Style;
use SugarCraft\Widgets\Lang;

/**
 * A yes/no prompt that can demand a typed confirmation word before a
 * destructive action.
 *
 * `Confirm::new($prompt)` answers on one key: `y`/`Y` confirms, `n`/`N` or
 * Esc cancels, and every other key is ignored, so a stray Enter never
 * confirms. `withTypedConfirm('delete')` raises the bar: printable keys and
 * Space type into a buffer, Backspace deletes, and Enter submits. Only the
 * exact word confirms (case-sensitive, no trimming); a wrong word leaves the
 * prompt pending with the text kept for correction, {@see isRejected()}
 * set until the next edit, and — W-15/064, the state must reach the screen
 * — a dim localized mismatch hint line under the typed echo, cleared by the
 * same next edit. Esc cancels in both modes.
 *
 * The key that resolves the prompt returns a Cmd that sends a
 * {@see ConfirmResolvedMsg} (none in silent-resolution mode, below); every
 * other key returns a null Cmd, and once answered the prompt ignores keys
 * until {@see reset()}. Unlike Tabs or Disclosure there is no focus gate: a
 * confirm is modal, so the host routes keys to it only while it is shown.
 * Key releases are ignored, so a terminal reporting press and release
 * answers once; Ctrl or Alt chords are ignored by default and cancel in
 * cancel-on-other-key mode (below).
 *
 * The prompt and the word are sanitized to one line and stripped of zone
 * sentinels, as Disclosure does for its title, and typed keys are cleaned
 * the same way, so a pasted escape never reaches the terminal and the typed
 * text compares against the word in the same form. The prompt is printed
 * as given; a host that wants the word spelled out puts it in the prompt.
 *
 * Immutable: every `with*()`, {@see reset()} and {@see update()} returns a
 * new instance through `mutate()` from sugar-core `Concerns\Mutable`. A
 * `with*()` setter applied to an answered prompt re-arms it: the result is
 * pending with no typed text, so a stale answer never stands for a question
 * or word that was not answered.
 *
 * Four opt-in modes let a host keep its own single-key gate on Confirm; each
 * is off by default, so `Confirm::new()` behaves as described above:
 *
 * - **Affirmative set** ({@see withAffirmatives()}): the keys that confirm,
 *   as a list of strings matched case-insensitively and multibyte-safe
 *   (`mb_strtolower` on both sides), for a localized affirmative such as
 *   German `j` or Russian `д`. The default set is `y`, which covers `y` and
 *   `Y`. An affirmative wins over `n`/`N`.
 * - **Cancel on other key** ({@see withCancelOnOtherKey()}): any key press
 *   that is not an affirmative cancels, Enter, Space, Ctrl and Alt chords
 *   (Ctrl+Y included) among them, instead of leaving the prompt pending.
 *   Key releases are still ignored.
 * - **No hint** ({@see withHint()} given false): view() prints the prompt
 *   without the ` [y/n]` suffix, for a host whose localized prompt carries
 *   its own hint.
 * - **Silent resolution** ({@see withResolvedCmd()} given false): the
 *   resolving key returns a null Cmd instead of the ConfirmResolvedMsg
 *   Cmd; the result is read from the returned model through
 *   {@see answer()} (true confirmed, false cancelled, null pending) or
 *   {@see isConfirmed()} and {@see isCancelled()}.
 *
 * The affirmative set and cancel on other key shape the single-key mode
 * only; with a typed word set, keys type into the buffer as before. The hint
 * belongs to the single-key view only. Silent resolution covers both modes.
 *
 * Mirrors charmbracelet/bubbletea's `tea.Model` (`Model`/`Update`/`View`)
 * contract and no upstream symbol: charmbracelet/bubbles ships no confirm
 * and no cancel component at any tag checked (v0.21.1, v1.0.1, v2.2.2 and
 * the current tip), so this is a SugarCraft original (huh's Confirm field
 * is ported separately as sugar-forms `Field\Confirm`, a form toggle with
 * no typed word).
 */
final class Confirm implements Model
{
    use Mutable;

    /** The default affirmative set: `y`, matched case-insensitively, so `Y` too. */
    private const DEFAULT_AFFIRMATIVES = ['y'];

    /**
     * @param ?bool $answer null while pending, true once confirmed, false once cancelled
     * @param list<string> $affirmatives lower-cased keys that confirm in single-key mode
     */
    private function __construct(
        public readonly string $prompt,
        public readonly string $word,
        public readonly string $typed,
        public readonly ?bool $answer,
        public readonly bool $rejected,
        public readonly array $affirmatives,
        public readonly bool $cancelOnOtherKey,
        public readonly bool $hint,
        public readonly bool $resolvedCmd,
    ) {
    }

    public static function new(string $prompt): self
    {
        return new self(
            prompt: self::cleanLine($prompt),
            word: '',
            typed: '',
            answer: null,
            rejected: false,
            affirmatives: self::DEFAULT_AFFIRMATIVES,
            cancelOnOtherKey: false,
            hint: true,
            resolvedCmd: true,
        );
    }

    public function init(): ?\Closure
    {
        return null;
    }

    public function subscriptions(): ?Subscriptions
    {
        return null;
    }

    /**
     * @return array{0: Confirm, 1: ?\Closure}
     */
    public function update(Msg $msg): array
    {
        if ($this->answer !== null
            || !$msg instanceof KeyMsg
            || $msg instanceof KeyReleaseMsg
        ) {
            return [$this, null];
        }
        if ($msg->ctrl || $msg->alt) {
            // A chord never answers yes (Ctrl+Y is redo in many hosts); in
            // cancel-on-other-key mode it is just another non-affirmative key.
            return $this->word === '' && $this->cancelOnOtherKey ? $this->resolve(false) : [$this, null];
        }
        if ($msg->type === KeyType::Escape) {
            return $this->resolve(false);
        }

        return $this->word === '' ? $this->updateSingleKey($msg) : $this->updateTyped($msg);
    }

    public function view(): string
    {
        if ($this->word === '') {
            return $this->hint ? $this->prompt . ' [y/n]' : $this->prompt;
        }
        $frame = $this->prompt . "\n> " . $this->typed;
        if ($this->rejected) {
            // W-15/064: the rejection is a state the frame must show, not
            // only an accessor — a mistyped word gets a visible hint line
            // until the next edit clears the flag, as it already does.
            $frame .= "\n" . Style::new()->dim()->render(
                '✗ ' . Lang::t('confirm.rejected_hint', ['typed' => $this->typed, 'word' => $this->word]),
            );
        }
        return $frame;
    }

    public function __toString(): string
    {
        return $this->view();
    }

    public function prompt(): string
    {
        return $this->prompt;
    }

    /** The word that must be typed to confirm, or `''` in single-key mode. */
    public function typedConfirm(): string
    {
        return $this->word;
    }

    /** The text typed so far in typed-word mode. */
    public function typed(): string
    {
        return $this->typed;
    }

    /**
     * The resolution result: true once confirmed, false once cancelled, null
     * while pending. The way to read the answer in silent-resolution mode,
     * where the resolving key returns no Cmd.
     */
    public function answer(): ?bool
    {
        return $this->answer;
    }

    /**
     * The keys that confirm in single-key mode, lower-cased; `['y']` by
     * default, which matches `y` and `Y`.
     *
     * @return list<string>
     */
    public function affirmatives(): array
    {
        return $this->affirmatives;
    }

    /** True in cancel-on-other-key mode. */
    public function cancelsOnOtherKey(): bool
    {
        return $this->cancelOnOtherKey;
    }

    /** True while view() adds the ` [y/n]` hint in single-key mode (the default). */
    public function showsHint(): bool
    {
        return $this->hint;
    }

    /** True while the resolving key returns a ConfirmResolvedMsg Cmd (the default). */
    public function sendsResolvedCmd(): bool
    {
        return $this->resolvedCmd;
    }

    public function isConfirmed(): bool
    {
        return $this->answer === true;
    }

    public function isCancelled(): bool
    {
        return $this->answer === false;
    }

    public function isPending(): bool
    {
        return $this->answer === null;
    }

    /** True after a wrong word was submitted, until the next edit. */
    public function isRejected(): bool
    {
        return $this->rejected;
    }

    /**
     * Require `$word` to be typed and submitted with Enter before the prompt
     * confirms. Clears any typed text and makes an answered prompt pending
     * again, since the new word was never typed. A word that is empty once
     * sanitized throws rather than silently falling back to a single `y`.
     *
     * @throws \InvalidArgumentException when the word is empty after sanitizing
     */
    public function withTypedConfirm(string $word): self
    {
        $clean = self::cleanLine($word);
        if ($clean === '') {
            throw new \InvalidArgumentException(Lang::t('confirm.word_empty'));
        }
        return $this->mutate(['word' => $clean, 'typed' => '', 'answer' => null, 'rejected' => false]);
    }

    /** Back to single-key mode; clears any typed text and makes an answered prompt pending again. */
    public function withoutTypedConfirm(): self
    {
        return $this->mutate(['word' => '', 'typed' => '', 'answer' => null, 'rejected' => false]);
    }

    /**
     * A new prompt is a new question, so an answered prompt becomes pending
     * again with no typed text; a pending prompt keeps what was typed.
     */
    public function withPrompt(string $prompt): self
    {
        $clean = self::cleanLine($prompt);
        if ($this->answer === null) {
            return $this->mutate(['prompt' => $clean]);
        }
        return $this->mutate(['prompt' => $clean, 'typed' => '', 'answer' => null, 'rejected' => false]);
    }

    /**
     * Affirmative-set mode: the keys that confirm in single-key mode, matched
     * case-insensitively and multibyte-safe, for a locale's taught
     * affirmative (`['y', 'j']` for German, `['y', 'д']` for Russian). The
     * set replaces the default `['y']`, so keep `'y'` in it to go on
     * accepting `y`. Each key is sanitized like the prompt and lower-cased;
     * duplicates collapse. An affirmative wins over `n`/`N`. Typed-word mode
     * ignores the set. An answered prompt becomes pending again.
     *
     * @param list<string> $keys
     * @throws \InvalidArgumentException when no key is left once sanitized, a key is not a string,
     *         a key is longer than one character (a single key press can never equal it), or a
     *         key is whitespace (Space, Enter and Tab are not character keys, so they never match)
     */
    public function withAffirmatives(array $keys): self
    {
        $set = [];
        foreach ($keys as $key) {
            if (!\is_string($key)) {
                throw new \InvalidArgumentException(
                    Lang::t('confirm.affirmative_not_string', ['type' => \get_debug_type($key)]),
                );
            }
            $line = self::cleanLine($key);
            // Length is checked before lower-casing: mb_strtolower('İ') is two
            // code points, yet the key press it matches is one.
            if (mb_strlen($line) > 1) {
                throw new \InvalidArgumentException(
                    Lang::t('confirm.affirmative_not_single_key', ['key' => $line]),
                );
            }
            // Sanitizing strips control characters and folds \n, \r and \t to
            // a space; Space, Enter and Tab arrive as their own KeyType, never
            // as a Char rune, so a space here could never confirm.
            if ($line === ' ') {
                throw new \InvalidArgumentException(Lang::t('confirm.affirmative_whitespace'));
            }
            $clean = mb_strtolower($line);
            if ($clean !== '' && !\in_array($clean, $set, true)) {
                $set[] = $clean;
            }
        }
        if ($set === []) {
            throw new \InvalidArgumentException(Lang::t('confirm.affirmatives_empty'));
        }
        return $this->rearmWith(['affirmatives' => $set]);
    }

    /**
     * Cancel-on-other-key mode: in single-key mode, any key press that is not
     * an affirmative cancels (Enter, Space, `x`, Ctrl and Alt chords such as
     * Ctrl+Y) instead of leaving the prompt pending; `false` restores the
     * default. Key releases and non-key messages are still ignored, and
     * typed-word mode is unaffected. An answered prompt becomes pending again.
     */
    public function withCancelOnOtherKey(bool $cancel = true): self
    {
        return $this->rearmWith(['cancelOnOtherKey' => $cancel]);
    }

    /**
     * No-hint mode: `false` makes view() print the single-key prompt without
     * the ` [y/n]` suffix, for a host whose localized prompt teaches its own
     * keys; `true` (the default) restores it. Typed-word mode shows no hint
     * either way. An answered prompt becomes pending again.
     */
    public function withHint(bool $show = true): self
    {
        return $this->rearmWith(['hint' => $show]);
    }

    /**
     * Silent-resolution mode: `false` makes the resolving key return a null
     * Cmd instead of the {@see ConfirmResolvedMsg} Cmd, so a host that
     * handles the key synchronously reads the result from the returned model
     * through {@see answer()}; `true` (the default) restores the Cmd. An
     * answered prompt becomes pending again.
     */
    public function withResolvedCmd(bool $send = true): self
    {
        return $this->rearmWith(['resolvedCmd' => $send]);
    }

    /** Pending again, with no typed text, keeping the prompt and the word. */
    public function reset(): self
    {
        return $this->mutate(['typed' => '', 'answer' => null, 'rejected' => false]);
    }

    /**
     * @return array{0: Confirm, 1: ?\Closure}
     */
    private function updateSingleKey(KeyMsg $msg): array
    {
        if ($msg->type === KeyType::Char) {
            if (\in_array(mb_strtolower($msg->rune), $this->affirmatives, true)) {
                return $this->resolve(true);
            }
            if ($msg->rune === 'n' || $msg->rune === 'N') {
                return $this->resolve(false);
            }
        }
        return $this->cancelOnOtherKey ? $this->resolve(false) : [$this, null];
    }

    /**
     * @return array{0: Confirm, 1: ?\Closure}
     */
    private function updateTyped(KeyMsg $msg): array
    {
        switch ($msg->type) {
            case KeyType::Enter:
                if ($this->typed === $this->word) {
                    return $this->resolve(true);
                }
                return [$this->rejected ? $this : $this->mutate(['rejected' => true]), null];
            case KeyType::Backspace:
                if ($this->typed === '') {
                    return [$this, null];
                }
                return [$this->mutate(['typed' => mb_substr($this->typed, 0, -1), 'rejected' => false]), null];
            case KeyType::Space:
                return [$this->mutate(['typed' => $this->typed . ' ', 'rejected' => false]), null];
            case KeyType::Char:
                $text = self::cleanLine($msg->rune);
                if ($text === '') {
                    return [$this, null];
                }
                return [$this->mutate(['typed' => $this->typed . $text, 'rejected' => false]), null];
            default:
                return [$this, null];
        }
    }

    /**
     * @return array{0: Confirm, 1: ?\Closure}
     */
    private function resolve(bool $confirmed): array
    {
        $next = $this->mutate(['answer' => $confirmed, 'rejected' => false]);
        if (!$this->resolvedCmd) {
            return [$next, null];
        }
        return [$next, Cmd::send(new ConfirmResolvedMsg($next->prompt, $confirmed))];
    }

    /**
     * A mode change on an answered prompt re-arms it, as withPrompt() does,
     * since the answer was given under the old rules; a pending prompt keeps
     * what was typed.
     *
     * @param array<string, mixed> $changes
     */
    private function rearmWith(array $changes): self
    {
        if ($this->answer === null) {
            return $this->mutate($changes);
        }
        return $this->mutate([...$changes, 'typed' => '', 'answer' => null, 'rejected' => false]);
    }

    /**
     * One line: escapes go first, whole, so no `[31m` remnant survives; the
     * zone sweep keeps a hostile prompt from forging sugar-mouse markers in
     * a marked frame; then the line breaks and tabs that `untrusted()` keeps
     * by design fold to spaces.
     */
    private static function cleanLine(string $text): string
    {
        return str_replace(["\r\n", "\n", "\r", "\t"], ' ', Sanitize::untrustedForMarkedFrames($text));
    }
}
