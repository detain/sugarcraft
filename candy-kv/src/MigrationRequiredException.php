<?php

declare(strict_types=1);

namespace SugarCraft\Kv;

/**
 * The read-only door's "this file still needs its migration" signal
 * (candy-kv-STEP-56, owner ruling C2).
 *
 * Thrown by a Database opened readOnly when the on-disk shape predates
 * {@see Database::SCHEMA_VERSION}: serving the read would mean either
 * running the migrations (the write the door forbids by contract) or
 * reading legacy expiry cells through the numeric predicate the affinity
 * rebuild retired (a silent lie). Store::readDatabase() catches this type
 * to auto-correct onto the write door; it extends \RuntimeException so a
 * caller that only ever caught the library's domain errors keeps catching
 * them.
 */
final class MigrationRequiredException extends \RuntimeException
{
}