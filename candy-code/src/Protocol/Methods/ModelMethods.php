<?php

declare(strict_types=1);

namespace SugarCraft\Code\Protocol\Methods;

use React\Promise\PromiseInterface;
use SugarCraft\Code\Agents\ModelAliases;
use SugarCraft\Code\Backend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\Settings\ModelChoice;
use SugarCraft\Code\Protocol\CallContext;
use SugarCraft\Code\Protocol\MethodRegistry;
use SugarCraft\Code\Protocol\MethodSpec;
use SugarCraft\Code\Protocol\Params;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Providers\EffortGate;
use SugarCraft\Code\Providers\FallbackProvider;
use SugarCraft\Code\Providers\HasModelCatalog;
use SugarCraft\Code\Providers\ModelCatalog;
use SugarCraft\Code\Providers\ShapesServiceTier;

/**
 * `models.list`: the models a session can be switched to, for a client's
 * picker, from the lists the terminal's own picker reads: what is running,
 * saved and configured per provider, then what the provider's endpoint names,
 * then the community table. A choice is made with `/model <provider> <model>`
 * through `command.exec`, and so is `/effort` and `/fast`.
 *
 * Only the running provider's endpoint is asked, once ({@see ModelCatalog})
 * and with that read's own time limit; one that does not answer costs the list its
 * rows, never the answer. Names only: no address, key or file of a provider.
 * Even a name can be a secret (an ARN, a model's path, the user's own aliases),
 * so only a client that may switch the model reads the list.
 */
final class ModelMethods
{
    private function __construct()
    {
    }

    public static function register(MethodRegistry $registry): void
    {
        $registry->add(MethodSpec::new('models.list', Scope::Write, 'The models a session can be switched to, by provider.', self::list(...)));
    }

    /** @return array<string, mixed>|PromiseInterface<array<string, mixed>> */
    private static function list(CallContext $call, Params $params): array|PromiseInterface
    {
        $backend = $call->host(SessionMethods::sessionId($params))->activeBackend();
        $catalog = self::catalogOf($backend);
        $answer = static fn (): array => self::answer($backend, $catalog);

        return (ModelCatalog::prefetchAsync($catalog) ?? ModelCatalog::pending($catalog))?->then($answer) ?? $answer();
    }

    /**
     * What `session.list` says of the two dials: the effort level (`auto` when
     * none is set) and whether the fast lane is on, each null when the model
     * has no such dial.
     *
     * @return array{effort: ?string, fast: ?bool}
     */
    public static function dials(?Backend $backend): array
    {
        if (!$backend instanceof EngineBackend) {
            return ['effort' => null, 'fast' => null];
        }
        $provider = $backend->provider();
        // A dial still turned on a model that lost it shows, so it can be turned back.
        $fast = $backend->serviceTier() === ShapesServiceTier::WORD_FAST;
        $lanes = $provider instanceof ShapesServiceTier && $provider->serviceTierFor($backend->model()) !== null;

        return [
            'effort' => EffortGate::verdict($provider, $backend->model()) ? (string) ($backend->reasoningEffort() ?? 'auto') : null,
            'fast' => $lanes || $fast ? $fast : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function answer(?Backend $backend, ?HasModelCatalog $catalog): array
    {
        $running = $backend instanceof EngineBackend ? $backend->providerName() : null;
        try {
            $providers = Bootstrap::availableProviders();
            $saved = Bootstrap::readUserConfig()['models'] ?? [];
        } catch (\Throwable) {
            // Settings that cannot be read leave the model that is running.
            $providers = $saved = [];
        }
        if ($running !== null) {
            $providers += [$running => []];
        }
        \ksort($providers);

        $aliases = ModelAliases::current();
        $items = [];
        foreach ($providers as $name => $config) {
            $name = (string) $name;
            $current = $name === $running && $backend instanceof EngineBackend ? $backend->model() : null;
            $default = $config['model'] ?? null;
            $models = ModelCatalog::merge(
                ModelChoice::paletteLabels(
                    $current,
                    \is_array($saved) && \is_string($saved[$name] ?? null) ? $saved[$name] : null,
                    \is_string($default) ? $default : null,
                ),
                $name === $running ? ModelCatalog::live($catalog) : null,
                ModelCatalog::litellm($name),
            );
            // A provider with no model to name can still be switched to: it runs its own.
            foreach ($models === [] ? [''] : $models as $model) {
                $also = $aliases->namesOf($model);
                $items[] = [
                    'provider' => $name,
                    'model' => $model,
                    'current' => $model === $current,
                    ...($also === [] ? [] : ['aliases' => $also]),
                ];
            }
        }

        return ['items' => $items];
    }

    private static function catalogOf(?Backend $backend): ?HasModelCatalog
    {
        $provider = $backend instanceof EngineBackend ? $backend->provider() : null;
        if ($provider instanceof FallbackProvider) {
            $provider = $provider->primary();
        }

        return $provider instanceof HasModelCatalog ? $provider : null;
    }
}
