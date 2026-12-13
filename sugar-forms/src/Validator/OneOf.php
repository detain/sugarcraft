<?php

declare(strict_types=1);

namespace SugarCraft\Forms\Validator;

use InvalidArgumentException;

use function implode;
use function in_array;
use function sprintf;
use function trim;

use SugarCraft\Forms\Lang;

/**
 * Accepts only inputs present in a fixed set of allowed values.
 *
 * Matching is exact and case-sensitive: the compared strings are the allowed
 * entries verbatim and the input verbatim (no trimming, no folding — a set
 * that needs those semantics composes with a normalizing field). The empty
 * input passes the membership leg, deferring the emptiness decision to
 * Required — the same composition convention as the other validators, which
 * keeps OneOf safe on optional fields.
 */
final class OneOf implements Validator
{
    /**
     * @param list<string> $allowed The exact strings the input may equal
     *
     * @throws InvalidArgumentException if the set is empty or an entry is not a string
     */
    public function __construct(
        public readonly array $allowed = [],
    ) {
        if ($allowed === []) {
            throw new InvalidArgumentException('OneOf needs at least one allowed value.');
        }
        foreach ($allowed as $value) {
            if (!\is_string($value)) {
                throw new InvalidArgumentException(sprintf(
                    'OneOf allowed values must be strings, %s given.',
                    \get_debug_type($value),
                ));
            }
        }
    }

    public function validate(string $input): true|string
    {
        // Empty input is the Required leg's job, same convention as MaxLength.
        if (trim($input) === '') {
            return true;
        }

        if (in_array($input, $this->allowed, true)) {
            return true;
        }

        return Lang::t('validator.one_of', ['values' => implode(', ', $this->allowed)]);
    }
}
