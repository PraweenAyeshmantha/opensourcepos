<?php

namespace App\Filters;

use App\Libraries\CloudposPlan;
use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Locks a CloudPOS shop whose plan has ended (after the grace period): every
 * page, including sign-in, shows the locked notice instead. Does nothing for
 * self-hosted installs or shops without a plan file.
 */
class CloudposPlanLock implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        $plan = CloudposPlan::current();

        if ($plan === null || !$plan->isLocked()) {
            return null;
        }

        $response = service('response')->setStatusCode(403)->setHeader('Cache-Control', 'no-store');

        if ($request->isAJAX()) {
            return $response->setJSON([
                'success' => false,
                'message' => $plan->lockReason() === 'plan'
                    ? 'This CloudPOS shop is locked because its plan has ended.'
                    : 'This CloudPOS shop is paused. The shop owner can contact CloudPOS support.',
            ]);
        }

        return $response->setBody(view('cloudpos/locked', ['plan' => $plan]));
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
    }
}
