<?php

declare(strict_types=1);

namespace CandyCode\Bundles\MsTeams\Tests\MsTeams;

use CandyCode\Bundles\MsTeams\Tests\Fixture\FaceHarness;
use PHPUnit\Framework\TestCase;

/**
 * candy-msteams-STEP-29 (finding candy-msteams-031): the shared fixture can
 * now carry `channelData`, so the tenant door's fallback leg
 * (`conversation.tenantId ?? channelData.tenant.id`, docs/SPEC.md §8.1) is
 * visible through the harness every feature suite uses — not just through
 * MsTeamsAccountTest's private helpers.
 *
 * Observation point is the SERVE door: a refused activity is dropped before
 * the router, so it mints no session (FakeServe::$createSeen stays 0) and
 * earns no platform egress. A same-shaped activity that names the home
 * tenant is the control pair — it proves the refusal is the tenant door
 * doing its job, not a fixture that never reaches anything.
 */
final class ChannelBoundaryTest extends TestCase
{
    use FaceHarness;

    private const HOME_TENANT = 'tenant-a';

    protected function setUp(): void
    {
        $this->bootFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownFixtures();
    }

    public function testTheFixtureOmitsChannelDataUnlessTheCallerNamesOne(): void
    {
        // Byte-compatibility of the optional param: the default shape is
        // exactly the pre-STEP-29 body, so every existing call site is
        // untouched by construction.
        self::assertArrayNotHasKey('channelData', $this->activity('u1', 'plain'));
        self::assertSame(
            ['tenant' => ['id' => self::HOME_TENANT]],
            $this->activity('u1', 'shaped', 'personal', [], 'message', '', ['tenant' => ['id' => self::HOME_TENANT]])['channelData'],
            'a named channelData rides the body verbatim',
        );
    }

    public function testAForeignTenantActivityNamedOnlyInChannelDataIsDroppedBeforeTheSession(): void
    {
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing'], null, self::HOME_TENANT);

        $this->face->handleActivity($this->activity(
            'u1', 'hello from elsewhere', 'personal', [], 'message', '',
            ['tenant' => ['id' => 'tenant-b']],
        ));
        $this->settle(300);

        self::assertSame(0, $this->served->createSeen, 'a foreign-tenant activity must never mint a session');
        self::assertSame([], $this->callsTo('POST', '/v3/conversations'), 'and it must earn no platform egress either');
    }

    public function testAMatchingTenantSpelledOnlyInChannelDataReachesTheSession(): void
    {
        // The control pair: same shape, home tenant — the fallback leg READS
        // channelData and admits. Neuter the fallback leg and this goes red.
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing'], null, self::HOME_TENANT);

        $this->face->handleActivity($this->activity(
            'u1', 'hello from home', 'personal', [], 'message', '',
            ['tenant' => ['id' => self::HOME_TENANT]],
        ));
        $this->settle(300);

        self::assertSame(1, $this->served->createSeen, 'the home tenant named in channelData reaches the router');
    }

    public function testConversationTenantIdOutranksTheChannelDataTenant(): void
    {
        // The `??` precedence, pinned through the fixture: with a foreign
        // PRIMARY present the fallback never vouches for the activity.
        // Flip the ?? order and this goes red.
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing'], null, self::HOME_TENANT);

        $activity = $this->activity(
            'u1', 'mixed signals', 'personal', [], 'message', '',
            ['tenant' => ['id' => self::HOME_TENANT]],
        );
        $activity['conversation']['tenantId'] = 'tenant-b';
        $this->face->handleActivity($activity);
        $this->settle(300);

        self::assertSame(0, $this->served->createSeen, 'a home tenant in the fallback cannot launder a foreign conversation tenantId');
    }

    public function testTheChannelDataTenantIsMatchedCaseInsensitively(): void
    {
        // strcasecmp floor reached THROUGH the fallback leg (the primary-leg
        // case pair lives in MsTeamsAccountTest): GUID case is not stable.
        $this->startServe();
        $this->serveFace(['dmPolicy' => 'pairing'], null, self::HOME_TENANT);

        $this->face->handleActivity($this->activity(
            'u1', 'caps ride the fallback too', 'personal', [], 'message', '',
            ['tenant' => ['id' => 'TENANT-A']],
        ));
        $this->settle(300);

        self::assertSame(1, $this->served->createSeen, 'the fallback comparison is case-insensitive like the primary one');
    }
}
