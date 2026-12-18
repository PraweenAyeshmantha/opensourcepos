<?php

namespace Tests\Filters;

use App\Filters\CloudposPlanLock;
use App\Libraries\CloudposPlan;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Test\CIUnitTestCase;

class CloudposPlanLockTest extends CIUnitTestCase
{
    protected function tearDown(): void
    {
        CloudposPlan::useForTesting(null);
        parent::tearDown();
    }

    private function planEndedDaysAgo(int $days): CloudposPlan
    {
        $end = time() - $days * 86400;

        return CloudposPlan::fromArray([
            'kind'           => 'trial',
            'seat_limit'     => 3,
            'access_ends_at' => gmdate(DATE_ATOM, $end),
            'grace_ends_at'  => gmdate(DATE_ATOM, $end + 3 * 86400),
            'delete_at'      => gmdate(DATE_ATOM, $end + 33 * 86400),
            'support_email'  => 'support@cloudpos.test',
            'account_url'    => 'https://cloudpos.test/signin',
        ]);
    }

    private function request(bool $ajax): IncomingRequest
    {
        $request = $this->createMock(IncomingRequest::class);
        $request->method('isAJAX')->willReturn($ajax);

        return $request;
    }

    public function testNoPlanPassesThrough(): void
    {
        CloudposPlan::useForTesting(null);
        $this->assertNull((new CloudposPlanLock())->before($this->request(false)));
    }

    public function testGracePeriodPassesThrough(): void
    {
        CloudposPlan::useForTesting($this->planEndedDaysAgo(1));
        $this->assertNull((new CloudposPlanLock())->before($this->request(false)));
    }

    public function testLockedShopShowsLockedPage(): void
    {
        CloudposPlan::useForTesting($this->planEndedDaysAgo(4));
        $response = (new CloudposPlanLock())->before($this->request(false));

        $this->assertInstanceOf(ResponseInterface::class, $response);
        $this->assertSame(403, $response->getStatusCode());
        $this->assertStringContainsString('id="cloudpos-locked"', $response->getBody());
        $this->assertStringContainsString('permanently deleted on', $response->getBody());
        $this->assertStringContainsString('support@cloudpos.test', $response->getBody());
    }

    public function testLockedShopRefusesAjax(): void
    {
        CloudposPlan::useForTesting($this->planEndedDaysAgo(10));
        $response = (new CloudposPlanLock())->before($this->request(true));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertFalse(json_decode($response->getBody(), true)['success']);
    }

    public function testPausedShopShowsWhyAndNoDeletionDate(): void
    {
        CloudposPlan::useForTesting(CloudposPlan::fromArray([
            'version' => 2, 'kind' => 'paid', 'seat_limit' => 8,
            'access_ends_at' => gmdate(DATE_ATOM, time() + 20 * 86400), 'grace_ends_at' => gmdate(DATE_ATOM, time() + 23 * 86400),
            'delete_at' => null, 'locked' => true, 'lock_reason' => 'admin', 'lock_message' => 'Payment check <b>pending</b>',
            'unlock_until' => null, 'support_email' => 'support@cloudpos.test', 'account_url' => 'https://cloudpos.test/signin',
        ]));
        $body = (string) (new CloudposPlanLock())->before($this->request(false))->getBody();

        $this->assertStringContainsString('This shop is paused', $body);
        $this->assertStringContainsString('Payment check &lt;b&gt;pending&lt;/b&gt;', $body);
        $this->assertStringNotContainsString('permanently deleted', $body);

        $ajax = (new CloudposPlanLock())->before($this->request(true));
        $this->assertStringContainsString('paused', json_decode($ajax->getBody(), true)['message']);
    }
}
