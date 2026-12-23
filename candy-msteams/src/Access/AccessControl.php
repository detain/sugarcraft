<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Access;

use CandyCode\Bundles\MsTeams\MsTeams\Rest;
use CandyCode\Bundles\MsTeams\Support\Log;
use React\EventLoop\LoopInterface;
use SugarCraft\Plugins\Authorization\AccountPins;
use SugarCraft\Plugins\Authorization\AuthorizationConfig;
use SugarCraft\Plugins\Authorization\AuthorizationGate;
use SugarCraft\Plugins\Authorization\InvalidShapeException;
use SugarCraft\Plugins\Bridge\PeopleServeClient;
use SugarCraft\Plugins\Host\AuthorizesSessions;
use SugarCraft\Plugins\Host\HostServices;
use SugarCraft\Plugins\Support\ErrorLine;

/**
 * Access control as the `authorization` section asks for it, for all accounts of a running
 * channel: one gate, and the one connection to the host.
 *
 * Whatever is wrong with the section, the host or the store of account pins is found out
 * before anything starts. A bot whose access control does not work must not run without it.
 *
 * MUTABLE ON PURPOSE: it holds the doors of a running channel, to close them.
 */
final class AccessControl
{
    /** @var list<AccessDoor> */
    private array $doors = [];

    private function __construct(
        public readonly AuthorizationConfig $config,
        public readonly PeopleServeClient $people,
        private readonly AuthorizationGate $gate,
        private readonly LoopInterface $loop,
        private readonly Log $log,
    ) {
    }

    /** The way in for one account, with the credentials and the tenant of that account. */
    public function doorFor(Rest $rest, string $tenantId): AccessDoor
    {
        return $this->doors[] = new AccessDoor(
            $this->gate,
            $this->people,
            // One spelling, because the pins of people are kept by it.
            new MemberLookup($rest, \strtolower($tenantId), $this->config->cacheSeconds, $this->loop),
            $this->config->replyWhenRefused,
            $this->log,
        );
    }

    /**
     * Null when access control is off.
     *
     * @param array<mixed>                                $settings the `channels.msteams` section
     * @param \Closure(string, \Throwable): \Throwable $refuse   the bundle's own form of a host refusal
     *
     * @throws \RuntimeException why the channel must not start, for the operator's log
     */
    public static function fromSettings(#[\SensitiveParameter] array $settings, HostServices $host, string $stateDir, LoopInterface $loop, Log $log, \Closure $refuse): ?self
    {
        foreach (\is_array($settings['accounts'] ?? null) ? $settings['accounts'] : [] as $name => $row) {
            if (\is_array($row) && \array_key_exists('authorization', $row)) {
                throw new \RuntimeException('accounts.' . ErrorLine::flatten((string) $name) . '.authorization is not read: access control is set once for the whole channel, as channels.msteams.authorization');
            }
        }
        try {
            $config = AuthorizationConfig::fromArray($settings['authorization'] ?? null);
        } catch (InvalidShapeException $e) {
            throw new \RuntimeException('the access control settings are wrong: ' . $e->getMessage(), 0, $e);
        }
        if (!$config->enabled) {
            return null;
        }
        if (!$host instanceof AuthorizesSessions) {
            throw new \RuntimeException('access control is on, and this version of candy-code cannot hold a session to the permissions of each person');
        }
        try {
            $gate = AuthorizationGate::fromConfig($config, AccountPins::open(AccountPins::pathIn($stateDir, TeamsMember::PLATFORM)), $loop);
        } catch (\Throwable $e) {
            throw new \RuntimeException('access control is on and cannot work: ' . $e->getMessage(), 0, $e);
        }

        return new self($config, new PeopleServeClient($host, $gate, $log, $loop, $config->cacheSeconds, $refuse), $gate, $loop, $log);
    }

    /**
     * Whether the token of an activity was made for the address in it, as Microsoft's own SDK
     * checks: who somebody is gets asked there. A token that names none was not.
     *
     * @param array<mixed> $claims of the verified token
     */
    public static function isSignedFor(array $claims, string $serviceUrl): bool
    {
        $signed = \array_change_key_case($claims)['serviceurl'] ?? null;

        return \is_string($signed) && $serviceUrl !== '' && \rtrim($signed, '/') === \rtrim($serviceUrl, '/');
    }

    /** The channel stops. Ends what runs for anybody, before the gate forgets who they are. */
    public function close(): void
    {
        foreach ($this->doors as $door) {
            $door->close();
        }
        $this->people->close();
        $this->gate->close();
    }
}
