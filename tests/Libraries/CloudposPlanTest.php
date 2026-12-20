<?php

namespace Tests\Libraries;

use App\Libraries\CloudposPlan;
use CodeIgniter\Test\CIUnitTestCase;

class CloudposPlanTest extends CIUnitTestCase
{
    private const END = 1_800_000_000;

    private function plan(int $now, string $kind = 'trial', int $seats = 3): CloudposPlan
    {
        return CloudposPlan::fromArray([
            'kind'           => $kind,
            'seat_limit'     => $seats,
            'access_ends_at' => gmdate(DATE_ATOM, self::END),
            'grace_ends_at'  => gmdate(DATE_ATOM, self::END + 3 * 86400),
            'delete_at'      => gmdate(DATE_ATOM, self::END + 33 * 86400),
            'support_email'  => 'support@cloudpos.test',
        ], $now);
    }

    protected function tearDown(): void
    {
        CloudposPlan::useForTesting(null);
        parent::tearDown();
    }

    public function testStagesFollowTheDates(): void
    {
        $this->assertSame('active', $this->plan(self::END - 1)->stage());
        $this->assertSame('grace', $this->plan(self::END)->stage());
        $this->assertSame('grace', $this->plan(self::END + 3 * 86400 - 1)->stage());
        $this->assertSame('locked', $this->plan(self::END + 3 * 86400)->stage());
        $this->assertTrue($this->plan(self::END + 40 * 86400)->isLocked());
    }

    public function testDaysLeftRoundsUp(): void
    {
        $this->assertSame(30, $this->plan(self::END - 30 * 86400)->daysLeft());
        $this->assertSame(1, $this->plan(self::END - 60)->daysLeft());
        $this->assertSame(0, $this->plan(self::END + 60)->daysLeft());
    }

    public function testBannerDuringTrialGraceAndLock(): void
    {
        $trial = $this->plan(self::END - 20 * 86400)->banner();
        $this->assertSame('info', $trial['level']);
        $this->assertStringContainsString('20 days left', $trial['text']);
        $this->assertStringContainsString('up to 3 users', $trial['text']);

        $this->assertSame('warning', $this->plan(self::END - 2 * 86400)->banner()['level']);

        $grace = $this->plan(self::END + 86400)->banner();
        $this->assertSame('danger', $grace['level']);
        $this->assertStringContainsString('support@cloudpos.test', $grace['text']);

        $this->assertNull($this->plan(self::END + 5 * 86400)->banner(), 'A locked shop never renders pages, so it has no banner.');
        $this->assertNull($this->plan(self::END - 20 * 86400, 'paid')->banner(), 'A paid plan far from its end needs no banner.');
    }

    public function testUserLimitWording(): void
    {
        $one = $this->plan(self::END - 20 * 86400, 'trial', 1);
        $this->assertStringEndsWith('), 1 user.', $one->banner()['text']);
        $this->assertSame(
            'Your CloudPOS plan allows 1 user, including the owner. To add more users, see the plans in your account at '
                . $one->accountUrl() . ' or write to support@cloudpos.test.',
            $one->seatLimitMessage(),
        );
        $this->assertSame(
            'Your CloudPOS plan allows up to 3 users, including the owner. Delete an employee you no longer need to free a place.'
                . ' To add more users, see the plans in your account at ' . $one->accountUrl() . ' or write to support@cloudpos.test.',
            $this->plan(self::END - 20 * 86400)->seatLimitMessage(),
        );
    }

    public function testInvalidOrMissingPlanDoesNotRestrict(): void
    {
        $this->assertNull(CloudposPlan::fromArray(['seat_limit' => 3]));
        $this->assertNull(CloudposPlan::fromArray(['seat_limit' => 0, 'access_ends_at' => 'now', 'grace_ends_at' => 'now', 'delete_at' => 'now']));
        $this->assertNull(CloudposPlan::fromFile(sys_get_temp_dir() . '/missing-' . uniqid() . '.json'));

        $file = tempnam(sys_get_temp_dir(), 'plan');
        file_put_contents($file, '{not json');
        $this->assertNull(CloudposPlan::fromFile($file));
        unlink($file);
    }

    public function testSelfHostedInstallHasNoPlan(): void
    {
        // CLOUDPOS_TENANT_DIR is only defined by the CloudPOS SaaS boot file.
        $this->assertFalse(defined('CLOUDPOS_TENANT_DIR'));
        $this->assertNull(CloudposPlan::current());
    }

