<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tui\FirstRunWizard;

/**
 * The action object the host consumes: kind plus, for the kinds that decide
 * values, the provider the operator stood on and (for
 * {@see FirstRunWizardActionKind::Finish}) the settings typed for it.
 *
 * A typed key rides here and nowhere else: the wizard never touches a store,
 * and the host hands the pair to {@see \SugarCraft\Code\Config\ProviderKeyStore}
 * when — and only when — it decides to persist.
 */
final class FirstRunWizardAction
{
    /** @param array<string, string> $settings */
    private function __construct(
        public readonly FirstRunWizardActionKind $kind,
        public readonly ?string $provider,
        public readonly array $settings,
    ) {
    }

    /**
     * @param array<string, string> $settings the provider's config keys to store
     *     (`apiKey`, `baseUrl`, `model`, `resource`); empty when the provider
     *     runs on what the machine already has
     */
    public static function finish(string $provider, #[\SensitiveParameter] array $settings = []): self
    {
        return new self(FirstRunWizardActionKind::Finish, $provider, $settings);
    }

    /** Plain skip carries no provider; the login deferral carries one. */
    public static function skip(?string $provider = null): self
    {
        return new self(FirstRunWizardActionKind::Skip, $provider, []);
    }

    public static function cancel(): self
    {
        return new self(FirstRunWizardActionKind::Cancel, null, []);
    }
}
