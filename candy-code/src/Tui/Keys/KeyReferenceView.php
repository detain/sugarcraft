<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\Keys;

use SugarCraft\Core\KeyType;
use SugarCraft\Core\Msg\KeyMsg;

/**
 * Where the open key reference stands: how far it is scrolled and, once `/`
 * was pressed, the filter typed so far.
 *
 * One object, so closing the reference drops both and a filter cannot outlive
 * the screen it belongs to.
 */
final readonly class KeyReferenceView
{
    /** @param ?string $filter null until a filter is started, '' for one with nothing typed yet */
    public function __construct(
        public int $offset = 0,
        public ?string $filter = null,
    ) {
    }

    public function scrolledTo(int $offset): self
    {
        return $offset === $this->offset ? $this : new self($offset, $this->filter);
    }

    /**
     * The view after $msg edited the filter, or null when $msg is not a key of
     * the filter. A changed filter is read from its first row: the old offset
     * counted lines of another list.
     */
    public function edited(KeyMsg $msg): ?self
    {
        $text = !$msg->ctrl && !$msg->alt ? match ($msg->type) {
            KeyType::Char => $msg->rune,
            KeyType::Space => ' ',
            default => null,
        } : null;
        if ($this->filter === null) {
            return $text === '/' ? new self(0, '') : null;
        }

        return match (true) {
            $text !== null => new self(0, $this->filter . $text),
            $msg->type === KeyType::Escape => new self(),
            // On an empty filter it leaves the filter, as Escape does.
            $msg->type === KeyType::Backspace => new self(0, $this->filter === '' ? null : mb_substr($this->filter, 0, -1, 'UTF-8')),
            $msg->type === KeyType::Char && $msg->ctrl && $msg->rune === 'u' => new self(0, ''),
            default => null,
        };
    }
}
