<?php

declare(strict_types=1);

namespace SugarCraft\Code\Providers;

/**
 * How a provider type gets its credential. {@see ProviderCredentials::kind()}
 * is the one place that assigns a type to a case; `candy-code login`, the
 * provider setup wizard and the palette's provider list branch on it.
 */
enum ProviderCredentialKind
{
    /** The vendor's own CLI logs in and keeps the token. */
    case VendorLogin;

    /** One API key, which candy-code can store. */
    case ApiKey;

    /** A server the user names: base URL and model, with an optional key. */
    case Endpoint;

    /** Credentials the cloud SDK finds in the environment. */
    case Ambient;
}
