<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

/**
 * GitLab Releases feed reader (BO-27, bucket 27: the plan asked for providers
 * beyond GitHub).
 *
 * Talks to `GET /api/v4/projects/<urlencoded-owner%2Fname>/releases` on
 * gitlab.com or any self-managed base, and hands the {@see ReleaseSelector}
 * entries wearing GitHub's vocabulary: `tag_name` matches directly, and each
 * release's `assets.links[]` collection is reshaped into
 * `assets[].{name,browser_download_url}` pairs. GitLab's auto-generated
 * `sources` and `commit` links are dropped from the mapping — neither is a
 * published artifact, and one of them naming the phar would invite the
 * selector to swap in a zip.
 *
 * Shape notes this dialect carries honestly:
 *
 *  - GitLab releases have no draft or prerelease flags, so nothing is
 *    skipped on that axis; tag-prefix grammar and the phar+sidecar asset
 *    pairing stay the selector's rules, unchanged.
 *  - There is no `candy-x/latest`-style moving release, and no
 *    `target_commitish` field. The stable channel works fully; the dev
 *    channel answers the selector's documented indeterminate shapes
 *    (`{@see ReleaseSelector::selectLatestRelease()}` finds no row, or
 *    {@see ReleaseSelector::latestDecision()} declines to order without a
 *    commit) rather than inventing a verdict this feed cannot supply.
 *  - A `PRIVATE-TOKEN` header is the only credential, and it never reaches
 *    refusal wording: transport deaths phrase through the renderer with the
 *    Guzzle exception text (status reasons only on status refusals), and the
 *    token rides headers on the wire, not in URLs where a redirect target
 *    could see it.
 *
 * @extends AbstractReleaseProvider
 */
final class GitLabReleaseProvider extends AbstractReleaseProvider
{
    /** The SaaS endpoint; self-managed instances arrive through {@see withApiBase()}. */
    public const DEFAULT_API_BASE = 'https://gitlab.com';

    /** GitLab's own page size knob, requested up the ceiling it allows. */
    public const PER_PAGE = 100;

    /** Auto-generated link rows the download mapping must never treat as artifacts. */
    protected const UNPUBLISHED_LINK_NAMES = ['sources', 'commit'];

    protected function __construct(
        ReleaseSource $source,
        ?\GuzzleHttp\ClientInterface $http,
        ?RetryPolicy $retries,
        int $pageLimit,
        ?\Closure $render,
        private readonly string $apiBase,
        private readonly string $privateToken,
    ) {
        parent::__construct($source, $http, $retries, $pageLimit, $render, [$apiBase, $privateToken]);
    }

    public static function new(ReleaseSource $source): self
    {
        return new self($source, null, null, ReleaseProvider::DEFAULT_PAGE_LIMIT, null, self::DEFAULT_API_BASE, '');
    }

    /**
     * The release-list request shape for this dialect, ceilings and explicit
     * verification included, with GitLab's plain `application/json` content
     * type (the versioned media GitHub asks with names nothing here). The
     * token stays out: it belongs on requests, not in client construction
     * only, so both the default transport and an injected one carry it.
     *
     * @return array<string, mixed>
     */
    public static function gitlabOptions(ReleaseSource $source): array
    {
        return self::baseTransportOptions($source, 'application/json');
    }

    /** Swap the GitLab instance; '' answers the SaaS default. Credentials, queries, and fragments are refused outright. */
    public function withApiBase(string $apiBase): self
    {
        $base = $apiBase === '' ? self::DEFAULT_API_BASE : $apiBase;
        $parts = \parse_url($base);
        $ok = \is_array($parts)
            && ($parts['scheme'] ?? '') === 'https'
            && isset($parts['host'])
            && !isset($parts['user'])
            && !isset($parts['pass'])
            && !isset($parts['query'])
            && !isset($parts['fragment']);
        if (!$ok) {
            throw new \InvalidArgumentException('GitLab API base must be an https URL without credentials, query, or fragment: ' . $apiBase);
        }

        [$source, $http, $retries, $pageLimit, $render] = $this->replayState();

        return new self($source, $http, $retries, $pageLimit, $render, \rtrim($base, '/'), $this->privateToken);
    }

    /** Attach (or with '' clear) the PRIVATE-TOKEN header; control characters are refused and the value is never echoed. */
    public function withPrivateToken(string $token): self
    {
        if ($token !== '' && \preg_match('/[\x00-\x1F\x7F]/', $token) === 1) {
            throw new \InvalidArgumentException('GitLab private token must not contain control characters');
        }

        [$source, $http, $retries, $pageLimit, $render] = $this->replayState();

        return new self($source, $http, $retries, $pageLimit, $render, $this->apiBase, $token);
    }

    protected function feedStartUrl(): string
    {
        return $this->apiBase . '/api/v4/projects/' . \rawurlencode($this->source()->repo) . '/releases?per_page=' . self::PER_PAGE;
    }

    /** @return array<string, mixed> */
    protected function transportOptions(): array
    {
        $options = self::gitlabOptions($this->source());
        if ($this->privateToken !== '') {
            $options['headers']['PRIVATE-TOKEN'] = $this->privateToken;
        }

        return $options;
    }

    /** @return array<string, string> */
    protected function requestHeaders(): array
    {
        $headers = [
            'Accept' => 'application/json',
            'User-Agent' => $this->source()->userAgent,
        ];
        if ($this->privateToken !== '') {
            $headers['PRIVATE-TOKEN'] = $this->privateToken;
        }

        return $headers;
    }
}