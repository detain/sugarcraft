<?php

declare(strict_types=1);

namespace SugarCraft\Code\Host;

use SugarCraft\Plugins\Authorization\AccessPolicy;
use SugarCraft\Plugins\Authorization\Principal;

/**
 * The people authorized in one session, by authorization id. In memory only:
 * whoever is not in here has to be authorized again.
 */
final class SessionAuthorizations
{
    /** @var array<string, SessionAuthorization> */
    private array $byId = [];

    /**
     * Take in what a plugin says about a person now.
     *
     * The same platform, id and account is the same person and keeps the id.
     * Another account behind the same platform id is somebody else to the
     * site: they get an id of their own, and the old one is gone.
     *
     * @return array{0: SessionAuthorization, 1: ?SessionAuthorization} the person now, and as they were
     */
    public function authorize(Principal $principal, AccessPolicy $policy): array
    {
        $before = null;
        foreach ($this->byId as $known) {
            if ($known->principal->platform === $principal->platform && $known->principal->id === $principal->id) {
                $before = $known;
            }
        }
        if ($before !== null && $before->principal->account !== $principal->account) {
            unset($this->byId[$before->id]);
        }
        try {
            $now = $before !== null && isset($this->byId[$before->id])
                ? $before->described($principal, $policy)
                : SessionAuthorization::new($principal, $policy);
        } catch (\Throwable $e) {
            // What was true of them is not any more, whatever is.
            if ($before !== null) {
                $before->validity->end();
                unset($this->byId[$before->id]);
            }

            throw $e;
        }
        $this->byId[$now->id] = $now;
        if ($before !== null && $before->validity !== $now->validity) {
            $before->validity->end();
        }

        return [$now, $before];
    }

    /** Nobody is authorized any more, and nothing goes on that was started for them. */
    public function end(): void
    {
        foreach ($this->byId as $person) {
            $person->validity->end();
        }
        $this->byId = [];
    }

    public function find(?string $id): ?SessionAuthorization
    {
        return $id === null ? null : $this->byId[$id] ?? null;
    }

    /** Put $changed in the place of the person it was made from; nothing when they are gone. */
    public function replace(SessionAuthorization $changed): void
    {
        if (isset($this->byId[$changed->id])) {
            $this->byId[$changed->id] = $changed;
        }
    }
}
