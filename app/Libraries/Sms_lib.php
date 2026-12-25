<?php

namespace app\Libraries;

use Config\OSPOS;
use Config\Services;
use Throwable;

/**
 * Sends texts with the store's own account at an SMS company, set in Settings > Email & SMS.
 *
 * Only the companies listed here can be used. A free address would let a store make this server call its own network.
 */
class Sms_lib
{
    public const TEXT_LK   = 'textlk';
    public const NOTIFY_LK = 'notifylk';

    /**
     * Company names are not translated.
     */
    public const GATEWAYS = [self::TEXT_LK => 'Text.lk', self::NOTIFY_LK => 'Notify.lk'];

    private const TIMEOUT = 8;

    public static function isConfigured(array $settings): bool
    {
        $gateway = $settings['msg_gateway'] ?? '';

        return isset(self::GATEWAYS[$gateway])
            && ! empty($settings['msg_pwd'])
            && trim((string) ($settings['msg_src'] ?? '')) !== ''
            && ($gateway !== self::NOTIFY_LK || trim((string) ($settings['msg_uid'] ?? '')) !== '');
    }

    /**
     * @param int $phone with the country code, such as 94771234567
     *
     * @return bool whether the SMS company accepted the message
     */
    public function sendSMS(int $phone, string $message): bool
    {
        $settings = config(OSPOS::class)->settings;

        if (! self::isConfigured($settings) || $phone <= 0 || $message === '') {
            return false;
        }

        try {
            $key     = (string) Services::encrypter()->decrypt($settings['msg_pwd']);
            $sender  = trim((string) $settings['msg_src']);
            $unicode = preg_match('/[^\x00-\x7F]/', $message) === 1;

            [$url, $options] = $settings['msg_gateway'] === self::TEXT_LK
                ? ['https://app.text.lk/api/v3/sms/send', [
                    'headers' => ['Authorization' => 'Bearer ' . $key, 'Accept' => 'application/json'],
                    'json'    => ['recipient' => (string) $phone, 'sender_id' => $sender, 'type' => 'plain', 'message' => $message],
                ]]
                : ['https://app.notify.lk/api/v1/send', [
                    'form_params' => ['user_id' => trim((string) $settings['msg_uid']), 'api_key' => $key, 'sender_id' => $sender, 'to' => (string) $phone, 'message' => $message]
                        + ($unicode ? ['type' => 'unicode'] : []),
                ]];

            $response = Services::curlrequest()->request('POST', $url, $options + ['timeout' => self::TIMEOUT, 'connect_timeout' => 4, 'http_errors' => false, 'allow_redirects' => false]);
            $answer   = json_decode((string) $response->getBody(), true);
        } catch (Throwable $e) {
            // The message can hold the request, and with it the key.
            log_message('error', 'SMS not sent: ' . $e::class);

            return false;
        }

        if ($response->getStatusCode() < 300 && ($answer['status'] ?? '') === 'success') {
            return true;
        }

        log_message('error', 'SMS refused by {gateway}: HTTP {status}', ['gateway' => $settings['msg_gateway'], 'status' => $response->getStatusCode()]);

        return false;
    }
}
