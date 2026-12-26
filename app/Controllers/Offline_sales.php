<?php

namespace App\Controllers;

use App\Libraries\CloudposPlan;
use App\Libraries\OfflinePriceList;
use App\Libraries\OfflineSigner;
use App\Libraries\Sale_lib;
use App\Models\OfflineDevice;
use App\Models\OfflineSale;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\ResponseInterface;
use Config\OSPOS;

/**
 * Prepares computers for selling offline and receives the sales they made. Any employee who may sell can send them;
 * the pass inside each sale says who made it. The list of what arrived needs its own permission.
 */
class Offline_sales extends Secure_Controller
{
    private const MAX_SALES      = 50;
    private const MAX_FILE_SALES = 2000;
    private const LIST_LENGTH    = 200;

    public function __construct()
    {
        parent::__construct('sales');
    }

    /**
     * The sales that arrived, and what to check about them.
     */
    public function getIndex(): string
    {
        $this->requireListPermission();
        $offlineSales = model(OfflineSale::class);

        return view('offline/manage', ['sales' => $offlineSales->latest(self::LIST_LENGTH), 'toCheck' => $offlineSales->countToCheck(), 'limit' => self::LIST_LENGTH]);
    }

    /**
     * @noinspection PhpUnused
     */
    public function postCheck(string $offlineSaleId): ResponseInterface
    {
        $this->requireListPermission();
        model(OfflineSale::class)->markChecked((int) $offlineSaleId, $this->employeeId());

        return redirect()->to('offline_sales');
    }

    /**
     * @noinspection PhpUnused
     */
    public function postRetry(string $offlineSaleId): ResponseInterface
    {
        $this->requireListPermission();
        $result = model(OfflineSale::class)->retry((int) $offlineSaleId, $this->employeeId());

        return $result !== null && $result['status'] === OfflineSale::SAVED
            ? redirect()->to('offline_sales')->with('success', lang('Offline.retry_saved', ['POS ' . $result['sale_id']]))
            : redirect()->to('offline_sales')->with('error', lang('Offline.retry_failed'));
    }

    /**
     * Reads the file made with "Save a copy", for a computer that can no longer send its sales itself.
     *
     * @noinspection PhpUnused
     */
    public function postLoad(): ResponseInterface
    {
        $this->requireListPermission();
        $file   = $this->request->getFile('copy');
        $copy   = $file !== null && $file->isValid() ? json_decode((string) file_get_contents($file->getTempName()), true) : null;
        $sales  = is_array($copy) ? $copy['sales'] ?? null : null;
        $device = is_array($copy) && is_string($copy['device'] ?? null) ? model(OfflineDevice::class)->findByCode($copy['device']) : null;

        if ($device === null || ! is_array($sales) || ! array_is_list($sales) || count($sales) > self::MAX_FILE_SALES) {
            return redirect()->to('offline_sales')->with('error', lang('Offline.load_invalid'));
        }

        $offlineSales = model(OfflineSale::class);
        $counts       = [OfflineSale::SAVED => 0, OfflineSale::HELD => 0, OfflineSale::REFUSED => 0];

        foreach ($sales as $sale) {
            $counts[$offlineSales->receive($device, is_array($sale) ? $sale : [], $this->employeeId())['status']]++;
        }

        return redirect()->to('offline_sales')->with($counts[OfflineSale::REFUSED] > 0 ? 'error' : 'success', lang('Offline.load_result', array_values($counts)));
    }

    /**
     * Lets the offline screen ask whether the server is back and the employee still signed in.
     *
     * @noinspection PhpUnused
     */
    public function getPing(): ResponseInterface
    {
        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON(['ok' => true]);
    }

    /**
     * What a computer needs to sell offline: prices, settings and the pass of whoever is signed in.
     *
     * @noinspection PhpUnused
     */
    public function getCatalog(): ResponseInterface
    {
        $device = $this->device();

        if ($device === null) {
            return $this->response->setStatusCode(403)->setJSON(['reason' => 'device']);
        }

        $config    = config(OSPOS::class)->settings;
        $priceList = new OfflinePriceList($config);
        $location  = (new Sale_lib())->get_sale_location();
        $this->session->close();

        if (! OfflinePriceList::enabled($config) || $device->removed_at !== null) {
            return $this->response->setJSON(['off' => $device->removed_at === null ? 'disabled' : 'removed']);
        }

        if ($priceList->blockedReason() !== null) {
            return $this->response->setJSON(['off' => $priceList->blockedReason()]);
        }

        $signer = new OfflineSigner($device->signing_key, (int) $device->device_id);
        $now    = time();
        $list   = $priceList->build($signer, $location, $now, (string) $this->request->getGet('version'), (int) $this->request->getGet('listed_at'));
        $pass   = $signer->issuePass($this->employeeId(), $location, $now, $this->planLock());
        model(OfflineDevice::class)->markReady((int) $device->device_id);
        $employee = $this->global_view_data['user_info'];

        return $this->response->setHeader('Cache-Control', 'no-store')->setJSON($list + [
            'now'        => $now,
            'pass'       => $pass,
            'expires_at' => $signer->readPass($pass)['expires_at'],
            'cashier'    => trim("{$employee->first_name} {$employee->last_name}"),
            // The receipt shows less of the name, like Sales::postComplete() does.
            'receipt_name' => $employee->first_name . ' ' . mb_substr((string) $employee->last_name, 0, 1),
            'one_off'    => $this->employee->has_grant('items', $this->employeeId()),
            'device'     => ['code' => $device->code, 'name' => $device->name],
        ]);
    }

    /**
     * @noinspection PhpUnused
     */
    public function postReceive(): ResponseInterface
    {
        $device = $this->device();

        if ($device === null) {
            return $this->response->setStatusCode(403)->setJSON(['reason' => 'device']);
        }

        try {
            $sales = $this->request->getJSON(true)['sales'] ?? null;
        } catch (HTTPException) {
            $sales = null;
        }

        if (! is_array($sales) || ! array_is_list($sales) || count($sales) > self::MAX_SALES) {
            return $this->response->setStatusCode(400)->setJSON(['reason' => 'sales']);
        }

        $senderId = $this->employeeId();
        // Only read from here on: the register in the same browser must not wait for the whole batch.
        $this->session->close();

        $offlineSales = model(OfflineSale::class);
        $results      = [];

        foreach ($sales as $sale) {
            $results[] = ['id' => is_array($sale) ? $sale['id'] ?? null : null]
                + $offlineSales->receive($device, is_array($sale) ? $sale : [], $senderId);
        }

        return $this->response->setJSON(['results' => $results]);
    }

    private function device(): ?object
    {
        $token = $this->request->getHeaderLine('X-Offline-Device');

        return $token === '' ? null : model(OfflineDevice::class)->findByToken($token);
    }

    private function employeeId(): int
    {
        return (int) $this->global_view_data['user_info']->person_id;
    }

    private function requireListPermission(): void
    {
        if (! $this->employee->has_grant('sales_offline', $this->employeeId())) {
            throw new RedirectException('no_access/sales/sales_offline');
        }
    }

    /**
     * When the shop's plan locks it. A pass never lasts longer.
     */
    private function planLock(): ?int
    {
        $plan = CloudposPlan::current();

        if ($plan === null || $plan->graceEndsAt() === null) {
            return null;
        }

        return max($plan->graceEndsAt(), $plan->unlockUntil() ?? 0);
    }
}
