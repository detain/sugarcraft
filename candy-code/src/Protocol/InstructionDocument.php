<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol;

use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Context\InstructionFileLoader;
use SugarCraft\Code\Host\ContextSources;
use SugarCraft\Code\Support\HomeDirectory;
use SugarCraft\Core\Util\PathJail;

/**
 * One instruction file a client may open for editing: a row of the listing
 * `context.sources` answers with, found again by the name that row carries.
 *
 * NO PATH COMES FROM THE CLIENT. A row's `entry` is a digest of what the
 * loader listed, so all a client can do is pick one of the server's own rows;
 * the listing is taken anew for every request, and a name it does not hold is
 * refused. The path is then judged a second time, against the directory the
 * loader read it from, because the listing says what was true a moment ago: a
 * file or a directory above it may have become a link since.
 */
final readonly class InstructionDocument
{
    /**
     * @param list<string> $boundaries the directories the file must resolve inside, every one of them
     */
    private function __construct(
        public string $path,
        public string $tier,
        private array $boundaries,
    ) {
    }

    /**
     * The name of a listed row, or null for one that is no file here (a
     * document fetched from a URL). Stable while the file keeps its place, so
     * a client may hold it across a new listing.
     */
    public static function entryOf(string $path, string $tier, ?string $root): ?string
    {
        if (\str_contains($path, '://')) {
            return null;
        }
        $prefix = \rtrim((string) $root, '/') . '/';
        $name = $tier === 'project' && $prefix !== '/' && \str_starts_with($path, $prefix) ? \substr($path, \strlen($prefix)) : $path;

        return \substr(\hash('sha256', $tier . "\0" . $name), 0, 32);
    }

    /**
     * The row of $root's listing that is named $entry.
     *
     * @throws RpcError instruction_not_listed
     */
    public static function listed(?string $root, string $entry): self
    {
        return self::find($root, static fn (string $path, string $tier): bool => self::entryOf($path, $tier, $root) === $entry);
    }

    /** What a save compares: the digest of the file's bytes, or null when there is no such file or it is too large to have been read. */
    public static function revisionAt(string $path): ?string
    {
        \clearstatcache(true, $path);
        if (!\is_file($path) || \filesize($path) > InstructionFileLoader::MAX_DOCUMENT_BYTES) {
            return null;
        }

        return \hash_file('sha256', $path) ?: null;
    }

    /**
     * Refuse the file unless its path still names a regular file inside the
     * directory it was listed from, and is not a link: an edit saved through a
     * link would land in a file nobody chose.
     *
     * @throws RpcError
     */
    public function verify(): void
    {
        // Everything, not only this path: a directory above it that became a
        // link would otherwise be judged by where it used to lead.
        \clearstatcache(true);
        if (\is_link($this->path)) {
            throw self::linked();
        }
        if ($this->boundaries === [] || !\is_file($this->path)) {
            throw self::notListed();
        }
        foreach ($this->boundaries as $boundary) {
            if (!PathJail::within($this->path, $boundary)) {
                throw RpcError::of(ErrorCode::Forbidden, 'that instruction path no longer resolves inside its jail', 'instruction_symlink');
            }
        }
    }

    /**
     * The whole text, and the revision a save must name to replace it.
     *
     * All of it or none: a file that is too large, or whose bytes a browser
     * cannot hold unchanged, is refused, because saving what was shown would
     * destroy the rest.
     *
     * @return array{bytes: int, revision: string, content: string}
     *
     * @throws RpcError
     */
    public function read(): array
    {
        $this->verify();
        $handle = @\fopen($this->path, 'rb');
        if ($handle === false) {
            throw RpcError::of(ErrorCode::Conflict, 'the instruction document could not be read', 'instruction_unreadable');
        }
        try {
            // Opening follows a link put there after the check above, so what
            // is open must be the very file the path names when judged again.
            $this->verify();
            $open = \fstat($handle);
            $named = @\lstat($this->path);
            if ($open === false || $named === false || $open['dev'] !== $named['dev'] || $open['ino'] !== $named['ino']) {
                throw RpcError::of(ErrorCode::Conflict, 'the file changed while it was being read', 'instruction_changed');
            }
            // One byte more than the limit shows a file that grew past it.
            $content = \stream_get_contents($handle, InstructionFileLoader::MAX_DOCUMENT_BYTES + 1);
        } finally {
            \fclose($handle);
        }
        if ($content === false) {
            throw RpcError::of(ErrorCode::Conflict, 'the instruction document could not be read', 'instruction_unreadable');
        }
        if (\strlen($content) > InstructionFileLoader::MAX_DOCUMENT_BYTES) {
            throw RpcError::invalidParams('that instruction document is larger than ' . InstructionFileLoader::MAX_DOCUMENT_BYTES . ' bytes', 'instruction_too_large');
        }
        if (\str_contains($content, "\0") || !\mb_check_encoding($content, 'UTF-8')) {
            throw RpcError::of(ErrorCode::Conflict, 'that instruction document is not UTF-8 text', 'instruction_not_text');
        }

        return ['bytes' => \strlen($content), 'revision' => \hash('sha256', $content), 'content' => $content];
    }

    /** @param \Closure(string, string): bool $is whether a path of that tier is the one asked for */
    private static function find(?string $root, \Closure $is): self
    {
        $listing = ContextSources::priceInstructionFiles($root);
        foreach (ContextSources::instructionRows($listing['files'] ?? null) ?? [] as $row) {
            if ($is($row['path'], $row['tier'])) {
                return new self($row['path'], $row['tier'], self::boundariesOf($row['path'], $row['tier'], $root));
            }
        }
        // A file that became a link to elsewhere is one the loader now refuses.
        // Only what the loader itself names is looked at, so an answer never
        // says anything about another path a client asks for.
        foreach ($listing['refused'] ?? [] as $row) {
            if (($is($row['path'], 'project') || $is($row['path'], 'personal')) && \is_link($row['path'])) {
                throw self::linked();
            }
        }

        throw self::notListed();
    }

    /**
     * Where a listed file may resolve to: the directory the loader judged it
     * by, never merely "the project or the home directory". A link from the
     * project into the home directory leads out of the project.
     *
     * @return list<string> empty when there is no telling, which refuses the file
     */
    private static function boundariesOf(string $path, string $tier, ?string $root): array
    {
        if ($tier === 'personal') {
            $home = HomeDirectory::owned();

            return $home === null ? [] : [\dirname($path), $home];
        }
        $project = Bootstrap::requireRoot($root);
        $ancestor = Bootstrap::instructionLoader($root)->ancestorRoot();
        // The home directory is for the user's own `instructions` patterns,
        // which may name files under it, by the name $HOME has as well when
        // that is a link.
        $home = HomeDirectory::resolved();
        $resolved = $home === null ? false : \realpath($home);
        foreach ([[$project, $project], [$ancestor, $ancestor], [$resolved, $resolved], [$home, $resolved]] as [$named, $boundary]) {
            if (\is_string($named) && $named !== '' && \is_string($boundary) && \str_starts_with($path, \rtrim($named, '/') . '/')) {
                return [$boundary];
            }
        }

        return [];
    }

    private static function linked(): RpcError
    {
        return RpcError::of(ErrorCode::Forbidden, 'that instruction path resolves through a symlink and will not be opened or written through', 'instruction_symlink');
    }

    private static function notListed(): RpcError
    {
        return RpcError::of(
            ErrorCode::NotFound,
            'instruction documents this session may open are the ones context.sources lists now (or "personal", to write your own)',
            'instruction_not_listed',
        );
    }
}
