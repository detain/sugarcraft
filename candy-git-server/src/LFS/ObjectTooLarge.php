<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\LFS;

/**
 * Thrown by {@see LocalStorageBackend::readAll()} when an object is (or
 * grows mid-stream to be) larger than the caller's byte cap.
 *
 * A dedicated RuntimeException subtype so the HTTP router can answer the
 * over-cap case with the protocol's own 413 instead of the generic 500
 * every untyped storage fault earns — the shape mirrors
 * HttpSmartProtocol\AuthBudgetExhausted, the same "policy refusal, not a
 * fault" precedent. It extends RuntimeException so the storage layer's
 * documented throw contract (RuntimeException for read failures) still
 * holds for callers that only catch the base class.
 */
final class ObjectTooLarge extends \RuntimeException
{
}
