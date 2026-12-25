<?php

namespace App\Controllers;

use App\Models\OfflineDevice;
use App\Models\OfflineSale;
use CodeIgniter\HTTP\Exceptions\HTTPException;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Receives the sales a computer made while it was offline. Any employee who may sell can send them; the pass inside
 * each sale says who made it.
 */
class Offline_sales extends Secure_Controller
{
    private const MAX_SALES = 50;

    public function __construct()
    {
        parent::__construct('sales');
    }

    /**
     * @noinspection PhpUnused
     */
    public function postReceive(): ResponseInterface
    {
        $token  = $this->request->getHeaderLine('X-Offline-Device');
        $device = $token === '' ? null : model(OfflineDevice::class)->findByToken($token);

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

        $senderId = (int) $this->session->get('person_id');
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
}
