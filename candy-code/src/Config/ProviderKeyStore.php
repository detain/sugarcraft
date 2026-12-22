<?php

declare(strict_types=1);

namespace SugarCraft\Code\Config;

use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Lang;

/**
 * The persist half of `candy-code login <provider>` — the typed API key's
 * whole write path into the user `config.json`'s `providers` map, lifted out
 * of {@see \SugarCraft\Code\Cli\Subcommands::loginStoreKey()} (C-TUI-5.d,
 * plan_comparison §5) so the first-run wizard's host can land a key through
 * exactly the door the CLI already uses, without a TTY conversation.
 *
 * The semantics are byte-faithful to the login verb, because a key stored by
 * either path must be indistinguishable on disk:
 *
 *  - the file's EXISTING `providers` map is merged, never replaced — one
 *    provider's key persist keeps every other provider's block (model,
 *    thinkingBudget, modelPrices, baseUrl — the C-PRV-1.c fields) intact;
 *  - a block already typed as a DIFFERENT provider is refused
 *    (`cli.sub.login.type_mismatch`), not silently re-typed;
 *  - control characters are refused (`cli.sub.login.control_chars`) —
 *    a pasted key rides the config file verbatim, and a control byte in it
 *    is a forgery vector for the human reader of the file later;
 *  - a non-array JSON body is refused (`cli.sub.login.corrupt_config`),
 *  - an existing file that cannot be read is refused (`cli.sub.login.unreadable`),
 *    never repaired;
 *  - the write goes through {@see Bootstrap::writeUserConfig()}, the one
 *    sanctioned `config.json` door (it can bail unwritten under lock
 *    contention or an unresolvable symlink), and the settle is VERIFIED by
 *    re-reading the exact slot before any success is promised — the same
 *    no-fabricated-success law `login` already obeys;
 *  - after a verified write, `login`'s own success echo
 *    (`cli.sub.login.stored`, which names the winning env variable from its
 *    private roster) is the caller's to print.
 *
 * The interactive half — the prompt, the line read, the trim — stays with
 * `login` itself; nothing in this file echoes or reads STDIN.
 *
 * `login` keeps its own persist door until a follow-up step re-points it
 * here (the census rosters credit both while they coexist); this class is
 * NOT dormant-by-accident — C-TUI-5.e wires it as the wizard's finish arm.
 */
