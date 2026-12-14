<?php

declare(strict_types=1);

namespace SugarCraft\Core\Tests\Support;

/**
 * The `stream_socket_pair()` domain a test fixture can actually get here.
 *
 * Windows PHP refuses `STREAM_PF_UNIX` pairs outright (the call returns false
 * with a warning) and supports only `STREAM_PF_INET`, which it builds from a
 * loopback TCP connection. A fixture that hard-codes the UNIX domain therefore
 * fails before the code under test runs. POSIX hosts keep the UNIX domain they
 * always had, so nothing changes there.
 */
final class LocalSocketPair
{
    public const DOMAIN = \DIRECTORY_SEPARATOR === '\\' ? \STREAM_PF_INET : \STREAM_PF_UNIX;
}
