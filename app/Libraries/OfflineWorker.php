<?php

namespace App\Libraries;

use CodeIgniter\HTTP\ResponseInterface;

/**
 * Serves the service worker of the offline register. It does not come straight from public/js, because a worker may
 * only serve pages below its own address unless the server allows more.
 */
class OfflineWorker
{
    /**
     * Browsers ask for this file by themselves after opening a page. Config/Routes.php calls it without a controller,
     * so no session starts: a new session ID here could sign out an employee who clicks at the same moment.
     */
    public static function response(): ResponseInterface
    {
        return service('response')
            ->setHeader('Cache-Control', 'no-cache')
            ->setHeader('Service-Worker-Allowed', (string) parse_url(base_url(), PHP_URL_PATH) ?: '/')
            ->setContentType('text/javascript')
            ->setBody((string) file_get_contents(FCPATH . 'js/offline/worker.js'));
    }
}
