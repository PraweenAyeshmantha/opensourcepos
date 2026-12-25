<?php

namespace App\Libraries;

use CodeIgniter\Session\Session;
use Config\Encryption;
use Config\OSPOS;
use Config\Services;
use Throwable;

/**
 * A one-time code that shows the customer agrees to their points being used.
 *
 * It goes by SMS and by the store's own email, whichever the store set up and the customer has. A code belongs to one
 * sale, one customer and the points it was asked for; fewer points need no new code.
 */
class RedeemCode
{
    private const SESSION  = 'loyalty_redeem_code';
    private const VALID    = 300;
    private const VERIFIED = 900;
    private const RESEND   = 60;

    private readonly Session $session;

    public function __construct(private readonly string $saleUuid, private readonly int $customerId, private readonly float $points)
    {
        $this->session = session();
    }

    public static function canSend(array $settings): bool
    {
        return Sms_lib::isConfigured($settings) || Email_lib::storeSmtpConfigured($settings);
    }

    public function isVerified(): bool
    {
        $state = $this->state();

        return $state !== null && ! empty($state['verified']) && $state['verified'] > time() - self::VERIFIED;
    }

    /**
     * Where the code went, while it can still be used.
     *
     * @return list<string>
     */
    public function sentTo(): array
    {
        $state = $this->state();

        return $state !== null && isset($state['digest']) && $state['sent'] > time() - self::VALID ? $state['to'] : [];
    }

    /**
     * @return string|null the language key of what went wrong
     */
    public function send(object $customer, int $employeeId): ?string
    {
        $settings = config(OSPOS::class)->settings;
        $mobile   = Sms_lib::isConfigured($settings) ? (string) ($customer->mobile ?? '') : '';
        $email    = Email_lib::storeSmtpConfigured($settings) && filter_var($customer->email ?? '', FILTER_VALIDATE_EMAIL) !== false ? $customer->email : '';

        if ($mobile === '' && $email === '') {
            return 'Sales.redeem_code_no_contact';
        }

        $throttler = Services::throttler();
        $state     = $this->state();
        if (($state !== null && ($state['sent'] ?? 0) > time() - self::RESEND)
            || ! $throttler->check('redeem-code-customer-' . $this->customerId, 4, 900)
            || ! $throttler->check('redeem-code-employee-' . $employeeId, 40, 3600)) {
            return 'Sales.redeem_code_wait';
        }

        $code    = sprintf('%06d', random_int(0, 999999));
        $company = mb_substr(trim((string) ($settings['company'] ?? '')), 0, 40);
        $text    = lang('Sales.redeem_code_message', [$code, round($this->points, 2), $company]);
        $to      = [];

        if ($mobile !== '' && (new Sms_lib())->sendSMS((int) ltrim($mobile, '+'), $text)) {
            $to[] = '••• ' . substr($mobile, -3);
        }
        if ($email !== '' && $this->sendEmail($email, $text)) {
            $to[] = mb_substr($email, 0, 1) . '•••' . strrchr($email, '@');
        }
        if ($to === []) {
            return 'Sales.redeem_code_failed';
        }

        $this->session->set(self::SESSION, $this->owner() + ['digest' => $this->digest($code), 'sent' => time(), 'to' => $to]);

        return null;
    }

    /**
     * @return string|null the language key of what went wrong
     */
    public function check(string $code): ?string
    {
        if (! Services::throttler()->check('redeem-code-check-' . $this->customerId, 5, 300)) {
            return 'Sales.redeem_code_too_many';
        }
        if ($this->sentTo() === []) {
            return 'Sales.redeem_code_expired';
        }

        $state = $this->state();
        if (! hash_equals($state['digest'], $this->digest(preg_replace('/\D/', '', $code)))) {
            return 'Sales.redeem_code_wrong';
        }
        unset($state['digest']);
        $this->session->set(self::SESSION, ['verified' => time()] + $state);

        return null;
    }

    public function forget(): void
    {
        $this->session->remove(self::SESSION);
    }

    private function sendEmail(string $email, string $text): bool
    {
        try {
            return (new Email_lib())->sendEmail($email, lang('Sales.redeem_code_subject'), esc($text));
        } catch (Throwable $e) {
            log_message('error', 'Points code email not sent: ' . $e::class);

            return false;
        }
    }

    /**
     * The code in this session, unless it was for another sale or customer or for fewer points.
     */
    private function state(): ?array
    {
        $state = $this->session->get(self::SESSION);

        return is_array($state) && $state['sale'] === $this->saleUuid && $state['customer'] === $this->customerId && $state['points'] >= $this->points
            ? $state
            : null;
    }

    private function owner(): array
    {
        return ['sale' => $this->saleUuid, 'customer' => $this->customerId, 'points' => $this->points];
    }

    private function digest(string $code): string
    {
        return hash_hmac('sha256', $code, config(Encryption::class)->key);
    }
}
