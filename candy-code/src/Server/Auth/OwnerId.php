<?php

declare(strict_types=1);

namespace SugarCraft\Code\Server\Auth;

use SugarCraft\Code\Support\Log;
use SugarCraft\Code\Support\PrivateRetainedDir;

/**
 * A name for the owner of this state directory: 16 random hex characters in
 * `<state dir>/account`, minted once. It stays the same whatever happens to the
 * owner token, and has nothing to do with it. A browser that has just signed in
 * is told it and keeps what its operator typed under that name, so that the
 * same one finds it again and nobody else does. It opens nothing.
 */
final class OwnerId
{
    public const FILE = 'account';

    private const LABEL = 'server state';

    private ?string $cached = null;

    private bool $told = false;

    private function __construct(private readonly TokenStore $tokens)
    {
    }

    public static function forTokenStore(TokenStore $tokens): self
    {
        return new self($tokens);
    }

    /**
     * The name, or null when the state directory cannot keep one: a name that
     * will not be there again would only hide the text stored under the real
     * one, and signing in works without.
     */
    public function value(): ?string
    {
        try {
            return $this->cached ??= $this->stored() ?? $this->mint();
        } catch (\RuntimeException $failure) {
            if (!$this->told) {
                $this->told = true;
                Log::raw($failure->getMessage() . '; signed-in browsers are told no account');
            }

            return null;
        }
    }

    /** Null when there is none; a present file that cannot be read now is not one to replace. */
    private function stored(): ?string
    {
        $path = $this->tokens->dir() . '/' . self::FILE;
        if (@\lstat($path) === false || !\is_file($path) || \is_link($path)) {
            return null;
        }
        $raw = @\file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException(\sprintf('the server account file %s exists but cannot be read; refusing to replace it', $path));
        }
        $name = \trim($raw);

        return \preg_match('/^[0-9a-f]{16}$/', $name) === 1 ? $name : null;
    }

    private function mint(): string
    {
        $name = \bin2hex(\random_bytes(8));
        PrivateRetainedDir::write($this->tokens->dir(), self::FILE, $name . "\n", self::LABEL);

        return $name;
    }
}
