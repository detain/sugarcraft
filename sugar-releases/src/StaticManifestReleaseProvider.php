<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

/**
 * Static manifest feed reader (BO-27): a releases.json — or any path the
 * publisher chose — hosted on plain static storage: S3-compatible buckets,
 * nginx directories, GitHub Pages, an internal file server. Operators who
 * mirror their phars off GitHub get self-update support without a forge API
 * account or a ListObjects credential: the manifest is the catalog.
 *
 * The manifest body is either a JSON list of GitHub-spelling release entries
 * or an object with a `releases` key holding that list; entries may carry
 * their artifacts as `assets[]` pairs directly or as `assets.links[]` rows
 * (folded by the same normalizer the GitLab dialect uses). One page is the
 * whole catalog: no `Link:` train exists on a static file, so the walk ends
 * after the manifest itself.
 *
 * Containment law: this provider answers for the URLs the manifest lists —
 * a manifest is publisher-authored bytes, and the publisher chose those
 * download URLs. Deployments whose threat model includes a hostile manifest
 * pin their transport with {@see withHttp()} and gate it themselves;
 * nothing here upgrades http to https behind the publisher's back, and no
 * credential surface exists to leak through a hop.
 *
 * @extends AbstractReleaseProvider
 */
final class StaticManifestReleaseProvider extends AbstractReleaseProvider
{
    /** Filename appended when the configured URL names a directory rather than a document. */
    public const DEFAULT_MANIFEST_NAME = 'releases.json';

    /** A static manifest has no auto-link families; nothing drops from the mapping. */
    protected const UNPUBLISHED_LINK_NAMES = [];

    protected function __construct(
        ReleaseSource $source,
        ?\GuzzleHttp\ClientInterface $http,
        ?RetryPolicy $retries,
        int $pageLimit,
        ?\Closure $render,
        private readonly string $manifestUrl,
    ) {
        parent::__construct($source, $http, $retries, $pageLimit, $render, [$manifestUrl]);
    }

    /**
     * @param string $manifestUrl absolute http(s) URL naming the manifest, or a
     *                            directory whose {@see DEFAULT_MANIFEST_NAME} should be served
     */
    public static function new(ReleaseSource $source, string $manifestUrl): self
    {
        return new self($source, null, null, ReleaseProvider::DEFAULT_PAGE_LIMIT, null, self::resolveManifestUrl($manifestUrl));
    }

    /**
     * The plain-JSON request shape shared by every manifest read: same E646
     * ceilings and explicit verification as the API dialects, no credential
     * header because a static host has none to send.
     *
     * @return array<string, mixed>
     */
    public static function manifestOptions(ReleaseSource $source): array
    {
        return self::baseTransportOptions($source, 'application/json');
    }

    protected function feedStartUrl(): string
    {
        return $this->manifestUrl;
    }

    /** @return array<string, mixed> */
    protected function transportOptions(): array
    {
        return self::manifestOptions($this->source());
    }

    /** @return array<string, string> */
    protected function requestHeaders(): array
    {
        return [
            'Accept' => 'application/json',
            'User-Agent' => $this->source()->userAgent,
        ];
    }

    /**
     * Accept a wrapped catalog (`{"releases": [...]}`) as well as a bare
     * list; any other body shape contributes no entries (the walk's status
     * judgment, not the decode's, carries refusals).
     */
    protected function unwrapFeed(mixed $decoded): array
    {
        if (\is_array($decoded) && isset($decoded['releases']) && \is_array($decoded['releases'])) {
            return array_values($decoded['releases']);
        }

        return parent::unwrapFeed($decoded);
    }

    /** Absolute http(s), no credentials in the URL; directories get the default manifest name appended, query strings preserved. */
    private static function resolveManifestUrl(string $manifestUrl): string
    {
        $parts = \parse_url($manifestUrl);
        $scheme = \is_array($parts) ? ($parts['scheme'] ?? '') : '';
        $ok = \is_array($parts)
            && ($scheme === 'https' || $scheme === 'http')
            && isset($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass']);
        if (!$ok) {
            throw new \InvalidArgumentException('manifest URL must be an absolute http(s) URL without credentials: ' . $manifestUrl);
        }
        $path = $parts['path'] ?? '';
        if ($path === '' || \substr($path, -1) === '/') {
            $path .= self::DEFAULT_MANIFEST_NAME;
        }
        $origin = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');

        return $origin . $path . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }
}
