<?php

declare(strict_types=1);

namespace SugarCraft\Releases;

/**
 * The discovery-and-delivery contract the update engine talks to.
 *
 * GitHub was the only feed shape this lib could read until bucket 27; the
 * engine now consumes this interface instead of the concrete class, and the
 * family ships {@see GitLabReleaseProvider} (Release API v4) and
 * {@see StaticManifestReleaseProvider} (a hand- or pipeline-generated
 * manifest on any static host, S3-like storage included) beside the
 * GitHub original {@see ReleaseProvider}, which keeps its exact shipped
 * behaviour behind the contract.
 *
 * Two laws bind every implementation, inherited from the GitHub client they
 * generalise:
 *
 *  - REFUSAL TEXT, NEVER SILENCE: both halves answer a typed
 *    `array{0: ?string, ...}` pair whose first slot carries the human
 *    wording on failure and null on success; a refusal names the asset and
 *    the status (or transport reason) rather than throwing past the caller's
 *    own error path.
 *  - JUDGED, NOT DECIDED: providers hand entries over unjudged. Draft
 *    filters, prerelease filters, tag-prefix grammar, and the highest-wins
 *    comparison all live in {@see ReleaseSelector}, so a new feed adds no
 *    second selection brain to audit.
 */
interface ReleaseProviderInterface
{
    /**
     * Walk the feed and hand back every release entry it lists, normalized
     * into the shape {@see ReleaseSelector} reads. `$firstPage` overrides the
     * starting URL when a caller (the engine's own seam) supplies one; null
     * asks the provider for its natural entry point.
     *
     * @return array{0: ?string, 1: list<array<array-key, mixed>>} [refusal text (null on success), entries]
     */
    public function listReleases(?string $firstPage = null): array;

    /**
     * Fetch one artifact by absolute URL. With `$sink` the bytes stream
     * straight there and the body slot answers ''; without it the body comes
     * back as text. Every refusal shape deletes a sink this call may have
     * half-filled before handing the refusal back.
     *
     * @return array{0: ?string, 1: string} [refusal text (null on success), body (empty when a sink was used)]
     */
    public function fetchAsset(string $url, string $asset, ?string $sink = null): array;
}