    private function v2(array $changes, int $now): ?CloudposPlan
    {
        return CloudposPlan::fromArray($changes + [
            'version'        => 2,
            'kind'           => 'trial',
            'seat_limit'     => 3,
            'access_ends_at' => gmdate(DATE_ATOM, self::END),
            'grace_ends_at'  => gmdate(DATE_ATOM, self::END + 3 * 86400),
            'delete_at'      => gmdate(DATE_ATOM, self::END + 33 * 86400),
            'locked'         => false,
            'lock_reason'    => null,
            'lock_message'   => '',
            'unlock_until'   => null,
            'support_email'  => 'support@cloudpos.test',
        ], $now);
    }

    public function testFreeForeverNeverEndsAndShowsNoBanner(): void
    {
        $plan = $this->v2(['kind' => 'comp', 'seat_limit' => 5, 'access_ends_at' => null, 'grace_ends_at' => null, 'delete_at' => null], self::END + 400 * 86400);

        $this->assertNotNull($plan);
        $this->assertTrue($plan->isComp());
        $this->assertSame('active', $plan->stage());
        $this->assertNull($plan->banner());
        $this->assertNull($plan->deleteAt());
        $this->assertSame(5, $plan->seatLimit());
    }

    public function testAdminLockAndSuspensionLockAtOnce(): void
    {
        $paused = $this->v2(['locked' => true, 'lock_reason' => 'admin', 'lock_message' => 'Call us', 'delete_at' => null], self::END - 10 * 86400);
        $this->assertTrue($paused->isLocked());
        $this->assertSame('admin', $paused->lockReason());
        $this->assertSame('Call us', $paused->lockMessage());
        $this->assertNull($paused->banner());

        $suspended = $this->v2(['kind' => 'comp', 'access_ends_at' => null, 'grace_ends_at' => null, 'delete_at' => null, 'locked' => true, 'lock_reason' => 'suspended'], self::END);
        $this->assertSame('suspended', $suspended->lockReason());

        $this->assertSame('plan', $this->plan(self::END + 5 * 86400)->lockReason());
        $this->assertNull($this->plan(self::END - 86400)->lockReason());
    }

    public function testTemporaryUnlockOpensALockedShopUntilItEnds(): void
    {
        $until = gmdate(DATE_ATOM, self::END + 10 * 86400);
        $open  = $this->v2(['unlock_until' => $until], self::END + 8 * 86400);
        $this->assertSame('grace', $open->stage());
        $this->assertTrue($open->isTemporarilyUnlocked());
        $this->assertSame('warning', $open->banner()['level']);
        $this->assertStringContainsString('keeps this shop open until', $open->banner()['text']);

        $this->assertTrue($this->v2(['unlock_until' => $until], self::END + 11 * 86400)->isLocked());
        $this->assertTrue($this->v2(['unlock_until' => $until, 'locked' => true, 'lock_reason' => 'admin'], self::END + 8 * 86400)->isLocked(), 'An admin lock wins over an unlock.');
    }

    public function testHeldShopHasNoDeletionDate(): void
    {
        $plan = $this->v2(['delete_at' => null], self::END + 50 * 86400);
        $this->assertTrue($plan->isLocked());
        $this->assertNull($plan->deleteAt());
    }

    public function testVersionTwoStillRejectsBadFiles(): void
    {
        $this->assertNull($this->v2(['access_ends_at' => null], self::END), 'Only free forever may have no dates.');
        $this->assertNull($this->v2(['delete_at' => 'not a date'], self::END));
        $this->assertNull($this->v2(['unlock_until' => ''], self::END));
    }

    public function testReadsThePlanFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'plan');
        file_put_contents($file, json_encode([
            'kind' => 'paid', 'seat_limit' => 7,
            'access_ends_at' => '2030-01-01T00:00:00+00:00', 'grace_ends_at' => '2030-01-04T00:00:00+00:00',
            'delete_at' => '2030-02-03T00:00:00+00:00',
        ]));
        $plan = CloudposPlan::fromFile($file, strtotime('2029-12-01T00:00:00Z'));
        unlink($file);

        $this->assertNotNull($plan);
        $this->assertFalse($plan->isTrial());
        $this->assertSame(7, $plan->seatLimit());
        $this->assertSame('active', $plan->stage());
    }
}
