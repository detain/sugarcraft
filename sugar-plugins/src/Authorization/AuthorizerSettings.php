<?php

declare(strict_types=1);

namespace SugarCraft\Plugins\Authorization;

use React\EventLoop\LoopInterface;

/**
 * The `authorizer` part of the configuration: which kind, and its options.
 *
 *     {"type": "command", "argv": ["/srv/bot/lookup", "--flag"], "timeoutSeconds": 5}
 *     {"type": "http", "url": "https://example.com/authorize", "timeoutSeconds": 5, "tokenFile": "/home/bot/token"}
 *     {"type": "static", "people": [{"email": "jane@example.com", "account": "42", "grants": ["role:staff"]}]}
 */
final class AuthorizerSettings
{
    public const DEFAULT_TIMEOUT_SECONDS = 5.0;
    public const MAX_TIMEOUT_SECONDS = 60.0;

    /** @param \Closure(LoopInterface): AuthorizerInterface $build */
    private function __construct(
        public readonly string $type,
        private readonly \Closure $build,
    ) {
    }

    /** @throws InvalidShapeException */
    public static function fromArray(#[\SensitiveParameter] mixed $data, string $path): self
    {
        $type = \is_array($data) ? ($data['type'] ?? null) : null;

        return match ($type) {
            'command' => self::command(StrictReader::object($data, $path, ['type', 'argv'], ['timeoutSeconds'])),
            'http' => self::http(StrictReader::object($data, $path, ['type', 'url'], ['timeoutSeconds', 'tokenFile'])),
            'static' => self::fixed(StrictReader::object($data, $path, ['type', 'people'])),
            default => throw new InvalidShapeException(
                \is_array($data) ? StrictReader::join($path, 'type') : $path,
                \is_array($data) ? 'must be one of: command, http, static' : 'must be an object',
            ),
        };
    }

    /**
     * @throws \LogicException      when a package this kind needs is not installed
     * @throws PrivateFileException when a file it needs is missing or not private
     */
    public function build(LoopInterface $loop): AuthorizerInterface
    {
        return ($this->build)($loop);
    }

    private static function command(StrictReader $in): self
    {
        $argv = $in->strings('argv');
        if ($argv === []) {
            throw new InvalidShapeException($in->at('argv'), 'must name a program');
        }
        foreach ($argv as $i => $argument) {
            if (\str_contains($argument, "\0")) {
                throw new InvalidShapeException($in->at('argv') . "[{$i}]", 'must not contain a NUL byte');
            }
        }
        // A bare name would be looked up, and a relative one would be taken from
        // whatever directory the bot was started in, which may be a workspace.
        if (!self::isAbsolute($argv[0])) {
            throw new InvalidShapeException($in->at('argv') . '[0]', 'must be the absolute path of a program');
        }
        $timeout = self::timeout($in);

        return new self('command', static fn (LoopInterface $loop): AuthorizerInterface => new CommandAuthorizer($argv, $timeout, $loop));
    }

    private static function http(StrictReader $in): self
    {
        $url = $in->string('url');
        $problem = HttpAuthorizer::urlProblem($url);
        if ($problem !== null) {
            throw new InvalidShapeException($in->at('url'), $problem);
        }
        $tokenFile = $in->has('tokenFile') ? $in->string('tokenFile') : null;
        if ($tokenFile !== null && !self::isAbsolute($tokenFile)) {
            throw new InvalidShapeException($in->at('tokenFile'), 'must be an absolute path');
        }
        $timeout = self::timeout($in);

        return new self('http', static function (LoopInterface $loop) use ($url, $timeout, $tokenFile): AuthorizerInterface {
            if ($tokenFile !== null) {
                // Find a bad token file at start, not at the first message.
                PrivateFile::secret($tokenFile, 'the token file');
            }

            return new HttpAuthorizer($url, $timeout, $loop, $tokenFile);
        });
    }

    private static function fixed(StrictReader $in): self
    {
        $authorizer = StaticAuthorizer::fromList($in->list('people'), $in->at('people'));

        return new self('static', static fn (LoopInterface $loop): AuthorizerInterface => $authorizer);
    }

    private static function timeout(StrictReader $in): float
    {
        return $in->has('timeoutSeconds')
            ? $in->seconds('timeoutSeconds', self::MAX_TIMEOUT_SECONDS)
            : self::DEFAULT_TIMEOUT_SECONDS;
    }

    private static function isAbsolute(string $path): bool
    {
        return \DIRECTORY_SEPARATOR === '\\'
            ? \preg_match('/^(?:[A-Za-z]:[\\\\\/]|\\\\\\\\)/', $path) === 1
            : $path[0] === '/';
    }
}