final class ProviderKeyStore
{
    /**
     * Persist $key for provider $type.
     *
     * @return null the key was written AND verified by re-read — the caller
     *     may announce success; a string is a finished, translated refusal
     *     message the caller should echo verbatim (nothing was written).
     */
    public static function store(string $type, #[\SensitiveParameter] string $key): ?string
    {
        return $key === '' ? Lang::t('cli.sub.login.empty_key') : self::storeSettings($type, ['apiKey' => $key]);
    }

    /**
     * {@see store()} for every setting the setup wizard asks for: a server the
     * user runs is an address and a model, with or without a key.
     *
     * @param array<string, string> $settings keys of the provider's config block, at least one
     * @param list<string> $droppedHeaders set to the names of the request headers a new server
     *                                     address removed, so that the caller can say so
     * @return string|null as {@see store()}
     */
    public static function storeSettings(string $type, #[\SensitiveParameter] array $settings, array &$droppedHeaders = []): ?string
    {
        $droppedHeaders = [];
        $path = Bootstrap::userConfigPath();

        if (\preg_match('/[\x00-\x1F\x7F]/', \implode('', $settings)) === 1) {
            return Lang::t('cli.sub.login.control_chars');
        }

        // Advisory pre-read, only so a corrupt file keeps its own refusal
        // message; the merge base is re-read INSIDE the lock below.
        if (\is_file($path)) {
            // Suppressed on purpose (the LayeredSettings read doctrine): an
            // existing-but-unreadable file must announce in the user's locale,
            // not leak a raw E_WARNING onto the terminal.
            $raw = @\file_get_contents($path);
            if ($raw === false) {
                return Lang::t('cli.sub.login.unreadable', ['path' => $path]);
            }
            if ($raw !== '' && !\is_array(\json_decode($raw, true))) {
                return Lang::t('cli.sub.login.corrupt_config', ['path' => $path]);
            }
        }

        // The read of `providers`, the merge and the write all happen under
        // the one cross-process lock: a base read before the lock lost a
        // concurrent login's key (two parallel `login` runs, one survived).
        $refusal = null;
        $dropped = [];
        Bootstrap::mutateUserConfig(static function (array $existing) use ($type, $settings, $path, &$refusal, &$dropped): ?array {
            $providers = \is_array($existing['providers'] ?? null) ? $existing['providers'] : [];
            $block = $providers[$type] ?? null;
            if (\is_array($block) && \array_key_exists('type', $block) && $block['type'] !== $type) {
                $actual = \is_string($block['type']) ? $block['type'] : \get_debug_type($block['type']);
                $refusal = Lang::t('cli.sub.login.type_mismatch', ['path' => $path, 'provider' => $type, 'actual' => $actual]);

                return null;
            }

            $kept = \is_array($block) ? $block : [];
            if (self::movesServer($kept, $settings)) {
                // They were given to the old server; the new one must not get them.
                $dropped = \is_array($kept['headers'] ?? null) ? \array_keys($kept['headers']) : [];
                unset($kept['apiKey'], $kept['headers']);
            }

            $providers[$type] = [...$kept, 'type' => $type, ...$settings];

            return [['providers' => $providers], []];
        });
        if ($refusal !== null) {
            return $refusal;
        }

        // writeUserConfig() can bail without writing (lock contention, an
        // unresolvable symlink); a success nobody verified is exactly the
        // fabricated path the login verb refuses, so re-read the slot.
        $settled = \json_decode((string) @\file_get_contents($path), true);
        $block = \is_array($settled) ? ($settled['providers'][$type] ?? null) : null;
        if (!\is_array($block) || \array_intersect_key($block, $settings) != $settings) {
            return Lang::t('cli.sub.login.stored_failed', ['path' => $path]);
        }
        // A list has no names, and its entries could hold a value.
        $droppedHeaders = \array_values(\array_filter($dropped, \is_string(...)));

        return null;
    }

    /**
     * Make $provider the one the next launch starts with.
     *
     * @return string|null as {@see store()}
     */
    public static function select(string $provider): ?string
    {
        Bootstrap::writeUserConfig(['provider' => $provider]);

        $path = Bootstrap::userConfigPath();
        $settled = \json_decode((string) @\file_get_contents($path), true);

        return \is_array($settled) && ($settled['provider'] ?? null) === $provider
            ? null
            : Lang::t('keys.wizard.not_saved', ['path' => $path, 'provider' => $provider]);
    }

    /**
     * Whether $settings point the block at another server than the stored one.
     * A path or a trailing slash is still the same server. A block without an
     * address does not count: its key was stored for whatever comes.
     *
     * @param array<array-key, mixed> $block
     * @param array<string, string>   $settings
     */
    private static function movesServer(#[\SensitiveParameter] array $block, #[\SensitiveParameter] array $settings): bool
    {
        $moved = static function (string $name, \Closure $server) use ($block, $settings): bool {
            $old = $block[$name] ?? null;

            return isset($settings[$name]) && \is_string($old) && \trim($old) !== '' && $server($old) !== $server($settings[$name]);
        };

        return $moved('resource', static fn (string $name): string => \strtolower(\trim($name)))
            || $moved('baseUrl', static function (string $url): string {
                $parts = \parse_url(\strtolower(\trim($url)));
                if (!\is_array($parts)) {
                    return $url;
                }
                $scheme = $parts['scheme'] ?? '';

                return $scheme . '://' . ($parts['host'] ?? '') . ':' . ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
            });
    }
}
