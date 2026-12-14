<?php

declare(strict_types=1);

namespace SugarCraft\Code\Support;

/**
 * The `$options` an `openssl_*` key or certificate call needs on this host.
 *
 * WHY. OpenSSL 3 reads a configuration file before it will mint a key, and
 * the Windows PHP builds look for it at a compile-time path
 * (`C:\Program Files\Common Files\SSL\openssl.cnf`) that a stock install does
 * not have. Without `OPENSSL_CONF` in the environment, `openssl_pkey_new()`
 * answers false ("configuration file routines::no such file"), so on Windows
 * `candy-code serve` could not mint its VAPID pair or a push message's
 * ephemeral ECDH key. PHP ships the file beside the binary, in
 * `extras/ssl/openssl.cnf`; {@see options()} names it as the call's `config`.
 *
 * Every other host, a Windows host whose `OPENSSL_CONF` names a file, and a
 * caller that already chose a `config` get their options back unchanged.
 */
final class OpenSslConfig
{
    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function options(array $options = []): array
    {
        if (\PHP_OS_FAMILY !== 'Windows' || isset($options['config'])) {
            return $options;
        }

        $configured = \getenv('OPENSSL_CONF');
        if (\is_string($configured) && $configured !== '' && \is_file($configured)) {
            return $options;
        }

        $shipped = \dirname(\PHP_BINARY) . '\\extras\\ssl\\openssl.cnf';
        if (\is_file($shipped)) {
            $options['config'] = $shipped;
        }

        return $options;
    }
}
