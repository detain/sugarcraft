<?php

declare(strict_types=1);

namespace SugarCraft\Sql\App;

use SugarCraft\Core\Concerns\Mutable;
use SugarCraft\Sql\Admin\ServerContextInterface;
use SugarCraft\Sql\Db\DatabaseInterface;
use SugarCraft\Sql\Db\Flavor;

/**
 * Connection/environment slice of the {@see \SugarCraft\Sql\App} model:
 * which database the app talks to, its flavor, and the (optional) admin
 * server context override. Grouped out of App's constructor per plan 3.3.
 */
final class ConnectionState
{
    use Mutable;

    public function __construct(
        public readonly DatabaseInterface $db,
        public readonly Flavor $flavor = Flavor::Sqlite,
        public readonly ?ServerContextInterface $serverContext = null,
        public readonly string $sslMode = '',
        /** SQL-O03: browse-only session — the in-grid edit chords refuse. */
        public readonly bool $readOnly = false,
        /**
         * D26: seam for the async transaction's dedicated dial —
         * `fn(ServerContextInterface): AsyncConnection`. Null (production)
         * builds the real React client for the context's driver; a closure
         * is the test seam, mirroring how AdminQueryCache wrappers are
         * pre-seeded by the async fold tests.
         */
        public readonly ?\Closure $asyncConnectionDial = null,
    ) {}

    public static function new(
        DatabaseInterface $db,
        Flavor $flavor = Flavor::Sqlite,
        ?ServerContextInterface $serverContext = null,
        string $sslMode = '',
        bool $readOnly = false,
        ?\Closure $asyncConnectionDial = null,
    ): self {
        return new self($db, $flavor, $serverContext, $sslMode, $readOnly, $asyncConnectionDial);
    }

    public function withReadOnly(bool $readOnly): self
    {
        return $this->mutate(['readOnly' => $readOnly]);
    }

    public function withServerContext(?ServerContextInterface $serverContext): self
    {
        return $this->mutate(['serverContext' => $serverContext]);
    }

    public function withSslMode(string $sslMode): self
    {
        return $this->mutate(['sslMode' => $sslMode]);
    }

    /** D26: install (or clear) the async transaction dial seam. */
    public function withAsyncConnectionDial(?\Closure $dial = null): self
    {
        return $this->mutate(['asyncConnectionDial' => $dial]);
    }
}
