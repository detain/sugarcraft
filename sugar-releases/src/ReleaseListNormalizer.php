<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

/**
 * Reshapes feed-native asset collections into the GitHub asset spelling the
 * {@see ReleaseSelector} reads (BO-27, bucket 27: feeds other than GitHub
 * carry their download listings in their own shapes).
 *
 * GitLab attaches links rather than assets: each release nests
 * `assets.links[]` rows of `{name, url, external}`. {@see assetsFromLinks()}
 * turns those into `{name, browser_download_url}` rows — the exact pair
 * vocabulary the selector matches — while dropping the auto-generated link
 * families (the `sources` archive bundle and the `commit` rows) which are
 * never the published artifact a self-update should swap in.
 */
final class ReleaseListNormalizer
{
    private function __construct()
    {
    }

    /**
     * @param array<array-key, mixed> $dropNames link names excluded from the mapping
     *
     * @return list<array{name: string, browser_download_url: string}>|null null when the collection carries nothing mappable
     */
    public static function assetsFromLinks(mixed $links, array $dropNames = []): ?array
    {
        if (!\is_array($links) || $links === []) {
            return null;
        }
        $assets = [];
        foreach ($links as $link) {
            if (!\is_array($link)) {
                continue;
            }
            $url = (string) ($link['url'] ?? '');
            $name = (string) ($link['name'] ?? '');
            if ($url === '' || \in_array($name, $dropNames, true)) {
                continue;
            }
            $assets[] = ['name' => $name, 'browser_download_url' => $url];
        }

        return $assets === [] ? null : $assets;
    }
}
