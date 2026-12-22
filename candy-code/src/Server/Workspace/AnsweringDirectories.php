<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Workspace;

use React\Promise\PromiseInterface;
use SugarCraft\Code\Support\Directories\DirectoryBrowser;
use SugarCraft\Code\Support\Directories\DirectoryReads;

/**
 * Which directories answered lately, so that the gateway may look at one
 * itself: routing a request resolves the directory it names, and one on a dead
 * network share would stop the server right there. The first request to name a
 * directory has it asked about in a child process ({@see DirectoryReads}).
 *
 * REQUESTS KEEP THEIR ORDER per directory: whoever names one that is being
 * asked about waits for the same answer, and is served in turn.
 *
 * DELIBERATELY MUTABLE: the live record of one gateway.
 *
 * @internal
 */
final class AnsweringDirectories
{
    /** Seconds an answer is good for. */
    public const TTL_SECONDS = 60.0;

    /** Directories remembered; the one asked longest ago goes first. */
    private const MAX_KNOWN = 512;

    /** @var array<string, float> directory => when it answered */
    private array $known = [];

    /** @var array<string, PromiseInterface<null>> directory => the answer being waited for */
    private array $asking = [];

    /** @param \Closure(): float $clock monotonic seconds */
    private function __construct(private readonly \Closure $clock)
    {
    }

    /** @param (\Closure(): float)|null $clock monotonic seconds; the system's when null */
    public static function new(?\Closure $clock = null): self
    {
        return new self($clock ?? static fn (): float => \hrtime(true) / 1e9);
    }

    /**
     * Null when $directory answered lately; else a promise that it did,
     * whether or not it is there. It rejects with a
     * {@see \SugarCraft\Code\Support\Directories\DirectoryBrowserException} when it does not answer.
     *
     * @param string $client who asks, for its share of the children ({@see \SugarCraft\Code\Support\Directories\DirectorySlots})
     * @return PromiseInterface<null>|null
     */
    public function ask(string $directory, string $client): ?PromiseInterface
    {
        if (\str_starts_with($directory, '/') && !\str_contains($directory . '/', '/../')) {
            // One name for one directory. Not across `..`, which goes elsewhere behind a link.
            $directory = DirectoryBrowser::spelled($directory, '/');
        }
        if (isset($this->asking[$directory])) {
            return $this->asking[$directory];
        }
        $at = $this->known[$directory] ?? null;
        if ($at !== null && ($this->clock)() - $at < self::TTL_SECONDS) {
            return null;
        }
        $settled = false;
        $answer = DirectoryReads::one($directory, static fn (): bool => \realpath($directory) !== false && \is_dir($directory), 'answers', $client)
            ->then(function () use ($directory): null {
                unset($this->known[$directory]);
                $this->known[$directory] = ($this->clock)();
                if (\count($this->known) > self::MAX_KNOWN) {
                    \array_shift($this->known);
                }

                return null;
            })
            ->finally(function () use ($directory, &$settled): void {
                $settled = true;
                unset($this->asking[$directory]);
            });
        if (!$settled) {
            $this->asking[$directory] = $answer;
        }

        return $answer;
    }
}
