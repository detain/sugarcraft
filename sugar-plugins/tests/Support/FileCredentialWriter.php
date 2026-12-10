<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Tests\Support;

use SugarCraft\Plugins\Channel\CredentialWriter;

/**
 * A whole-record file writer for the store tests: the lib's write law
 * routes through the host's CredentialWriter, and the bundles' suites
 * shipped this same 0600 file-backed double. Ported verbatim from the
 * channel-bundle test helper under P4-10C so the store's mode law is
 * exercised through a writer that actually lands a file.
 */
final class FileCredentialWriter implements CredentialWriter
{
    public function __construct(private readonly string $path)
    {
    }

    /** @param \Closure(array<string,mixed>):array<string,mixed> $change */
    public function mutate(\Closure $change): array
    {
        $data = [];
        if (is_file($this->path)) {
            $decoded = \json_decode((string) \file_get_contents($this->path), true, 64, \JSON_THROW_ON_ERROR);
            $data = is_array($decoded) ? $decoded : [];
        }

        $next = $change($data);
        $dir = \dirname($this->path);
        if (!is_dir($dir)) {
            \mkdir($dir, 0o700, true);
        }
        \file_put_contents(
            $this->path,
            \json_encode($next, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR) . "\n",
        );
        \chmod($this->path, 0o600);

        return $next;
    }
}
