<?php

namespace Tests\Libraries;

use App\Libraries\CloudposPlan;
use CodeIgniter\Test\CIUnitTestCase;

class CloudposPlanTest extends CIUnitTestCase
{
    private const END = 1_800_000_000;

    private function plan(int $now, string $kind = 'trial'): CloudposPlan
    {
        return CloudposPlan::fromArray([
            'kind'           => $kind,
            'seat_limit'     => 3,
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
